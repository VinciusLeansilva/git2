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
            '/controladoria/orcamento/solicitacoes/' . $id, 'sd-' . $id, $empresaId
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
            Notificacoes::enviar((int) $s['solicitante_id'], 'aprovacao', 'Despesa rejeitada', '"' . $s['descricao'] . '": ' . $parecer, '/controladoria/orcamento/solicitacoes/' . $id, 'sd-no-' . $id, (int) $s['empresa_id']);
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

    /** Tipos de conta que aparecem na grade do orçamento (tudo que entra na DRE). */
    public const TIPOS_GRADE = ['RECEITA', 'DEDUCAO', 'CUSTO_VARIAVEL', 'DESPESA_VARIAVEL', 'DESPESA_FIXA', 'DEPRECIACAO', 'RECEITA_FINANCEIRA', 'DESPESA_FINANCEIRA', 'IMPOSTO_LUCRO', 'INVESTIMENTO', 'NAO_OPERACIONAL'];

    /**
     * Semáforo do consumo do orçamento: até 90% verde, até 100% amarelo, acima de 100% vermelho.
     * Em contas de receita a leitura é de atingimento da meta (≥ 100% verde, ≥ 90% amarelo, abaixo vermelho).
     * @return array{nivel:string,rotulo:string,cor:string,pct:?int} pct em escala 4
     */
    public static function semaforo(int $previsto, int $realizado, bool $receita = false): array
    {
        if ($previsto <= 0) {
            return $realizado > 0 && !$receita
                ? ['nivel' => 'nao_orcado', 'rotulo' => 'Sem orçamento', 'cor' => 'red', 'pct' => null]
                : ['nivel' => 'neutro', 'rotulo' => '—', 'cor' => 'gray', 'pct' => null];
        }
        $pct = Dec::mulDiv($realizado, 1_000_000, $previsto);
        if ($receita) {
            return $pct >= 1_000_000 ? ['nivel' => 'verde', 'rotulo' => 'Meta atingida', 'cor' => 'green', 'pct' => $pct]
                : ($pct >= 900_000 ? ['nivel' => 'amarelo', 'rotulo' => 'Perto da meta', 'cor' => 'yellow', 'pct' => $pct]
                : ['nivel' => 'vermelho', 'rotulo' => 'Abaixo da meta', 'cor' => 'red', 'pct' => $pct]);
        }
        return $pct <= 900_000 ? ['nivel' => 'verde', 'rotulo' => 'Dentro', 'cor' => 'green', 'pct' => $pct]
            : ($pct <= 1_000_000 ? ['nivel' => 'amarelo', 'rotulo' => 'Atenção', 'cor' => 'yellow', 'pct' => $pct]
            : ['nivel' => 'vermelho', 'rotulo' => 'Estourado', 'cor' => 'red', 'pct' => $pct]);
    }

    /**
     * Orçado × realizado do mês e acumulado do ano até o mês, por conta, com semáforo.
     * Despesas e custos: valores positivos (consumo); receitas: realizado a crédito.
     * @param list<int>|null $ccIds
     * @return array<string,mixed>
     */
    public static function acompanhamento(int $ano, int $mes, ?int $versaoId = null, ?array $ccIds = null): array
    {
        $or = self::orcadoRealizado($ano, $versaoId, $ccIds);
        $linhas = [];
        $tot = ['mes_prev' => 0, 'mes_real' => 0, 'ac_prev' => 0, 'ac_real' => 0, 'ano_prev' => 0];
        $rec = ['mes_prev' => 0, 'mes_real' => 0, 'ac_prev' => 0, 'ac_real' => 0, 'ano_prev' => 0];
        $estouros = 0;
        foreach ($or['linhas'] as $l) {
            $acP = 0;
            $acR = 0;
            for ($m = 1; $m <= $mes; $m++) {
                $acP += $l['meses'][$m]['previsto'];
                $acR += $l['meses'][$m]['realizado'];
            }
            $mp = $l['meses'][$mes]['previsto'];
            $mr = $l['meses'][$mes]['realizado'];
            $item = [
                'id' => $l['id'], 'codigo' => $l['codigo'], 'nome' => $l['nome'], 'tipo' => $l['tipo'], 'receita' => $l['receita'],
                'mes_prev' => $mp, 'mes_real' => $mr, 'ac_prev' => $acP, 'ac_real' => $acR, 'ano_prev' => $l['previsto'],
                'mes_sem' => self::semaforo($mp, $mr, $l['receita']), 'ac_sem' => self::semaforo($acP, $acR, $l['receita']),
            ];
            if (!$l['receita'] && $item['mes_sem']['nivel'] === 'vermelho') {
                $estouros++;
            }
            $alvo = &$tot;
            if ($l['receita']) {
                $alvo = &$rec;
            }
            foreach (['mes_prev', 'mes_real', 'ac_prev', 'ac_real', 'ano_prev'] as $k) {
                $alvo[$k] += $item[$k];
            }
            unset($alvo);
            if ($mp !== 0 || $mr !== 0 || $acP !== 0 || $acR !== 0 || $l['previsto'] !== 0) {
                $linhas[] = $item;
            }
        }
        return [
            'versao' => $or['versao'], 'ano' => $ano, 'mes' => $mes, 'linhas' => $linhas, 'estouros' => $estouros,
            'despesas' => $tot + ['mes_sem' => self::semaforo($tot['mes_prev'], $tot['mes_real']), 'ac_sem' => self::semaforo($tot['ac_prev'], $tot['ac_real'])],
            'receitas' => $rec + ['mes_sem' => self::semaforo($rec['mes_prev'], $rec['mes_real'], true), 'ac_sem' => self::semaforo($rec['ac_prev'], $rec['ac_real'], true)],
        ];
    }

    /**
     * Orçado da versão vigente por conta, somado nos meses informados ('Y-m'), com o sinal da DRE
     * (receitas positivas, custos e despesas negativos). Usado na coluna "Orçado" da DRE.
     * @param list<string> $meses
     * @param list<int>|null $ccIds null = todos
     * @return array<int,int>
     */
    public static function previstoPorConta(array $meses, ?array $ccIds = null): array
    {
        $raiz = Empresa::raiz();
        $porAno = [];
        foreach ($meses as $ym) {
            $porAno[(int) substr($ym, 0, 4)][] = (int) substr($ym, 5, 2);
        }
        $out = [];
        foreach ($porAno as $ano => $ms) {
            $versao = self::versaoVigente($ano, $raiz);
            if ($versao === null) {
                continue;
            }
            $params = array_merge([$versao], $ms);
            $sql = 'SELECT o.plano_conta_id, pc.tipo, SUM(o.valor_previsto) v FROM orcamentos o JOIN plano_contas pc ON pc.id = o.plano_conta_id
                    WHERE o.versao_id = ? AND o.mes IN (' . DB::in($ms) . ')';
            if ($ccIds !== null) {
                $sql .= ' AND o.centro_custo_id IN (' . DB::in($ccIds) . ')';
                array_push($params, ...$ccIds);
            }
            foreach (DB::all($sql . ' GROUP BY o.plano_conta_id, pc.tipo', $params) as $r) {
                $v = Dec::cents((string) $r['v']);
                $id = (int) $r['plano_conta_id'];
                $out[$id] = ($out[$id] ?? 0) + (in_array($r['tipo'], self::TIPOS_RECEITA, true) ? $v : -$v);
            }
        }
        return $out;
    }

    /** Nova versão em branco (rascunho) para o ano. */
    public static function criarVersao(int $ano, string $nome, ?string $observacoes = null): int
    {
        $erros = [];
        $nome = trim($nome);
        if ($ano < 2000 || $ano > 2100) {
            $erros['ano'] = 'Informe um ano entre 2000 e 2100.';
        }
        if (mb_strlen($nome) < 3 || mb_strlen($nome) > 80) {
            $erros['nome'] = 'Dê um nome à versão (3 a 80 caracteres), ex.: "Orçamento ' . $ano . '".';
        }
        $raiz = Empresa::raiz();
        if (!$erros && DB::val('SELECT 1 FROM orcamentos_versoes WHERE empresa_id = ? AND ano = ? AND nome = ?', [$raiz, $ano, $nome])) {
            $erros['nome'] = 'Já existe uma versão com este nome neste ano.';
        }
        if ($erros) {
            throw new ValidationException($erros, 'Verifique os campos destacados.');
        }
        $obs = $observacoes !== null && trim($observacoes) !== '' ? mb_substr(trim($observacoes), 0, 500) : null;
        return Repo::insert('orcamentos_versoes', ['empresa_id' => $raiz, 'ano' => $ano, 'nome' => $nome, 'observacoes' => $obs]);
    }

    /**
     * Grade da versão para um centro de custo: contas da DRE × 12 meses (centavos).
     * @return array{versao:array<string,mixed>,centro:array<string,mixed>,contas:list<array<string,mixed>>}
     */
    public static function grade(int $versaoId, int $ccId): array
    {
        $raiz = Empresa::raiz();
        $v = DB::one('SELECT * FROM orcamentos_versoes WHERE id = ? AND empresa_id = ?', [$versaoId, $raiz]);
        if (!$v) {
            throw new HttpException(404, 'Versão de orçamento não encontrada.');
        }
        $cc = DB::one('SELECT id, codigo, nome FROM centros_custo WHERE id = ? AND empresa_id = ?', [$ccId, $raiz]);
        $permitidos = Auth::centrosPermitidos();
        if (!$cc || ($permitidos !== null && !in_array($ccId, $permitidos, true))) {
            throw new HttpException(404, 'Centro de custo não encontrado ou fora dos centros que você gerencia.');
        }
        $valores = [];
        foreach (DB::all('SELECT plano_conta_id, mes, valor_previsto FROM orcamentos WHERE versao_id = ? AND centro_custo_id = ?', [$versaoId, $ccId]) as $r) {
            $valores[(int) $r['plano_conta_id']][(int) $r['mes']] = Dec::cents((string) $r['valor_previsto']);
        }
        $contas = [];
        foreach (DB::all('SELECT id, codigo, nome, tipo, papel, ativo FROM plano_contas WHERE empresa_id = ? AND analitica = 1 AND tipo IN (' . DB::in(self::TIPOS_GRADE) . ') ORDER BY codigo',
            array_merge([$raiz], self::TIPOS_GRADE)) as $c) {
            $id = (int) $c['id'];
            if (!(int) $c['ativo'] && !isset($valores[$id])) {
                continue;
            }
            $meses = [];
            for ($m = 1; $m <= 12; $m++) {
                $meses[$m] = $valores[$id][$m] ?? null;
            }
            $contas[] = ['id' => $id, 'codigo' => $c['codigo'], 'nome' => $c['nome'], 'tipo' => $c['tipo'], 'ativo' => (int) $c['ativo'], 'meses' => $meses];
        }
        usort($contas, static fn (array $a, array $b): int => strnatcmp((string) $a['codigo'], (string) $b['codigo']));
        return ['versao' => $v, 'centro' => $cc, 'contas' => $contas];
    }

    /**
     * Grava a grade de um centro (entrada do formulário em pt-BR: [plano_conta_id][mes] => "1.234,56").
     * Valida todas as células (erros por campo "v[conta][mes]"), confere a trava otimista da versão,
     * grava só o que mudou e audita célula a célula (antes/depois).
     * @param array<mixed> $entrada
     * @return int células alteradas
     */
    public static function salvarGrade(int $versaoId, int $ccId, array $entrada, ?int $versao = null): int
    {
        $g = self::grade($versaoId, $ccId);
        $v = $g['versao'];
        if ($v['status'] !== 'RASCUNHO') {
            throw ValidationException::one('versao', 'Somente versões em rascunho podem ser editadas. Crie uma revisão a partir desta versão.');
        }
        CentrosCusto::lancavel($ccId, (int) $v['empresa_id'], 'cc');
        $atuais = [];
        foreach ($g['contas'] as $c) {
            $atuais[$c['id']] = $c['meses'];
        }
        $erros = [];
        $novos = [];
        foreach ($entrada as $plano => $meses) {
            $plano = (int) $plano;
            if (!isset($atuais[$plano]) || !is_array($meses)) {
                continue;
            }
            foreach ($meses as $mes => $txt) {
                $mes = (int) $mes;
                if ($mes < 1 || $mes > 12 || !is_scalar($txt)) {
                    continue;
                }
                $txt = trim((string) $txt);
                $cents = $txt === '' ? null : Dec::parse($txt, 2);
                if ($txt !== '' && ($cents === null || $cents < 0)) {
                    $erros["v[$plano][$mes]"] = 'Valor inválido em ' . mes_nome($mes, true) . ': use números positivos, ex.: 1.250,00.';
                    continue;
                }
                if ($cents !== null && $cents > 99_999_999_999) {
                    $erros["v[$plano][$mes]"] = 'Valor acima do limite em ' . mes_nome($mes, true) . '.';
                    continue;
                }
                $antes = $atuais[$plano][$mes];
                if ($cents === null && $antes === null) {
                    continue;
                }
                $cents ??= 0;
                if ($cents !== $antes) {
                    $novos[$plano][$mes] = [$antes, $cents];
                }
            }
        }
        if ($erros) {
            throw new ValidationException($erros, 'Há valores inválidos na grade. Corrija as células destacadas.');
        }
        return DB::tx(static function () use ($versaoId, $ccId, $versao, $novos, $v): int {
            $atual = DB::one('SELECT versao, status FROM orcamentos_versoes WHERE id = ? FOR UPDATE', [$versaoId]);
            if ($versao !== null && (int) $atual['versao'] !== $versao) {
                throw new HttpException(409, 'Esta versão do orçamento foi alterada por outra pessoa enquanto você editava. Recarregue a página e refaça a alteração.');
            }
            if (!$novos) {
                return 0;
            }
            $valores = [];
            $antes = [];
            $depois = [];
            $n = 0;
            foreach ($novos as $plano => $meses) {
                foreach ($meses as $mes => [$a, $d]) {
                    $valores[$plano][$ccId][$mes] = $d;
                    $chave = $plano . '/' . $mes;
                    $antes[$chave] = $a !== null ? Dec::money($a) : null;
                    $depois[$chave] = Dec::money($d);
                    $n++;
                }
            }
            self::salvarValores($versaoId, $valores);
            DB::exec('UPDATE orcamentos_versoes SET versao = versao + 1, atualizado_em = NOW(), atualizado_por = ? WHERE id = ?', [Auth::id(), $versaoId]);
            Audit::record('orcamentos_versoes', $versaoId, 'EDITAR_GRADE', ['centro_custo_id' => $ccId] + $antes, ['centro_custo_id' => $ccId] + $depois, null, (int) $v['empresa_id']);
            return $n;
        });
    }

    /** @return list<array<string,mixed>> políticas de controle da matriz */
    public static function politicas(): array
    {
        return DB::all(
            "SELECT op.*, CONCAT(pc.codigo, ' ', pc.nome) AS conta, CONCAT(cc.codigo, ' ', cc.nome) AS centro FROM orcamento_politicas op
             LEFT JOIN plano_contas pc ON pc.id = op.plano_conta_id LEFT JOIN centros_custo cc ON cc.id = op.centro_custo_id
             WHERE op.empresa_id = ? ORDER BY op.plano_conta_id IS NULL, pc.codigo, op.centro_custo_id IS NULL, cc.codigo",
            [Empresa::raiz()]
        );
    }

    /**
     * Cria ou altera uma política ALERTA/BLOQUEIO por conta e/ou centro (vazio = todas/todos).
     * @param array<string,mixed> $in plano_conta_id, centro_custo_id, politica, tolerancia ("5" ou "2,5")
     */
    public static function salvarPolitica(array $in): int
    {
        $raiz = Empresa::raiz();
        $erros = [];
        $plano = (int) ($in['plano_conta_id'] ?? 0) ?: null;
        $cc = (int) ($in['centro_custo_id'] ?? 0) ?: null;
        $pol = (string) ($in['politica'] ?? '');
        if (!in_array($pol, ['ALERTA', 'BLOQUEIO'], true)) {
            $erros['politica'] = 'Escolha alertar ou bloquear.';
        }
        $tolTxt = trim((string) ($in['tolerancia'] ?? ''));
        $tol = $tolTxt === '' ? 0 : Dec::parse($tolTxt, 4);
        if ($tol === null || $tol < 0 || $tol > 1000_0000) {
            $erros['tolerancia'] = 'Tolerância entre 0% e 1.000%.';
        }
        if ($plano !== null && !DB::val("SELECT 1 FROM plano_contas WHERE id = ? AND empresa_id = ? AND analitica = 1 AND tipo <> 'PATRIMONIAL'", [$plano, $raiz])) {
            $erros['plano_conta_id'] = 'Escolha uma conta analítica de resultado.';
        }
        if ($cc !== null && !DB::val('SELECT 1 FROM centros_custo WHERE id = ? AND empresa_id = ?', [$cc, $raiz])) {
            $erros['centro_custo_id'] = 'Centro de custo inválido.';
        }
        if ($erros) {
            throw new ValidationException($erros, 'Verifique os campos destacados.');
        }
        $tolDec = Dec::fromE4((int) $tol);
        return DB::tx(static function () use ($raiz, $plano, $cc, $pol, $tolDec): int {
            $atual = DB::one('SELECT * FROM orcamento_politicas WHERE empresa_id = ? AND plano_conta_id <=> ? AND centro_custo_id <=> ? FOR UPDATE', [$raiz, $plano, $cc]);
            if ($atual) {
                DB::update('orcamento_politicas', ['politica' => $pol, 'tolerancia_percentual' => $tolDec], 'id = ?', [(int) $atual['id']]);
                Audit::record('orcamento_politicas', (int) $atual['id'], 'EDITAR', ['politica' => $atual['politica'], 'tolerancia_percentual' => $atual['tolerancia_percentual']],
                    ['politica' => $pol, 'tolerancia_percentual' => $tolDec], null, $raiz);
                return (int) $atual['id'];
            }
            $id = DB::insert('orcamento_politicas', ['empresa_id' => $raiz, 'plano_conta_id' => $plano, 'centro_custo_id' => $cc, 'politica' => $pol,
                'tolerancia_percentual' => $tolDec, 'criado_por' => Auth::id()]);
            Audit::record('orcamento_politicas', $id, 'CRIAR', null, ['plano_conta_id' => $plano, 'centro_custo_id' => $cc, 'politica' => $pol, 'tolerancia_percentual' => $tolDec], null, $raiz);
            return $id;
        });
    }

    /** Remove uma política (volta a valer a regra mais geral), com justificativa auditada. */
    public static function removerPolitica(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $p = DB::one('SELECT * FROM orcamento_politicas WHERE id = ? AND empresa_id = ? FOR UPDATE', [$id, Empresa::raiz()]);
            if (!$p) {
                throw new HttpException(404, 'Política não encontrada.');
            }
            DB::exec('DELETE FROM orcamento_politicas WHERE id = ?', [$id]);
            Audit::record('orcamento_politicas', $id, 'REMOVER', $p, null, $motivo, (int) $p['empresa_id']);
        });
    }
}
