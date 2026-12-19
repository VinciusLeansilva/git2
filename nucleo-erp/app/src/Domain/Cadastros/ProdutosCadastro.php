<?php

declare(strict_types=1);

namespace Erp\Domain\Cadastros;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Domain\Precos;
use Erp\Domain\Produtos;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Cadastro de produtos e serviços: validação com mensagens por campo, gravação auditada com trava
 * otimista, fornecedores do produto, sugestões (código, NCM, tributação) e formação do preço pela margem.
 * Custo e margem só são lidos e gravados por quem tem produtos.ver_custos; os demais mantêm o valor salvo.
 */
final class ProdutosCadastro
{
    /** Origem da mercadoria (tabela da NF-e). */
    public const ORIGENS = [
        0 => '0 — Nacional',
        1 => '1 — Estrangeira, importação direta',
        2 => '2 — Estrangeira, comprada no mercado interno',
        3 => '3 — Nacional, conteúdo de importação de 40% a 70%',
        4 => '4 — Nacional, processo produtivo básico (PPB)',
        5 => '5 — Nacional, conteúdo de importação até 40%',
        6 => '6 — Estrangeira, importação direta sem similar (CAMEX)',
        7 => '7 — Estrangeira, mercado interno sem similar (CAMEX)',
        8 => '8 — Nacional, conteúdo de importação acima de 70%',
    ];

    /**
     * Valida e normaliza o formulário (ou uma linha de planilha). Lança ValidationException com todos os campos inválidos.
     * @param array<string,mixed> $in
     * @return array{dados:array<string,mixed>,fornecedores:?list<array<string,mixed>>}
     */
    public static function normalizar(array $in, ?int $id = null): array
    {
        $e = [];
        $txt = static fn (string $k, int $max): ?string => ($v = mb_substr(trim((string) ($in[$k] ?? '')), 0, $max)) !== '' ? $v : null;
        $dig = static fn (string $k): string => preg_replace('/\D/', '', (string) ($in[$k] ?? '')) ?? '';
        $atual = $id !== null ? (DB::one('SELECT * FROM produtos WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Produto não encontrado.')) : null;
        $custos = Auth::can('produtos.ver_custos');

        $tipo = strtoupper(trim((string) ($in['tipo'] ?? 'PRODUTO')));
        if (!isset(Produtos::TIPOS[$tipo])) {
            $e['tipo'] = 'Escolha produto ou serviço.';
            $tipo = 'PRODUTO';
        }
        $servico = $tipo === 'SERVICO';
        $nome = $txt('nome', 160);
        if ($nome === null || mb_strlen($nome) < 3) {
            $e['nome'] = 'Informe a descrição (pelo menos 3 caracteres).';
        }
        $categoria = self::referencia($in, 'categoria_id', 'categorias_produto', 'Escolha uma categoria ativa.', $atual, $e);
        $grupo = self::referencia($in, 'grupo_tributario_id', 'grupos_tributarios', 'Escolha um grupo tributário ativo.', $atual, $e);

        $codigo = mb_strtoupper(trim((string) ($in['codigo'] ?? '')));
        if ($codigo === '') {
            $codigo = self::sugestoes($categoria, $tipo)['codigo'];
        } elseif (!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,39}$/', $codigo) && $codigo !== mb_strtoupper((string) ($atual['codigo'] ?? ''))) {
            $e['codigo'] = 'Use até 40 letras sem acento, números, ponto, hífen ou sublinhado (sem espaços).';
        } elseif ($outro = DB::one('SELECT codigo, nome FROM produtos WHERE codigo = ? AND id <> ?', [$codigo, $id ?? 0])) {
            $e['codigo'] = sprintf('Este código já é do produto "%s".', $outro['nome']);
        }

