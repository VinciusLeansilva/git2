<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\Settings;
use Erp\Platform\Notificacoes;
use Erp\Support\Dec;

/**
 * Tarefas agendadas dos módulos: recorrências, depreciação e avisos proativos
 * (vencimentos, estoque mínimo, orçamentos de venda expirando, certificado digital).
 */
final class Alertas
{
    /** @return array<string,array{0:int,1:callable():mixed}> */
    public static function jobs(): array
    {
        return [
            'recorrencias' => [3600, static fn (): int => Recorrencias::gerar()],
            'depreciacao' => [86400, static fn (): int => Patrimonio::depreciarPendentes()],
            'vencimentos' => [43200, static fn (): int => self::vencimentos()],
            'estoque_minimo' => [86400, static fn (): int => self::estoqueMinimo()],
            'orcamentos_venda' => [43200, static fn (): int => self::orcamentosVenda()],
            'certificado' => [86400, static fn (): int => self::certificado()],
        ];
    }

    /** Títulos que vencem hoje e vencidos: um aviso por empresa e dia. */
    public static function vencimentos(): int
    {
        if (!Settings::bool('lembrete_vencimentos')) {
            return 0;
        }
        $hoje = date('Y-m-d');
        $n = 0;
        $rows = DB::all(
            "SELECT empresa_id, tipo,
                    SUM(CASE WHEN data_vencimento = ? THEN valor_total - valor_liquidado ELSE 0 END) AS hoje,
                    SUM(CASE WHEN data_vencimento = ? THEN 1 ELSE 0 END) AS qtd_hoje,
                    SUM(CASE WHEN data_vencimento < ? THEN valor_total - valor_liquidado ELSE 0 END) AS vencido,
                    SUM(CASE WHEN data_vencimento < ? THEN 1 ELSE 0 END) AS qtd_vencido
             FROM lancamentos WHERE tipo IN ('RECEBER','PAGAR') AND status IN ('ABERTO','PARCIAL') AND sinal = 1 AND estornado = 0 AND data_vencimento <= ?
             GROUP BY empresa_id, tipo",
            [$hoje, $hoje, $hoje, $hoje, $hoje]
        );
        foreach ($rows as $r) {
            $receber = $r['tipo'] === 'RECEBER';
            $partes = [];
            if ((int) $r['qtd_hoje'] > 0) {
                $partes[] = sprintf('%d vencem hoje (R$ %s)', (int) $r['qtd_hoje'], Dec::format(Dec::cents((string) $r['hoje']), 2));
            }
            if ((int) $r['qtd_vencido'] > 0) {
                $partes[] = sprintf('%d vencidos (R$ %s)', (int) $r['qtd_vencido'], Dec::format(Dec::cents((string) $r['vencido']), 2));
            }
            if (!$partes) {
                continue;
            }
            $n += Notificacoes::paraPermissao(
                'financeiro.ver', 'financeiro',
                $receber ? 'Contas a receber: ' . implode(' e ', $partes) : 'Contas a pagar: ' . implode(' e ', $partes),
                $receber ? 'Cobre os clientes em atraso para proteger o caixa.' : 'Evite juros e multas: programe os pagamentos.',
                $receber ? '/financeiro/receber?situacao=vencidos' : '/financeiro/pagar?situacao=vencidos',
                'venc-' . $r['tipo'] . '-' . $r['empresa_id'] . '-' . $hoje,
                (int) $r['empresa_id']
            );
        }
        return $n;
    }

    public static function estoqueMinimo(): int
    {
        $rows = DB::all(
            "SELECT d.empresa_id, COUNT(*) AS qtd, GROUP_CONCAT(p.nome ORDER BY p.nome SEPARATOR ', ') AS nomes FROM (
               SELECT s.produto_id, dd.empresa_id, SUM(s.quantidade - s.reservado) AS disp FROM estoque_saldos s JOIN depositos dd ON dd.id = s.deposito_id GROUP BY s.produto_id, dd.empresa_id
             ) d JOIN produtos p ON p.id = d.produto_id
             WHERE p.ativo = 1 AND p.controla_estoque = 1 AND p.estoque_minimo > 0 AND d.disp <= p.estoque_minimo
             GROUP BY d.empresa_id"
        );
        $n = 0;
        $semana = date('o-W');
        foreach ($rows as $r) {
            $nomes = mb_strimwidth((string) $r['nomes'], 0, 180, '…');
            $n += Notificacoes::paraPermissao(
                'estoque.ver', 'estoque', (int) $r['qtd'] . ' produto(s) no estoque mínimo ou abaixo',
                $nomes . '. Veja a sugestão de compra.', '/compras/sugestao', 'estmin-' . $r['empresa_id'] . '-' . $semana, (int) $r['empresa_id']
            );
        }
        return $n;
    }

    /** Orçamentos que expiram amanhã: lembra o vendedor de fazer o follow-up. */
    public static function orcamentosVenda(): int
    {
        $amanha = date('Y-m-d', strtotime('+1 day'));
        $n = 0;
        foreach (DB::all(
            "SELECT v.id, v.numero, v.total, v.vendedor_id, v.empresa_id, COALESCE(p.nome, v.cliente_nome, 'cliente') AS cliente
             FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id
             WHERE v.status = 'ORCAMENTO' AND v.validade = ? AND v.vendedor_id IS NOT NULL",
            [$amanha]
        ) as $v) {
            Notificacoes::enviar(
                (int) $v['vendedor_id'], 'venda', 'Orçamento #' . $v['numero'] . ' expira amanhã',
                sprintf('Faça o follow-up com %s (R$ %s) antes que a proposta expire.', $v['cliente'], Dec::format(Dec::cents((string) $v['total']), 2)),
                '/vendas/' . $v['id'], 'orc-exp-' . $v['id'], (int) $v['empresa_id']
            );
            $n++;
        }
        return $n;
    }

    public static function certificado(): int
    {
        $validade = Settings::get('fiscal_certificado_validade');
        if ($validade === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $validade)) {
            return 0;
        }
        $dias = (int) floor((strtotime(substr($validade, 0, 10)) - strtotime(date('Y-m-d'))) / 86400);
        if ($dias > 30) {
            return 0;
        }
        $titulo = $dias < 0 ? 'Certificado digital vencido' : "Certificado digital vence em $dias dia(s)";
        return Notificacoes::paraPermissao(
            'fiscal.configurar', 'fiscal', $titulo, 'Sem certificado válido não é possível emitir NF-e. Renove o certificado A1.',
            '/fiscal/configuracoes', 'cert-' . substr($validade, 0, 10) . '-' . ($dias < 0 ? 'venc' : (string) min($dias, 30)), null
        );
    }
}
