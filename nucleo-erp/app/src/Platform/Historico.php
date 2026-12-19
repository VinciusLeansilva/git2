<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\DB;

/**
 * Linha do tempo de um registro a partir da trilha de auditoria (quem, quando, de onde, o que mudou).
 * Usada pelo componente components/historico.
 */
final class Historico
{
    /** Campos técnicos que não interessam a quem lê o histórico. */
    private const IGNORAR = ['atualizado_em', 'atualizado_por', 'criado_em', 'criado_por', 'versao', 'empresa_id', 'inativado_em', 'inativado_por'];

    /**
     * @return list<array{id:int,acao:string,quando:string,usuario:?string,ip:?string,motivo:?string,mudancas:list<array{campo:string,antes:mixed,depois:mixed}>}>
     */
    public static function de(string $tabela, int|string $registroId, int $limite = 50): array
    {
        $rows = DB::all(
            'SELECT id, acao, dados_anteriores, dados_novos, motivo, usuario_nome, ip, criado_em FROM audit_logs
             WHERE tabela = ? AND registro_id = ? ORDER BY id DESC LIMIT ' . max(1, min(500, $limite)),
            [$tabela, (string) $registroId]
        );
        $out = [];
        foreach ($rows as $r) {
            $mud = [];
            if ($r['acao'] !== 'CRIAR') {
                foreach (Audit::diff($r['dados_anteriores'], $r['dados_novos']) as $d) {
                    if (!in_array($d['campo'], self::IGNORAR, true)) {
                        $mud[] = $d;
                    }
                }
            }
            $out[] = [
                'id' => (int) $r['id'], 'acao' => (string) $r['acao'], 'quando' => (string) $r['criado_em'],
                'usuario' => $r['usuario_nome'], 'ip' => $r['ip'], 'motivo' => $r['motivo'], 'mudancas' => $mud,
            ];
        }
        return $out;
    }
}
