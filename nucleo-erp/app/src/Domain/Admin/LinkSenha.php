<?php

declare(strict_types=1);

namespace Erp\Domain\Admin;

use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\RateLimiter;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;

/**
 * Link de "definir senha" de uso único, enviado por e-mail no lugar da senha.
 * O token (256 bits) só existe no e-mail: no banco fica o SHA-256. Vale 48 h, morre ao ser usado
 * e quando outro link é gerado para o mesmo usuário.
 */
final class LinkSenha
{
    public const VALIDADE_HORAS = 48;

    /** Gera um link novo (invalida os anteriores) e devolve o token em claro. */
    public static function gerar(int $usuarioId): string
    {
        $token = bin2hex(random_bytes(32));
        DB::tx(static function () use ($usuarioId, $token): void {
            DB::exec('UPDATE usuarios_tokens_senha SET invalidado_em = NOW() WHERE usuario_id = ? AND usado_em IS NULL AND invalidado_em IS NULL', [$usuarioId]);
            DB::insert('usuarios_tokens_senha', [
                'usuario_id' => $usuarioId, 'token_hash' => self::hash($token),
                'expira_em' => date('Y-m-d H:i:s', time() + self::VALIDADE_HORAS * 3600), 'criado_por' => Auth::id(),
            ]);
        });
        return $token;
    }

    /**
     * Usuário dono de um link ainda válido (ou null: inexistente, usado, substituído, vencido ou usuário inativo).
     * @return array{id:int,nome:string,email:string,expira_em:string}|null
     */
    public static function validar(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $r = DB::one(
            'SELECT u.id, u.nome, u.email, t.expira_em FROM usuarios_tokens_senha t JOIN usuarios u ON u.id = t.usuario_id
              WHERE t.token_hash = ? AND t.usado_em IS NULL AND t.invalidado_em IS NULL AND t.expira_em > NOW() AND u.ativo = 1',
            [self::hash($token)]
        );
        return $r ? ['id' => (int) $r['id'], 'nome' => (string) $r['nome'], 'email' => (string) $r['email'], 'expira_em' => (string) $r['expira_em']] : null;
    }

    /** Define a senha pelo link (uso único). */
    public static function definir(string $token, string $senha, string $confirmacao, string $ip): int
    {
        if (!RateLimiter::hit('definir-senha:' . $ip, 20, 900)) {
            throw new HttpException(429, 'Muitas tentativas. Aguarde alguns minutos.');
        }
        $u = self::validar($token);
        if (!$u) {
            throw new HttpException(410, 'Este link não vale mais: já foi usado, venceu ou foi substituído por um mais novo. Peça um novo ao administrador.');
        }
        if (($p = Auth::passwordProblem($senha, $u['email'], $u['nome'])) !== null) {
            throw ValidationException::one('senha_nova', $p);
        }
        if ($senha !== $confirmacao) {
            throw ValidationException::one('senha_confirmacao', 'A confirmação não confere com a senha.');
        }
        return DB::tx(static function () use ($token, $senha, $u, $ip): int {
            $t = DB::one('SELECT id FROM usuarios_tokens_senha WHERE token_hash = ? AND usado_em IS NULL AND invalidado_em IS NULL AND expira_em > NOW() FOR UPDATE', [self::hash($token)]);
            if (!$t) {
                throw new HttpException(410, 'Este link acabou de ser usado. Entre com a senha definida.');
            }
            DB::exec('UPDATE usuarios_tokens_senha SET usado_em = NOW() WHERE id = ?', [(int) $t['id']]);
            DB::exec('UPDATE usuarios_tokens_senha SET invalidado_em = NOW() WHERE usuario_id = ? AND id <> ? AND usado_em IS NULL AND invalidado_em IS NULL', [$u['id'], (int) $t['id']]);
            DB::exec('UPDATE usuarios SET senha_hash = ?, deve_trocar_senha = 0, senha_alterada_em = NOW(), falhas_login = 0, bloqueado_ate = NULL WHERE id = ?',
                [Crypto::hashPassword($senha), $u['id']]);
            Audit::record('usuarios', $u['id'], 'DEFINIR_SENHA', null, ['por_link' => 1, 'ip' => $ip], 'Senha definida pelo link enviado por e-mail');
            return $u['id'];
        });
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
