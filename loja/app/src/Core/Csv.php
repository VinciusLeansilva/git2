<?php

declare(strict_types=1);

namespace Loja\Core;

/**
 * CSV compatível com Excel em português (separador ";" e BOM UTF-8), com proteção
 * contra injeção de fórmulas ao abrir a planilha.
 */
final class Csv
{
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $s = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        if ($s !== '' && preg_match('/^[=+\-@\t]/', $s) && !is_numeric(str_replace(',', '.', $s))) {
            $s = "'" . $s;
        }
        return $s;
    }

    /**
     * @param list<string> $header
     * @param iterable<array<int|string,mixed>> $rows
     */
    public static function response(string $filename, array $header, iterable $rows): Response
    {
        $res = new Response('', 200);
        $res->headers['Content-Type'] = 'text/csv; charset=UTF-8';
        $res->headers['Content-Disposition'] = 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', $filename) . '"';
        $res->headers['X-Content-Type-Options'] = 'nosniff';
        $res->noCache();
        $res->stream = static function () use ($header, $rows): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, ';', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_map([self::class, 'cell'], array_values($row)), ';', '"', '');
            }
            fclose($out);
        };
        return $res;
    }

    /** Gera o CSV em memória (usado em testes e no modelo de importação). */
    public static function toString(array $header, iterable $rows): string
    {
        $out = fopen('php://temp', 'w+b');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header, ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'cell'], array_values($row)), ';', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    /**
     * Lê um CSV (";" ou ","), com cabeçalho na primeira linha. Chaves do cabeçalho
     * são normalizadas (minúsculas, sem acentos, espaços viram "_").
     *
     * @return list<array<string,string>> linhas indexadas pelo cabeçalho
     */
    public static function read(string $path, int $maxRows = 5000): array
    {
        $raw = (string) file_get_contents($path);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($raw, "\n") ?: '';
        $delimiter = substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';
        $fh = fopen('php://temp', 'w+b');
        fwrite($fh, $raw);
        rewind($fh);
        $header = fgetcsv($fh, 0, $delimiter, '"', '');
        if (!$header) {
            fclose($fh);
            return [];
        }
        $keys = array_map(
            static fn ($h): string => trim((string) $h) === '' ? '' : str_replace('-', '_', Str::slug((string) $h, 60)),
            $header
        );
        $rows = [];
        $line = 1;
        while (($cols = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cols === [null] || (count($cols) === 1 && trim((string) $cols[0]) === '')) {
                continue;
            }
            if (count($rows) >= $maxRows) {
                throw ValidationException::one('file', 'O arquivo tem mais de ' . $maxRows . ' linhas. Divida em partes menores.');
            }
            $row = ['_line' => (string) $line];
            foreach ($keys as $i => $k) {
                if ($k === '') {
                    continue;
                }
                $v = trim((string) ($cols[$i] ?? ''));
                if (str_starts_with($v, "'") && preg_match('/^\'[=+\-@\t]/', $v)) {
                    $v = substr($v, 1);
                }
                $row[$k] = $v;
            }
            $rows[] = $row;
        }
        fclose($fh);
        return $rows;
    }
}
