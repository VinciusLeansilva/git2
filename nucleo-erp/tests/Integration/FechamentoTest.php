<?php

declare(strict_types=1);

namespace Erp\Tests\Integration;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Dre;
use Erp\Domain\Fechamento;
use Erp\Domain\Seeds;
use Erp\Domain\Titulos;
use Erp\Platform\Empresa;

/** Usa uma empresa própria para não fechar períodos das outras suítes. */
final class FechamentoTest extends ErpTestCase
{
    private static int $outra = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$outra === 0) {
            self::$outra = DB::insert('empresas_unidades', ['tipo' => 'EMPRESA', 'nome' => 'Empresa do fechamento', 'razao_social' => 'Empresa do fechamento', 'crt' => 1]);
            Seeds::basico(self::$outra);
        }
        Empresa::set(self::$outra);
    }

    protected function tearDown(): void
    {
        Empresa::set(self::$empresa);
    }

    public function testMesFechadoFicaImutavelECorrecaoEntraNoPeriodoAberto(): void
    {
        $mesPassado = date('Y-m-01', (int) strtotime(date('Y-m-01') . ' -1 month'));
        $fim = date('Y-m-t', (int) strtotime($mesPassado));
        $plano = self::pc('5.2.1', self::$outra);
        $id = Titulos::criar([
            'empresa_id' => self::$outra, 'tipo' => 'PAGAR', 'descricao' => 'Aluguel', 'plano_conta_id' => $plano, 'valor_total' => 300_000,
            'data_competencia' => $mesPassado, 'data_vencimento' => $mesPassado,
            'rateio' => [['centro_custo_id' => self::cc('1', self::$outra), 'percentual' => 1_000_000]],
        ]);
        $prox = Fechamento::proximoMes();
        self::assertSame(['ano' => (int) substr($mesPassado, 0, 4), 'mes' => (int) substr($mesPassado, 5, 2)], $prox);

        $f = Fechamento::fechar($prox['ano'], $prox['mes'], 'Fechamento de teste');
        self::assertTrue(Fechamento::verificar($f));
        $lucro = Dre::gerar(['de' => $mesPassado, 'ate' => $fim])['totais']['lucro_liquido'];
        self::assertSame(-300_000, $lucro);

        try {
            Titulos::criar(['empresa_id' => self::$outra, 'tipo' => 'PAGAR', 'descricao' => 'Retroativo', 'plano_conta_id' => $plano,
                'valor_total' => 1_000, 'data_competencia' => $mesPassado, 'data_vencimento' => date('Y-m-d')]);
            self::fail('Aceitou lançamento em mês fechado');
        } catch (ValidationException) {
            self::addToAssertionCount(1);
        }

        $est = Titulos::estornar($id, 'Aluguel lançado na empresa errada');
        self::assertGreaterThan($fim, (string) self::lancamento($est)['data_competencia'], 'estorno cai no período aberto');
        self::assertSame($lucro, Dre::gerar(['de' => $mesPassado, 'ate' => $fim])['totais']['lucro_liquido'], 'o mês fechado não muda');

        $this->expectException(ValidationException::class);
        Fechamento::fechar($prox['ano'], $prox['mes']);
    }
}
