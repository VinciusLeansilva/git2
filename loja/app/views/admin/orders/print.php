<?php
/** @var \Loja\Core\View $this */

use Loja\Core\Str;

$addressLines = array_filter([
    trim($o['ship_street'] . ', ' . $o['ship_number'] . ($o['ship_complement'] ? ' — ' . $o['ship_complement'] : ''), ' ,'),
    trim(($o['ship_district'] ? $o['ship_district'] . ' — ' : '') . $o['ship_city'] . ($o['ship_uf'] ? '/' . $o['ship_uf'] : '')),
    $o['ship_cep'] ? 'CEP ' . Str::formatCep((string) $o['ship_cep']) : '',
]);
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex">
<title>Separação #<?= (int) $o['number'] ?></title>
<style nonce="<?= e(nonce()) ?>">
  *{box-sizing:border-box}body{font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#111;margin:0;padding:24px}
  h1{font-size:20px;margin:0}h2{font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:#555;margin:0 0 6px}
  .row{display:flex;gap:24px;flex-wrap:wrap}.box{border:1px solid #bbb;border-radius:8px;padding:14px;flex:1;min-width:260px}
  .label{border:2px dashed #111;border-radius:8px;padding:18px;font-size:16px;line-height:1.5;max-width:420px}
  table{width:100%;border-collapse:collapse;margin-top:8px}th,td{border-bottom:1px solid #ddd;padding:8px 6px;text-align:left;vertical-align:top}
  th{font-size:12px;text-transform:uppercase;color:#555}.r{text-align:right}.chk{width:28px}.chk span{display:inline-block;width:16px;height:16px;border:1.5px solid #333;border-radius:3px}
  .muted{color:#666;font-size:12px}.actions{margin-bottom:16px}.actions button{font:inherit;padding:8px 14px;border-radius:8px;border:1px solid #999;background:#fff;cursor:pointer}
  @media print{.actions{display:none}body{padding:0}}
</style>
</head>
<body>
  <div class="actions"><button type="button" id="print">Imprimir</button></div>
  <div class="row" style="justify-content:space-between;align-items:flex-start;margin-bottom:18px">
    <div><h1><?= e(store_name()) ?></h1><p class="muted">Pedido #<?= (int) $o['number'] ?> · <?= e(dt($o['created_at'])) ?> · <?= e($o['shipping_method'] ?? '') ?></p></div>
    <p class="muted" style="text-align:right">Pago em <?= e(dt($o['paid_at']) ?: '—') ?><br><?= plural(array_sum(array_map(static fn (array $i): int => (int) $i['quantity'], $items)), 'item', 'itens') ?></p>
  </div>
  <div class="row">
    <div class="label">
      <h2>Destinatário</h2>
      <strong><?= e($o['name']) ?></strong><br>
      <?php foreach ($addressLines as $line): ?><?= e($line) ?><br><?php endforeach; ?>
      <?php if ($o['phone']): ?><span class="muted">Tel.: <?= e(Str::formatPhone((string) $o['phone'])) ?></span><?php endif; ?>
    </div>
    <div class="box">
      <h2>Remetente</h2>
      <?= e(setting('company_name') ?: store_name()) ?><br>
      <?= nl2br(e(setting('address'))) ?>
    </div>
  </div>
  <h2 style="margin-top:22px">Itens para separar</h2>
  <table>
    <thead><tr><th class="chk"></th><th>Produto</th><th>SKU</th><th class="r">Qtd.</th></tr></thead>
    <tbody>
    <?php foreach ($items as $i): ?>
      <tr><td class="chk"><span></span></td><td><?= e($i['name']) ?><?= $i['variant_title'] && $i['variant_title'] !== 'Padrão' ? '<br><span class="muted">' . e($i['variant_title']) . '</span>' : '' ?><?= $i['type'] === 'digital' ? '<br><span class="muted">Digital — não enviar</span>' : '' ?></td><td><?= e($i['sku'] ?? '') ?></td><td class="r"><strong><?= (int) $i['quantity'] ?></strong></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($o['customer_note']): ?><p style="margin-top:16px"><strong>Observação do cliente:</strong> <?= e($o['customer_note']) ?></p><?php endif; ?>
  <script nonce="<?= e(nonce()) ?>">document.getElementById('print').addEventListener('click', function () { window.print(); });</script>
</body>
</html>
