<?php
/**
 * Itens e totais da nota (formato do montador: valores em centavos, quantidade em milésimos).
 * @var list<array<string,mixed>> $itens
 * @var array<string,int> $totais
 */
use Erp\Domain\Fiscal\Tabelas;

$cfopRotulo = ['5101' => 'Produção própria', '6101' => 'Produção própria', '5102' => 'Revenda', '6102' => 'Revenda', '5124' => 'Industrialização',
    '6124' => 'Industrialização', '5405' => 'Revenda c/ ST', '6404' => 'Revenda c/ ST', '6107' => 'Produção — não contrib.', '6108' => 'Revenda — não contrib.'];
?>
<div class="table-wrap">
  <table class="table table-compact">
    <thead>
      <tr><th class="w-8">#</th><th>Produto</th><th>NCM</th><th>CFOP</th><th class="text-right">Qtd.</th><th class="text-right">Unitário</th><th class="text-right">Total</th></tr>
    </thead>
    <tbody>
    <?php foreach ($itens as $i => $it): ?>
      <tr>
        <td class="text-ink-muted tnum"><?= $i + 1 ?></td>
        <td class="min-w-[220px]">
          <div class="font-medium"><?= e($it['xProd']) ?></div>
          <div class="font-mono text-xs text-ink-muted"><?= e($it['cProd']) ?><?= ($it['xPed'] ?? '') !== '' ? ' · pedido ' . e($it['xPed']) : '' ?></div>
        </td>
        <td class="whitespace-nowrap font-mono text-xs"><?= $it['NCM'] ? e(substr($it['NCM'], 0, 4) . '.' . substr($it['NCM'], 4, 2) . '.' . substr($it['NCM'], 6)) : '<span class="text-bad">sem NCM</span>' ?></td>
        <td class="whitespace-nowrap"><span class="font-mono text-sm font-semibold"><?= e($it['CFOP']) ?></span>
          <div class="text-xs text-ink-muted" title="<?= e(Tabelas::rotuloTributacao((string) $it['icms']['cst'])) ?>"><?= e($cfopRotulo[$it['CFOP']] ?? '') ?> · <?= strlen((string) $it['icms']['cst']) === 3 ? 'CSOSN' : 'CST' ?> <?= e($it['icms']['cst']) ?></div></td>
        <td class="whitespace-nowrap text-right tnum"><?= e(qty((int) $it['qCom'])) ?> <span class="text-xs text-ink-muted"><?= e($it['uCom']) ?></span></td>
        <td class="whitespace-nowrap text-right tnum"><?= e(money(Erp\Support\Dec::money($it['vUnCom']))) ?></td>
        <td class="whitespace-nowrap text-right tnum font-medium"><?= e(money(Erp\Support\Dec::money($it['vProd']))) ?>
          <?php if ($it['vDesc'] > 0): ?><div class="text-xs text-ink-muted">desc. <?= e(money(Erp\Support\Dec::money($it['vDesc']))) ?></div><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<dl class="grid grid-cols-2 gap-x-6 gap-y-1 border-t border-line p-4 text-sm sm:grid-cols-3 lg:grid-cols-6">
  <?php foreach (['vProd' => 'Produtos', 'vDesc' => 'Desconto', 'vFrete' => 'Frete', 'vOutro' => 'Outras despesas', 'vICMS' => 'ICMS destacado'] as $k => $rot): ?>
    <div><dt class="text-ink-muted"><?= e($rot) ?></dt><dd class="tnum"><?= e(money(Erp\Support\Dec::money($totais[$k]))) ?></dd></div>
  <?php endforeach; ?>
  <div><dt class="font-medium text-ink">Total da nota</dt><dd class="tnum text-lg font-semibold"><?= e(money(Erp\Support\Dec::money($totais['vNF']))) ?></dd></div>
</dl>
