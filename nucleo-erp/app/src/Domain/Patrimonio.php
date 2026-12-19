<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\App;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Empresa;
use Erp\Platform\Periodo;
use Erp\Platform\Repo;
use Erp\Support\Dec;
use Throwable;

/**
 * Patrimônio: depreciação linear mensal dos bens (provisão na conta de depreciação, rateada
 * ao centro de custo do bem). O último mês absorve o arredondamento.
 */
final class Patrimonio
{
    public const CATEGORIAS = [
        'EQUIPAMENTO' => 'Máquina / equipamento', 'FERRAMENTA' => 'Ferramenta / dispositivo', 'INSTRUMENTO' => 'Instrumento de medição',
        'INFORMATICA' => 'Informática', 'MOVEL' => 'Móveis e utensílios', 'VEICULO' => 'Veículo', 'IMOVEL' => 'Imóvel / instalações', 'OUTRO' => 'Outro',
    ];
    public const STATUS = [
        'DISPONIVEL' => ['Disponível', 'green'], 'EMPRESTADO' => ['Emprestado', 'blue'],
        'EM_MANUTENCAO' => ['Em manutenção', 'orange'], 'BAIXADO' => ['Baixado', 'gray'],
    ];
    public const CONDICOES = ['NOVO' => 'Novo', 'BOM' => 'Bom', 'REGULAR' => 'Regular', 'RUIM' => 'Ruim'];

