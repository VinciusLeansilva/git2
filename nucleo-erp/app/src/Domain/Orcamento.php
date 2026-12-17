<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Notificacoes;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Orçamento empresarial mensal por conta gerencial e centro de custo.
 * A versão vigente (aprovada) é usada para alertar ou bloquear despesas acima do previsto.
 */
final class Orcamento
{
    /** Tipos cujo realizado é medido a crédito (metas de receita). */
    public const TIPOS_RECEITA = ['RECEITA', 'RECEITA_FINANCEIRA', 'NAO_OPERACIONAL'];

    public static function versaoVigente(int $ano, ?int $empresaId = null): ?int
    {
        $raiz = Empresa::raiz($empresaId);
        $id = DB::val("SELECT id FROM orcamentos_versoes WHERE empresa_id = ? AND ano = ? AND vigente = 1 AND status = 'APROVADO' LIMIT 1", [$raiz, $ano]);
        return $id ? (int) $id : null;
    }

    /** @return array{0:string,1:int} [ALERTA|BLOQUEIO, tolerância em escala 4] */
    public static function politica(int $raiz, int $planoId, int $ccId): array
    {
        $rows = DB::all(
            'SELECT plano_conta_id, centro_custo_id, politica, tolerancia_percentual FROM orcamento_politicas
             WHERE empresa_id = ? AND (plano_conta_id = ? OR plano_conta_id IS NULL) AND (centro_custo_id = ? OR centro_custo_id IS NULL)',
            [$raiz, $planoId, $ccId]
        );
        $melhor = null;
        $melhorPeso = -1;
        foreach ($rows as $r) {
            $peso = ($r['plano_conta_id'] !== null ? 2 : 0) + ($r['centro_custo_id'] !== null ? 1 : 0);
            if ($peso > $melhorPeso) {
                $melhor = $r;
                $melhorPeso = $peso;
            }
        }
        if ($melhor) {
            return [(string) $melhor['politica'], Dec::e4((string) $melhor['tolerancia_percentual'])];
        }
        $pol = Settings::get('orcamento_politica', 'ALERTA') === 'BLOQUEIO' ? 'BLOQUEIO' : 'ALERTA';
        return [$pol, Dec::e4(Settings::get('orcamento_tolerancia_percentual', '0'))];
    }

    /** Realizado (débitos − créditos) da conta/centro no mês, no grupo da matriz. */
    public static function realizadoMes(int $raiz, int $planoId, int $ccId, int $ano, int $mes, ?int $ignorarLancamentoId = null): int
    {
        $grupo = Empresa::grupo($raiz);
        $ini = sprintf('%04d-%02d-01', $ano, $mes);
        $fim = date('Y-m-t', (int) strtotime($ini));
        $params = array_merge($grupo, [$planoId, $ccId, $ini, $fim]);
        $sql = "SELECT COALESCE(SUM(CASE WHEN l.natureza = 'D' THEN 1 ELSE -1 END * l.sinal * r.valor), 0)
                FROM lancamentos l JOIN lancamentos_rateio r ON r.lancamento_id = l.id
                WHERE l.empresa_id IN (" . DB::in($grupo) . ") AND l.plano_conta_id = ? AND r.centro_custo_id = ?
                  AND l.data_competencia BETWEEN ? AND ? AND l.status <> 'CANCELADO'";
        if ($ignorarLancamentoId !== null) {
            $sql .= ' AND l.id <> ?';
            $params[] = $ignorarLancamentoId;
        }
        return Dec::cents((string) DB::val($sql, $params));
    }