        $gtin = strtoupper(trim((string) ($in['gtin'] ?? ''))) === 'SEM GTIN' ? '' : $dig('gtin');
        if ($gtin !== '') {
            if (!in_array(strlen($gtin), [8, 12, 13, 14], true)) {
                $e['gtin'] = 'O EAN tem 8, 12, 13 ou 14 dígitos.';
            } elseif (!Produtos::gtinValido($gtin)) {
                $e['gtin'] = 'EAN inválido: o dígito verificador não confere. Confira o número do código de barras.';
            } elseif ($o = DB::one('SELECT codigo, nome FROM produtos WHERE gtin IN (' . DB::in($gt = Produtos::variantesGtin($gtin)) . ') AND id <> ? LIMIT 1', [...$gt, $id ?? 0])) {
                $e['gtin'] = sprintf('Este EAN já está no produto %s — %s.', $o['codigo'], $o['nome']);
            }
        }
        $unidade = mb_strtoupper(trim((string) ($in['unidade'] ?? '')));
        $um = $unidade !== '' ? DB::one('SELECT sigla, ativo FROM unidades_medida WHERE sigla = ?', [$unidade]) : null;
        if (!$um || (!(int) $um['ativo'] && $unidade !== ($atual['unidade'] ?? null))) {
            $e['unidade'] = 'Escolha uma unidade de medida cadastrada.';
        }
        $frac = $in['fracionavel'] ?? null;
        $frac = $frac === null || $frac === '' ? null : (self::sim($frac) ? 1 : 0);

        // Dados que a NF-e exige do item: NCM, CEST (com ST), origem, grupo (CST/CFOP) e unidade tributável.
        $ncm = $dig('ncm');
        if ($ncm === '' && !$servico) {
            $e['ncm'] = 'Informe o NCM: sem ele a NF-e é rejeitada (8 dígitos, ex.: 8480.71.00).';
        } elseif ($ncm !== '' && strlen($ncm) !== 8) {
            $e['ncm'] = 'O NCM tem 8 dígitos (ex.: 8480.71.00).';
        } elseif ($ncm !== '' && ((int) substr($ncm, 0, 2) < 1 || (int) substr($ncm, 0, 2) > 97)) {
            $e['ncm'] = 'NCM inválido: o capítulo (2 primeiros dígitos) vai de 01 a 97.';
        }
        if (!$servico && $grupo === null && !isset($e['grupo_tributario_id'])) {
            $e['grupo_tributario_id'] = 'Escolha o grupo tributário: ele define CST e CFOP da NF-e.';
        }
        $cest = $dig('cest');
        if ($cest !== '' && strlen($cest) !== 7) {
            $e['cest'] = 'O CEST tem 7 dígitos (ex.: 01.999.00).';
        } elseif ($cest === '' && !$servico && $grupo !== null && self::grupoComSt($grupo)) {
            $e['cest'] = 'Este grupo tributário tem substituição tributária: informe o CEST.';
        }
        $uTrib = mb_strtoupper(trim((string) ($in['unidade_tributavel'] ?? '')));
        $fatorTrib = null;
        if ($uTrib !== '' && $uTrib !== $unidade) {
            if (!DB::val('SELECT 1 FROM unidades_medida WHERE sigla = ? AND (ativo = 1 OR sigla = ?)', [$uTrib, (string) ($atual['unidade_tributavel'] ?? '')])) {
                $e['unidade_tributavel'] = 'Escolha uma unidade de medida cadastrada.';
            }
            $fatorTrib = Dec::parse(trim((string) ($in['fator_tributavel'] ?? '')), 6);
            if ($fatorTrib === null || $fatorTrib <= 0) {
                $e['fator_tributavel'] = sprintf('Informe quantos %s equivalem a 1 %s (maior que zero).', $uTrib, $unidade !== '' ? $unidade : 'unidade comercial');
            }
        } else {
            $uTrib = '';
        }
        $origem = trim((string) ($in['origem'] ?? '0'));
        if ($origem === '' || !ctype_digit($origem) || !isset(self::ORIGENS[(int) $origem])) {
            $e['origem'] = 'Escolha a origem da mercadoria (0 a 8).';
        }

