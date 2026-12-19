<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Admin;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Usuarios;
use Erp\Platform\Auth;
use Erp\Tests\Integration\ErpTestCase;

final class UsuariosTest extends ErpTestCase
{
    private static int $n = 0;

    /** @param array<string,mixed> $extra @return array{id:int,senha:string,email_id:int} */
    private static function novo(string $perfil = 'VENDEDOR', array $extra = []): array
    {
        $n = ++self::$n . bin2hex(random_bytes(3));
        return Usuarios::criar($extra + [
            'nome' => 'Pessoa de Teste ' . $n, 'email' => 'pessoa' . $n . '@testes.invalid', 'perfil' => $perfil,
            'empresas' => [self::$empresa], 'comissao_percentual' => '2,5', 'desconto_max_percentual' => '',
        ]);
    }

    /** @param list<string> $perms */
    private static function perfilCom(array $perms): string
    {
        return Usuarios::salvarPerfil(null, ['nome' => 'Perfil teste ' . bin2hex(random_bytes(4)), 'descricao' => 'Teste', 'permissoes' => $perms]);
    }

    public function testCriaComSenhaProvisoriaEmpresaEEmailNaFila(): void
    {
        $r = self::novo();
        $u = DB::one('SELECT * FROM usuarios WHERE id = ?', [$r['id']]);
        self::assertSame(1, (int) $u['deve_trocar_senha']);
        self::assertTrue(password_verify($r['senha'], (string) $u['senha_hash']));
        self::assertNull(Auth::passwordProblem($r['senha']));
        self::assertSame('2.5000', (string) $u['comissao_percentual']);
        self::assertNull($u['desconto_max_percentual']);
        self::assertSame([self::$empresa], Usuarios::empresasDe($r['id']));
        $mail = DB::one('SELECT * FROM email_queue WHERE id = ?', [$r['email_id']]);
        self::assertSame($u['email'], $mail['to_email']);
        self::assertStringNotContainsString($r['senha'], (string) $mail['html'] . (string) $mail['text_body']);
        self::assertMatchesRegularExpression('#/definir-senha/[a-f0-9]{64}#', (string) $mail['html']);
        $audit = (string) DB::val("SELECT dados_novos FROM audit_logs WHERE tabela = 'usuarios' AND registro_id = ? AND acao = 'CRIAR'", [(string) $r['id']]);
        self::assertStringNotContainsString($r['senha'], $audit);
        self::assertStringContainsString('"senha_hash":"***"', $audit);
    }

    public function testExigeEmpresaEValidaCampos(): void
    {
        try {
            Usuarios::criar(['nome' => 'X', 'email' => 'invalido', 'perfil' => 'NAO_EXISTE', 'empresas' => [], 'comissao_percentual' => '150']);
            self::fail('Deveria recusar');
        } catch (ValidationException $e) {
            self::assertEqualsCanonicalizing(['nome', 'email', 'perfil', 'empresas', 'comissao_percentual'], array_keys($e->errors));
        }
        $r = self::novo();
        $email = DB::val('SELECT email FROM usuarios WHERE id = ?', [$r['id']]);
        try {
            self::novo('VENDEDOR', ['email' => strtoupper((string) $email)]);
            self::fail('E-mail duplicado deveria ser recusado');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('email', $e->errors);
        }
    }

    public function testNaoConcedePermissaoQueNaoTem(): void
    {
        $gestor = self::perfilCom(['admin.usuarios', 'vendas.ver', 'vendas.criar', 'painel.ver']);
        $g = self::novo($gestor);
        $vend = self::novo('VENDEDOR');
        Auth::actingAs($g['id']);
        try {
            self::novo('ADMINISTRADOR');
            self::fail('Não pode atribuir Administrador');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('perfil', $e->errors);
        }
        try {
            self::perfilCom(['vendas.ver', 'financeiro.baixar']);
            self::fail('Não pode criar perfil com permissão que não tem');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('permissoes', $e->errors);
        }
        try {
            Usuarios::inativar(self::$admin, 'Tentativa de derrubar o administrador');
            self::fail('Não pode mexer em quem tem mais acesso');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }
        try {
            // O Vendedor tem permissões (PDV, CRM) que este gestor não tem.
            Usuarios::resetar2fa($vend['id'], 'Celular perdido pelo vendedor');
            self::fail('Não pode mexer em quem tem acesso diferente do seu');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }
        $menor = self::perfilCom(['vendas.ver', 'painel.ver']);
        $ok = self::novo($menor);
        self::assertGreaterThan(0, $ok['id']);
        try {
            Usuarios::salvarPerfil($menor, ['nome' => 'Escalada', 'permissoes' => ['vendas.ver', 'admin.configuracoes']]);
            self::fail('Não pode escalar perfil existente');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('permissoes', $e->errors);
        }
    }

