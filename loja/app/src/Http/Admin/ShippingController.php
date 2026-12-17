<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\DB;
use Loja\Core\Money;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Core\Validator;
use Loja\Domain\Shipping;

final class ShippingController extends AdminController
{
    public function index(Request $req): Response
    {
        $editId = (int) $req->query('editar');
        $simulation = null;
        $cep = Str::digits($req->query('simular_cep'));
        if ($cep !== '') {
            $subtotal = Money::parse($req->query('simular_valor')) ?? 10000;
            $weight = max(0, (int) $req->query('simular_peso'));
            $simulation = [
                'cep' => $cep,
                'uf' => Validator::ufFromCep($cep),
                'subtotal' => $subtotal,
                'weight' => $weight,
                'options' => Validator::cep($cep) ? Shipping::quote($cep, $subtotal, $weight) : [],
            ];
        }
        return $this->view('admin/shipping', [
            'title' => 'Frete e entrega',
            'active' => 'frete',
            'rules' => DB::all('SELECT * FROM shipping_rules ORDER BY position, id'),
            'edit' => $editId ? DB::one('SELECT * FROM shipping_rules WHERE id = ?', [$editId]) : null,
            'simulation' => $simulation,
        ]);
    }

    public function save(Request $req): Response
    {
        $id = $req->int('id');
        if ($id && DB::val('SELECT id FROM shipping_rules WHERE id = ?', [$id]) === null) {
            $this->notFound();
        }
        $back = '/admin/frete' . ($id ? '?editar=' . $id : '');
        $errors = [];
        $name = mb_substr($req->str('name'), 0, 120);
        if (mb_strlen($name) < 2) {
            $errors['name'] = 'Dê um nome à modalidade (ex.: PAC, SEDEX, Motoboy).';
        }
        $ufs = array_values(array_unique(array_filter(array_map(static fn ($u): string => strtoupper(trim((string) $u)), $req->arr('ufs')))));
        foreach ($ufs as $uf) {
            if (!Validator::uf($uf)) {
                $errors['ufs'] = 'UF inválida: ' . $uf;
            }
        }
        $cepStart = Str::digits($req->str('cep_start'));
        $cepEnd = Str::digits($req->str('cep_end'));
        if (($cepStart !== '' || $cepEnd !== '') && (strlen($cepStart) !== 8 || strlen($cepEnd) !== 8 || $cepStart > $cepEnd)) {
            $errors['cep_start'] = 'Informe a faixa de CEP completa (8 dígitos), com o início menor que o fim.';
        }
        $base = Money::parse($req->str('base'));
        if ($base === null || $base < 0) {
            $errors['base'] = 'Informe o valor do frete (use 0 para grátis).';
        }
        $perKg = Money::parse($req->str('per_kg')) ?? 0;
        $freeAbove = Money::parse($req->str('free_above'));
        $min = max(0, min(120, $req->int('days_min')));
        $max = max(0, min(120, $req->int('days_max')));
        if ($max < $min || $max === 0) {
            $errors['days_max'] = 'Informe o prazo em dias úteis (o máximo deve ser maior ou igual ao mínimo).';
        }
        if ($errors) {
            return $this->withErrors($req, $errors, $back);
        }
        $data = [
            'name' => $name,
            'ufs' => $ufs ? implode(',', $ufs) : null,
            'cep_start' => $cepStart !== '' ? $cepStart : null,
            'cep_end' => $cepEnd !== '' ? $cepEnd : null,
            'base_cents' => (int) $base,
            'per_kg_cents' => max(0, $perKg),
            'free_above_cents' => $freeAbove !== null && $freeAbove > 0 ? $freeAbove : null,
            'days_min' => $min,
            'days_max' => $max,
            'active' => $req->bool('active') ? 1 : 0,
            'position' => max(0, min(999, $req->int('position'))),
        ];
        if ($id) {
            DB::update('shipping_rules', $data, 'id = ?', [$id]);
        } else {
            $id = DB::insert('shipping_rules', $data);
        }
        Settings::set('shipping_reviewed_at', DB::now());
        $this->audit('shipping_rule_save', 'shipping_rule', $id, ['name' => $name]);
        return $this->ok('Regra de frete salva.', '/admin/frete');
    }

    public function destroy(Request $req): Response
    {
        $id = (int) $req->param('id');
        DB::exec('DELETE FROM shipping_rules WHERE id = ?', [$id]);
        $this->audit('shipping_rule_delete', 'shipping_rule', $id);
        return $this->ok('Regra excluída.', '/admin/frete');
    }

    public function settings(Request $req): Response
    {
        $free = Money::parse($req->str('free_shipping_above'));
        Settings::setMany([
            'free_shipping_above_cents' => (string) max(0, (int) $free),
            'pickup_enabled' => $req->bool('pickup_enabled') ? '1' : '0',
            'pickup_address' => mb_substr($req->str('pickup_address'), 0, 300),
            'pickup_days' => (string) max(0, min(30, $req->int('pickup_days', 1))),
            'shipping_reviewed_at' => DB::now(),
        ]);
        $this->audit('shipping_settings', 'settings');
        return $this->ok('Configurações de entrega salvas.', '/admin/frete');
    }
}
