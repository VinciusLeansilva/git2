<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\ValidationException;
use Erp\Support\Dec;

/**
 * Lançamento bloqueado pela política de orçamento. Carrega o detalhamento para a interface
 * oferecer "Solicitar aprovação" ao controller.
 */
final class OrcamentoExcedido extends ValidationException
{
    /** @param list<array<string,mixed>> $alertas */
    public function __construct(public readonly array $alertas)
    {
        $partes = [];
        foreach ($alertas as $a) {
            $partes[] = sprintf(
                '%s: previsto R$ %s, realizado R$ %s, com este lançamento R$ %s',
                $a['centro_custo_nome'], Dec::format($a['previsto'], 2), Dec::format($a['realizado'], 2), Dec::format($a['novo'], 2)
            );
        }
        $msg = 'Orçamento excedido — lançamento bloqueado pela política de orçamento. ' . implode('; ', $partes)
            . '. Solicite aprovação ao controller.';
        parent::__construct(['orcamento' => $msg], $msg);
    }
}
