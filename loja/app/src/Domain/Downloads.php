<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\App;
use Loja\Core\DB;
use Loja\Core\Settings;
use Loja\Core\Str;

/** Entrega de produtos digitais por links com token, limite de downloads e validade. */
final class Downloads
{
    public static function grantForOrder(int $orderId): int
    {
        $files = DB::all(
            "SELECT DISTINCT pf.id FROM order_items oi JOIN product_files pf ON pf.product_id = oi.product_id
             WHERE oi.order_id = ? AND oi.type = 'digital'",
            [$orderId]
        );
        $n = 0;
        foreach ($files as $f) {
            $n += DB::exec(
                'INSERT IGNORE INTO downloads (order_id, product_file_id, token, max_downloads, expires_at) VALUES (?, ?, ?, ?, ?)',
                [
                    $orderId,
                    (int) $f['id'],
                    Str::token(20),
                    max(1, Settings::int('digital_download_limit', 5)),
                    date('Y-m-d H:i:s', time() + 86400 * max(1, Settings::int('digital_download_days', 30))),
                ]
            );
        }
        return $n;
    }

    /** @return list<array<string,mixed>> */
    public static function forOrder(int $orderId): array
    {
        return DB::all(
            'SELECT d.*, pf.original_name, pf.size_bytes FROM downloads d JOIN product_files pf ON pf.id = d.product_file_id WHERE d.order_id = ? ORDER BY d.id',
            [$orderId]
        );
    }

    /**
     * Valida o token e reserva um download. Retorna o caminho do arquivo e o nome original.
     * @return array{path:string,name:string,mime:string}|string mensagem de erro
     */
    public static function consume(string $token): array|string
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return 'Link inválido.';
        }
        return DB::tx(static function () use ($token): array|string {
            $d = DB::one(
                'SELECT d.*, pf.stored_name, pf.original_name, pf.mime, o.payment_status, o.status AS order_status
                 FROM downloads d JOIN product_files pf ON pf.id = d.product_file_id JOIN orders o ON o.id = d.order_id
                 WHERE d.token = ? FOR UPDATE',
                [$token]
            );
            if (!$d) {
                return 'Link inválido.';
            }
            if ($d['payment_status'] !== 'approved' || in_array($d['order_status'], ['refunded', 'canceled'], true)) {
                return 'Download indisponível para este pedido.';
            }
            if (strtotime((string) $d['expires_at']) < time()) {
                return 'Este link expirou. Fale com a loja para gerar um novo.';
            }
            if ((int) $d['download_count'] >= (int) $d['max_downloads']) {
                return 'Limite de downloads atingido. Fale com a loja se precisar de um novo link.';
            }
            $path = App::storagePath('private/files/' . basename((string) $d['stored_name']));
            if (!is_file($path)) {
                return 'Arquivo não encontrado. Fale com a loja.';
            }
            DB::exec('UPDATE downloads SET download_count = download_count + 1, last_download_at = NOW() WHERE id = ?', [$d['id']]);
            return ['path' => $path, 'name' => (string) $d['original_name'], 'mime' => (string) ($d['mime'] ?: 'application/octet-stream')];
        });
    }

    /**
     * Guarda arquivo digital fora da pasta pública.
     * @param array{tmp_name?:string,error?:int,size?:int,name?:string} $upload
     */
    public static function storeUpload(int $productId, array $upload): int
    {
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($upload['tmp_name'])) {
            throw \Loja\Core\ValidationException::one('file', 'Falha no envio do arquivo.');
        }
        $original = basename(str_replace('\\', '/', (string) ($upload['name'] ?? 'arquivo')));
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $allowed = ['pdf', 'zip', 'epub', 'mp3', 'mp4', 'docx', 'xlsx', 'pptx', 'png', 'jpg', 'jpeg'];
        if (!in_array($ext, $allowed, true)) {
            throw \Loja\Core\ValidationException::one('file', 'Tipo de arquivo não permitido. Use: ' . implode(', ', $allowed) . '.');
        }
        $dir = App::storagePath('private/files');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stored = Str::token(16) . '.' . $ext;
        $tmp = (string) $upload['tmp_name'];
        $ok = PHP_SAPI === 'cli' ? copy($tmp, $dir . '/' . $stored) : move_uploaded_file($tmp, $dir . '/' . $stored);
        if (!$ok) {
            throw new \RuntimeException('Não foi possível salvar o arquivo.');
        }
        $mime = function_exists('mime_content_type') ? (mime_content_type($dir . '/' . $stored) ?: null) : null;
        return DB::insert('product_files', [
            'product_id' => $productId,
            'original_name' => mb_substr($original, 0, 200),
            'stored_name' => $stored,
            'size_bytes' => (int) filesize($dir . '/' . $stored),
            'mime' => $mime,
        ]);
    }

    public static function deleteFile(int $fileId): void
    {
        $f = DB::one('SELECT * FROM product_files WHERE id = ?', [$fileId]);
        if (!$f) {
            return;
        }
        $path = App::storagePath('private/files/' . basename((string) $f['stored_name']));
        DB::exec('DELETE FROM product_files WHERE id = ?', [$fileId]);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