    /**
     * Confronta um lançamento de despesa com o orçamento vigente do mês.
     * @param list<array{centro_custo_id:int,unidade_id:int|null,percentual:int,valor:int}> $rateio
     * @return list<array<string,mixed>> alertas (vazio = dentro do orçamento)
     */
    public static function verificar(int $empresaId, int $planoId, array $rateio, string $competencia, ?int $ignorarLancamentoId = null): array
    {
        $raiz = Empresa::raiz($empresaId);
        $ano = (int) substr($competencia, 0, 4);
        $mes = (int) substr($competencia, 5, 2);
        $versao = self::versaoVigente($ano, $raiz);
        if ($versao === null) {
            return [];
        }
        $porCc = [];
        foreach ($rateio as $l) {
            $porCc[$l['centro_custo_id']] = ($porCc[$l['centro_custo_id']] ?? 0) + $l['valor'];
        }
        $alertas = [];
        foreach ($porCc as $cc => $valor) {
            $prev = DB::val('SELECT valor_previsto FROM orcamentos WHERE versao_id = ? AND mes = ? AND plano_conta_id = ? AND centro_custo_id = ?', [$versao, $mes, $planoId, $cc]);
            $ccNome = (string) DB::val("SELECT CONCAT(codigo, ' ', nome) FROM centros_custo WHERE id = ?", [$cc]);
            $realizado = self::realizadoMes($raiz, $planoId, (int) $cc, $ano, $mes, $ignorarLancamentoId);
            $novo = $realizado + $valor;
            if ($prev === null) {
                $alertas[] = [
                    'tipo' => 'NAO_ORCADO', 'politica' => 'ALERTA', 'centro_custo_id' => (int) $cc, 'centro_custo_nome' => $ccNome,
                    'previsto' => 0, 'realizado' => $realizado, 'novo' => $novo, 'excedente' => $novo, 'ano' => $ano, 'mes' => $mes,
                ];
                continue;
            }
            $previsto = Dec::cents((string) $prev);
            [$politica, $tol] = self::politica($raiz, $planoId, (int) $cc);
            $limite = $previsto + Dec::percentOf($previsto, $tol);
            if ($novo > $limite) {
                $alertas[] = [
                    'tipo' => 'EXCEDIDO', 'politica' => $politica, 'centro_custo_id' => (int) $cc, 'centro_custo_nome' => $ccNome,
                    'previsto' => $previsto, 'realizado' => $realizado, 'novo' => $novo, 'excedente' => $novo - $previsto, 'ano' => $ano, 'mes' => $mes,
                ];
            }
        }
        return $alertas;
    }

    /** @param list<array<string,mixed>> $alertas */
    public static function bloqueia(array $alertas): bool
    {
        foreach ($alertas as $a) {
            if ($a['tipo'] === 'EXCEDIDO' && $a['politica'] === 'BLOQUEIO') {
                return true;
            }
        }
        return false;
    }

    /** Avisa gestores dos centros que estouraram o orçamento (uma vez por centro/conta/mês). */
    public static function notificar(int $empresaId, int $planoId, array $alertas): void
    {
        foreach ($alertas as $a) {
            if ($a['tipo'] !== 'EXCEDIDO') {
                continue;
            }
            $gestor = DB::val('SELECT gestor_id FROM centros_custo WHERE id = ?', [$a['centro_custo_id']]);
            $conta = (string) DB::val("SELECT CONCAT(codigo, ' ', nome) FROM plano_contas WHERE id = ?", [$planoId]);
            $titulo = 'Orçamento excedido: ' . $a['centro_custo_nome'];
            $msg = sprintf('%s em %02d/%d: previsto R$ %s, realizado R$ %s.', $conta, $a['mes'], $a['ano'], Dec::format($a['previsto'], 2), Dec::format($a['novo'], 2));
            $chave = sprintf('orc-%d-%d-%04d%02d', $planoId, $a['centro_custo_id'], $a['ano'], $a['mes']);
            if ($gestor) {
                Notificacoes::enviar((int) $gestor, 'orcamento', $titulo, $msg, '/controladoria/orcamento', $chave, $empresaId);
            }
            Notificacoes::paraPermissao('controladoria.aprovar', 'orcamento', $titulo, $msg, '/controladoria/orcamento', $chave, $empresaId);
        }
    }

