<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use Erp\Core\Crypto;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Domain\Fiscal\Arquivos;
use Erp\Domain\Fiscal\Assinador;
use Erp\Domain\Fiscal\Certificado;
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\SefazSimulada;
use Erp\Core\DB;

final class CertificadoAssinaturaTest extends FiscalTestCase
{
    public function testInstalaCertificadoComSenhaCifradaForaDoPublic(): void
    {
        $info = Certificado::instalar(Fixtures\CertificadoTeste::pfx('s3nha'), 's3nha');
        self::assertSame(self::CNPJ, $info['cnpj']);
        $arq = (string) Settings::get('fiscal_certificado_arquivo');
        self::assertStringStartsWith('certificados/', $arq);
        self::assertTrue(Arquivos::existe($arq));
        $bruto = (string) DB::val("SELECT valor FROM configuracoes WHERE chave = 'fiscal_certificado_senha'");
        self::assertNotSame('s3nha', $bruto, 'senha nunca em claro no banco');
        self::assertSame('s3nha', Crypto::decrypt($bruto));
        self::assertFalse(Certificado::info()['vencido']);
    }

    public function testSenhaErradaEOutroCnpjSaoRecusados(): void
    {
        try {
            Certificado::instalar(Fixtures\CertificadoTeste::pfx('certa'), 'errada');
            self::fail('Aceitou senha errada');
        } catch (ValidationException $e) {
            self::assertStringContainsString('senha', mb_strtolower($e->errors['senha'] ?? ''));
        }
        $this->expectException(ValidationException::class);
        Certificado::instalar(Fixtures\CertificadoTeste::pfx('x', '11444777000161'), 'x');
    }

    public function testAssinaturaAdulteradaEhRejeitadaPeloSimulador(): void
    {
        self::comCertificado();
        DB::update('empresas_unidades', ['ie' => '110042490114'], 'id = ?', [self::$empresa]);
        self::setting('fiscal_transporte', 'simulado');
        $v = self::vendaFaturada(self::cliente(), [[self::item('500.00'), 1_000]]);
        $prev = \Erp\Domain\Fiscal\Previa::montar($v);
        self::assertSame([], $prev['pendencias']);
        self::setting('fiscal_simulacao_rejeicao', '108');
        $r = Emissor::emitir($v);
        self::assertSame('ASSINADA', $r['status'], 'SEFAZ fora do ar: continua assinada para transmitir de novo');
        $xml = (string) Arquivos::ler((string) DB::val('SELECT xml_arquivo FROM nfes WHERE id = ?', [$r['nfe_id']]));
        self::assertTrue(Assinador::verificar($xml, 'infNFe')['ok']);

        $adulterado = str_replace('<vProd>500.00</vProd>', '<vProd>5.00</vProd>', $xml);
        $resp = (new SefazSimulada())->autorizar($adulterado, 2, 'SP');
        self::assertSame(297, $resp->cStat);

        $ok = Emissor::transmitir($r['nfe_id']);
        self::assertSame('AUTORIZADA', $ok['status']);
        $this->expectException(HttpException::class);
        Emissor::transmitir($r['nfe_id']);
    }
}
