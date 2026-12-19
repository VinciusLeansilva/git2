<?php

declare(strict_types=1);

namespace Erp\Tests\Integration\Fiscal;

use DOMDocument;
use DOMXPath;
use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Fiscal\Arquivos;
use Erp\Domain\Fiscal\Chave;
use Erp\Domain\Fiscal\Esquema;
use Erp\Domain\Fiscal\Eventos;
use Erp\Domain\Fiscal\Remessa;
use Erp\Domain\Producao\Ordens;

/** Retorno que referencia uma remessa própria: chave conferida no sistema, saldo e valor limitados, baixa e estorno. */
final class RetornoProprioTest extends FiscalTestCase
{
    /** @return array{id:int,chave:string,dest:int,itens:list<array<string,mixed>>} */
    private static function remessaConserto(): array
    {
        self::comCertificado();
        $dest = self::cliente();
        $op = Ordens::salvar(null, ['descricao' => 'Manutenção do centro de usinagem', 'quantidade' => '1']);
        $r = Remessa::emitir([
            'tipo' => 'REMESSA_CONSERTO', 'destinatario_id' => $dest, 'ordem_id' => $op, 'retorno_previsto' => date('Y-m-d', strtotime('+20 days')),
            'itens' => [
                ['descricao' => 'Cabeçote do centro de usinagem', 'codigo' => 'CAB-01', 'ncm' => '84669330', 'unidade' => 'PC', 'quantidade' => '2', 'valor_unitario' => '1.250,00'],
                ['descricao' => 'Placa de extração', 'codigo' => 'PLX-02', 'ncm' => '84807100', 'unidade' => 'PC', 'quantidade' => '1', 'valor_unitario' => '800,00'],
            ],
        ]);
        self::assertSame('AUTORIZADA', $r['status'], (string) $r['motivo']);
        return ['id' => $r['nfe_id'], 'chave' => (string) DB::val('SELECT chave FROM nfes WHERE id = ?', [$r['nfe_id']]), 'dest' => $dest,
            'itens' => DB::all('SELECT * FROM nfes_itens WHERE nfe_id = ? ORDER BY numero_item', [$r['nfe_id']])];
    }

    /** @param array<string,mixed> $extra @return array<string,string> */
    private static function erros(array $extra): array
    {
        try {
            Remessa::previa($extra + ['tipo' => 'RETORNO_CONSERTO']);
        } catch (ValidationException $e) {
            return $e->errors;
        }
        return [];
    }

    public function testChaveDoProprioCnpjPrecisaExistirESerRemessaDoMesmoTipo(): void
    {
        $rem = self::remessaConserto();
        $cnpj = Chave::partes($rem['chave'])['cnpj'];
        $inexistente = Chave::montar(35, date('ym'), $cnpj, 55, 1, 999_888_777, 1, '12345678');
        self::assertStringContainsString('não há NF-e com ela', self::erros(['destinatario_id' => $rem['dest'], 'chave_referenciada' => $inexistente])['chave_referenciada'] ?? '');
        $tipoErrado = self::erros(['tipo' => 'RETORNO_INDUSTRIALIZACAO', 'destinatario_id' => $rem['dest'], 'chave_referenciada' => $rem['chave']]);
        self::assertStringContainsString('não é uma remessa para industrialização', $tipoErrado['chave_referenciada'] ?? '');
        $outroDest = self::erros(['destinatario_id' => self::cliente(), 'chave_referenciada' => $rem['chave']]);
        self::assertArrayHasKey('destinatario_id', $outroDest);
        // Nota de terceiro: só o DV; a prévia avisa que não confere no sistema.
        $terceiro = Chave::montar(35, date('ym'), '11444777000161', 55, 1, 321, 1, '87654321');
        $p = Remessa::previa(['tipo' => 'RETORNO_CONSERTO', 'destinatario_id' => $rem['dest'], 'chave_referenciada' => $terceiro,
            'itens' => [['descricao' => 'Molde do cliente', 'ncm' => '84807100', 'quantidade' => '1', 'valor_unitario' => '100,00']]]);
        self::assertSame(1, $p['tpNF']);
        self::assertStringContainsString('terceiro', implode(' ', array_column($p['avisos'], 'texto')));
    }

