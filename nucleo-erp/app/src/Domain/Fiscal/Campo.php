<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\ValidationException;

/**
 * Erro de um campo que a tela mostra ao lado do próprio campo. O aviso do topo fica curto (aponta para o campo)
 * para a mesma frase não aparecer duas vezes.
 */
final class Campo
{
    public static function erro(string $campo, string $mensagem): ValidationException
    {
        return new ValidationException([$campo => $mensagem], 'Não foi possível concluir: veja a mensagem no campo destacado.');
    }
}
