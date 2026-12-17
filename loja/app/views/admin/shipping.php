<?php
/** @var \Loja\Core\View $this */

use Loja\Core\Validator;
use Loja\Domain\Auth;
use Loja\Domain\Shipping;

$this->layout('layouts/admin');
$canEdit = Auth::can('manager');
$v = static fn (string $k, mixed $d = '') => old($k, $edit[$k] ?? $d);
$moneyField = static fn (string $k, string $col) => old($k, $edit && $edit[$col] !== null && (int) $edit[$col] > 0 ? money((int) $edit[$col], false) : ($k === 'base' && $edit ? '0,00' : ''));
$selectedUfs = old('ufs', $edit && $edit['ufs'] ? explode(',', (string) $edit['ufs']) : []);
$selectedUfs = is_array($selectedUfs) ? $selectedUfs : [];
$freeAbove = (int) setting('free_shipping_above_cents');
$reviewed = (string) setting('shipping_reviewed_at');
?>
<?php if (!$rules && !setting('pickup_enabled')): ?>
  <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status">
    <strong>Nenhuma forma de entrega cadastrada.</strong> Sem regras de frete ou retirada, clientes com produtos físicos não conseguem finalizar a compra. Cadastre ao menos uma regra (por exemplo, "PAC — todo o Brasil").
  </div>
