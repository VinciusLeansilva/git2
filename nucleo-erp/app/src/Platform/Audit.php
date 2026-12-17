<?php

declare(strict_types=1);

namespace Erp\Platform;

use DateTimeImmutable;
use Erp\Core\App;
use Erp\Core\DB;

/**
 * Trilha de auditoria encadeada.
 *
 * Cada registro guarda o HMAC-SHA256 do anterior: apagar, alterar ou inserir linhas no meio
 * quebra a cadeia, e sem a chave da aplicação (fora do banco) não é possível recalculá-la.
 * Dentro de uma transação os registros ficam pendentes e são gravados juntos logo antes do
 * COMMIT: o lock de serialização da cadeia é sempre o último a ser obtido (sem deadlocks) e
 * uma transação desfeita não deixa rastro falso.
 */
final class Audit
{
    private const SENSITIVE = ['senha_hash', 'totp_secret', 'senha', 'password', 'smtp_pass', 'fiscal_certificado_senha', 'token'];

    /** @var list<array<string,mixed>> */
    private static array $pending = [];
    /** Transação (DB::txSerial) para a qual o flush foi agendado; 0 = nenhuma. */
    private static int $pendingTx = 0;

    /**
     * @param array<string,mixed>|null $antes
     * @param array<string,mixed>|null $depois
     */
    public static function record(
        string $tabela,
        int|string|null $registroId,
        string $acao,
        ?array $antes = null,
        ?array $depois = null,
        ?string $motivo = null,
        ?int $empresaId = null,
    ): void {
        $user = Auth::user();
        $now = new DateTimeImmutable('now');
        $entry = [
            'empresa_id' => $empresaId ?? Empresa::idOrNull(),
            'tabela' => mb_substr($tabela, 0, 64),
            'registro_id' => $registroId !== null ? mb_substr((string) $registroId, 0, 64) : null,
            'acao' => mb_substr(mb_strtoupper($acao), 0, 30),
            'dados_anteriores' => $antes !== null ? self::json($antes) : null,
            'dados_novos' => $depois !== null ? self::json($depois) : null,
            'motivo' => $motivo !== null && trim($motivo) !== '' ? mb_substr(trim($motivo), 0, 500) : null,
            'usuario_id' => $user ? (int) $user['id'] : null,
            'usuario_nome' => $user ? mb_substr((string) $user['nome'], 0, 120) : (Auth::sistema() ? 'Sistema (tarefa automática)' : (PHP_SAPI === 'cli' ? 'Sistema (linha de comando)' : null)),
            'ip' => PHP_SAPI === 'cli' ? null : (mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null),
            'user_agent' => PHP_SAPI === 'cli' ? null : (mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null),
            'criado_em' => $now->format('Y-m-d H:i:s.u'),
        ];
        if (!DB::inTx()) {
            DB::tx(static function () use ($entry): void {
                self::write([$entry]);
            });
            return;
        }
        if (self::$pendingTx !== DB::txSerial()) {
            // Primeira auditoria desta transação (pendências de uma transação desfeita são descartadas).
            self::$pending = [];
            self::$pendingTx = DB::txSerial();
            DB::beforeCommit(static function (): void {
                $batch = self::$pending;
                self::$pending = [];
                self::$pendingTx = 0;
                if ($batch) {
                    self::write($batch);
                }
            });
        }
        self::$pending[] = $entry;
    }

    /** @param list<array<string,mixed>> $entries */
    private static function write(array $entries): void
    {
        $estado = DB::one('SELECT ultimo_id, ultimo_hash FROM audit_estado WHERE id = 1 FOR UPDATE');
        if (!$estado) {
            DB::exec("INSERT INTO audit_estado (id, ultimo_id, ultimo_hash) VALUES (1, 0, REPEAT('0', 64))");
            $estado = ['ultimo_id' => 0, 'ultimo_hash' => str_repeat('0', 64)];
        }
        $prev = (string) $estado['ultimo_hash'];
        $lastId = (int) $estado['ultimo_id'];
        foreach ($entries as $entry) {
            $entry['hash_anterior'] = $prev;
            $entry['hash'] = self::hash($entry);
            $lastId = DB::insert('audit_logs', $entry);
            $prev = $entry['hash'];
        }
        DB::exec('UPDATE audit_estado SET ultimo_id = ?, ultimo_hash = ? WHERE id = 1', [$lastId, $prev]);
    }