    /**
     * Pede aprovação de uma despesa bloqueada. O payload é o mesmo aceito por Titulos::criar
     * (ou Titulos::parcelar com a chave "parcelas_lista").
     * @param array<string,mixed> $payload
     * @param list<array<string,mixed>> $alertas
     */
    public static function solicitar(array $payload, string $justificativa, array $alertas): int
    {
        $justificativa = Repo::motivo($justificativa, 'justificativa');
        $empresaId = (int) ($payload['empresa_id'] ?? Empresa::id());
        $payload['empresa_id'] = $empresaId;
        $excedente = 0;
        foreach ($alertas as $a) {
            $excedente += max(0, (int) $a['excedente']);
        }
        $cc = $alertas[0]['centro_custo_id'] ?? null;
        $id = DB::tx(static function () use ($payload, $justificativa, $excedente, $empresaId, $cc): int {
            $id = DB::insert('solicitacoes_despesa', [
                'empresa_id' => $empresaId,
                'solicitante_id' => Auth::id(),
                'descricao' => mb_substr((string) $payload['descricao'], 0, 255),
                'valor_total' => Dec::money((int) $payload['valor_total']),
                'excedente' => Dec::money($excedente),
                'plano_conta_id' => (int) $payload['plano_conta_id'],
                'centro_custo_id' => $cc,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'justificativa' => $justificativa,
            ]);
            Audit::record('solicitacoes_despesa', $id, 'SOLICITAR', null, ['descricao' => $payload['descricao'], 'valor_total' => Dec::money((int) $payload['valor_total'])], $justificativa, $empresaId);
            return $id;
        });
        Notificacoes::paraPermissao(
            'controladoria.aprovar', 'aprovacao', 'Despesa aguardando aprovação',
            sprintf('%s pediu aprovação de "%s" (R$ %s) acima do orçamento.', Auth::nome(), $payload['descricao'], Dec::format((int) $payload['valor_total'], 2)),
            '/controladoria/aprovacoes', 'sd-' . $id, $empresaId
        );
        return $id;
    }

    /** Aprova a solicitação e cria o(s) título(s) sem nova checagem de orçamento. */
    public static function aprovar(int $id, ?string $parecer = null): int
    {
        return DB::tx(static function () use ($id, $parecer): int {
            $s = DB::one('SELECT * FROM solicitacoes_despesa WHERE id = ? FOR UPDATE', [$id]);
            if (!$s) {
                throw new HttpException(404, 'Solicitação não encontrada.');
            }
            if ($s['status'] !== 'PENDENTE') {
                throw ValidationException::one('status', 'Esta solicitação já foi decidida.');
            }
            if ((int) $s['solicitante_id'] === Auth::id() && !Auth::isAdmin()) {
                throw ValidationException::one('status', 'Quem solicitou não pode aprovar a própria despesa.');
            }
            $payload = json_decode((string) $s['payload'], true, 32, JSON_THROW_ON_ERROR);
            if (isset($payload['parcelas_lista'])) {
                $ids = Titulos::parcelar($payload, $payload['parcelas_lista'], false);
                $lancId = $ids[0];
            } else {
                $lancId = Titulos::criar($payload, false);
            }
            DB::update('solicitacoes_despesa', [
                'status' => 'APROVADA', 'decidido_por' => Auth::id(), 'decidido_em' => DB::now(),
                'parecer' => $parecer !== null ? mb_substr(trim($parecer), 0, 500) : null, 'lancamento_id' => $lancId,
            ], 'id = ?', [$id]);
            Audit::record('solicitacoes_despesa', $id, 'APROVAR', ['status' => 'PENDENTE'], ['status' => 'APROVADA', 'lancamento_id' => $lancId], $parecer, (int) $s['empresa_id']);
            Notificacoes::enviar((int) $s['solicitante_id'], 'aprovacao', 'Despesa aprovada', '"' . $s['descricao'] . '" foi aprovada e lançada.', '/financeiro/pagar/' . $lancId, 'sd-ok-' . $id, (int) $s['empresa_id']);
            return $lancId;
        });
    }

