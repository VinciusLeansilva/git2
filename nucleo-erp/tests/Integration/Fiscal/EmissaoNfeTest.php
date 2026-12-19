<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use DOMDocument;
use DOMXPath;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Fiscal\Arquivos;
use Erp\Domain\Fiscal\Assinador;
use Erp\Domain\Fiscal\Chave;
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\Esquema;
use Erp\Domain\Fiscal\Previa;
use Erp\Domain\Fiscal\Tabelas;
use Erp\Platform\Auth;

final class EmissaoNfeTest extends FiscalTestCase
{
    private static function xpath(string $xml): DOMXPath
    {
        $d = new DOMDocument();
        $d->loadXML($xml);
        $x = new DOMXPath($d);
        $x->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        return $x;
    }

    private static function v(DOMXPath $x, string $q): string
    {
        return (string) $x->evaluate("string($q)");
    }

    public function testSemCertificadoGeraXmlValidoProntoParaTransmitir(): void
    {
        $molde = self::item('48500.00', '84807100', self::grupo('102', '5101', '6101'));
        $compo = self::item('120.50', '73181500', self::grupo('102', '5102', '6102'));
        $v = self::vendaFaturada(self::cliente(), [[$molde, 1_000], [$compo, 4_000]]);

        $r = Emissor::emitir($v);

        self::assertSame('RASCUNHO', $r['status'], 'sem certificado a nota fica pronta para transmitir');
        $n = DB::one('SELECT * FROM nfes WHERE id = ?', [$r['nfe_id']]);
        self::assertTrue(Chave::valida($n['chave']));
        self::assertSame('35', substr($n['chave'], 0, 2));
        self::assertSame(self::CNPJ, substr($n['chave'], 6, 14));
        self::assertSame(str_pad((string) $n['numero'], 9, '0', STR_PAD_LEFT), substr($n['chave'], 25, 9));
        self::assertSame($n['codigo_numerico'], substr($n['chave'], 35, 8));
        self::assertSame('48982.00', $n['valor_total']);

        $xml = (string) Arquivos::ler($n['xml_arquivo']);
        openssl_pkcs12_read(Fixtures\CertificadoTeste::pfx(), $c, 'senha-teste');
        self::assertSame([], Esquema::validar(Assinador::assinar($xml, 'infNFe', openssl_pkey_get_private($c['pkey']), $c['cert'])), 'XML no leiaute 4.00 (falta só assinar)');
        $x = self::xpath($xml);
        self::assertSame('NFe' . $n['chave'], self::v($x, '//n:infNFe/@Id'));
        self::assertSame('Venda de produção do estabelecimento', self::v($x, '//n:ide/n:natOp'));
        self::assertSame('5101', self::v($x, '//n:det[@nItem=1]/n:prod/n:CFOP'));
        self::assertSame('84807100', self::v($x, '//n:det[@nItem=1]/n:prod/n:NCM'));
        self::assertSame('5102', self::v($x, '//n:det[@nItem=2]/n:prod/n:CFOP'));
        self::assertSame('482.00', self::v($x, '//n:det[@nItem=2]/n:prod/n:vProd'));
        self::assertSame('102', self::v($x, '//n:det[@nItem=1]//n:ICMSSN102/n:CSOSN'));
        self::assertSame('49', self::v($x, '//n:det[@nItem=1]//n:PISOutr/n:CST'));
        self::assertSame('1', self::v($x, '//n:emit/n:CRT'));
        self::assertSame('48982.00', self::v($x, '//n:ICMSTot/n:vNF'));
        self::assertSame('0.00', self::v($x, '//n:ICMSTot/n:vICMS'));
        self::assertSame(Tabelas::DEST_HOMOLOGACAO, self::v($x, '//n:dest/n:xNome'));
        self::assertSame('1', self::v($x, '//n:dest/n:indIEDest'));
        self::assertStringContainsString('SIMPLES NACIONAL', self::v($x, '//n:infAdic/n:infCpl'));
        self::assertSame('48982.00', self::v($x, '//n:pag/n:detPag/n:vPag'));
        self::assertSame(0, (int) $x->evaluate('count(//*[local-name()="Signature"])'));

        // Gerar de novo mantém o número e a chave muda só pela data/cNF igual
        $r2 = Emissor::reemitir($r['nfe_id']);
        self::assertSame('RASCUNHO', $r2['status']);
        $n2 = DB::one('SELECT numero, codigo_numerico FROM nfes WHERE id = ?', [$r['nfe_id']]);
        self::assertSame([$n['numero'], $n['codigo_numerico']], [$n2['numero'], $n2['codigo_numerico']]);
    }

