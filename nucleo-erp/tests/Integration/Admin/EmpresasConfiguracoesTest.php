<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Admin;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Domain\Empresas;
use Erp\Domain\Usuarios;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Tests\Integration\ErpTestCase;

final class EmpresasConfiguracoesTest extends ErpTestCase
{
    private static function cnpj(): string
    {
        $n = array_map('intval', str_split(sprintf('%08d', random_int(10000000, 99999999)) . '0001'));
        foreach ([[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]] as $pesos) {
            $s = 0;
            foreach ($pesos as $i => $p) {
                $s += $n[$i] * $p;
            }
            $r = $s % 11;
            $n[] = $r < 2 ? 0 : 11 - $r;
        }
        return implode('', $n);
    }

    /** @return array<string,mixed> */
    private static function emitente(string $cnpj): array
    {
        return ['nome' => 'Matriz de testes', 'razao_social' => 'Ferramentaria Testes Ltda', 'cnpj' => $cnpj, 'ie' => '254.123.456', 'crt' => '1',
            'cnae' => '2543-8/00', 'cep' => '89201-000', 'logradouro' => 'Rua do Príncipe', 'numero' => '100', 'bairro' => 'Centro',
            'cidade' => 'joinville', 'uf' => 'SC', 'telefone' => '(47) 3433-0000', 'email' => 'NFE@TESTES.INVALID'];
    }

    public function testDadosDoEmitenteCompletamAsPendenciasDaNfe(): void
    {
        $cnpj = self::cnpj();
        $v = (int) DB::val('SELECT versao FROM empresas_unidades WHERE id = ?', [self::$empresa]);
        Empresas::salvar(self::$empresa, self::emitente($cnpj), $v);
        $e = Empresas::find(self::$empresa);
        self::assertSame($cnpj, $e['cnpj']);
        self::assertSame('254123456', $e['ie']);
        self::assertSame('4209102', $e['codigo_municipio']);
        self::assertSame('Joinville', $e['cidade']);
        self::assertSame('nfe@testes.invalid', $e['email']);
        self::assertSame([], Empresas::pendenciasNfe($e));

        try {
            Empresas::salvar(self::$empresa, ['nome' => 'X', 'cnpj' => '11.111.111/1111-11', 'ie' => 'abc', 'uf' => 'SC', 'cidade' => 'Cidade Inexistente'], (int) $e['versao']);
            self::fail('Deveria recusar');
        } catch (ValidationException $ex) {
            self::assertEqualsCanonicalizing(['nome', 'cnpj', 'ie', 'cidade'], array_keys($ex->errors));
        }
    }

    public function testFilialEUnidadeEInativacao(): void
    {
        $cnpjMatriz = (string) DB::val('SELECT cnpj FROM empresas_unidades WHERE id = ?', [self::$empresa]);
        $id = Empresas::salvar(null, ['tipo' => 'FILIAL', 'parent_id' => self::$empresa, 'nome' => 'Filial Teste ' . random_int(1, 99999)]);
        $f = Empresas::find($id);
        self::assertSame('FILIAL', $f['tipo']);
        self::assertSame(self::$empresa, (int) $f['parent_id']);
        if ($cnpjMatriz !== '') {
            try {
                Empresas::salvar($id, ['nome' => $f['nome'], 'cnpj' => $cnpjMatriz]);
                self::fail('CNPJ repetido');
            } catch (ValidationException $ex) {
                self::assertArrayHasKey('cnpj', $ex->errors);
            }
        }
        $un = Empresas::salvar(null, ['tipo' => 'UNIDADE_NEGOCIO', 'parent_id' => self::$empresa, 'nome' => 'Moldes novos ' . random_int(1, 99999), 'cnpj' => 'ignorado']);
        self::assertNull(Empresas::find($un)['cnpj']);
        try {
            Empresas::salvar(null, ['tipo' => 'EMPRESA', 'nome' => 'Outra matriz']);
            self::fail('Matriz nova não é criada por aqui');
        } catch (ValidationException $ex) {
            self::assertArrayHasKey('tipo', $ex->errors);
        }
        try {
            Empresas::inativar(self::$empresa, 'Tentando inativar a matriz');
            self::fail('Matriz não inativa');
        } catch (HttpException $ex) {
            self::assertSame(409, $ex->status);
        }
        Empresas::inativar($id, 'Filial fechada no teste');
        self::assertSame(0, (int) Empresas::find($id)['ativo']);
        Empresas::reativar($id, 'Filial reaberta no teste');
        self::assertSame(1, (int) Empresas::find($id)['ativo']);
    }

