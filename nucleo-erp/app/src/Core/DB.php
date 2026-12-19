<?php

declare(strict_types=1);

namespace Erp\Core;

use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Acesso ao MySQL via PDO com prepared statements reais (sem emulação).
 */
final class DB
{
    private static ?PDO $pdo = null;
    private static int $txDepth = 0;
    private static int $txSerial = 0;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = self::connect((array) App::config('db', []));
        }
        return self::$pdo;
    }

    public static function setPdo(?PDO $pdo): void
    {
        self::$pdo = $pdo;
        self::$txDepth = 0;
    }

    /** @param array<string,mixed> $cfg */
    public static function connect(array $cfg): PDO
    {
        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $port = (int) ($cfg['port'] ?? 3306);
        $name = (string) ($cfg['name'] ?? '');
        if ($name === '') {
            throw new RuntimeException('Banco de dados não configurado.');
        }
        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        $pdo = new PDO($dsn, (string) ($cfg['user'] ?? ''), (string) ($cfg['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '-03:00', "
            . "sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        return $pdo;
    }

    /** @param array<int|string,mixed> $params */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $param = is_int($key) ? $key + 1 : (str_starts_with((string) $key, ':') ? (string) $key : ':' . $key);
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($param, is_bool($value) ? (int) $value : $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** @return list<array<string,mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function val(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** @return list<mixed> */
    public static function col(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function exec(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /** @param array<string,mixed> $data */
    public static function insert(string $table, array $data): int
    {
        self::assertIdent($table);
        $cols = array_keys($data);
        array_walk($cols, [self::class, 'assertIdent']);
        $sql = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')';
        self::run($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    /**
     * @param array<string,mixed> $data
     * @param array<int,mixed> $whereParams
     */
    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        self::assertIdent($table);
        $sets = [];
        foreach (array_keys($data) as $col) {
            self::assertIdent($col);
            $sets[] = '`' . $col . '` = ?';
        }
        $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', $sets) . ' WHERE ' . $where;
        return self::exec($sql, array_merge(array_values($data), $whereParams));
    }

    /** @var list<callable():void> Executados logo antes do COMMIT da transação externa. */
    private static array $beforeCommit = [];

    /**
     * Executa em transação. Transações aninhadas reutilizam a externa.
     * Em caso de deadlock (1213) ou espera de lock esgotada (1205) a transação externa é repetida
     * até 2 vezes: o callable deve ter efeitos apenas no banco (o que vale para os serviços do ERP).
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if (self::$txDepth > 0) {
            self::$txDepth++;
            try {
                return $fn();
            } finally {
                self::$txDepth--;
            }
        }
        for ($attempt = 1; ; $attempt++) {
            $pdo->beginTransaction();
            self::$txDepth = 1;
            self::$txSerial++;
            self::$beforeCommit = [];
            try {
                $result = $fn();
                while (self::$beforeCommit) {
                    $cb = array_shift(self::$beforeCommit);
                    $cb();
                }
                $pdo->commit();
                return $result;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                self::$beforeCommit = [];
                $code = $e instanceof \PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
                if (in_array($code, [1213, 1205], true) && $attempt < 3) {
                    self::$txDepth = 0;
                    usleep(random_int(20_000, 120_000) * $attempt);
                    continue;
                }
                throw $e;
            } finally {
                self::$txDepth = 0;
            }
        }
    }

    /** Agenda uma ação para o fim da transação atual (antes do COMMIT). Fora de transação, executa já. */
    public static function beforeCommit(callable $fn): void
    {
        if (self::$txDepth === 0) {
            $fn();
            return;
        }
        self::$beforeCommit[] = $fn;
    }

    /** Identificador da transação externa corrente (muda a cada BEGIN). */
    public static function txSerial(): int
    {
        return self::$txSerial;
    }

    public static function inTx(): bool
    {
        return self::$txDepth > 0;
    }

    /** Gera "?, ?, ?" para cláusulas IN. */
    public static function in(array $values): string
    {
        return implode(',', array_fill(0, max(1, count($values)), '?'));
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function assertIdent(string $ident): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $ident)) {
            throw new RuntimeException('Identificador SQL inválido: ' . $ident);
        }
    }
}
