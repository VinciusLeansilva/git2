<?php

declare(strict_types=1);

namespace Erp\Domain\Cadastros;

use Erp\Core\App;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Str;
use Erp\Core\ValidationException;
use Erp\Platform\Auth;

/**
 * Importação de produtos por planilha CSV: modelo para baixar, prévia linha a linha com os erros de cada
 * campo e gravação só das linhas válidas (cada produto entra auditado como criação, com a linha de origem).
 * O arquivo enviado fica fora da pasta pública (storage/private/importacoes) até a confirmação.
 */
final class ProdutosImportacao
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_LINHAS = 2000;

    /** Cabeçalho do modelo: chave normalizada (Csv::read) => [rótulo, campo do cadastro]. */
    public const COLUNAS = [
        'tipo' => ['Tipo', 'tipo'], 'codigo' => ['Código', 'codigo'], 'descricao' => ['Descrição', 'nome'], 'ean' => ['EAN', 'gtin'],
        'unidade' => ['Unidade', 'unidade'], 'fracionavel' => ['Fracionável', 'fracionavel'],
        'unidade_tributavel' => ['Unidade tributável', 'unidade_tributavel'], 'fator_tributavel' => ['Fator tributável', 'fator_tributavel'], 'categoria' => ['Categoria', 'categoria_id'],
        'marca' => ['Marca', 'marca'], 'ncm' => ['NCM', 'ncm'], 'cest' => ['CEST', 'cest'], 'origem' => ['Origem', 'origem'],
        'grupo_tributario' => ['Grupo tributário', 'grupo_tributario_id'], 'preco_de_venda' => ['Preço de venda', 'preco_venda'],
        'custo' => ['Custo', 'custo_referencia'], 'margem_desejada' => ['Margem desejada (%)', 'margem_alvo_percentual'],
        'preco_promocional' => ['Preço promocional', 'preco_promocional'], 'promocao_inicio' => ['Promoção início', 'promocao_inicio'],
        'promocao_fim' => ['Promoção fim', 'promocao_fim'], 'controla_estoque' => ['Controla estoque', 'controla_estoque'],
        'estoque_minimo' => ['Estoque mínimo', 'estoque_minimo'], 'estoque_maximo' => ['Estoque máximo', 'estoque_maximo'],
        'localizacao' => ['Localização', 'localizacao'], 'peso_bruto_kg' => ['Peso bruto (kg)', 'peso_bruto_kg'],
        'peso_liquido_kg' => ['Peso líquido (kg)', 'peso_liquido_kg'], 'descricao_complementar' => ['Descrição complementar', 'descricao'],
        'observacoes' => ['Observações', 'observacoes'],
    ];

    /** Outros nomes de coluna aceitos (planilhas de outros sistemas). */
    private const SINONIMOS = [
        'nome' => 'descricao', 'produto' => 'descricao', 'gtin' => 'ean', 'ean_gtin' => 'ean', 'codigo_de_barras' => 'ean', 'sku' => 'codigo',
        'preco' => 'preco_de_venda', 'preco_venda' => 'preco_de_venda', 'custo_de_referencia' => 'custo', 'margem' => 'margem_desejada',
        'estoque_min' => 'estoque_minimo', 'estoque_max' => 'estoque_maximo', 'grupo' => 'grupo_tributario', 'un' => 'unidade',
    ];

    /** Planilha-modelo com o cabeçalho e duas linhas de exemplo (que a prévia recusa se não forem apagadas). */
    public static function modelo(): string
    {
        return Csv::toString(array_column(self::COLUNAS, 0), [
            ['Produto', 'EXEMPLO-001', 'Coluna-guia temperada Ø25 × 150 mm', '7894900011517', 'UN', 'Não', '', '', 'Componentes para moldes', 'Marca do fabricante', '73269090', '',
                '0', 'Simples Nacional — revenda de mercadorias', '118,90', '62,50', '45', '', '', '', 'Sim', '10', '40', 'A-03', '0,42', '0,40', '', 'Apague esta linha'],
            ['Serviço', 'EXEMPLO-002', 'Retífica plana (hora)', '', 'H', 'Sim', '', '', 'Serviços de ferramentaria', '', '', '',
                '0', '', '160,00', '', '', '', '', '', 'Não', '', '', '', '', '', '', 'Apague esta linha'],
        ]);
    }

    /**
     * Valida o arquivo enviado (tamanho, extensão e conteúdo de texto) e guarda fora da pasta pública.
     * @param array<string,mixed> $upload item de $_FILES
     * @return string token da importação
     */
    public static function receber(array $upload): string
    {
        $erro = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($erro === UPLOAD_ERR_NO_FILE || empty($upload['tmp_name'])) {
            throw ValidationException::one('arquivo', 'Escolha a planilha (arquivo .csv) para enviar.');
        }
        if ($erro === UPLOAD_ERR_INI_SIZE || $erro === UPLOAD_ERR_FORM_SIZE || (int) ($upload['size'] ?? 0) > self::MAX_BYTES) {
            throw ValidationException::one('arquivo', 'Arquivo grande demais (máximo 2 MB). Divida a planilha em partes.');
        }
        if ($erro !== UPLOAD_ERR_OK || (PHP_SAPI !== 'cli' && !is_uploaded_file((string) $upload['tmp_name']))) {
            throw ValidationException::one('arquivo', 'O envio do arquivo falhou. Tente de novo.');
        }
        $tmp = (string) $upload['tmp_name'];
        $ext = strtolower(pathinfo((string) ($upload['name'] ?? ''), PATHINFO_EXTENSION));
        $inicio = (string) file_get_contents($tmp, false, null, 0, 8192);
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($ext, ['csv', 'txt'], true) || str_contains($inicio, "\0") || !preg_match('#^(text/|application/(csv|vnd\.ms-excel)$)#', $mime)) {
            throw ValidationException::one('arquivo', 'Envie um arquivo CSV (no Excel: Salvar como › CSV UTF-8, separado por ponto e vírgula).');
        }
        $dir = self::pasta();
        foreach (glob($dir . '/produtos-*.csv') ?: [] as $velho) {
            if (filemtime($velho) < time() - 86400) {
                @unlink($velho);
            }
        }
        $token = bin2hex(random_bytes(16));
        if (!copy($tmp, $dir . '/produtos-' . $token . '.csv')) {
            throw new \RuntimeException('Não foi possível guardar a planilha para a prévia.');
        }
        return $token;
    }

    /** Caminho do arquivo de uma importação em andamento. */
    public static function arquivo(string $token): string
    {
        $f = self::pasta() . '/produtos-' . $token . '.csv';
        if (!preg_match('/^[a-f0-9]{32}$/', $token) || !is_file($f)) {
            throw new HttpException(409, 'A prévia expirou ou já foi importada. Envie a planilha de novo.');
        }
        return $f;
    }

    public static function descartar(string $token): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token)) {
            @unlink(self::pasta() . '/produtos-' . $token . '.csv');
        }
    }

    /**
     * Prévia: valida cada linha com as mesmas regras do cadastro, sem gravar.
     * @return array{linhas:list<array{linha:int,codigo:string,nome:string,preco:string,erros:array<string,string>,in:array<string,mixed>}>,validas:int,invalidas:int,ignoradas:list<string>,sem_custos:bool}
     */
    public static function analisar(string $arquivo): array
    {
        try {
            $rows = Csv::read($arquivo, self::MAX_LINHAS);
        } catch (ValidationException $e) {
            throw ValidationException::one('arquivo', $e->errors['file'] ?? $e->getMessage());
        }
        $chaves = $rows ? array_keys(array_diff_key($rows[0], ['_line' => 1])) : [];
        $chaves = array_map(static fn (string $k): string => self::SINONIMOS[$k] ?? $k, $chaves);
        if (!$rows) {
            throw ValidationException::one('arquivo', 'A planilha está vazia: a primeira linha deve ser o cabeçalho e as seguintes, os produtos.');
        }
        if (!in_array('descricao', $chaves, true)) {
            throw ValidationException::one('arquivo', 'A planilha não tem a coluna "Descrição". Baixe o modelo e copie seus dados para ele.');
        }
        $custos = Auth::can('produtos.ver_custos');
        $out = ['linhas' => [], 'validas' => 0, 'invalidas' => 0, 'sem_custos' => false,
            'ignoradas' => array_values(array_filter($chaves, static fn (string $k): bool => !isset(self::COLUNAS[$k])))];
        $codigos = [];
        $eans = [];
        foreach ($rows as $row) {
            $linha = (int) $row['_line'];
            $cols = [];
            foreach ($row as $k => $v) {
                $cols[self::SINONIMOS[$k] ?? $k] = $v;
            }
            [$in, $erros] = self::mapear($cols);
            $out['sem_custos'] = $out['sem_custos'] || (!$custos && (($cols['custo'] ?? '') !== '' || ($cols['margem_desejada'] ?? '') !== ''));
            if ($in['codigo'] === '') {
                $in['codigo'] = ProdutosCadastro::proximoCodigo(self::prefixo($in), array_keys($codigos));
            }
            $codigo = mb_strtoupper($in['codigo']);
            if (str_starts_with($codigo, 'EXEMPLO')) {
                $erros['codigo'] = 'Linha de exemplo do modelo: apague-a antes de importar.';
            } elseif (isset($codigos[$codigo])) {
                $erros['codigo'] = sprintf('Código repetido na linha %d da planilha.', $codigos[$codigo]);
            }
            $ean = preg_replace('/\D/', '', (string) ($in['gtin'] ?? '')) ?? '';
            if ($ean !== '' && isset($eans[$ean])) {
                $erros['gtin'] = sprintf('EAN repetido na linha %d da planilha.', $eans[$ean]);
            }
            try {
                ProdutosCadastro::normalizar($in);
            } catch (ValidationException $e) {
                $erros += $e->errors;
            }
            $codigos[$codigo] ??= $linha;
            if ($ean !== '') {
                $eans[$ean] ??= $linha;
            }
            $rotulos = array_column(self::COLUNAS, 0, 1);
            $msgs = [];
            foreach ($erros as $campo => $msg) {
                $msgs[$rotulos[$campo] ?? ucfirst(str_replace('_', ' ', $campo))] = $msg;
            }
            $out['linhas'][] = ['linha' => $linha, 'codigo' => $codigo, 'nome' => (string) ($in['nome'] ?? ''), 'preco' => (string) ($in['preco_venda'] ?? ''), 'erros' => $msgs, 'in' => $in];
            $msgs ? $out['invalidas']++ : $out['validas']++;
        }
        return $out;
    }

    /**
     * Grava as linhas válidas (em uma transação) e devolve o resultado com as linhas recusadas.
     * @return array{criados:list<int>,recusadas:list<array<string,mixed>>}
     */
    public static function importar(string $arquivo, string $nomeOriginal): array
    {
        return DB::tx(static function () use ($arquivo, $nomeOriginal): array {
            $analise = self::analisar($arquivo);
            $criados = [];
            $nome = mb_substr(basename($nomeOriginal), 0, 120);
            foreach ($analise['linhas'] as $l) {
                if (!$l['erros']) {
                    $criados[] = ProdutosCadastro::salvar(null, $l['in'], null, sprintf('Importado da planilha "%s" (linha %d)', $nome, $l['linha']));
                }
            }
            return ['criados' => $criados, 'recusadas' => array_values(array_filter($analise['linhas'], static fn (array $l): bool => (bool) $l['erros']))];
        });
    }

    /**
     * Relatório das linhas com erro, no mesmo formato para corrigir e reenviar.
     * @param list<array<string,mixed>> $linhas
     * @return list<list<string>>
     */
    public static function relatorio(array $linhas): array
    {
        $out = [];
        foreach ($linhas as $l) {
            if ($l['erros']) {
                $out[] = [(string) $l['linha'], $l['codigo'], $l['nome'], implode(' | ', array_map(static fn (string $c, string $m): string => "$c: $m", array_keys($l['erros']), $l['erros']))];
            }
        }
        return $out;
    }

    /**
     * Linha da planilha → campos do cadastro (+ erros de referência: categoria e grupo tributário por nome).
     * @param array<string,string> $c
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private static function mapear(array $c): array
    {
        $in = ['codigo' => ''];
        $erros = [];
        foreach (self::COLUNAS as $chave => [, $campo]) {
            if (isset($c[$chave]) && trim($c[$chave]) !== '') {
                $in[$campo] = trim($c[$chave]);
            }
        }
        $tipo = strtoupper(Str::ascii((string) ($in['tipo'] ?? 'PRODUTO')));
        $in['tipo'] = str_starts_with($tipo, 'SERV') ? 'SERVICO' : (str_starts_with($tipo, 'PROD') ? 'PRODUTO' : $tipo);
        if (isset($in['categoria_id'])) {
            $cat = Categorias::porNome((string) $in['categoria_id']);
            if ($cat === null) {
                $erros['categoria_id'] = sprintf('Categoria "%s" não encontrada (use o nome exato de uma categoria ativa).', $in['categoria_id']);
            }
            $in['categoria_id'] = $cat;
        }
        if (isset($in['grupo_tributario_id'])) {
            $g = (string) $in['grupo_tributario_id'];
            $id = ctype_digit($g) ? DB::val('SELECT id FROM grupos_tributarios WHERE id = ? AND ativo = 1', [(int) $g])
                : DB::val('SELECT id FROM grupos_tributarios WHERE nome = ? AND ativo = 1 LIMIT 1', [$g]);
            if (!$id) {
                $erros['grupo_tributario_id'] = sprintf('Grupo tributário "%s" não encontrado.', $g);
            }
            $in['grupo_tributario_id'] = $id ? (int) $id : null;
        }
        // Sem unidade na planilha: a mais usada na categoria (serviços por hora, aços em KG...) ou UN.
        $in['unidade'] ??= ProdutosCadastro::sugestoes(is_int($in['categoria_id'] ?? null) ? $in['categoria_id'] : null, (string) $in['tipo'])['unidade'] ?? 'UN';
        if (isset($in['origem'])) {
            $in['origem'] = preg_replace('/^\s*(\d).*$/s', '$1', (string) $in['origem']); // aceita "0 — Nacional"
        }
        return [$in, $erros];
    }

    /** @param array<string,mixed> $in */
    private static function prefixo(array $in): string
    {
        $sug = ProdutosCadastro::sugestoes(is_int($in['categoria_id'] ?? null) ? $in['categoria_id'] : null, (string) $in['tipo']);
        return (string) preg_replace('/-\d+$/', '', $sug['codigo']);
    }

    private static function pasta(): string
    {
        $dir = App::storagePath('private/importacoes');
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException('Não foi possível criar a pasta de importações.');
        }
        return $dir;
    }
}
