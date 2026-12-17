<?php if ((int) $order['requires_shipping'] && $order['ship_street']): ?>
<p style="margin:18px 0 0;font-size:14px;color:#334155;"><strong>Entrega em:</strong><br>
<?= e($order['ship_street']) ?>, <?= e($order['ship_number']) ?><?= $order['ship_complement'] ? ' — ' . e($order['ship_complement']) : '' ?><br>
<?= e($order['ship_district']) ?> · <?= e($order['ship_city']) ?>/<?= e($order['ship_uf']) ?> · CEP <?= e(\Loja\Core\Str::formatCep((string) $order['ship_cep'])) ?></p>
<?php endif; ?>