    public function testNaoInativaASiMesmoNemTrocaOProprioPerfil(): void
    {
        try {
            Usuarios::inativar(self::$admin, 'Saindo da empresa hoje');
            self::fail('Não pode inativar a si mesmo');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
        $u = DB::one('SELECT * FROM usuarios WHERE id = ?', [self::$admin]);
        try {
            Usuarios::atualizar(self::$admin, ['nome' => $u['nome'], 'email' => $u['email'], 'perfil' => 'VENDEDOR', 'todas_empresas' => 1]);
            self::fail('Não pode trocar o próprio perfil');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('perfil', $e->errors);
        }
    }

    public function testUltimoAdministradorEProtegido(): void
    {
        $outros = array_map('intval', DB::col(
            "SELECT u.id FROM usuarios u JOIN perfis p ON p.codigo = u.perfil WHERE u.ativo = 1 AND JSON_CONTAINS(p.permissoes, '\"*\"') AND u.id <> ?",
            [self::$admin]
        ));
        Auth::comoSistema(static function () use ($outros): void {
            foreach ($outros as $id) {
                Usuarios::inativar($id, 'Teste do último administrador');
            }
        });
        try {
            Auth::comoSistema(static fn () => Usuarios::inativar(self::$admin, 'Tentando ficar sem administrador'));
            self::fail('Último administrador não pode ser inativado');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
            self::assertStringContainsString('administrador', $e->getMessage());
        }
        $u = DB::one('SELECT * FROM usuarios WHERE id = ?', [self::$admin]);
        try {
            Auth::comoSistema(static fn () => Usuarios::atualizar(self::$admin, ['nome' => $u['nome'], 'email' => $u['email'], 'perfil' => 'VENDEDOR', 'todas_empresas' => 1]));
            self::fail('Último administrador não pode perder o acesso total');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame('ADMINISTRADOR', DB::val('SELECT perfil FROM usuarios WHERE id = ?', [self::$admin]));
        self::assertSame(1, (int) DB::val('SELECT ativo FROM usuarios WHERE id = ?', [self::$admin]));
        Auth::comoSistema(static function () use ($outros): void {
            foreach ($outros as $id) {
                Usuarios::reativar($id, 'Fim do teste do último administrador');
            }
        });
        // Com outro administrador ativo, inativar passa.
        $b = self::novo('ADMINISTRADOR');
        Usuarios::inativar($b['id'], 'Administrador temporário do teste');
        self::assertSame(0, (int) DB::val('SELECT ativo FROM usuarios WHERE id = ?', [$b['id']]));
    }

    public function testResetar2faExigeJustificativaEFicaNaAuditoria(): void
    {
        $r = self::novo();
        DB::exec("UPDATE usuarios SET totp_secret = 'segredo-cifrado' WHERE id = ?", [$r['id']]);
        try {
            Usuarios::resetar2fa($r['id'], 'curto');
            self::fail('Justificativa curta deveria ser recusada');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('motivo', $e->errors);
        }
        self::assertNotNull(DB::val('SELECT totp_secret FROM usuarios WHERE id = ?', [$r['id']]));
        Usuarios::resetar2fa($r['id'], 'Vendedor perdeu o celular na obra');
        self::assertNull(DB::val('SELECT totp_secret FROM usuarios WHERE id = ?', [$r['id']]));
        $log = DB::one("SELECT * FROM audit_logs WHERE tabela = 'usuarios' AND registro_id = ? AND acao = 'RESETAR_2FA'", [(string) $r['id']]);
        self::assertSame('Vendedor perdeu o celular na obra', $log['motivo']);
        self::assertSame(self::$admin, (int) $log['usuario_id']);
    }

    public function testDesbloqueioERedefinicaoDeSenha(): void
    {
        $r = self::novo();
        DB::exec('UPDATE usuarios SET falhas_login = 0, bloqueado_ate = DATE_ADD(NOW(), INTERVAL 10 MINUTE), deve_trocar_senha = 0 WHERE id = ?', [$r['id']]);
        Usuarios::desbloquear($r['id']);
        self::assertNull(DB::val('SELECT bloqueado_ate FROM usuarios WHERE id = ?', [$r['id']]));
        $nova = Usuarios::redefinirSenha($r['id'], 'Esqueceu a senha no fim de semana');
        $u = DB::one('SELECT senha_hash, deve_trocar_senha FROM usuarios WHERE id = ?', [$r['id']]);
        self::assertTrue(password_verify($nova['senha'], (string) $u['senha_hash']));
        self::assertFalse(password_verify($r['senha'], (string) $u['senha_hash']));
        self::assertSame(1, (int) $u['deve_trocar_senha']);
        self::assertGreaterThan(0, $nova['email_id']);
    }

    public function testMudancaDePermissaoValeNoProximoRequest(): void
    {
        $perfil = self::perfilCom(['painel.ver', 'vendas.ver']);
        $r = self::novo($perfil);
        Auth::actingAs($r['id']);
        self::assertFalse(Auth::can('relatorios.ver'));
        Auth::actingAs(self::$admin);
        $versao = (int) DB::val('SELECT versao FROM perfis WHERE codigo = ?', [$perfil]);
        Usuarios::salvarPerfil($perfil, ['nome' => 'Vendas com relatórios ' . $perfil, 'permissoes' => ['painel.ver', 'vendas.ver', 'relatorios.ver']], $versao);
        Auth::actingAs($r['id']);
        self::assertTrue(Auth::can('relatorios.ver'));
        Auth::actingAs(self::$admin);
        $log = DB::one("SELECT dados_novos FROM audit_logs WHERE tabela = 'perfis' AND registro_id = ? AND acao = 'EDITAR' ORDER BY id DESC LIMIT 1", [$perfil]);
        self::assertStringContainsString('"incluidas":["relatorios.ver"]', (string) $log['dados_novos']);
        try {
            Usuarios::salvarPerfil($perfil, ['nome' => 'Outro nome', 'permissoes' => ['painel.ver']], $versao);
            self::fail('Versão antiga deveria dar conflito');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
    }

    public function testMatrizDuplicarEExcluir(): void
    {
        self::assertSame(['estoque.*', 'painel.ver'], Usuarios::matriz(['painel.ver', 'estoque.ver', 'estoque.movimentar', 'estoque.inventario', 'hack.x'], ['estoque.*']));
        self::assertSame(['estoque.ver', 'painel.ver'], Usuarios::matriz(['painel.ver', 'estoque.ver'], ['estoque.*']));
        $admin = Usuarios::salvarPerfil(Usuarios::PERFIL_ADMIN, ['nome' => 'Administrador', 'permissoes' => ['vendas.ver']]);
        self::assertSame(['*'], Usuarios::perfil($admin)['permissoes']);

        $copia = Usuarios::duplicarPerfil('VENDEDOR');
        $p = Usuarios::perfil($copia);
        self::assertSame(0, (int) $p['sistema']);
        self::assertStringStartsWith('Cópia de Vendedor', (string) $p['nome']);
        self::assertContains('pdv.operar', $p['permissoes']);

        $r = self::novo($copia);
        try {
            Usuarios::excluirPerfil($copia, 'Perfil não é mais usado');
            self::fail('Perfil em uso não pode ser removido');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
        try {
            Usuarios::excluirPerfil('VENDEDOR', 'Perfil padrão não sai');
            self::fail('Perfil padrão não pode ser removido');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
        $u = DB::one('SELECT * FROM usuarios WHERE id = ?', [$r['id']]);
        Usuarios::atualizar($r['id'], ['nome' => $u['nome'], 'email' => $u['email'], 'perfil' => 'VENDEDOR', 'empresas' => [self::$empresa]], (int) $u['versao']);
        Usuarios::excluirPerfil($copia, 'Perfil criado só para o teste');
        self::assertNull(DB::val('SELECT codigo FROM perfis WHERE codigo = ?', [$copia]));
        self::assertSame(1, (int) DB::val("SELECT COUNT(*) FROM audit_logs WHERE tabela = 'perfis' AND registro_id = ? AND acao = 'EXCLUIR'", [$copia]));
    }
}
