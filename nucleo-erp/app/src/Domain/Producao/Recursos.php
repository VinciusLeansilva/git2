<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\CentrosCusto;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Recursos produtivos (máquinas, postos de bancada e terceiros) com custo-hora e capacidade.
 * O custo-hora pode ser digitado ou calculado: custos realizados do centro de custo nos últimos
 * 3 meses completos ÷ horas disponíveis dos recursos ativos do centro.
 */
final class Recursos
{
    public const TIPOS = ['MAQUINA' => 'Máquina', 'POSTO' => 'Posto de trabalho', 'TERCEIRO' => 'Terceiro'];

    /** Contas cujo custo já é apropriado direto às ordens (não entram no custo-hora, evita contar duas vezes). */
    private const PAPEIS_FORA_DO_POOL = ['materia_prima', 'insumos_producao', 'servicos_terceiros_producao', 'cmv', 'perdas_estoque', 'sobras_estoque', 'imobilizado'];
    private const TIPOS_NO_POOL = ['CUSTO_VARIAVEL', 'DESPESA_VARIAVEL', 'DESPESA_FIXA', 'DEPRECIACAO'];

    /**
     * @param array<string,mixed> $in
     */
    public static function salvar(?int $id, array $in, ?int $versao = null): int
    {
        $empresaId = Empresa::id();
        $atual = $id ? Repo::findOrFail('producao_recursos', $id) : null;
        $erros = [];

        $codigo = mb_strtoupper(trim((string) ($in['codigo'] ?? '')));
        if ($codigo === '' || mb_strlen($codigo) > 30) {
            $erros['codigo'] = 'Informe o código (até 30 caracteres).';
        } elseif (DB::val('SELECT 1 FROM producao_recursos WHERE empresa_id = ? AND codigo = ? AND id <> ?', [$empresaId, $codigo, $id ?? 0])) {
            $erros['codigo'] = 'Já existe um recurso com este código.';
        }
        $nome = trim((string) ($in['nome'] ?? ''));
        if (mb_strlen($nome) < 3) {
            $erros['nome'] = 'Informe o nome do recurso (mínimo 3 caracteres).';
        }
        $tipo = (string) ($in['tipo'] ?? 'MAQUINA');
        if (!isset(self::TIPOS[$tipo])) {
            $erros['tipo'] = 'Tipo inválido.';
        }
        $cc = (int) ($in['centro_custo_id'] ?? 0);
        if ($cc > 0) {
            try {
                CentrosCusto::lancavel($cc, $empresaId);
            } catch (ValidationException $e) {
                $erros['centro_custo_id'] = $e->getMessage();
            }
        } else {
            $erros['centro_custo_id'] = 'Escolha o centro de custo produtivo do recurso.';
        }
        $bem = (int) ($in['bem_id'] ?? 0) ?: null;
        if ($bem !== null && !DB::val('SELECT 1 FROM bens WHERE id = ? AND empresa_id = ?', [$bem, $empresaId])) {
            $erros['bem_id'] = 'Bem do patrimônio inválido.';
        }
        $forn = (int) ($in['fornecedor_id'] ?? 0) ?: null;
        if ($forn !== null && !DB::val('SELECT 1 FROM parceiros WHERE id = ? AND fornecedor = 1', [$forn])) {
            $erros['fornecedor_id'] = 'Fornecedor inválido.';
        }
        $cap = Dec::parse((string) ($in['capacidade_min_dia'] ?? ''), 0);
        if ($cap === null || $cap < 1 || $cap > 1440) {
            $erros['capacidade_min_dia'] = 'Informe a capacidade diária em minutos (1 a 1.440).';
        }
        $dias = Calendario::normalizarDias($in['dias_trabalho'] ?? ($atual['dias_trabalho'] ?? '12345'));
        if ($dias === '') {
            $erros['dias_trabalho'] = 'Marque ao menos um dia de trabalho.';
        }

        $dados = [
            'codigo' => $codigo, 'nome' => mb_substr($nome, 0, 120), 'tipo' => $tipo, 'centro_custo_id' => $cc ?: null,
            'bem_id' => $bem, 'fornecedor_id' => $forn, 'capacidade_min_dia' => $cap ?? 480, 'dias_trabalho' => $dias,
            'observacoes' => trim((string) ($in['observacoes'] ?? '')) ?: null,
        ];
        // Custo-hora só é lido de quem pode ver custos; os demais mantêm o valor existente.
        if (Auth::can('producao.custos') && array_key_exists('custo_hora', $in)) {
            $ch = Dec::parse((string) $in['custo_hora'], 2);
            if ($ch === null || $ch < 0) {
                $erros['custo_hora'] = 'Informe o custo-hora (zero ou maior).';
            } else {
                $dados['custo_hora'] = Dec::money($ch);
                if ($atual === null || Dec::cents((string) $atual['custo_hora']) !== $ch) {
                    $dados['custo_hora_origem'] = 'MANUAL';
                }
            }
        }
        if ($erros) {
            throw new ValidationException($erros, 'Verifique os campos destacados.');
        }
        if ($id === null) {
            return Repo::insert('producao_recursos', $dados + ['empresa_id' => $empresaId]);
        }
        Repo::update('producao_recursos', $id, $dados, $versao);
        return $id;
    }

