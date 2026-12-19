<?php

declare(strict_types=1);

namespace Erp\Support;

/**
 * Rótulos e cores dos status, para usar com badge($status, Status::X).
 * Cores: gray, blue, indigo, green, yellow, orange, red, purple, teal.
 */
final class Status
{
    public const VENDA = [
        'ORCAMENTO' => ['Orçamento', 'gray'], 'APROVADO' => ['Aprovado', 'blue'], 'FATURADO' => ['Faturado', 'indigo'],
        'ENTREGUE' => ['Entregue', 'green'], 'CANCELADO' => ['Cancelado', 'red'], 'PERDIDO' => ['Perdido', 'orange'],
    ];
    public const VENDA_TIPO = ['ORCAMENTO' => ['Orçamento', 'gray'], 'PEDIDO' => ['Pedido', 'blue'], 'PDV' => ['PDV', 'teal']];
    public const COMPRA = [
        'RASCUNHO' => ['Rascunho', 'gray'], 'AGUARDANDO_APROVACAO' => ['Aguardando aprovação', 'yellow'], 'APROVADO' => ['Aprovado', 'blue'],
        'RECEBIDO' => ['Recebido', 'green'], 'CANCELADO' => ['Cancelado', 'red'],
    ];
    public const TITULO = [
        'ABERTO' => ['Em aberto', 'blue'], 'VENCIDO' => ['Vencido', 'red'], 'PARCIAL' => ['Parcial', 'yellow'],
        'LIQUIDADO' => ['Liquidado', 'green'], 'CANCELADO' => ['Cancelado', 'gray'], 'ESTORNADO' => ['Estornado', 'gray'],
    ];
    public const NFE = [
        'RASCUNHO' => ['Pronta para transmitir', 'blue'], 'ASSINADA' => ['Assinada', 'blue'], 'ENVIADA' => ['Enviada', 'indigo'], 'AUTORIZADA' => ['Autorizada', 'green'],
        'REJEITADA' => ['Rejeitada', 'orange'], 'DENEGADA' => ['Denegada', 'red'], 'CANCELADA' => ['Cancelada', 'gray'], 'INUTILIZADA' => ['Inutilizada', 'gray'],
    ];
    public const CAIXA = ['ABERTO' => ['Aberto', 'green'], 'FECHADO' => ['Fechado', 'gray']];

    /**
     * Status de exibição de um título: "Vencido" quando em aberto e com vencimento passado.
     * @param array<string,mixed> $l linha de lancamentos (status, data_vencimento, estornado)
     */
    public static function titulo(array $l): string
    {
        if (!empty($l['estornado'])) {
            return 'ESTORNADO';
        }
        $st = (string) ($l['status'] ?? 'ABERTO');
        if (in_array($st, ['ABERTO', 'PARCIAL'], true) && !empty($l['data_vencimento']) && (string) $l['data_vencimento'] < date('Y-m-d')) {
            return 'VENCIDO';
        }
        return $st;
    }
}