    public function testComCertificadoAssinaETransmiteParaSimulador(): void
    {
        self::comCertificado();
        $v = self::vendaFaturada(self::cliente('MG', 'Belo Horizonte', '3106200'), [[self::item('9800.00', '84804100', self::grupo('102', '5101', '6101')), 2_000]], 'BOLETO');

        $r = Emissor::emitir($v);

        self::assertSame('AUTORIZADA', $r['status'], (string) $r['motivo']);
        self::assertSame(100, $r['cstat']);
        $n = DB::one('SELECT * FROM nfes WHERE id = ?', [$r['nfe_id']]);
        self::assertMatchesRegularExpression('/^\d{15}$/', (string) $n['protocolo']);
        self::assertSame('simulado', $n['transporte']);
        $xml = (string) Arquivos::ler($n['xml_arquivo']);
        self::assertSame([], Esquema::validar($xml));
        $ver = Assinador::verificar($xml, 'infNFe');
        self::assertTrue($ver['ok'], (string) $ver['erro']);
        $x = self::xpath($xml);
        self::assertSame('6101', self::v($x, '//n:det/n:prod/n:CFOP'), 'interestadual');
        self::assertSame('2', self::v($x, '//n:ide/n:idDest'));
        self::assertSame('15', self::v($x, '//n:detPag/n:tPag'));
        self::assertSame('1', self::v($x, '//n:detPag/n:indPag'));
        self::assertSame('19600.00', self::v($x, '//n:cobr/n:fat/n:vLiq'));

        $proc = (string) Arquivos::ler($n['xml_autorizado']);
        self::assertSame([], Esquema::validar($proc, Esquema::PROC_NFE));
        self::assertSame($n['protocolo'], self::v(self::xpath($proc), '//n:protNFe/n:infProt/n:nProt'));
        self::assertSame(1, (int) DB::val("SELECT COUNT(*) FROM nfes_transmissoes WHERE nfe_id = ? AND servico = 'AUTORIZACAO' AND cstat = 100", [$n['id']]));
        self::assertSame(1, (int) DB::val("SELECT COUNT(*) FROM audit_logs WHERE tabela = 'nfes' AND registro_id = ? AND acao = 'AUTORIZAR'", [$n['id']]));
    }

    public function testIndustrializacaoEComponentesComCfopsDaFerramentaria(): void
    {
        $v = self::vendaFaturada(self::cliente(), [
            [self::item('2500.00', '84807900', self::grupo('102', '5124', '6124')), 1_000],
            [self::item('35.90', '84831090', self::grupo('102', '5102', '6102')), 10_000],
        ]);
        $p = Previa::montar($v);
        self::assertSame([], $p['pendencias']);
        self::assertSame(['5124', '5102'], array_column($p['itens'], 'CFOP'));
        self::assertSame(285_900, $p['totais']['vNF']);
    }

    public function testRejeicaoMantemNumeroECorrigidoAutoriza(): void
    {
        self::comCertificado();
        $v = self::vendaFaturada(self::cliente(), [[self::item('1000.00'), 1_000]]);
        self::setting('fiscal_simulacao_rejeicao', '778');

        $r = Emissor::emitir($v);
        self::assertSame('REJEITADA', $r['status']);
        self::assertSame(778, $r['cstat']);
        $numero = (int) DB::val('SELECT numero FROM nfes WHERE id = ?', [$r['nfe_id']]);

        $r2 = Emissor::reemitir($r['nfe_id']);
        self::assertSame('AUTORIZADA', $r2['status'], 'a simulação é de uma tentativa só');
        self::assertSame($numero, (int) DB::val('SELECT numero FROM nfes WHERE id = ?', [$r['nfe_id']]));
        self::assertSame(2, (int) DB::val('SELECT COUNT(*) FROM nfes_transmissoes WHERE nfe_id = ?', [$r['nfe_id']]));
    }

