<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\DB;
use Erp\Platform\Empresa;

/**
 * Números fiscais do mês. Faturamento conta só notas de VENDA autorizadas no ambiente atual; remessas e retornos
 * (sem valor comercial) e notas de homologação ficam à parte, para não inflar o faturamento.
 */
final class Painel
{
    /** @return array{autorizadas_mes:int,valor_mes:string,remessas_mes:int,valor_remessas_mes:string,pendentes:int} */
    public static function resumo(?int $empresaId = null, ?string $mes = null): array
    {
        $ini = ($mes ?? date('Y-m')) . '-01';
        $fim = date('Y-m-d', (int) strtotime($ini . ' +1 month'));
        $r = DB::one("SELECT
                COALESCE(SUM(status = 'AUTORIZADA' AND operacao = 'VENDA' AND data_emissao >= ? AND data_emissao < ?), 0) AS autorizadas_mes,
                COALESCE(SUM(CASE WHEN status = 'AUTORIZADA' AND operacao = 'VENDA' AND data_emissao >= ? AND data_emissao < ? THEN valor_total END), 0) AS valor_mes,
                COALESCE(SUM(status = 'AUTORIZADA' AND operacao <> 'VENDA' AND data_emissao >= ? AND data_emissao < ?), 0) AS remessas_mes,
                COALESCE(SUM(CASE WHEN status = 'AUTORIZADA' AND operacao <> 'VENDA' AND data_emissao >= ? AND data_emissao < ? THEN valor_total END), 0) AS valor_remessas_mes,
                COALESCE(SUM(status IN ('RASCUNHO','ASSINADA','ENVIADA','REJEITADA')), 0) AS pendentes
            FROM nfes WHERE empresa_id = ? AND ambiente = ?", [$ini, $fim, $ini, $fim, $ini, $fim, $ini, $fim, $empresaId ?? Empresa::id(), Configuracao::ambiente()]) ?? [];
        return [
            'autorizadas_mes' => (int) ($r['autorizadas_mes'] ?? 0), 'valor_mes' => (string) ($r['valor_mes'] ?? '0'),
            'remessas_mes' => (int) ($r['remessas_mes'] ?? 0), 'valor_remessas_mes' => (string) ($r['valor_remessas_mes'] ?? '0'),
            'pendentes' => (int) ($r['pendentes'] ?? 0),
        ];
    }

    /**
     * Painel: faturamento por mês (6 meses), CFOPs do mês, remessas com retorno vencido, prazos de cancelamento abertos,
     * eventos recentes e números sem uso a inutilizar.
     * @return array<string,mixed>
     */
    public static function dados(?int $empresaId = null): array
    {
        $emp = $empresaId ?? Empresa::id();
        $amb = Configuracao::ambiente();
        $ini6 = date('Y-m-01', (int) strtotime('first day of -5 months'));
        $meses = [];
        for ($i = 5; $i >= 0; $i--) {
            $meses[date('Y-m', (int) strtotime("first day of -$i months"))] = ['venda' => 0, 'remessa' => 0, 'notas' => 0];
        }
        foreach (DB::all("SELECT DATE_FORMAT(data_emissao, '%Y-%m') AS mes, operacao = 'VENDA' AS venda, COUNT(*) AS q, SUM(valor_total) AS v
                FROM nfes WHERE empresa_id = ? AND ambiente = ? AND status = 'AUTORIZADA' AND data_emissao >= ? GROUP BY mes, venda", [$emp, $amb, $ini6]) as $r) {
            if (isset($meses[$r['mes']])) {
                $meses[$r['mes']][(int) $r['venda'] ? 'venda' : 'remessa'] += \Erp\Support\Dec::cents((string) $r['v']);
                $meses[$r['mes']]['notas'] += (int) $r['q'];
            }
        }
        $mesIni = date('Y-m-01');
        return [
            'resumo' => self::resumo($emp),
            'meses' => $meses,
            'cfops' => DB::all("SELECT i.cfop, COUNT(DISTINCT n.id) AS notas, SUM(i.valor_total) AS valor FROM nfes_itens i JOIN nfes n ON n.id = i.nfe_id
                WHERE n.empresa_id = ? AND n.ambiente = ? AND n.status = 'AUTORIZADA' AND n.data_emissao >= ? GROUP BY i.cfop ORDER BY valor DESC LIMIT 12", [$emp, $amb, $mesIni]),
            'remessas_vencidas' => DB::all("SELECT n.id, n.numero, n.operacao, n.retorno_previsto, p.nome AS destinatario FROM nfes n LEFT JOIN parceiros p ON p.id = n.destinatario_id
                WHERE n.empresa_id = ? AND n.ambiente = ? AND n.status = 'AUTORIZADA' AND n.operacao LIKE 'REMESSA%' AND n.retorno_previsto < CURDATE()
                AND EXISTS (SELECT 1 FROM nfes_itens i WHERE i.nfe_id = n.id AND i.quantidade > (SELECT COALESCE(SUM(r.quantidade), 0) FROM nfes_retornos r WHERE r.nfe_item_id = i.id))
                ORDER BY n.retorno_previsto LIMIT 10", [$emp, $amb]),
            'cancelaveis' => DB::all("SELECT n.id, n.numero, n.valor_total, n.autorizada_em, p.nome AS destinatario FROM nfes n LEFT JOIN parceiros p ON p.id = n.destinatario_id
                WHERE n.empresa_id = ? AND n.ambiente = ? AND n.status = 'AUTORIZADA' AND n.autorizada_em > DATE_SUB(NOW(), INTERVAL " . Eventos::PRAZO_CANCELAMENTO_H . ' HOUR)
                ORDER BY n.autorizada_em LIMIT 10', [$emp, $amb]),
            'eventos' => DB::all("SELECT e.tipo, e.sequencia, e.cstat, e.criado_em, n.id AS nfe_id, n.numero FROM nfes_eventos e JOIN nfes n ON n.id = e.nfe_id
                WHERE e.empresa_id = ? ORDER BY e.id DESC LIMIT 8", [$emp]),
            'paradas' => DB::all("SELECT id, numero, status, data_emissao FROM nfes WHERE empresa_id = ? AND ambiente = ? AND status IN ('RASCUNHO','REJEITADA')
                AND data_emissao < DATE_SUB(NOW(), INTERVAL 1 DAY) ORDER BY numero LIMIT 10", [$emp, $amb]),
            'ambiente' => $amb,
        ];
    }
}
