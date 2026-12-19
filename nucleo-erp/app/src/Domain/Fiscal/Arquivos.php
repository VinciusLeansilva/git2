<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\App;

/**
 * Arquivos fiscais fora da pasta pública: XML das notas em storage/private/nfe/AAAA/MM e
 * certificados em storage/private/certificados. O banco guarda só o caminho relativo.
 */
final class Arquivos
{
    private const RELATIVO = '#^(nfe/\d{4}/\d{2}|certificados)/[A-Za-z0-9][A-Za-z0-9._-]{0,90}$#';

    /** Grava o XML da nota e devolve o caminho relativo (ex.: nfe/2026/12/3526...-nfe-a1b2c3.xml). */
    public static function gravarNfe(string $conteudo, string $chave, string $sufixo): string
    {
        if (!preg_match('/^\d{41,44}$/', $chave) || !preg_match('/^[a-z]{2,12}$/', $sufixo)) {
            throw new \InvalidArgumentException('Nome de arquivo fiscal inválido.');
        }
        $rel = sprintf('nfe/%s/%s/%s-%s-%s.xml', date('Y'), date('m'), $chave, $sufixo, bin2hex(random_bytes(4)));
        self::gravar($rel, $conteudo);
        return $rel;
    }

    public static function gravar(string $relativo, string $conteudo): void
    {
        $path = self::caminho($relativo);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Não foi possível criar a pasta de arquivos fiscais.');
        }
        $tmp = $path . '.tmp' . bin2hex(random_bytes(3));
        if (file_put_contents($tmp, $conteudo, LOCK_EX) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Não foi possível gravar o arquivo fiscal.');
        }
        @chmod($path, 0600);
    }

    public static function ler(?string $relativo): ?string
    {
        if ($relativo === null || $relativo === '') {
            return null;
        }
        $path = self::caminho($relativo);
        if (!is_file($path)) {
            return null;
        }
        $c = file_get_contents($path);
        return $c === false ? null : $c;
    }

    public static function existe(?string $relativo): bool
    {
        return $relativo !== null && $relativo !== '' && is_file(self::caminho($relativo));
    }

    public static function remover(?string $relativo): void
    {
        if ($relativo !== null && $relativo !== '' && is_file(self::caminho($relativo))) {
            @unlink(self::caminho($relativo));
        }
    }

    /** Caminho absoluto, só para nomes gerados pelo próprio sistema (sem "..", sem barra inicial). */
    public static function caminho(string $relativo): string
    {
        if (!preg_match(self::RELATIVO, $relativo) || str_contains($relativo, '..')) {
            throw new \InvalidArgumentException('Caminho de arquivo fiscal inválido.');
        }
        return App::storagePath('private/' . $relativo);
    }
}