    public function testQuantidadeEValorLimitadosAoSaldoEItemForaDaRemessa(): void
    {
        $rem = self::remessaConserto();
        $base = ['destinatario_id' => $rem['dest'], 'chave_referenciada' => $rem['chave']];
        $e = self::erros($base + ['itens' => [['remessa_item_id' => $rem['itens'][0]['id'], 'quantidade' => '5']]]);
        self::assertStringContainsString('saldo a retornar', $e['itens.0.quantidade'] ?? '');
        $e = self::erros($base + ['itens' => [['descricao' => 'Cabeçote do centro de usinagem', 'quantidade' => '1', 'valor_unitario' => '3.500,00']]]);
        self::assertStringContainsString('1.250,00', $e['itens.0.valor_unitario'] ?? '');
        $e = self::erros($base + ['itens' => [['descricao' => 'Motor de outra remessa', 'ncm' => '85015210', 'quantidade' => '1', 'valor_unitario' => '10,00']]]);
        self::assertStringContainsString('não está na remessa', $e['itens.0.descricao'] ?? '');
        // Duas linhas do mesmo item somadas também respeitam o saldo.
        $id0 = $rem['itens'][0]['id'];
        $e = self::erros($base + ['itens' => [['remessa_item_id' => $id0, 'quantidade' => '2'], ['remessa_item_id' => $id0, 'quantidade' => '1']]]);
        self::assertArrayHasKey('itens.1.quantidade', $e);
    }

    public function testRetornoParcialViraEntradaBaixaSaldoECancelamentoEstorna(): void
    {
        $rem = self::remessaConserto();
        $r = Remessa::emitir(['tipo' => 'RETORNO_CONSERTO', 'chave_referenciada' => Chave::formatar($rem['chave']),
            'itens' => [['remessa_item_id' => $rem['itens'][0]['id'], 'quantidade' => '1']]]);
        self::assertSame('AUTORIZADA', $r['status'], (string) $r['motivo']);
        $n = DB::one('SELECT * FROM nfes WHERE id = ?', [$r['nfe_id']]);
        self::assertSame($rem['dest'], (int) $n['destinatario_id']);
        $xml = (string) Arquivos::ler($n['xml_arquivo']);
        self::assertSame([], Esquema::validar($xml));
        $d = new DOMDocument();
        $d->loadXML($xml);
        $x = new DOMXPath($d);
        $x->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        self::assertSame('0', $x->evaluate('string(//n:ide/n:tpNF)'));
        self::assertSame('1916', $x->evaluate('string(//n:det[1]/n:prod/n:CFOP)'));
        self::assertSame('1250.00', $x->evaluate('string(//n:ICMSTot/n:vNF)'));
        self::assertSame($rem['chave'], $x->evaluate('string(//n:NFref/n:refNFe)'));
        self::assertSame(1, (int) $x->evaluate('count(//n:det)'));

        self::assertSame([1_000, 1_000], array_column(Remessa::saldo($rem['id']), 'saldo'));

        // Sem itens: devolve todo o saldo restante.
        $p = Remessa::previa(['tipo' => 'RETORNO_CONSERTO', 'chave_referenciada' => $rem['chave']]);
        self::assertSame([1_000, 1_000], array_column($p['itens'], 'qCom'));
        self::assertSame([125_000, 80_000], array_column($p['itens'], 'vUnCom'));

        Eventos::cancelar($r['nfe_id'], 'Retorno lançado com quantidade errada pelo almoxarifado');
        self::assertSame([2_000, 1_000], array_column(Remessa::saldo($rem['id']), 'saldo'));
    }
}