    public static function rejeitar(int $id, string $parecer): void
    {
        $parecer = Repo::motivo($parecer, 'parecer');
        DB::tx(static function () use ($id, $parecer): void {
            $s = DB::one('SELECT * FROM solicitacoes_despesa WHERE id = ? FOR UPDATE', [$id]);
            if (!$s) {
                throw new HttpException(404, 'Solicitação não encontrada.');
            }
            if ($s['status'] !== 'PENDENTE') {
                throw ValidationException::one('status', 'Esta solicitação já foi decidida.');
            }
            DB::update('solicitacoes_despesa', ['status' => 'REJEITADA', 'decidido_por' => Auth::id(), 'decidido_em' => DB::now(), 'parecer' => $parecer], 'id = ?', [$id]);
            Audit::record('solicitacoes_despesa', $id, 'REJEITAR', ['status' => 'PENDENTE'], ['status' => 'REJEITADA'], $parecer, (int) $s['empresa_id']);
            Notificacoes::enviar((int) $s['solicitante_id'], 'aprovacao', 'Despesa rejeitada', '"' . $s['descricao'] . '": ' . $parecer, '/controladoria/aprovacoes', 'sd-no-' . $id, (int) $s['empresa_id']);
        });
    }

    /**
     * Grava os valores previstos de uma versão (somente em rascunho).
     * @param array<int,array<int,array<int,int>>> $valores [plano_conta_id][centro_custo_id][mes] = centavos
     */
    public static function salvarValores(int $versaoId, array $valores): int
    {
        return DB::tx(static function () use ($versaoId, $valores): int {
            $v = DB::one('SELECT * FROM orcamentos_versoes WHERE id = ? FOR UPDATE', [$versaoId]);
            if (!$v || (int) $v['empresa_id'] !== Empresa::raiz()) {
                throw new HttpException(404, 'Versão de orçamento não encontrada.');
            }
            if ($v['status'] !== 'RASCUNHO') {
                throw ValidationException::one('versao', 'Somente versões em rascunho podem ser editadas. Crie uma nova versão (revisão) a partir desta.');
            }
            $n = 0;
            foreach ($valores as $plano => $porCc) {
                PlanoContas::lancavel((int) $plano, (int) $v['empresa_id']);
                foreach ($porCc as $cc => $meses) {
                    CentrosCusto::lancavel((int) $cc, (int) $v['empresa_id']);
                    foreach ($meses as $mes => $cents) {
                        $mes = (int) $mes;
                        if ($mes < 1 || $mes > 12 || $cents < 0) {
                            continue;
                        }
                        DB::exec(
                            'INSERT INTO orcamentos (versao_id, ano, mes, plano_conta_id, centro_custo_id, valor_previsto, atualizado_em, atualizado_por)
                             VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)
                             ON DUPLICATE KEY UPDATE valor_previsto = VALUES(valor_previsto), atualizado_em = NOW(), atualizado_por = VALUES(atualizado_por)',
                            [$versaoId, (int) $v['ano'], $mes, (int) $plano, (int) $cc, Dec::money((int) $cents), Auth::id()]
                        );
                        $n++;
                    }
                }
            }
            Audit::record('orcamentos_versoes', $versaoId, 'EDITAR_VALORES', null, ['celulas' => $n], null, (int) $v['empresa_id']);
            return $n;
        });
    }

    /** Aprova uma versão e a torna vigente (a anterior do mesmo ano deixa de ser vigente). */
    public static function aprovarVersao(int $versaoId): void
    {
        DB::tx(static function () use ($versaoId): void {
            $v = DB::one('SELECT * FROM orcamentos_versoes WHERE id = ? FOR UPDATE', [$versaoId]);
            if (!$v || (int) $v['empresa_id'] !== Empresa::raiz()) {
                throw new HttpException(404, 'Versão de orçamento não encontrada.');
            }
            if ($v['status'] !== 'RASCUNHO') {
                throw ValidationException::one('versao', 'Esta versão já foi aprovada ou encerrada.');
            }
            $anterior = DB::val('SELECT id FROM orcamentos_versoes WHERE empresa_id = ? AND ano = ? AND vigente = 1', [$v['empresa_id'], $v['ano']]);
            DB::exec('UPDATE orcamentos_versoes SET vigente = 0 WHERE empresa_id = ? AND ano = ?', [$v['empresa_id'], $v['ano']]);
            if ($anterior) {
                DB::exec("UPDATE orcamentos_versoes SET status = 'ENCERRADO' WHERE id = ? AND status = 'APROVADO'", [$anterior]);
            }
            DB::update('orcamentos_versoes', ['status' => 'APROVADO', 'vigente' => 1, 'aprovado_por' => Auth::id(), 'aprovado_em' => DB::now(), 'versao' => (int) $v['versao'] + 1], 'id = ?', [$versaoId]);
            Audit::record('orcamentos_versoes', $versaoId, 'APROVAR', ['status' => $v['status'], 'vigente' => (int) $v['vigente']], ['status' => 'APROVADO', 'vigente' => 1, 'substitui' => $anterior], null, (int) $v['empresa_id']);
        });
    }

    /** Nova versão (rascunho) copiando os valores de outra — revisão do orçamento. */
    public static function copiarVersao(int $origemId, string $nome): int
    {
        return DB::tx(static function () use ($origemId, $nome): int {
            $v = DB::one('SELECT * FROM orcamentos_versoes WHERE id = ?', [$origemId]);
            if (!$v || (int) $v['empresa_id'] !== Empresa::raiz()) {
                throw new HttpException(404, 'Versão de orçamento não encontrada.');
            }
            $nome = trim($nome);
            if (mb_strlen($nome) < 3) {
                throw ValidationException::one('nome', 'Dê um nome à nova versão (ex.: "Revisão 1").');
            }
            if (DB::val('SELECT 1 FROM orcamentos_versoes WHERE empresa_id = ? AND ano = ? AND nome = ?', [$v['empresa_id'], $v['ano'], $nome])) {
                throw ValidationException::one('nome', 'Já existe uma versão com este nome neste ano.');
            }
            $id = Repo::insert('orcamentos_versoes', ['empresa_id' => (int) $v['empresa_id'], 'ano' => (int) $v['ano'], 'nome' => $nome, 'observacoes' => 'Cópia de ' . $v['nome']]);
            DB::exec(
                'INSERT INTO orcamentos (versao_id, ano, mes, plano_conta_id, centro_custo_id, valor_previsto, observacao, atualizado_em, atualizado_por)
                 SELECT ?, ano, mes, plano_conta_id, centro_custo_id, valor_previsto, observacao, NOW(), ? FROM orcamentos WHERE versao_id = ?',
                [$id, Auth::id(), $origemId]
            );
            return $id;
        });
    }

    /**
     * Orçado × realizado por conta (linhas) e mês (colunas).
     * @param list<int>|null $ccIds null = todos os centros permitidos ao usuário
     * @return array{versao:?array<string,mixed>,linhas:list<array<string,mixed>>,totais:array<string,mixed>}
     */
    public static function orcadoRealizado(int $ano, ?int $versaoId = null, ?array $ccIds = null, ?int $empresaId = null): array
    {
        $raiz = Empresa::raiz($empresaId);
        $versaoId ??= self::versaoVigente($ano, $raiz)
            ?? (($x = DB::val('SELECT id FROM orcamentos_versoes WHERE empresa_id = ? AND ano = ? ORDER BY id DESC LIMIT 1', [$raiz, $ano])) ? (int) $x : null);
        $versao = $versaoId ? DB::one('SELECT * FROM orcamentos_versoes WHERE id = ? AND empresa_id = ?', [$versaoId, $raiz]) : null;
        $permitidos = Auth::centrosPermitidos();
        if ($permitidos !== null) {
            $ccIds = $ccIds === null ? $permitidos : array_values(array_intersect($ccIds, $permitidos));
            if (!$ccIds) {
                $ccIds = [0];
            }
        }
        $ccSql = $ccIds !== null ? ' AND %s IN (' . DB::in($ccIds) . ')' : '';

        $prev = [];
        if ($versao) {
            $params = array_merge([$versao['id']], $ccIds ?? []);
            foreach (DB::all('SELECT plano_conta_id, mes, SUM(valor_previsto) v FROM orcamentos WHERE versao_id = ?' . sprintf($ccSql, 'centro_custo_id') . ' GROUP BY plano_conta_id, mes', $params) as $r) {
                $prev[(int) $r['plano_conta_id']][(int) $r['mes']] = Dec::cents((string) $r['v']);
            }
        }
        $grupo = Empresa::grupo($raiz);
        $params = array_merge($grupo, ["$ano-01-01", "$ano-12-31"], $ccIds ?? []);
        $real = [];
        foreach (DB::all(
            "SELECT l.plano_conta_id, MONTH(l.data_competencia) mes, pc.tipo,
                    SUM(CASE WHEN l.natureza = 'C' THEN 1 ELSE -1 END * l.sinal * r.valor) v
             FROM lancamentos l JOIN lancamentos_rateio r ON r.lancamento_id = l.id JOIN plano_contas pc ON pc.id = l.plano_conta_id
             WHERE l.empresa_id IN (" . DB::in($grupo) . ") AND l.data_competencia BETWEEN ? AND ? AND l.status <> 'CANCELADO'
               AND pc.tipo <> 'PATRIMONIAL'" . sprintf($ccSql, 'r.centro_custo_id') . '
             GROUP BY l.plano_conta_id, mes, pc.tipo',
            $params
        ) as $r) {
            $v = Dec::cents((string) $r['v']);
            $real[(int) $r['plano_conta_id']][(int) $r['mes']] = in_array($r['tipo'], self::TIPOS_RECEITA, true) ? $v : -$v;
        }

        $contas = DB::all("SELECT id, codigo, nome, tipo FROM plano_contas WHERE empresa_id = ? AND analitica = 1 AND tipo <> 'PATRIMONIAL' ORDER BY codigo", [$raiz]);
        $linhas = [];
        $totPrev = array_fill(1, 12, 0);
        $totReal = array_fill(1, 12, 0);
        foreach ($contas as $c) {
            $id = (int) $c['id'];
            if (!isset($prev[$id]) && !isset($real[$id])) {
                continue;
            }
            $receita = in_array($c['tipo'], self::TIPOS_RECEITA, true);
            $meses = [];
            $tp = 0;
            $tr = 0;
            for ($m = 1; $m <= 12; $m++) {
                $p = $prev[$id][$m] ?? 0;
                $r = $real[$id][$m] ?? 0;
                $meses[$m] = ['previsto' => $p, 'realizado' => $r];
                $tp += $p;
                $tr += $r;
                if (!$receita) {
                    $totPrev[$m] += $p;
                    $totReal[$m] += $r;
                }
            }
            $linhas[] = [
                'id' => $id, 'codigo' => $c['codigo'], 'nome' => $c['nome'], 'tipo' => $c['tipo'], 'receita' => $receita,
                'meses' => $meses, 'previsto' => $tp, 'realizado' => $tr,
                'variacao' => $tr - $tp,
                'percentual' => $tp > 0 ? Dec::mulDiv($tr, 1_000_000, $tp) : null,
                'estourou' => !$receita && $tp > 0 && $tr > $tp,
            ];
        }
        return [
            'versao' => $versao,
            'linhas' => $linhas,
            'totais' => ['previsto_mes' => $totPrev, 'realizado_mes' => $totReal, 'previsto' => array_sum($totPrev), 'realizado' => array_sum($totReal)],
        ];
    }
}