<?php elseif ($reviewed === ''): ?>
  <div class="mb-6 rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900" role="status">
    Revise os valores e prazos abaixo — eles vieram de um modelo padrão. Ao salvar qualquer regra ou configuração, este item fica marcado como revisado no checklist de lançamento.
  </div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-5">
  <div class="space-y-6 xl:col-span-3">
    <section class="card overflow-hidden" aria-labelledby="rules-title">
      <div class="flex items-center justify-between px-5 pt-4">
        <h2 id="rules-title" class="font-semibold">Regras de frete</h2>
        <span class="text-xs text-ink-muted">A regra mais específica vence: faixa de CEP › UF › Brasil todo</span>
      </div>
      <?php if (!$rules): ?>
        <p class="px-5 py-6 text-sm text-ink-muted">Nenhuma regra cadastrada.</p>
      <?php else: ?>
      <div class="overflow-x-auto">
        <table class="adm-table mt-2">
          <thead><tr><th scope="col">Modalidade</th><th scope="col">Abrangência</th><th scope="col" class="text-right">Valor</th><th scope="col">Prazo</th><th scope="col"><span class="sr-only">Ações</span></th></tr></thead>
          <tbody>
          <?php foreach ($rules as $r): ?>
            <tr class="<?= (int) $r['active'] ? '' : 'opacity-60' ?>">
              <td>
                <div class="font-medium"><?= e($r['name']) ?></div>
                <?php if (!(int) $r['active']): ?><span class="badge badge-gray">Inativa</span><?php endif; ?>
              </td>
              <td class="text-sm">
                <?php if ($r['cep_start']): ?>
                  CEP <?= e(\Loja\Core\Str::formatCep((string) $r['cep_start'])) ?> a <?= e(\Loja\Core\Str::formatCep((string) $r['cep_end'])) ?>
                <?php elseif ($r['ufs']): ?>
                  <?= e(str_replace(',', ', ', (string) $r['ufs'])) ?>
                <?php else: ?>
                  Todo o Brasil
                <?php endif; ?>
              </td>
              <td class="whitespace-nowrap text-right tabular-nums">
                <?= (int) $r['base_cents'] === 0 ? 'Grátis' : e(money((int) $r['base_cents'])) ?>
                <?php if ((int) $r['per_kg_cents'] > 0): ?><div class="text-xs text-ink-muted">+ <?= e(money((int) $r['per_kg_cents'])) ?>/kg adicional</div><?php endif; ?>
                <?php if ($r['free_above_cents']): ?><div class="text-xs text-emerald-700">grátis acima de <?= e(money((int) $r['free_above_cents'])) ?></div><?php endif; ?>
              </td>
              <td class="whitespace-nowrap text-sm"><?= e(Shipping::deliveryText((int) $r['days_min'], (int) $r['days_max'])) ?></td>
              <td class="whitespace-nowrap text-right">
                <?php if ($canEdit): ?>
                  <a class="btn btn-ghost btn-sm" href="/admin/frete?editar=<?= (int) $r['id'] ?>">Editar</a>
                  <form method="post" action="/admin/frete/<?= (int) $r['id'] ?>/excluir" class="inline" data-confirm="Excluir a regra <?= e($r['name']) ?>?"><?= csrf_field() ?><button class="btn btn-ghost btn-sm text-rose-700" aria-label="Excluir <?= e($r['name']) ?>"><?= icon('trash', 'h-4 w-4') ?></button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </section>

    <section class="card card-pad" aria-labelledby="sim-title">
      <h2 id="sim-title" class="font-semibold">Simular frete</h2>
      <p class="help">Veja exatamente o que o cliente verá no carrinho para um CEP.</p>
      <form method="get" action="/admin/frete" class="mt-3 grid gap-3 sm:grid-cols-4">
        <div><label class="label" for="simular_cep">CEP</label><input class="input input-sm" id="simular_cep" name="simular_cep" value="<?= e($simulation['cep'] ?? '') ?>" inputmode="numeric" maxlength="9" placeholder="01001-000" required></div>
        <div><label class="label" for="simular_valor">Valor do pedido (R$)</label><input class="input input-sm" id="simular_valor" name="simular_valor" value="<?= e(isset($simulation['subtotal']) ? money((int) $simulation['subtotal'], false) : '100,00') ?>" inputmode="decimal"></div>
        <div><label class="label" for="simular_peso">Peso (g)</label><input class="input input-sm" type="number" min="0" id="simular_peso" name="simular_peso" value="<?= e((string) ($simulation['weight'] ?? 500)) ?>"></div>
        <div class="flex items-end"><button class="btn btn-outline btn-sm w-full">Simular</button></div>
      </form>
      <?php if ($simulation !== null): ?>
        <div class="mt-4 rounded-lg border border-slate-200 p-3 text-sm" aria-live="polite">
          <?php if ($simulation['uf'] === null): ?>
            <p class="text-rose-700">CEP inválido.</p>
          <?php elseif (!$simulation['options']): ?>
            <p class="text-rose-700">Nenhuma opção de entrega para <?= e($simulation['uf']) ?>. O cliente não conseguirá finalizar a compra com produtos físicos.</p>
          <?php else: ?>
            <p class="mb-2 text-ink-muted">Destino: <?= e($simulation['uf']) ?></p>
            <ul class="divide-y divide-slate-100">
              <?php foreach ($simulation['options'] as $o): ?>
                <li class="flex items-center justify-between py-2">
                  <span><span class="font-medium"><?= e($o['name']) ?></span> <span class="text-ink-muted">· <?= e($o['pickup'] ? 'pronto em ' . plural((int) $o['days_max'], 'dia útil', 'dias úteis') : Shipping::deliveryText((int) $o['days_min'], (int) $o['days_max'])) ?></span></span>
                  <span class="tabular-nums font-semibold"><?= $o['price_cents'] === 0 ? 'Grátis' : e(money((int) $o['price_cents'])) ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>

    <?php if ($canEdit): ?>
    <section class="card card-pad" aria-labelledby="cfg-title">
      <h2 id="cfg-title" class="font-semibold">Frete grátis e retirada</h2>
      <form method="post" action="/admin/frete/config" class="mt-4 space-y-4">
        <?= csrf_field() ?>
        <div>
          <label class="label" for="free_shipping_above">Frete grátis para pedidos acima de (R$)</label>
          <input class="input input-sm max-w-xs" id="free_shipping_above" name="free_shipping_above" value="<?= e($freeAbove > 0 ? money($freeAbove, false) : '') ?>" inputmode="decimal" placeholder="desativado">
          <p class="help">Aplica-se à opção mais barata disponível para o CEP. Deixe vazio para desativar. O valor aparece na barra de progresso do carrinho.</p>
        </div>
        <label class="flex items-center gap-2 text-sm"><input class="checkbox" type="checkbox" name="pickup_enabled" value="1" <?= setting('pickup_enabled') ? 'checked' : '' ?>>Permitir retirada no local</label>
        <div class="grid gap-3 sm:grid-cols-3">
          <div class="sm:col-span-2"><label class="label" for="pickup_address">Endereço e horário de retirada</label><input class="input input-sm" id="pickup_address" name="pickup_address" value="<?= e((string) setting('pickup_address')) ?>" maxlength="300" placeholder="Rua..., nº — seg. a sex., 9h às 18h"></div>
          <div><label class="label" for="pickup_days">Pronto em (dias úteis)</label><input class="input input-sm" type="number" min="0" max="30" id="pickup_days" name="pickup_days" value="<?= (int) (setting('pickup_days') ?: 1) ?>"></div>
        </div>
        <button class="btn btn-primary btn-sm">Salvar</button>
      </form>
    </section>
    <?php endif; ?>
  </div>

  <?php if ($canEdit): ?>
  <section class="card card-pad xl:col-span-2" aria-labelledby="form-title">
    <div class="flex items-center justify-between">
      <h2 id="form-title" class="font-semibold"><?= $edit ? 'Editar regra' : 'Nova regra' ?></h2>
      <?php if ($edit): ?><a class="text-sm text-primary hover:underline" href="/admin/frete">+ Nova</a><?php endif; ?>
    </div>
    <form method="post" action="/admin/frete" class="mt-4 space-y-4">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
      <div>
        <label class="label" for="name">Nome da modalidade</label>
        <input class="input input-sm" id="name" name="name" value="<?= e($v('name')) ?>" maxlength="120" required placeholder="PAC, SEDEX, Motoboy..." list="shipping-names">
        <datalist id="shipping-names"><option value="PAC"><option value="SEDEX"><option value="Motoboy"><option value="Transportadora"><option value="Entrega local"></datalist>
        <p class="help">Regras com o mesmo nome são a mesma modalidade: crie "PAC" para o Brasil todo e outro "PAC" mais barato para SP — o cliente de SP verá só o mais específico.</p>
        <?= error_for('name') ?>
      </div>
      <fieldset>
        <legend class="label">Estados (deixe tudo desmarcado para o Brasil todo)</legend>
        <div class="grid grid-cols-6 gap-1 text-xs sm:grid-cols-9">
          <?php foreach (Validator::UFS as $uf): ?>
            <label class="flex items-center gap-1"><input class="checkbox h-3.5 w-3.5" type="checkbox" name="ufs[]" value="<?= $uf ?>" <?= in_array($uf, $selectedUfs, true) ? 'checked' : '' ?>><?= $uf ?></label>
          <?php endforeach; ?>
        </div>
        <?= error_for('ufs') ?>
      </fieldset>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="label" for="cep_start">CEP inicial (opcional)</label><input class="input input-sm" id="cep_start" name="cep_start" value="<?= e($v('cep_start')) ?>" inputmode="numeric" maxlength="9" placeholder="01000-000"><?= error_for('cep_start') ?></div>
        <div><label class="label" for="cep_end">CEP final</label><input class="input input-sm" id="cep_end" name="cep_end" value="<?= e($v('cep_end')) ?>" inputmode="numeric" maxlength="9" placeholder="05999-999"></div>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="label" for="base">Valor (R$)</label><input class="input input-sm" id="base" name="base" value="<?= e($moneyField('base', 'base_cents')) ?>" inputmode="decimal" required placeholder="0,00 = grátis"><?= error_for('base') ?></div>
        <div><label class="label" for="per_kg">+ por kg adicional (R$)</label><input class="input input-sm" id="per_kg" name="per_kg" value="<?= e($moneyField('per_kg', 'per_kg_cents')) ?>" inputmode="decimal" placeholder="0,00"></div>
        <div class="col-span-2"><label class="label" for="free_above">Grátis acima de (R$)</label><input class="input input-sm" id="free_above" name="free_above" value="<?= e($moneyField('free_above', 'free_above_cents')) ?>" inputmode="decimal" placeholder="opcional, só nesta modalidade"></div>
      </div>
      <div class="grid grid-cols-3 gap-3">
        <div><label class="label" for="days_min">Prazo mín.</label><input class="input input-sm" type="number" min="0" max="120" id="days_min" name="days_min" value="<?= e((string) $v('days_min', 3)) ?>"></div>
        <div><label class="label" for="days_max">Prazo máx.</label><input class="input input-sm" type="number" min="1" max="120" id="days_max" name="days_max" value="<?= e((string) $v('days_max', 8)) ?>"></div>
        <div><label class="label" for="position">Ordem</label><input class="input input-sm" type="number" min="0" max="999" id="position" name="position" value="<?= e((string) $v('position', 0)) ?>"></div>
      </div>
      <?= error_for('days_max') ?>
      <p class="help -mt-2">Prazos em dias úteis, já incluindo o tempo de separação do pedido.</p>
      <label class="flex items-center gap-2 text-sm"><input class="checkbox" type="checkbox" name="active" value="1" <?= $v('active', 1) ? 'checked' : '' ?>>Ativa</label>
      <button class="btn btn-primary btn-sm w-full">Salvar regra</button>
    </form>
  </section>
  <?php endif; ?>
</div>