    /** Recurso indisponível (inativo ou com a máquina em manutenção/baixada)? Devolve o motivo ou null. @param array<string,mixed> $r */
    public static function indisponivel(array $r): ?string
    {
        if (!(int) $r['ativo']) {
            return 'recurso inativo';
        }
        if (!empty($r['bem_id'])) {
            $st = DB::val('SELECT status FROM bens WHERE id = ?', [(int) $r['bem_id']]);
            if ($st === 'EM_MANUTENCAO') {
                return 'máquina em manutenção';
            }
            if ($st === 'BAIXADO') {
                return 'máquina baixada do patrimônio';
            }
        }
        return null;
    }

    /** @return list<array<string,mixed>> recursos com situação de disponibilidade */
    public static function listar(bool $apenasAtivos = false): array
    {
        $rows = DB::all(
            'SELECT r.*, cc.codigo AS cc_codigo, cc.nome AS cc_nome, b.codigo AS bem_codigo, b.nome AS bem_nome, b.status AS bem_status
             FROM producao_recursos r LEFT JOIN centros_custo cc ON cc.id = r.centro_custo_id LEFT JOIN bens b ON b.id = r.bem_id
             WHERE r.empresa_id = ?' . ($apenasAtivos ? ' AND r.ativo = 1' : '') . ' ORDER BY r.ativo DESC, r.tipo, r.codigo',
            [Empresa::id()]
        );
        foreach ($rows as &$r) {
            $r['indisponivel'] = self::indisponivel($r);
        }
        return $rows;
    }

