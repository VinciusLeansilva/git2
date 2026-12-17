<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;
use Throwable;

final class Audit
{
    /** @param array<string,mixed> $data */
    public static function log(string $action, string $entity, ?string $entityId = null, array $data = [], ?int $adminId = null): void
    {
        try {
            DB::insert('admin_audit', [
                'admin_id' => $adminId ?? Auth::id(),
                'action' => mb_substr($action, 0, 60),
                'entity' => mb_substr($entity, 0, 60),
                'entity_id' => $entityId !== null ? mb_substr($entityId, 0, 60) : null,
                'data' => $data ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
                'ip' => isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
                'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
            ]);
        } catch (Throwable) {
            // Auditoria não pode impedir a operação principal.
        }
    }
}
