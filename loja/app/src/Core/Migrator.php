<?php

declare(strict_types=1);

namespace Loja\Core;

final class Migrator
{
    /** @return list<string> migrações aplicadas nesta execução */
    public static function migrate(?string $dir = null): array
    {
        $dir ??= App::appPath('migrations');
        $pdo = DB::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS migrations (
            name VARCHAR(190) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        $applied = array_flip(DB::col('SELECT name FROM migrations'));
        $files = glob($dir . '/*.sql') ?: [];
        sort($files);
        $ran = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (isset($applied[$name])) {
                continue;
            }
            foreach (self::split((string) file_get_contents($file)) as $statement) {
                $pdo->exec($statement);
            }
            DB::insert('migrations', ['name' => $name]);
            $ran[] = $name;
        }
        return $ran;
    }

    /** @return list<string> */
    public static function split(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
        $parts = preg_split('/;\s*$/m', $sql) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $s): bool => $s !== ''));
    }
}