    /**
     * Memória de cálculo do custo-hora sugerido.
     * @return array<string,mixed>
     */
    public static function sugestaoCustoHora(int $recursoId, ?string $hoje = null): array
    {
        $r = Repo::findOrFail('producao_recursos', $recursoId);
        $hoje ??= date('Y-m-d');
        $ate = date('Y-m-d', strtotime('last day of previous month', strtotime($hoje . ' 12:00:00')));
        $de = date('Y-m-d', strtotime('first day of -2 months', strtotime($ate . ' 12:00:00')));
        $cc = (int) $r['centro_custo_id'];
        $out = ['recurso_id' => $recursoId, 'de' => $de, 'ate' => $ate, 'centro_custo_id' => $cc, 'custos' => 0, 'contas' => [], 'recursos' => [],
            'minutos' => 0, 'custo_hora' => null, 'motivo' => null];
        if ($cc <= 0) {
            $out['motivo'] = 'O recurso não tem centro de custo.';
            return $out;
        }
        $centros = CentrosCusto::descendentes($cc);
        $papeis = DB::in(self::PAPEIS_FORA_DO_POOL);
        $tipos = DB::in(self::TIPOS_NO_POOL);
        $contas = DB::all(
            "SELECT pc.codigo, pc.nome, pc.tipo, SUM(l.sinal * r.valor) AS v
             FROM lancamentos l JOIN lancamentos_rateio r ON r.lancamento_id = l.id JOIN plano_contas pc ON pc.id = l.plano_conta_id
             WHERE l.empresa_id IN (SELECT id FROM empresas_unidades WHERE id = ? OR parent_id = ?) AND l.natureza = 'D' AND l.status <> 'CANCELADO'
               AND r.centro_custo_id IN (" . DB::in($centros) . ') AND l.data_competencia BETWEEN ? AND ?
               AND pc.tipo IN (' . $tipos . ') AND (pc.papel IS NULL OR pc.papel NOT IN (' . $papeis . '))
             GROUP BY pc.id, pc.codigo, pc.nome, pc.tipo HAVING v <> 0 ORDER BY v DESC',
            array_merge([Empresa::raiz(), Empresa::raiz()], $centros, [$de, $ate], self::TIPOS_NO_POOL, self::PAPEIS_FORA_DO_POOL)
        );
        $total = 0;
        foreach ($contas as $c) {
            $v = Dec::cents((string) $c['v']);
            $total += $v;
            $out['contas'][] = ['codigo' => $c['codigo'], 'nome' => $c['nome'], 'tipo' => $c['tipo'], 'valor' => $v];
        }
        $out['custos'] = $total;
        // Horas disponíveis: recursos ativos do centro (e o próprio), capacidade × dias de trabalho do período.
        $recs = DB::all(
            'SELECT id, codigo, nome, capacidade_min_dia, dias_trabalho FROM producao_recursos WHERE empresa_id = ? AND centro_custo_id = ? AND tipo <> ? AND (ativo = 1 OR id = ?) ORDER BY codigo',
            [Empresa::id(), $cc, 'TERCEIRO', $recursoId]
        );
        $minutos = 0;
        foreach ($recs as $x) {
            $dias = count(Calendario::diasUteis($de, $ate, (string) $x['dias_trabalho']));
            $m = $dias * (int) $x['capacidade_min_dia'];
            $minutos += $m;
            $out['recursos'][] = ['codigo' => $x['codigo'], 'nome' => $x['nome'], 'dias' => $dias, 'minutos_dia' => (int) $x['capacidade_min_dia'], 'minutos' => $m];
        }
        $out['minutos'] = $minutos;
        if ($total <= 0) {
            $out['motivo'] = 'O centro de custo não teve custos realizados nos últimos 3 meses completos.';
        } elseif ($minutos <= 0) {
            $out['motivo'] = 'Sem horas disponíveis no centro de custo.';
        } else {
            $out['custo_hora'] = Dec::mulDiv($total, 60, $minutos);
        }
        return $out;
    }

    public static function adotarSugestao(int $recursoId, ?int $versao = null): int
    {
        if (!Auth::can('producao.custos')) {
            throw new HttpException(403, 'Seu perfil não pode alterar o custo-hora.');
        }
        $s = self::sugestaoCustoHora($recursoId);
        if ($s['custo_hora'] === null) {
            throw ValidationException::one('custo_hora', (string) $s['motivo']);
        }
        Repo::update('producao_recursos', $recursoId, [
            'custo_hora' => Dec::money((int) $s['custo_hora']), 'custo_hora_origem' => 'CALCULADO',
        ], $versao, 'EDITAR', sprintf('Custo-hora calculado: %s ÷ %s h (%s a %s)', Dec::money((int) $s['custos']), Dec::format((int) $s['minutos'], 0, 0), date('d/m/Y', strtotime($s['de'])), date('d/m/Y', strtotime($s['ate']))));
        return (int) $s['custo_hora'];
    }

    /** Custo-hora (centavos) do recurso. */
    public static function custoHora(array $r): int
    {
        return Dec::cents((string) $r['custo_hora']);
    }
}