    /** @param array<string,mixed> $row */
    public static function hash(array $row): string
    {
        $fields = ['hash_anterior', 'empresa_id', 'tabela', 'registro_id', 'acao', 'dados_anteriores', 'dados_novos',
            'motivo', 'usuario_id', 'usuario_nome', 'ip', 'user_agent', 'criado_em'];
        $parts = [];
        foreach ($fields as $f) {
            $v = $row[$f] ?? null;
            $parts[] = $v === null ? "\0" : (string) $v;
        }
        return hash_hmac('sha256', implode("\x1f", $parts), self::key());
    }

    private static function key(): string
    {
        return hash('sha256', 'nucleo-erp|audit-chain|' . App::key(), true);
    }

    /** @param array<string,mixed> $data */
    public static function json(array $data): string
    {
        foreach ($data as $k => $v) {
            if (in_array((string) $k, self::SENSITIVE, true) && $v !== null && $v !== '') {
                $data[$k] = '***';
            }
        }
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Verifica a cadeia inteira (ou a partir de um id), em blocos.
     * @return array{ok:bool,verificados:int,primeiro_erro:?int,detalhe:?string,ultimo_hash:string}
     */
    public static function verify(int $desdeId = 0, int $limite = 0): array
    {
        $prev = null;
        if ($desdeId > 1) {
            $prev = (string) DB::val('SELECT hash FROM audit_logs WHERE id < ? ORDER BY id DESC LIMIT 1', [$desdeId]);
        }
        $prev = $prev ?: str_repeat('0', 64);
        $count = 0;
        $cursor = max(0, $desdeId - 1);
        while (true) {
            $rows = DB::all('SELECT * FROM audit_logs WHERE id > ? ORDER BY id LIMIT 1000', [$cursor]);
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                $count++;
                if (!hash_equals($prev, (string) $row['hash_anterior'])) {
                    return ['ok' => false, 'verificados' => $count, 'primeiro_erro' => (int) $row['id'],
                        'detalhe' => 'Elo quebrado: o registro anterior foi removido ou alterado.', 'ultimo_hash' => $prev];
                }
                if (!hash_equals(self::hash($row), (string) $row['hash'])) {
                    return ['ok' => false, 'verificados' => $count, 'primeiro_erro' => (int) $row['id'],
                        'detalhe' => 'Conteúdo do registro foi alterado após a gravação.', 'ultimo_hash' => $prev];
                }
                $prev = (string) $row['hash'];
                $cursor = (int) $row['id'];
                if ($limite > 0 && $count >= $limite) {
                    break 2;
                }
            }
        }
        if ($limite === 0 || $count < $limite) {
            $estado = DB::one('SELECT ultimo_id, ultimo_hash FROM audit_estado WHERE id = 1');
            if ($estado && $count > 0 && !hash_equals((string) $estado['ultimo_hash'], $prev)) {
                return ['ok' => false, 'verificados' => $count, 'primeiro_erro' => (int) $estado['ultimo_id'],
                    'detalhe' => 'Os registros mais recentes da trilha foram removidos.', 'ultimo_hash' => $prev];
            }
        }
        return ['ok' => true, 'verificados' => $count, 'primeiro_erro' => null, 'detalhe' => null, 'ultimo_hash' => $prev];
    }

    /**
     * Diferença campo a campo entre dois estados (para exibir na tela de auditoria).
     * @return list<array{campo:string,antes:mixed,depois:mixed}>
     */
    public static function diff(?string $antesJson, ?string $depoisJson): array
    {
        $a = $antesJson ? (array) json_decode($antesJson, true) : [];
        $d = $depoisJson ? (array) json_decode($depoisJson, true) : [];
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($d))) as $k) {
            $va = $a[$k] ?? null;
            $vd = $d[$k] ?? null;
            if ($va !== $vd) {
                $out[] = ['campo' => (string) $k, 'antes' => $va, 'depois' => $vd];
            }
        }
        return $out;
    }
}