    /**
     * Valida o cadastro do bem (junta todos os erros). Depois da primeira depreciação, custo e data de aquisição
     * ficam travados; vida útil e residual podem mudar (efeito daqui para a frente), sem ficar abaixo do já depreciado.
     * @param array<string,mixed> $in
     * @param array<string,mixed>|null $atual
     * @return array<string,mixed> colunas de bens
     */
    public static function normalizarBem(array $in, ?array $atual = null): array
    {
        $e = [];
        $txt = static fn (string $k, int $max): ?string => ($v = mb_substr(trim((string) ($in[$k] ?? '')), 0, $max)) !== '' ? $v : null;
        $empresa = $atual ? (int) $atual['empresa_id'] : Empresa::id();

        $codigo = $txt('codigo', 40);
        if ($codigo === null) {
            $codigo = self::proximoCodigo($empresa);
        } elseif (!preg_match('/^[A-Za-z0-9._\/-]+$/', $codigo)) {
            $e['codigo'] = 'Use letras, números, ponto, barra ou hífen (sem espaços).';
        } else {
            $codigo = mb_strtoupper($codigo);
            $outro = DB::one('SELECT id, nome FROM bens WHERE empresa_id = ? AND codigo = ? AND id <> ?', [$empresa, $codigo, (int) ($atual['id'] ?? 0)]);
            if ($outro) {
                $e['codigo'] = sprintf('Código já usado por "%s".', $outro['nome']);
            }
        }
        $nome = $txt('nome', 160);
        if ($nome === null || mb_strlen($nome) < 3) {
            $e['nome'] = 'Descreva o bem (ex.: "Micrômetro externo 25–50 mm").';
        }
        $categoria = (string) ($in['categoria'] ?? '');
        if (!isset(self::CATEGORIAS[$categoria])) {
            $e['categoria'] = 'Escolha a categoria.';
        }
        $condicao = (string) ($in['condicao'] ?? 'BOM');
        if (!isset(self::CONDICOES[$condicao])) {
            $e['condicao'] = 'Condição inválida.';
        }
        $cc = (int) ($in['centro_custo_id'] ?? 0) ?: null;
        if ($cc !== null && !DB::val('SELECT 1 FROM centros_custo WHERE id = ? AND empresa_id = ? AND ativo = 1 AND analitico = 1', [$cc, Empresa::raiz($empresa)])) {
            $e['centro_custo_id'] = 'Centro de custo inválido (use um centro analítico ativo).';
        }
        $forn = (int) ($in['fornecedor_id'] ?? 0) ?: null;
        if ($forn !== null && !DB::val('SELECT 1 FROM parceiros WHERE id = ? AND fornecedor = 1', [$forn])) {
            $e['fornecedor_id'] = 'Fornecedor não encontrado. Escolha na lista.';
        }
        $data = null;
        if (trim((string) ($in['data_aquisicao'] ?? '')) !== '') {
            $data = self::data((string) $in['data_aquisicao']);
            if ($data === null || $data > date('Y-m-d')) {
                $e['data_aquisicao'] = 'Data inválida (não pode ser futura).';
            }
        }
        $aq = self::valor($in, 'valor_aquisicao', $e, 'Valor de aquisição inválido.');
        $res = self::valor($in, 'valor_residual', $e, 'Valor residual inválido.');
        if (!isset($e['valor_residual']) && !isset($e['valor_aquisicao']) && $res > $aq) {
            $e['valor_residual'] = 'O residual não pode passar do valor de aquisição.';
        }
        $vidaIn = trim((string) ($in['vida_util_meses'] ?? ''));
        $vida = 0;
        if ($vidaIn !== '') {
            if (!ctype_digit($vidaIn) || (int) $vidaIn > 600) {
                $e['vida_util_meses'] = 'Vida útil em meses (0 a 600).';
            } else {
                $vida = (int) $vidaIn;
            }
        }
        if ($vida > 0 && $data === null && !isset($e['data_aquisicao'])) {
            $e['data_aquisicao'] = 'Informe a data de aquisição: a depreciação começa nela.';
        }
        if ($atual !== null) {
            $acum = Dec::cents((string) $atual['depreciacao_acumulada']);
            $depreciado = $acum > 0 || DB::val('SELECT 1 FROM depreciacoes WHERE bem_id = ? LIMIT 1', [(int) $atual['id']]);
            if ($depreciado && $aq !== Dec::cents((string) $atual['valor_aquisicao'])) {
                $e['valor_aquisicao'] = 'O bem já tem depreciação lançada: o custo de aquisição não pode mudar.';
            }
            if ($depreciado && $data !== $atual['data_aquisicao']) {
                $e['data_aquisicao'] = 'O bem já tem depreciação lançada: a data de aquisição não pode mudar.';
            }
            if (!isset($e['valor_residual']) && $aq - $res < $acum) {
                $e['valor_residual'] = sprintf('Já foram depreciados %s: o residual máximo é %s.', 'R$ ' . Dec::format($acum, 2), 'R$ ' . Dec::format($aq - $acum, 2));
            }
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        return [
            'codigo' => $codigo, 'nome' => $nome, 'categoria' => $categoria, 'marca' => $txt('marca', 60), 'modelo' => $txt('modelo', 60),
            'numero_serie' => $txt('numero_serie', 80), 'localizacao' => $txt('localizacao', 80), 'centro_custo_id' => $cc, 'fornecedor_id' => $forn,
            'data_aquisicao' => $data, 'valor_aquisicao' => Dec::money($aq), 'valor_residual' => Dec::money($res), 'vida_util_meses' => $vida,
            'condicao' => $condicao, 'observacoes' => $txt('observacoes', 5000),
        ];
    }

    /** @param array<string,mixed> $in */
    public static function salvarBem(?int $id, array $in, ?int $versao = null): int
    {
        if ($id === null) {
            return Repo::insert('bens', self::normalizarBem($in) + ['empresa_id' => Empresa::id(), 'status' => 'DISPONIVEL']);
        }
        return DB::tx(static function () use ($id, $in, $versao): int {
            $atual = self::travarBem($id);
            if ($atual['status'] === 'BAIXADO') {
                throw new HttpException(409, 'Bem baixado não pode ser alterado.');
            }
            if ($versao !== null && (int) $atual['versao'] !== $versao) {
                throw new HttpException(409, 'Este bem foi alterado por outra pessoa enquanto você editava. Recarregue a página e refaça a alteração.');
            }
            Repo::update('bens', $id, self::normalizarBem($in, $atual), $versao);
            return $id;
        });
    }

    /** Baixa do bem (venda, sucata, perda, furto) com justificativa; não vale para bem emprestado ou com manutenção aberta. */
    public static function baixar(int $id, string $motivo, ?string $data = null, ?int $versao = null): void
    {
        $motivo = Repo::motivo($motivo);
        $data = $data !== null && trim($data) !== '' ? self::data($data) : date('Y-m-d');
        if ($data === null || $data > date('Y-m-d')) {
            throw ValidationException::one('data_baixa', 'Data da baixa inválida (não pode ser futura).');
        }
        DB::tx(static function () use ($id, $motivo, $data, $versao): void {
            $b = self::travarBem($id);
            Periodo::assertAberto($data, (int) $b['empresa_id'], 'data_baixa', 'Data da baixa');
            if ($b['status'] === 'BAIXADO') {
                throw new HttpException(409, 'Este bem já foi baixado.');
            }
            if ($b['status'] === 'EMPRESTADO' || DB::val('SELECT 1 FROM emprestimos WHERE bem_id = ? AND devolvido_em IS NULL', [$id])) {
                throw new HttpException(409, 'O bem está emprestado. Registre a devolução antes de dar baixa.');
            }
            if (DB::val("SELECT 1 FROM manutencoes WHERE bem_id = ? AND status = 'ABERTA'", [$id])) {
                throw new HttpException(409, 'Há manutenção em aberto para este bem. Conclua a manutenção antes de dar baixa.');
            }
            if ($b['data_aquisicao'] !== null && $data < $b['data_aquisicao']) {
                throw ValidationException::one('data_baixa', 'A baixa não pode ser anterior à aquisição (' . date('d/m/Y', (int) strtotime((string) $b['data_aquisicao'])) . ').');
            }
            Repo::update('bens', $id, ['status' => 'BAIXADO', 'baixado_em' => $data, 'motivo_baixa' => $motivo], $versao, 'BAIXAR', $motivo);
        });
    }

    /**
     * Depreciação mês a mês: meses lançados (tabela depreciacoes) e projeção dos seguintes pela mesma regra
     * de quota(), até zerar a base depreciável.
     * @return array{linhas:list<array{ano:int,mes:int,valor:int,acumulado:int,contabil:int,lancado:bool}>,quota:int,base:int,acumulado:int,restantes:int,saldo_inicial:int}
     */
    public static function cronograma(array $bem, int $maxProjecao = 600): array
    {
        $aq = Dec::cents((string) $bem['valor_aquisicao']);
        $base = $aq - Dec::cents((string) $bem['valor_residual']);
        $linhas = [];
        $rows = DB::all('SELECT ano, mes, valor FROM depreciacoes WHERE bem_id = ? ORDER BY ano, mes', [(int) $bem['id']]);
        $acumBem = Dec::cents((string) $bem['depreciacao_acumulada']);
        $saldoInicial = max(0, $acumBem - array_sum(array_map(static fn (array $d): int => Dec::cents((string) $d['valor']), $rows)));
        $acum = $saldoInicial;
        foreach ($rows as $d) {
            $v = Dec::cents((string) $d['valor']);
            $acum += $v;
            $linhas[] = ['ano' => (int) $d['ano'], 'mes' => (int) $d['mes'], 'valor' => $v, 'acumulado' => $acum, 'contabil' => $aq - $acum, 'lancado' => true];
        }
        $acum = max($acum, $acumBem);
        $quota = self::quota($bem);
        $restantes = 0;
        if ($bem['status'] !== 'BAIXADO' && (int) $bem['vida_util_meses'] > 0 && $bem['data_aquisicao'] !== null && $quota > 0) {
            $ult = $linhas ? end($linhas) : null;
            // Sem meses lançados: começa na aquisição; com saldo de carga inicial (sem linhas), começa no mês corrente.
            $t = $ult ? strtotime(sprintf('%04d-%02d-01 +1 month', $ult['ano'], $ult['mes']))
                : ($saldoInicial > 0 ? strtotime(date('Y-m-01')) : strtotime(substr((string) $bem['data_aquisicao'], 0, 7) . '-01'));
            $sim = $bem;
            while ($restantes < $maxProjecao) {
                $sim['depreciacao_acumulada'] = Dec::money($acum);
                $v = self::quota($sim);
                if ($v <= 0) {
                    break;
                }
                $acum += $v;
                $restantes++;
                $linhas[] = ['ano' => (int) date('Y', $t), 'mes' => (int) date('n', $t), 'valor' => $v, 'acumulado' => $acum, 'contabil' => $aq - $acum, 'lancado' => false];
                $t = strtotime('+1 month', $t);
            }
        }
        return ['linhas' => $linhas, 'quota' => $quota, 'base' => $base, 'acumulado' => $acumBem, 'restantes' => $restantes,
            'saldo_inicial' => $saldoInicial];
    }

    /** Próximo código patrimonial livre da empresa (PAT-0001, PAT-0002...). */
    public static function proximoCodigo(?int $empresaId = null): string
    {
        $max = (int) DB::val("SELECT MAX(CAST(SUBSTRING(codigo, 5) AS UNSIGNED)) FROM bens WHERE empresa_id = ? AND codigo REGEXP '^PAT-[0-9]+$'", [$empresaId ?? Empresa::id()]);
        return sprintf('PAT-%04d', $max + 1);
    }

    /** Bem da empresa ativa, travado para gravação. @return array<string,mixed> */
    public static function travarBem(int $id): array
    {
        $b = DB::one('SELECT * FROM bens WHERE id = ? AND empresa_id = ? FOR UPDATE', [$id, Empresa::id()]);
        if (!$b) {
            throw new HttpException(404, 'Bem não encontrado nesta empresa.');
        }
        return $b;
    }

    /** @param array<string,mixed> $in @param array<string,string> $e */
    private static function valor(array $in, string $k, array &$e, string $msg): int
    {
        $raw = trim((string) ($in[$k] ?? ''));
        if ($raw === '') {
            return 0;
        }
        $v = Dec::parse($raw, 2);
        if ($v === null || $v < 0 || $v > 99_999_999_999) {
            $e[$k] = $msg;
            return 0;
        }
        return $v;
    }

    private static function data(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $dt && $dt->format('Y-m-d') === $v && $v >= '1950-01-01' ? $v : null;
    }
    /** Quota mensal (centavos) que ainda cabe ao bem. */
    public static function quota(array $bem): int
    {
        $vida = (int) $bem['vida_util_meses'];
        if ($vida <= 0) {
            return 0;
        }
        $base = Dec::cents((string) $bem['valor_aquisicao']) - Dec::cents((string) $bem['valor_residual']);
        $acum = Dec::cents((string) $bem['depreciacao_acumulada']);
        $restante = $base - $acum;
        if ($restante <= 0) {
            return 0;
        }
        return min($restante, max(1, Dec::mulDiv($base, 1, $vida)));
    }

    /** Lança a depreciação do mês para os bens da matriz. @return int bens depreciados */
    public static function depreciar(int $ano, int $mes, ?int $raiz = null): int
    {
        $raiz = Empresa::raiz($raiz);
        $grupo = Empresa::grupo($raiz);
        $ini = sprintf('%04d-%02d-01', $ano, $mes);
        $fim = date('Y-m-t', (int) strtotime($ini));
        if (!Periodo::aberto($fim, $raiz)) {
            return 0;
        }
        $conta = PlanoContas::papelOuNull('depreciacao', $raiz);
        if ($conta === null) {
            return 0;
        }
        $ids = DB::col(
            "SELECT b.id FROM bens b WHERE b.empresa_id IN (" . DB::in($grupo) . ") AND b.status <> 'BAIXADO' AND b.vida_util_meses > 0
               AND b.data_aquisicao IS NOT NULL AND b.data_aquisicao <= ? AND b.depreciacao_acumulada < b.valor_aquisicao - b.valor_residual
               AND NOT EXISTS (SELECT 1 FROM depreciacoes d WHERE d.bem_id = b.id AND d.ano = ? AND d.mes = ?)",
            array_merge($grupo, [$fim, $ano, $mes])
        );
        $n = 0;
        foreach ($ids as $id) {
            try {
                DB::tx(static function () use ($id, $ano, $mes, $fim, $conta, &$n): void {
                    $bem = DB::one('SELECT * FROM bens WHERE id = ? FOR UPDATE', [$id]);
                    if (!$bem || DB::val('SELECT 1 FROM depreciacoes WHERE bem_id = ? AND ano = ? AND mes = ?', [$id, $ano, $mes])) {
                        return;
                    }
                    $valor = self::quota($bem);
                    if ($valor <= 0) {
                        return;
                    }
                    $rateio = $bem['centro_custo_id'] ? [['centro_custo_id' => (int) $bem['centro_custo_id'], 'percentual' => 1_000_000]] : [];
                    $lanc = Titulos::criar([
                        'empresa_id' => (int) $bem['empresa_id'],
                        'tipo' => 'PROVISAO',
                        'natureza' => 'D',
                        'descricao' => sprintf('Depreciação %02d/%d — %s %s', $mes, $ano, $bem['codigo'], $bem['nome']),
                        'plano_conta_id' => $conta,
                        'valor_total' => $valor,
                        'data_competencia' => $fim,
                        'origem' => 'DEPRECIACAO',
                        'origem_id' => (int) $id,
                        'rateio' => $rateio,
                    ], false);
                    DB::insert('depreciacoes', ['bem_id' => $id, 'ano' => $ano, 'mes' => $mes, 'valor' => Dec::money($valor), 'lancamento_id' => $lanc]);
                    $acum = Dec::cents((string) $bem['depreciacao_acumulada']) + $valor;
                    DB::exec('UPDATE bens SET depreciacao_acumulada = ? WHERE id = ?', [Dec::money($acum), $id]);
                    Audit::record('bens', (int) $id, 'DEPRECIAR', ['depreciacao_acumulada' => $bem['depreciacao_acumulada']], ['depreciacao_acumulada' => Dec::money($acum), 'mes' => sprintf('%02d/%d', $mes, $ano)], null, (int) $bem['empresa_id']);
                    $n++;
                });
            } catch (Throwable $e) {
                App::logException($e, ['bem' => $id]);
            }
        }
        return $n;
    }

    /** Tarefa agendada: deprecia os meses já encerrados ainda pendentes (até 12 meses para trás). */
    public static function depreciarPendentes(): int
    {
        $n = 0;
        foreach (DB::col("SELECT id FROM empresas_unidades WHERE tipo = 'EMPRESA' AND ativo = 1") as $raiz) {
            for ($i = 12; $i >= 1; $i--) {
                $t = strtotime(date('Y-m-01') . " -$i months");
                $n += self::depreciar((int) date('Y', $t), (int) date('n', $t), (int) $raiz);
            }
        }
        return $n;
    }

    /** Valor contábil (aquisição − depreciação acumulada). */
    public static function valorContabil(array $bem): int
    {
        return Dec::cents((string) $bem['valor_aquisicao']) - Dec::cents((string) $bem['depreciacao_acumulada']);
    }
}
