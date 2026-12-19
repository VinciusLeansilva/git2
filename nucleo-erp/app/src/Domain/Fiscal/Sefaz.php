<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\App;

/**
 * Escolhe o transporte da SEFAZ: simulado (configuração fiscal_transporte=simulado, desenvolvimento e testes)
 * ou real (padrão em produção). Testes podem injetar outro transporte com Sefaz::usar().
 */
final class Sefaz
{
    private static ?SefazTransporte $forcado = null;

    public static function usar(?SefazTransporte $transporte): void
    {
        self::$forcado = $transporte;
    }

    public static function transporte(): SefazTransporte
    {
        if (self::$forcado !== null) {
            return self::$forcado;
        }
        if (App::isTesting() || Configuracao::transporte() === 'simulado') {
            return new SefazSimulada();
        }
        return new SefazSoap(Certificado::carregar());
    }
}
