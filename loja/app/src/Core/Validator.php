<?php

declare(strict_types=1);

namespace Loja\Core;

final class Validator
{
    public const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    public static function email(string $email): bool
    {
        return strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && (bool) preg_match('/@[^@]+\.[a-z]{2,}$/i', $email);
    }

    public static function cpf(string $cpf): bool
    {
        $d = Str::digits($cpf);
        if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d)) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $d[$i] * (($t + 1) - $i);
            }
            $check = ((10 * $sum) % 11) % 10;
            if ((int) $d[$t] !== $check) {
                return false;
            }
        }
        return true;
    }

    public static function cnpj(string $cnpj): bool
    {
        $d = Str::digits($cnpj);
        if (strlen($d) !== 14 || preg_match('/^(\d)\1{13}$/', $d)) {
            return false;
        }
        $weights = [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]];
        foreach ([12, 13] as $k => $len) {
            $sum = 0;
            for ($i = 0; $i < $len; $i++) {
                $sum += (int) $d[$i] * $weights[$k][$i];
            }
            $r = $sum % 11;
            $check = $r < 2 ? 0 : 11 - $r;
            if ((int) $d[$len] !== $check) {
                return false;
            }
        }
        return true;
    }

    public static function cep(string $cep): bool
    {
        return (bool) preg_match('/^\d{8}$/', Str::digits($cep)) && Str::digits($cep) !== '00000000';
    }

    public static function phone(string $phone): bool
    {
        $d = Str::digits($phone);
        if (str_starts_with($d, '55') && strlen($d) > 11) {
            $d = substr($d, 2);
        }
        return (bool) preg_match('/^[1-9]{2}9?\d{8}$/', $d);
    }

    public static function uf(string $uf): bool
    {
        return in_array(strtoupper($uf), self::UFS, true);
    }

    /** Estado (UF) a partir do CEP, pelas faixas oficiais dos Correios. */
    public static function ufFromCep(string $cep): ?string
    {
        $d = Str::digits($cep);
        if (strlen($d) !== 8) {
            return null;
        }
        $n = (int) substr($d, 0, 5);
        $ranges = [
            ['SP', 1000, 19999], ['RJ', 20000, 28999], ['ES', 29000, 29999], ['MG', 30000, 39999],
            ['BA', 40000, 48999], ['SE', 49000, 49999], ['PE', 50000, 56999], ['AL', 57000, 57999],
            ['PB', 58000, 58999], ['RN', 59000, 59999], ['CE', 60000, 63999], ['PI', 64000, 64999],
            ['MA', 65000, 65999], ['PA', 66000, 68899], ['AP', 68900, 68999], ['AM', 69000, 69299],
            ['RR', 69300, 69399], ['AM', 69400, 69899], ['AC', 69900, 69999], ['DF', 70000, 72799],
            ['GO', 72800, 72999], ['DF', 73000, 73699], ['GO', 73700, 76799], ['RO', 76800, 76999],
            ['TO', 77000, 77999], ['MT', 78000, 78899], ['MS', 79000, 79999], ['PR', 80000, 87999],
            ['SC', 88000, 89999], ['RS', 90000, 99999],
        ];
        foreach ($ranges as [$uf, $from, $to]) {
            if ($n >= $from && $n <= $to) {
                return $uf;
            }
        }
        return null;
    }
}