    public function testConfiguracoesValidamGravamEAuditam(): void
    {
        Empresas::salvarConfiguracoes('vendas', ['vendas_validade_orcamento_dias' => '20', 'vendas_desconto_max_percentual' => '12,5',
            'vendas_aliquota_impostos' => '6', 'vendas_reserva_estoque' => '1']);
        self::assertSame('12.5', Settings::get('vendas_desconto_max_percentual'));
        self::assertSame('20', Settings::get('vendas_validade_orcamento_dias'));
        self::assertSame('0', Settings::get('estoque_permite_negativo'));
        $log = DB::one("SELECT * FROM audit_logs WHERE tabela = 'configuracoes' AND registro_id = 'vendas' ORDER BY id DESC LIMIT 1");
        self::assertStringContainsString('"vendas_desconto_max_percentual":"12.5"', (string) $log['dados_novos']);

        try {
            Empresas::salvarConfiguracoes('seguranca', ['seg_inatividade_minutos' => '2', 'seg_sessao_max_horas' => 'abc']);
            self::fail('Deveria recusar');
        } catch (ValidationException $ex) {
            self::assertEqualsCanonicalizing(['seg_inatividade_minutos', 'seg_sessao_max_horas'], array_keys($ex->errors));
        }
        Empresas::salvarConfiguracoes('orcamento', ['orcamento_politica' => 'BLOQUEIO', 'orcamento_tolerancia_percentual' => '5']);
        self::assertSame('BLOQUEIO', Settings::get('orcamento_politica'));
        Empresas::salvarConfiguracoes('orcamento', ['orcamento_politica' => 'ALERTA', 'orcamento_tolerancia_percentual' => '0']);

        Empresas::salvarConfiguracoes('email', ['mail_transport' => 'smtp', 'smtp_host' => 'smtp.exemplo.invalid', 'smtp_port' => '465', 'smtp_encryption' => 'ssl', 'smtp_pass' => 'segredo-smtp-1']);
        Empresas::salvarConfiguracoes('email', ['mail_transport' => 'log', 'smtp_host' => 'smtp.exemplo.invalid', 'smtp_port' => '465', 'smtp_encryption' => 'ssl', 'smtp_pass' => '']);
        self::assertSame('segredo-smtp-1', Settings::get('smtp_pass'));
        $logs = implode(' ', DB::col("SELECT COALESCE(dados_novos, '') FROM audit_logs WHERE tabela = 'configuracoes' AND registro_id = 'email'"));
        self::assertStringNotContainsString('segredo-smtp-1', $logs);
        self::assertGreaterThan(0, Empresas::testarEmail('teste@testes.invalid'));
    }

    public function testRemoverDemonstracaoExigeConfirmacaoEMantemACadeia(): void
    {
        try {
            Empresas::removerDemonstracao('curto', 'remover');
            self::fail('Deveria exigir justificativa e REMOVER');
        } catch (ValidationException $ex) {
            self::assertEqualsCanonicalizing(['motivo', 'confirmacao'], array_keys($ex->errors));
        }
        $r = Empresas::removerDemonstracao('Início da operação real nos testes', 'REMOVER');
        self::assertIsArray($r);
        self::assertGreaterThan(0, (int) DB::val('SELECT COUNT(*) FROM plano_contas'));
        self::assertTrue(Audit::verify()['ok']);
    }

    public function testSemPermissaoRecebe403(): void
    {
        $perfil = Usuarios::salvarPerfil(null, ['nome' => 'Sem admin ' . bin2hex(random_bytes(3)), 'permissoes' => ['painel.ver']]);
        $u = Usuarios::criar(['nome' => 'Sem Admin Teste', 'email' => 'semadmin' . bin2hex(random_bytes(3)) . '@testes.invalid', 'perfil' => $perfil, 'empresas' => [self::$empresa]]);
        Auth::actingAs($u['id']);
        foreach ([static fn () => Empresas::salvarConfiguracoes('gerais', ['app_nome' => 'Hack']), static fn () => Empresas::salvar(self::$empresa, ['nome' => 'Hack']),
            static fn () => Empresas::removerDemonstracao('Tentativa sem permissão', 'REMOVER')] as $fn) {
            try {
                $fn();
                self::fail('Deveria dar 403');
            } catch (HttpException $ex) {
                self::assertSame(403, $ex->status);
            }
        }
    }
}