    public function testNumeracaoSemLacunasMesmoComFalhaDeValidacao(): void
    {
        $cli = self::cliente();
        $a = Emissor::emitir(self::vendaFaturada($cli, [[self::item('10.00'), 1_000]]));
        $semNcm = self::item('10.00', '');
        $falha = self::vendaFaturada($cli, [[$semNcm, 1_000]]);
        try {
            Emissor::emitir($falha);
            self::fail('Emitiu item sem NCM');
        } catch (ValidationException $e) {
            self::assertStringContainsString('NCM', $e->getMessage());
        }
        $b = Emissor::emitir(self::vendaFaturada($cli, [[self::item('10.00'), 1_000]]));
        $na = (int) DB::val('SELECT numero FROM nfes WHERE id = ?', [$a['nfe_id']]);
        $nb = (int) DB::val('SELECT numero FROM nfes WHERE id = ?', [$b['nfe_id']]);
        self::assertSame($na + 1, $nb, 'a falha não consumiu número');
        self::assertSame(0, (int) DB::val('SELECT COUNT(*) FROM nfes WHERE venda_id = ?', [$falha]));
    }

    public function testUnidadeTributavelComFator(): void
    {
        // Jogo de 4 colunas-guia vendido em CJ e tributado em UN (fator 4).
        $p = self::item('300.00', '84807900');
        DB::update('produtos', ['unidade' => 'CJ', 'unidade_tributavel' => 'UN', 'fator_tributavel' => '4.000000'], 'id = ?', [$p]);
        $r = Emissor::emitir(self::vendaFaturada(self::cliente(), [[$p, 3_000]]));
        $x = self::xpath((string) Arquivos::ler((string) DB::val('SELECT xml_arquivo FROM nfes WHERE id = ?', [$r['nfe_id']])));
        self::assertSame(['CJ', '3.0000', '300.00'], [self::v($x, '//n:prod/n:uCom'), self::v($x, '//n:prod/n:qCom'), self::v($x, '//n:prod/n:vUnCom')]);
        self::assertSame(['UN', '12.0000', '75.00'], [self::v($x, '//n:prod/n:uTrib'), self::v($x, '//n:prod/n:qTrib'), self::v($x, '//n:prod/n:vUnTrib')]);
        self::assertSame('900.00', self::v($x, '//n:prod/n:vProd'));
    }

    public function testVendaComNotaAtivaNaoEmiteDeNovo(): void
    {
        $v = self::vendaFaturada(self::cliente(), [[self::item('10.00'), 1_000]]);
        Emissor::emitir($v);
        $this->expectException(HttpException::class);
        Emissor::emitir($v);
    }

    public function testServicosFicamForaEVendaSoDeServicoEhPendencia(): void
    {
        $cli = self::cliente();
        $srv = self::item('800.00', '', null, 'SERVICO');
        $v = self::vendaFaturada($cli, [[self::item('200.00'), 1_000], [$srv, 1_000]]);
        $p = Previa::montar($v);
        self::assertCount(1, $p['itens']);
        self::assertSame(80_000, $p['valor_servicos']);
        self::assertSame(20_000, $p['totais']['vNF']);
        self::assertNotEmpty($p['avisos']);

        $so = self::vendaFaturada($cli, [[$srv, 1_000]]);
        self::assertStringContainsString('NFS-e', Previa::montar($so)['pendencias'][0]['texto']);
    }

    public function testPendenciasDoClienteEDoEmitente(): void
    {
        $cli = self::parceiro();
        $v = self::vendaFaturada($cli, [[self::item('10.00'), 1_000]]);
        DB::update('empresas_unidades', ['ie' => ''], 'id = ?', [self::$empresa]);
        $p = Previa::montar($v);
        $textos = implode(' | ', array_column($p['pendencias'], 'texto'));
        self::assertStringContainsString('Falta o CNPJ/CPF do destinatário', $textos);
        self::assertStringContainsString('Inscrição estadual', $textos);
        try {
            Emissor::emitir($v);
            self::fail('Emitiu com pendências');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('pendencias', $e->errors);
        }
    }

    public function testPerfilSemEmitirRecebe403(): void
    {
        $v = self::vendaFaturada(self::cliente(), [[self::item('10.00'), 1_000]]);
        $perfil = 'VISUALIZADOR';
        $u = DB::insert('usuarios', ['nome' => 'Leitor fiscal', 'email' => 'leitor' . self::seq() . '@fiscal.invalid', 'senha_hash' => password_hash('x', PASSWORD_DEFAULT), 'perfil' => $perfil]);
        Auth::actingAs($u);
        try {
            Emissor::emitir($v);
            self::fail('Visualizador emitiu');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }
    }
}
