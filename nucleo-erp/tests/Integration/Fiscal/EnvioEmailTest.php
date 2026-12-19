<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\EnvioEmail;

final class EnvioEmailTest extends FiscalTestCase
{
    public function testEnviaComLinksAssinadosEValidaOLink(): void
    {
        self::comCertificado();
        $cliente = self::cliente();
        DB::update('parceiros', ['email_nfe' => 'fiscal@cliente-teste.com.br'], 'id = ?', [$cliente]);
        $id = Emissor::emitir(self::vendaFaturada($cliente, [[self::item('800.00'), 2_000]]))['nfe_id'];

        $antes = (int) DB::val('SELECT COALESCE(MAX(id), 0) FROM email_queue');
        $r = EnvioEmail::enviar($id, '');
        self::assertSame('fiscal@cliente-teste.com.br', $r['para']);
        $mail = DB::one('SELECT * FROM email_queue WHERE id > ? ORDER BY id DESC LIMIT 1', [$antes]);
        self::assertNotNull($mail);
        self::assertSame('fiscal@cliente-teste.com.br', $mail['to_email']);
        self::assertStringContainsString('1.600,00', $mail['html']);
        self::assertSame(1, preg_match('#/nfe/' . $id . '/(\d+)/([a-f0-9]{64})/xml#', $mail['html'], $m));
        self::assertSame('fiscal@cliente-teste.com.br', DB::val('SELECT email_enviado_para FROM nfes WHERE id = ?', [$id]));

        // Link íntegro abre a nota; assinatura adulterada, outra nota ou link vencido não.
        self::assertSame($id, (int) EnvioEmail::notaDoLink($id, (int) $m[1], $m[2])['id']);
        $this->esperaHttp(404, fn () => EnvioEmail::notaDoLink($id, (int) $m[1] + 1, $m[2]));
        $this->esperaHttp(404, fn () => EnvioEmail::notaDoLink($id, (int) $m[1], str_repeat('0', 64)));
        $n = Emissor::nota($id);
        $vencido = time() - 10;
        preg_match('#/([a-f0-9]{64})/xml$#', EnvioEmail::link($n, 'xml', $vencido), $v);
        $this->esperaHttp(410, fn () => EnvioEmail::notaDoLink($id, $vencido, $v[1]));
    }

    public function testRecusaEmailInvalidoENotaNaoAutorizada(): void
    {
        self::comCertificado();
        $id = Emissor::emitir(self::vendaFaturada(self::cliente(), [[self::item('300.00'), 1_000]]))['nfe_id'];
        try {
            EnvioEmail::enviar($id, 'nao-e-email');
            self::fail('Aceitou e-mail inválido');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('email', $e->errors);
        }
        DB::update('nfes', ['status' => 'REJEITADA'], 'id = ?', [$id]);
        $this->esperaHttp(409, fn () => EnvioEmail::enviar($id, 'compras@cliente-teste.com.br'));
        $this->esperaHttp(404, fn () => EnvioEmail::notaDoLink($id, time() + 100, str_repeat('a', 64)));
    }

    private function esperaHttp(int $status, callable $fn): void
    {
        try {
            $fn();
            self::fail('Esperava HTTP ' . $status);
        } catch (HttpException $e) {
            self::assertSame($status, $e->status);
        }
    }
}