        $preco = self::numero($in, 'preco_venda', 2, 'Preço de venda inválido.', $e);
        $custo = $custos ? self::numero($in, 'custo_referencia', 4, 'Custo inválido.', $e) : null;
        $margem = $custos ? self::numero($in, 'margem_alvo_percentual', 4, 'Margem inválida.', $e) : null;
        if ($margem !== null && $margem >= 1_000_000) {
            $e['margem_alvo_percentual'] = 'A margem desejada precisa ser menor que 100%.';
        }
        if ($preco === null && $custo !== null && $custo > 0 && $margem !== null && !isset($e['margem_alvo_percentual'])) {
            $preco = Precos::sugerido($custo, $margem); // preço pela margem desejada (markup divisor)
        }
        $preco ??= 0;
        $promo = self::numero($in, 'preco_promocional', 2, 'Preço promocional inválido.', $e);
        $ini = self::data($in['promocao_inicio'] ?? null);
        $fim = self::data($in['promocao_fim'] ?? null);
        if ($promo !== null && $promo > 0) {
            if (!isset($e['preco_venda']) && $promo >= $preco) {
                $e['preco_promocional'] = 'O preço promocional precisa ser menor que o preço de venda.';
            }
            if ($ini === false) {
                $e['promocao_inicio'] = 'Data inválida.';
            }
            if ($fim === false) {
                $e['promocao_fim'] = 'Data inválida.';
            } elseif (is_string($ini) && is_string($fim) && $fim < $ini) {
                $e['promocao_fim'] = 'O fim da promoção não pode ser antes do início.';
            }
        } else {
            [$promo, $ini, $fim] = [null, null, null]; // sem preço promocional não há vigência
        }

