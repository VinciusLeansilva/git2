<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Admin;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Admin\LinkSenha;
use Erp\Domain\Usuarios;
use Erp\Tests\Integration\ErpTestCase;

final class LinkSenhaTest extends ErpTestCase
{
    /** @return array{id:int,token:string,email_id:int} */
    private static function novo(): array
    {
        $r = Usuarios::criar(['nome' => 'Link Teste', 'email' => 'link' . bin2hex(random_bytes(4)) . '@testes.invalid', 'perfil' => 'VENDEDOR', 'empresas' => [self::$empresa]]);
        $html = (string) DB::val('SELECT html FROM email_queue WHERE id = ?', [$r['email_id']]);
        self::assertSame(1, preg_match('#/definir-senha/([a-f0-9]{64})#', $html, $m));
        return ['id' => $r['id'], 'token' => $m[1], 'email_id' => $r['email_id']];
    }

    public function testTokenSoEmHashEUsoUnico(): void
    {
        $n = self::novo();
        self::assertSame(0, (int) DB::val('SELECT COUNT(*) FROM usuarios_tokens_senha WHERE token_hash = ?', [$n['token']]));
        self::assertSame(1, (int) DB::val('SELECT COUNT(*) FROM usuarios_tokens_senha WHERE token_hash = ?', [hash('sha256', $n['token'])]));
        self::assertSame($n['id'], LinkSenha::validar($n['token'])['id'] ?? null);

        try {
            LinkSenha::definir($n['token'], 'curta1', 'curta1', '127.0.0.1');
            self::fail('Senha fraca');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('senha_nova', $e->errors);
        }
        try {
            LinkSenha::definir($n['token'], 'Moldes-Matriz-2027-Xq', 'Outra-Coisa-2027-Xq', '127.0.0.1');
            self::fail('Confirmação diferente');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('senha_confirmacao', $e->errors);
        }
        LinkSenha::definir($n['token'], 'Moldes-Matriz-2027-Xq', 'Moldes-Matriz-2027-Xq', '127.0.0.1');
        $u = DB::one('SELECT senha_hash, deve_trocar_senha FROM usuarios WHERE id = ?', [$n['id']]);
        self::assertTrue(password_verify('Moldes-Matriz-2027-Xq', (string) $u['senha_hash']));
        self::assertSame(0, (int) $u['deve_trocar_senha']);
        self::assertSame(1, (int) DB::val("SELECT COUNT(*) FROM audit_logs WHERE tabela = 'usuarios' AND registro_id = ? AND acao = 'DEFINIR_SENHA'", [(string) $n['id']]));
        self::assertNull(LinkSenha::validar($n['token']));
        try {
            LinkSenha::definir($n['token'], 'Outra-Senha-Forte-2027', 'Outra-Senha-Forte-2027', '127.0.0.1');
            self::fail('Link usado não vale de novo');
        } catch (HttpException $e) {
            self::assertSame(410, $e->status);
        }
    }

    public function testNovoLinkInvalidaOAnteriorEVencido(): void
    {
        $n = self::novo();
        $r = Usuarios::redefinirSenha($n['id'], 'Pessoa não recebeu o primeiro e-mail');
        self::assertNull(LinkSenha::validar($n['token']), 'O link antigo deve morrer quando outro é gerado');
        $html = (string) DB::val('SELECT html FROM email_queue WHERE id = ?', [$r['email_id']]);
        preg_match('#/definir-senha/([a-f0-9]{64})#', $html, $m);
        self::assertNotNull(LinkSenha::validar($m[1]));
        self::assertStringNotContainsString($r['senha'], $html);
        DB::exec('UPDATE usuarios_tokens_senha SET expira_em = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE token_hash = ?', [hash('sha256', $m[1])]);
        self::assertNull(LinkSenha::validar($m[1]), 'Link vencido');
        self::assertNull(LinkSenha::validar('xyz'));

        $outro = LinkSenha::gerar($n['id']);
        Usuarios::inativar($n['id'], 'Desligado antes de usar o link');
        self::assertNull(LinkSenha::validar($outro), 'Usuário inativo não usa link');
    }
}
