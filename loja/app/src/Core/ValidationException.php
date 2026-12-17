<?php

declare(strict_types=1);

namespace Loja\Core;

use RuntimeException;

/** Erro de regra de negócio/entrada com mensagens por campo para o usuário. */
final class ValidationException extends RuntimeException
{
    /** @param array<string,string> $errors */
    public function __construct(public readonly array $errors, string $message = '')
    {
        parent::__construct($message !== '' ? $message : (string) (reset($errors) ?: 'Dados inválidos.'));
    }

    public static function one(string $field, string $message): self
    {
        return new self([$field => $message], $message);
    }
}
