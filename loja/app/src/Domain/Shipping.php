<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Core\Validator;

/**
 * Frete por tabela (regiões/UF/faixa de CEP), com frete grátis acima de um valor e retirada.
 */
final class Shipping
{
    /**
     * @return list<array{id:string,name:string,price_cents:int,days_min:int,days_max:int,free:bool,pickup:bool,note:string}>
     */
    public static function quote(string $cep, int $subtotalAfterDiscount, int $weightG): array
    {
        $cep = Str::digits($cep);
        $uf = Validator::ufFromCep($cep);
        if ($uf === null) {
            return [];
        }
        $rules = DB::all('SELECT * FROM shipping_rules WHERE active = 1 ORDER BY position, id');
        $best = [];
        foreach ($rules as $r) {
            $spec = self::specificity($r, $cep, $uf);
            if ($spec === 0) {
                continue;
            }
            $key = mb_strtolower(trim((string) $r['name']));
            if (!isset($best[$key]) || $spec > $best[$key]['spec']) {
                $best[$key] = ['spec' => $spec, 'rule' => $r];
            }
        }

        $options = [];
        foreach ($best as $b) {
            $r = $b['rule'];
            $kg = (int) ceil(max(1, $weightG) / 1000);
            $price = (int) $r['base_cents'] + (int) $r['per_kg_cents'] * max(0, $kg - 1);
            $free = $r['free_above_cents'] !== null && (int) $r['free_above_cents'] > 0 && $subtotalAfterDiscount >= (int) $r['free_above_cents'];
            $options[] = [
                'id' => 'rule:' . $r['id'],
                'name' => (string) $r['name'],
                'price_cents' => $free ? 0 : $price,
                'days_min' => (int) $r['days_min'],
                'days_max' => (int) $r['days_max'],
                'free' => $free,
                'pickup' => false,
                'note' => '',
            ];
        }
        usort($options, static fn (array $a, array $b): int => [$a['price_cents'], $a['days_max']] <=> [$b['price_cents'], $b['days_max']]);

        $freeAbove = Settings::int('free_shipping_above_cents');
        if ($options && $freeAbove > 0 && $subtotalAfterDiscount >= $freeAbove) {
            $options[0]['price_cents'] = 0;
            $options[0]['free'] = true;
        }

        if (Settings::bool('pickup_enabled')) {
            $options[] = [
                'id' => 'pickup',
                'name' => 'Retirar na loja',
                'price_cents' => 0,
                'days_min' => Settings::int('pickup_days', 1),
                'days_max' => Settings::int('pickup_days', 1),
                'free' => true,
                'pickup' => true,
                'note' => Settings::get('pickup_address'),
            ];
        }
        return $options;
    }

    /** @return array<string,mixed>|null */
    public static function option(string $cep, int $subtotalAfterDiscount, int $weightG, string $optionId): ?array
    {
        foreach (self::quote($cep, $subtotalAfterDiscount, $weightG) as $o) {
            if ($o['id'] === $optionId) {
                return $o;
            }
        }
        return null;
    }

    /** 0 = não atende; 1 = todas as UFs; 2 = UF listada; 3 = faixa de CEP. */
    private static function specificity(array $rule, string $cep, string $uf): int
    {
        if ($rule['cep_start'] && $rule['cep_end']) {
            return ($cep >= $rule['cep_start'] && $cep <= $rule['cep_end']) ? 3 : 0;
        }
        $ufs = array_filter(array_map('trim', explode(',', strtoupper((string) $rule['ufs']))));
        if ($ufs) {
            return in_array($uf, $ufs, true) ? 2 : 0;
        }
        return 1;
    }

    public static function deliveryText(int $min, int $max): string
    {
        if ($min === $max) {
            return $min <= 1 ? 'em até 1 dia útil' : 'em até ' . $max . ' dias úteis';
        }
        return 'de ' . $min . ' a ' . $max . ' dias úteis';
    }
}
