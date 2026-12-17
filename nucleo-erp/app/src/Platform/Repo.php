<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;

/**
 * Gravação auditada: toda criação, edição, inativação e estorno passa por aqui (ou chama
 * Audit diretamente), registrando usuário, data/hora, IP e valores antes/depois.
 * Edição usa trava otimista pela coluna "versao": se outra pessoa salvou antes, a gravação
 * é recusada em vez de sobrescrever silenciosamente.
 */
final class Repo
{
    /** @var array<string,list<string>> */
    private static array $columns = [];

    /** @return list<string> */
    public static function columns(string $tabela): array
    {
        if (!isset(self::$columns[$tabela])) {
            self::assertIdent($tabela);
            self::$columns[$tabela] = array_map('strval', DB::col('SHOW COLUMNS FROM `' . $tabela . '`'));
        }
        return self::$columns[$tabela];
    }

    /** @param array<string,mixed> $dados */
    public static function insert(string $tabela, array $dados, string $acao = 'CRIAR', ?string $motivo = null): int
    {
        $cols = self::columns($tabela);
        if (in_array('criado_por', $cols, true) && !array_key_exists('criado_por', $dados)) {
            $dados['criado_por'] = Auth::id();
        }
        if (in_array('empresa_id', $cols, true) && !array_key_exists('empresa_id', $dados)) {
            $dados['empresa_id'] = Empresa::id();
        }
        return DB::tx(static function () use ($tabela, $dados, $acao, $motivo): int {
            $id = DB::insert($tabela, $dados);
            Audit::record($tabela, $id, $acao, null, $dados, $motivo, isset($dados['empresa_id']) ? (int) $dados['empresa_id'] : null);
            return $id;
        });
    }

    /**
     * @param array<string,mixed> $dados
     * @return array<string,mixed> registro atualizado
     */
    public static function update(string $tabela, int $id, array $dados, ?int $versao = null, string $acao = 'EDITAR', ?string $motivo = null): array
    {
        self::assertIdent($tabela);
        return DB::tx(static function () use ($tabela, $id, $dados, $versao, $acao, $motivo): array {
            $atual = DB::one('SELECT * FROM `' . $tabela . '` WHERE id = ? FOR UPDATE', [$id]);
            if (!$atual) {
                throw new HttpException(404, 'Registro não encontrado.');
            }
            if ($versao !== null && array_key_exists('versao', $atual) && (int) $atual['versao'] !== $versao) {
                throw new HttpException(409, 'Este registro foi alterado por outra pessoa enquanto você editava. Recarregue a página para ver a versão atual e refaça a alteração.');
            }
            $mudou = [];
            foreach ($dados as $k => $v) {
                if (!array_key_exists($k, $atual)) {
                    throw new \LogicException("Coluna {$k} não existe em {$tabela}.");
                }
                if (self::differs($atual[$k], $v)) {
                    $mudou[$k] = $v;
                }
            }
            if (!$mudou) {
                return $atual;
            }
            $antes = array_intersect_key($atual, $mudou);
            $depois = $mudou;
            if (array_key_exists('versao', $atual)) {
                $mudou['versao'] = (int) $atual['versao'] + 1;
            }
            if (array_key_exists('atualizado_em', $atual)) {
                $mudou['atualizado_em'] = DB::now();
            }
            if (array_key_exists('atualizado_por', $atual)) {
                $mudou['atualizado_por'] = Auth::id();
            }
            DB::update($tabela, $mudou, 'id = ?', [$id]);
            Audit::record($tabela, $id, $acao, $antes, $depois, $motivo, isset($atual['empresa_id']) ? (int) $atual['empresa_id'] : null);
            return array_merge($atual, $mudou);
        });
    }

    /** Exclusão lógica com justificativa obrigatória (mín. 10 caracteres). */
    public static function inativar(string $tabela, int $id, string $motivo, ?int $versao = null): array
    {
        $motivo = self::motivo($motivo);
        return self::update($tabela, $id, [
            'ativo' => 0,
            'motivo_inativacao' => $motivo,
            'inativado_em' => DB::now(),
            'inativado_por' => Auth::id(),
        ], $versao, 'INATIVAR', $motivo);
    }

    public static function reativar(string $tabela, int $id, string $motivo): array
    {
        $motivo = self::motivo($motivo);
        return self::update($tabela, $id, [
            'ativo' => 1,
            'motivo_inativacao' => null,
            'inativado_em' => null,
            'inativado_por' => null,
        ], null, 'REATIVAR', $motivo);
    }

    /** Valida e normaliza justificativas (exclusão, estorno, cancelamento). */
    public static function motivo(?string $motivo, string $campo = 'motivo'): string
    {
        $m = trim(preg_replace('/\s+/u', ' ', (string) $motivo) ?? '');
        if (mb_strlen($m) < 10) {
            throw ValidationException::one($campo, 'Informe a justificativa com pelo menos 10 caracteres.');
        }
        return mb_substr($m, 0, 500);
    }

    /** @return array<string,mixed>|null */
    public static function find(string $tabela, int $id, bool $daEmpresa = true): ?array
    {
        self::assertIdent($tabela);
        $sql = 'SELECT * FROM `' . $tabela . '` WHERE id = ?';
        $params = [$id];
        if ($daEmpresa && in_array('empresa_id', self::columns($tabela), true)) {
            $sql .= ' AND empresa_id = ?';
            $params[] = Empresa::id();
        }
        return DB::one($sql, $params);
    }

    /** @return array<string,mixed> */
    public static function findOrFail(string $tabela, int $id, bool $daEmpresa = true): array
    {
        return self::find($tabela, $id, $daEmpresa) ?? throw new HttpException(404, 'Registro não encontrado.');
    }

    private static function differs(mixed $old, mixed $new): bool
    {
        if ($old === null || $new === null) {
            return $old !== $new;
        }
        if (is_bool($new)) {
            $new = (int) $new;
        }
        return (string) $old !== (string) $new;
    }

    private static function assertIdent(string $ident): void
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $ident)) {
            throw new \LogicException('Nome de tabela inválido: ' . $ident);
        }
    }
}
