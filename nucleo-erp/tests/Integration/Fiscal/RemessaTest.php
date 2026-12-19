<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use DOMDocument;
use DOMXPath;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Fiscal\Arquivos;
use Erp\Domain\Fiscal\Chave;
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\Esquema;
use Erp\Domain\Fiscal\Remessa;
use Erp\Domain\Producao\Ordens;

final class RemessaTest extends FiscalTestCase
{
    private static function op(): int
    {
        return Ordens::salvar(null, ['descricao' => 'Molde 4 cavidades tampa 38 mm', 'quantidade' => '1']);
    }

    /** @return array<string,mixed> */
    private static function entrada(array $extra = []): array
    {
        return $extra + [
            'tipo' => 'REMESSA_INDUSTRIALIZACAO', 'destinatario_id' => self::cliente(), 'ordem_id' => self::op(),
            'retorno_previsto' => date('Y-m-d', strtotime('+15 days')),
            'itens' => [
                ['descricao' => 'Placa porta-cavidade aço P20 para têmpera', 'ncm' => '84807100', 'unidade' => 'PC', 'quantidade' => '2', 'valor_unitario' => '3.500,00'],
                ['descricao' => 'Postiços de cavidade H13', 'ncm' => '84807900', 'unidade' => 'PC', 'quantidade' => '8', 'valor_unitario' => '420,00'],
            ],
        ];
    }

    private static function x(int $nfeId): DOMXPath
    {
        $d = new DOMDocument();
        $d->loadXML((string) Arquivos::ler((string) DB::val('SELECT xml_arquivo FROM nfes WHERE id = ?', [$nfeId])));
        $x = new DOMXPath($d);
        $x->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        return $x;
    }

    public function testRemessaParaTratamentoTermicoVinculadaAOpESaldoARetornar(): void
    {
        self::comCertificado();
        $in = self::entrada();
        $r = Remessa::emitir($in);
        self::assertSame('AUTORIZADA', $r['status'], (string) $r['motivo']);
        $n = DB::one('SELECT * FROM nfes WHERE id = ?', [$r['nfe_id']]);
        self::assertSame(['REMESSA_INDUSTRIALIZACAO', (int) $in['ordem_id']], [$n['operacao'], (int) $n['ordem_id']]);
        self::assertNull($n['venda_id']);
        $xml = (string) Arquivos::ler($n['xml_arquivo']);
        self::assertSame([], Esquema::validar($xml));
        $x = self::x($r['nfe_id']);
        self::assertSame('5901', $x->evaluate('string(//n:det[1]/n:prod/n:CFOP)'));
        self::assertSame('400', $x->evaluate('string(//n:det[1]//n:ICMSSN102/n:CSOSN)'));
        self::assertSame('90', $x->evaluate('string(//n:detPag/n:tPag)'));
        self::assertSame('0.00', $x->evaluate('string(//n:detPag/n:vPag)'));
        self::assertSame('10360.00', $x->evaluate('string(//n:ICMSTot/n:vNF)'));
        self::assertStringContainsString('Remessa para industrializacao', $x->evaluate('string(//n:ide/n:natOp)'));
        self::assertStringContainsString('OP n', $x->evaluate('string(//n:infCpl)'));

        $saldo = Remessa::saldo($r['nfe_id']);
        self::assertSame([2_000, 8_000], array_column($saldo, 'saldo'));
        Remessa::registrarRetorno($r['nfe_id'], ['data_retorno' => date('Y-m-d'), 'numero_nfe_retorno' => '4471',
            'quantidades' => [$saldo[0]['item_id'] => '2', $saldo[1]['item_id'] => '5']]);
        self::assertSame([0, 3_000], array_column(Remessa::saldo($r['nfe_id']), 'saldo'));
        try {
            Remessa::registrarRetorno($r['nfe_id'], ['data_retorno' => date('Y-m-d'), 'numero_nfe_retorno' => '4480', 'quantidades' => [$saldo[1]['item_id'] => '4']]);
            self::fail('Retornou mais que o saldo');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('quantidades.' . $saldo[1]['item_id'], $e->errors);
        }
    }

    public function testInterestadualUsa6901EValidacoes(): void
    {
        $p = Remessa::previa(self::entrada(['destinatario_id' => self::cliente('MG', 'Belo Horizonte', '3106200')]));
        self::assertSame('6901', $p['itens'][0]['CFOP']);
        try {
            Remessa::previa(self::entrada(['ordem_id' => 0, 'retorno_previsto' => '2020-01-01', 'itens' => [['descricao' => 'Peça', 'quantidade' => '1', 'valor_unitario' => '10', 'ncm' => '12']]]));
            self::fail('Aceitou remessa inválida');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('ordem_id', $e->errors);
            self::assertArrayHasKey('retorno_previsto', $e->errors);
            self::assertArrayHasKey('itens.0.ncm', $e->errors);
        }
    }

    public function testRetornoDeConsertoReferenciaNotaDoCliente(): void
    {
        $chaveCliente = Chave::montar(35, '2611', '11444777000161', 55, 1, 812, 1, '40213377');
        try {
            Remessa::previa(self::entrada(['tipo' => 'RETORNO_CONSERTO', 'chave_referenciada' => '123']));
            self::fail('Retorno sem chave válida');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('chave_referenciada', $e->errors);
        }
        $r = Remessa::emitir(self::entrada(['tipo' => 'RETORNO_CONSERTO', 'chave_referenciada' => $chaveCliente]));
        self::assertSame('RASCUNHO', $r['status'], 'sem certificado: pronta para transmitir');
        $x = self::x($r['nfe_id']);
        self::assertSame('5916', $x->evaluate('string(//n:det/n:prod/n:CFOP)'));
        self::assertSame($chaveCliente, $x->evaluate('string(//n:ide/n:NFref/n:refNFe)'));
        // Reemissão de remessa reconstrói a partir da nota gravada, mesmo número
        $num = (int) DB::val('SELECT numero FROM nfes WHERE id = ?', [$r['nfe_id']]);
        $r2 = Emissor::reemitir($r['nfe_id']);
        self::assertSame($num, (int) DB::val('SELECT numero FROM nfes WHERE id = ?', [$r2['nfe_id']]));
        $this->expectException(HttpException::class);
        Remessa::registrarRetorno($r['nfe_id'], ['data_retorno' => date('Y-m-d'), 'numero_nfe_retorno' => '1', 'quantidades' => []]);
    }
}