        $controla = !$servico && self::sim($in['controla_estoque'] ?? ($atual['controla_estoque'] ?? '1'));
        $min = self::numero($in, 'estoque_minimo', 3, 'Quantidade inválida.', $e) ?? 0;
        $max = self::numero($in, 'estoque_maximo', 3, 'Quantidade inválida.', $e);
        if ($max !== null && $max < $min) {
            $e['estoque_maximo'] = 'O estoque máximo não pode ser menor que o mínimo.';
        }
        $med = [];
        foreach (['peso_bruto_kg', 'peso_liquido_kg', 'comprimento_mm', 'largura_mm', 'altura_mm'] as $k) {
            $med[$k] = self::numero($in, $k, 3, 'Medida inválida.', $e);
        }
        if ($med['peso_liquido_kg'] !== null && $med['peso_bruto_kg'] !== null && $med['peso_liquido_kg'] > $med['peso_bruto_kg']) {
            $e['peso_liquido_kg'] = 'O peso líquido não pode ser maior que o bruto.';
        }
        $fornecedores = !empty($in['_fornecedores']) ? self::fornecedores((array) ($in['fornecedores'] ?? []), $id, $custos, $e) : null;
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }

        $dados = [
            'tipo' => $tipo, 'codigo' => $codigo, 'gtin' => $gtin !== '' ? $gtin : null, 'nome' => $nome, 'descricao' => $txt('descricao', 2000),
            'observacoes' => $txt('observacoes', 5000), 'categoria_id' => $categoria, 'marca' => $txt('marca', 60), 'unidade' => $unidade,
            'fracionavel' => $frac, 'ncm' => !$servico && $ncm !== '' ? $ncm : null, 'cest' => !$servico && $cest !== '' ? $cest : null,
            'origem' => (int) $origem, 'grupo_tributario_id' => $grupo,
            'unidade_tributavel' => !$servico && $uTrib !== '' ? $uTrib : null,
            'fator_tributavel' => !$servico && $uTrib !== '' && $fatorTrib !== null ? Dec::fromScaled($fatorTrib, 6) : null, 'preco_venda' => Dec::money($preco),
            'preco_promocional' => $promo !== null ? Dec::money($promo) : null, 'promocao_inicio' => $ini ?: null, 'promocao_fim' => $fim ?: null,
            'controla_estoque' => $controla ? 1 : 0, 'estoque_minimo' => Dec::qty($controla ? $min : 0),
            'estoque_maximo' => $controla && $max !== null ? Dec::qty($max) : null, 'localizacao' => $controla ? $txt('localizacao', 40) : null,
        ];
        foreach ($med as $k => $v) {
            $dados[$k] = $v !== null ? Dec::qty($v) : null;
        }
        if ($custos) {
            $dados['custo_referencia'] = Dec::fromE4($custo ?? 0);
            $dados['margem_alvo_percentual'] = $margem !== null ? Dec::fromE4($margem) : null;
        }
        return ['dados' => $dados, 'fornecedores' => $fornecedores];
    }

    /**
     * Cria (id null) ou altera um produto. $versao = trava otimista do formulário de edição.
     * @param array<string,mixed> $in
     */
    public static function salvar(?int $id, array $in, ?int $versao = null, ?string $motivo = null): int
    {
        return DB::tx(static function () use ($id, $in, $versao, $motivo): int {
            $atual = null;
            if ($id !== null) {
                $atual = DB::one('SELECT id, versao FROM produtos WHERE id = ? FOR UPDATE', [$id]) ?? throw new HttpException(404, 'Produto não encontrado.');
                if ($versao !== null && (int) $atual['versao'] !== $versao) {
                    throw new HttpException(409, 'Este produto foi alterado por outra pessoa enquanto você editava. Recarregue a página para ver a versão atual e refaça a alteração.');
                }
            }
            ['dados' => $dados, 'fornecedores' => $fornecedores] = self::normalizar($in, $id);
            if ($id === null) {
                $id = Repo::insert('produtos', $dados, 'CRIAR', $motivo);
                $versaoGravada = null;
            } else {
                $versaoGravada = (int) Repo::update('produtos', $id, $dados, $versao)['versao'];
            }
            if ($fornecedores !== null && self::gravarFornecedores($id, $fornecedores) && $versaoGravada === (int) ($atual['versao'] ?? -1)) {
                DB::exec('UPDATE produtos SET versao = versao + 1, atualizado_em = ?, atualizado_por = ? WHERE id = ?', [DB::now(), Auth::id(), $id]);
            }
            return $id;
        });
    }

    /**
     * Sugestões para um produto novo na categoria: próximo código da série usada nela (ex.: CMP-010),
     * NCM, grupo tributário e unidade mais comuns.
     * @return array{codigo:string,ncm:?string,grupo_tributario_id:?int,unidade:?string}
     */
    /** CST/CSOSN do ICMS com substituição tributária (CEST obrigatório no item). */
    public const CST_ST = ['10', '30', '60', '70', '201', '202', '203', '500'];

    public static function grupoComSt(int $grupoId): bool
    {
        $cst = DB::val('SELECT icms_cst FROM grupos_tributarios WHERE id = ?', [$grupoId]);
        return $cst !== null && in_array((string) $cst, self::CST_ST, true);
    }

    public static function sugestoes(?int $categoriaId, string $tipo = 'PRODUTO'): array
    {
        $prefixos = [];
        if ($categoriaId) {
            foreach (DB::col('SELECT codigo FROM produtos WHERE categoria_id = ?', [$categoriaId]) as $c) {
                if (preg_match('/^([A-Z]{2,6})-\d+$/', (string) $c, $m)) {
                    $prefixos[$m[1]] = ($prefixos[$m[1]] ?? 0) + 1;
                }
            }
        }
        arsort($prefixos);
        $prefixo = (string) (array_key_first($prefixos) ?? ($tipo === 'SERVICO' ? 'SRV' : 'PRD'));
        $comum = static fn (string $col): mixed => $categoriaId ? DB::val(
            "SELECT $col FROM produtos WHERE categoria_id = ? AND tipo = ? AND ativo = 1 AND $col IS NOT NULL GROUP BY $col ORDER BY COUNT(*) DESC, $col LIMIT 1",
            [$categoriaId, $tipo === 'SERVICO' ? 'SERVICO' : 'PRODUTO']
        ) : null;
        $grupo = $comum('grupo_tributario_id');
        return [
            'codigo' => self::proximoCodigo($prefixo),
            'ncm' => $tipo === 'SERVICO' ? null : (($n = $comum('ncm')) !== null ? (string) $n : null),
            'grupo_tributario_id' => $grupo !== null ? (int) $grupo : null,
            'unidade' => ($u = $comum('unidade')) !== null ? (string) $u : null,
        ];
    }

    /** Próximo código livre da série (PRD-001, PRD-002…), respeitando a quantidade de dígitos já usada. @param list<string> $reservados */
    public static function proximoCodigo(string $prefixo, array $reservados = []): string
    {
        $max = 0;
        $largura = 3;
        foreach (array_merge(DB::col('SELECT codigo FROM produtos WHERE codigo LIKE ?', [$prefixo . '-%']), $reservados) as $c) {
            if (preg_match('/^' . preg_quote($prefixo, '/') . '-(\d+)$/', (string) $c, $m)) {
                $max = max($max, (int) $m[1]);
                $largura = max($largura, strlen($m[1]));
            }
        }
        return sprintf('%s-%0' . $largura . 'd', $prefixo, $max + 1);
    }

    /**
     * Calculadora de formação de preço: preço sugerido pela margem desejada (Precos::sugerido) e o inverso
     * (margem real de um preço, Precos::margem), com markup e margem depois dos impostos sobre a venda.
     * @return array{sugerido:?int,margem:?int,markup:?int,impostos:int,margem_liquida:?int}
     */
    public static function calcularPreco(?int $custoE4, ?int $margemE4, ?int $precoCents): array
    {
        $impostos = Dec::e4(Settings::get('vendas_aliquota_impostos', '0') ?: '0');
        $sugerido = $custoE4 !== null && $custoE4 > 0 && $margemE4 !== null && $margemE4 < 1_000_000 ? Precos::sugerido($custoE4, $margemE4) : null;
        $preco = $precoCents ?? $sugerido;
        $margem = $preco !== null && $custoE4 !== null ? Precos::margem($preco, $custoE4) : null;
        return [
            'sugerido' => $sugerido,
            'margem' => $margem,
            'markup' => $preco !== null && $custoE4 !== null && $custoE4 > 0 ? Dec::mulDiv($preco, 1_000_000, $custoE4) : null,
            'impostos' => $impostos,
            'margem_liquida' => $margem !== null ? $margem - $impostos : null,
        ];
    }

    /** "Sim/Não", "1/0", "on", "x"… → bool. */
    public static function sim(mixed $v): bool
    {
        return in_array(mb_strtolower(trim((string) $v)), ['1', 'on', 'true', 'sim', 's', 'yes', 'y', 'x'], true);
    }

    // ------------------------------------------------------------------ partes internas

    /**
     * @param list<mixed> $linhas
     * @param array<string,string> $e
     * @return list<array<string,mixed>>
     */
    private static function fornecedores(array $linhas, ?int $produtoId, bool $custos, array &$e): array
    {
        $out = [];
        $vistos = [];
        $salvos = [];
        if ($produtoId !== null) {
            foreach (DB::all('SELECT parceiro_id, ultimo_custo FROM produtos_fornecedores WHERE produto_id = ?', [$produtoId]) as $r) {
                $salvos[(int) $r['parceiro_id']] = $r['ultimo_custo'];
            }
        }
        foreach (array_values($linhas) as $i => $l) {
            $l = is_array($l) ? $l : [];
            $pid = (int) ($l['parceiro_id'] ?? 0);
            $cod = mb_substr(trim((string) ($l['codigo_fornecedor'] ?? '')), 0, 60);
            $custoTxt = trim((string) ($l['ultimo_custo'] ?? ''));
            $prazo = trim((string) ($l['prazo_entrega_dias'] ?? ''));
            if ($pid <= 0 && $cod === '' && $custoTxt === '' && $prazo === '') {
                continue; // linha em branco
            }
            $k = 'fornecedores.' . $i;
            $p = $pid > 0 ? DB::one('SELECT nome, fornecedor, ativo FROM parceiros WHERE id = ?', [$pid]) : null;
            if (!$p || !(int) $p['fornecedor'] || !(int) $p['ativo']) {
                $e[$k] = 'Escolha um fornecedor ativo na lista.';
                continue;
            }
            if (isset($vistos[$pid])) {
                $e[$k] = sprintf('%s aparece mais de uma vez.', $p['nome']);
                continue;
            }
            $vistos[$pid] = true;
            if ($cod !== '' && ($o = DB::one(
                'SELECT pr.codigo, pr.nome FROM produtos_fornecedores pf JOIN produtos pr ON pr.id = pf.produto_id WHERE pf.parceiro_id = ? AND pf.codigo_fornecedor = ? AND pf.produto_id <> ?',
                [$pid, $cod, $produtoId ?? 0]
            ))) {
                $e[$k] = sprintf('%s já usa o código %s no produto %s — %s.', $p['nome'], $cod, $o['codigo'], $o['nome']);
            }
            if ($prazo !== '' && (!ctype_digit($prazo) || (int) $prazo > 365)) {
                $e[$k] = 'Prazo de entrega em dias (0 a 365).';
            }
            $linha = ['parceiro_id' => $pid, 'codigo_fornecedor' => $cod !== '' ? $cod : null, 'prazo_entrega_dias' => $prazo !== '' && ctype_digit($prazo) ? (int) $prazo : null];
            if ($custos) {
                $c = $custoTxt !== '' ? Dec::parse($custoTxt, 4) : null;
                if ($custoTxt !== '' && ($c === null || $c < 0)) {
                    $e[$k] = 'Último custo inválido.';
                }
                $linha['ultimo_custo'] = $c !== null && $c >= 0 ? Dec::fromE4($c) : null;
            } else {
                $linha['ultimo_custo'] = $salvos[$pid] ?? null; // sem permissão de custos: mantém o que estava gravado
            }
            $out[] = $linha;
        }
        return $out;
    }

    /** Sincroniza os fornecedores do produto; registra a mudança no histórico do produto. @param list<array<string,mixed>> $lista */
    private static function gravarFornecedores(int $produtoId, array $lista): bool
    {
        $resumo = static fn (): string => implode('; ', array_map(
            static fn (array $r): string => $r['nome'] . ($r['codigo_fornecedor'] ? ' (cód. ' . $r['codigo_fornecedor'] . ')' : '') . ($r['prazo_entrega_dias'] !== null ? ', ' . $r['prazo_entrega_dias'] . ' dias' : ''),
            DB::all('SELECT p.nome, pf.codigo_fornecedor, pf.prazo_entrega_dias FROM produtos_fornecedores pf JOIN parceiros p ON p.id = pf.parceiro_id WHERE pf.produto_id = ? ORDER BY p.nome', [$produtoId])
        ));
        $antes = $resumo();
        $atuais = [];
        foreach (DB::all('SELECT * FROM produtos_fornecedores WHERE produto_id = ? ORDER BY id', [$produtoId]) as $r) {
            $atuais[(int) $r['parceiro_id']][] = $r;
        }
        foreach ($lista as $f) {
            $atuais[$f['parceiro_id']] ??= [];
            $existente = array_shift($atuais[$f['parceiro_id']]);
            $dados = ['codigo_fornecedor' => $f['codigo_fornecedor'], 'prazo_entrega_dias' => $f['prazo_entrega_dias'], 'ultimo_custo' => $f['ultimo_custo']];
            if ($existente === null) {
                DB::insert('produtos_fornecedores', ['produto_id' => $produtoId, 'parceiro_id' => $f['parceiro_id']] + $dados);
            } else {
                DB::update('produtos_fornecedores', $dados, 'id = ?', [(int) $existente['id']]);
            }
        }
        foreach ($atuais as $sobra) {
            foreach ($sobra as $r) {
                DB::exec('DELETE FROM produtos_fornecedores WHERE id = ?', [(int) $r['id']]);
            }
        }
        $depois = $resumo();
        if ($antes === $depois) {
            return false;
        }
        Audit::record('produtos', $produtoId, 'EDITAR', ['fornecedores' => $antes !== '' ? $antes : null], ['fornecedores' => $depois !== '' ? $depois : null]);
        return true;
    }

    /** @param array<string,mixed> $in @param array<string,mixed>|null $atual @param array<string,string> $e */
    private static function referencia(array $in, string $campo, string $tabela, string $erro, ?array $atual, array &$e): ?int
    {
        $v = (int) ($in[$campo] ?? 0);
        if ($v <= 0) {
            return null;
        }
        $ativo = DB::val("SELECT ativo FROM `$tabela` WHERE id = ?", [$v]);
        if ($ativo === null || (!(int) $ativo && $v !== (int) ($atual[$campo] ?? 0))) {
            $e[$campo] = $erro;
        }
        return $v;
    }

    /** Número digitado (pt-BR) na escala; null se vazio. @param array<string,mixed> $in @param array<string,string> $e */
    private static function numero(array $in, string $campo, int $escala, string $erro, array &$e): ?int
    {
        $txt = trim((string) ($in[$campo] ?? ''));
        if ($txt === '') {
            return null;
        }
        $v = Dec::parse($txt, $escala);
        if ($v === null || $v < 0) {
            $e[$campo] = $v !== null ? 'Não pode ser negativo.' : $erro;
            return null;
        }
        return $v;
    }

    /** dd/mm/aaaa ou aaaa-mm-dd → aaaa-mm-dd; null se vazio; false se inválida. */
    private static function data(mixed $v): string|false|null
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $dt && $dt->format('Y-m-d') === $v ? $v : false;
    }
}
