<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Ordens;

$this->layout('layouts/app', ['title' => $title]);
?>
<?php $this->insert('components/page-header', [
    'title' => 'Abrir OP do pedido ' . (int) $venda['numero'],
    'desc' => $venda['cliente'] ?? '',
    'crumbs' => [['Produção', '/producao'], ['Ordens', '/producao'], ['Nova OP']],
]) ?>
<div class="card">
  <?php if (!$itens): ?>
    <?php $this->insert('components/empty', ['icon' => 'clipboard', 'title' => 'Nenhum item deste pedido pode virar OP',
        'text' => 'Só itens sob encomenda (molde, estampo, dispositivo, peça usinada) de pedidos aprovados ou faturados abrem ordem de produção.']) ?>
  <?php else: ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Item</th><th class="text-right">Quantidade</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($itens as $i): ?>
        <tr>
          <td><span class="font-mono text-xs text-ink-muted"><?= e($i['codigo']) ?></span> <?= e($i['descricao']) ?></td>
          <td class="text-right tnum"><?= e(qty($i['quantidade'])) ?></td>
          <td class="text-right">
            <?php if ($i['op']): ?>
              <a class="link" href="<?= e(url('/producao/ordens/' . (int) $i['op']['id'])) ?>">Já tem a OP <?= (int) $i['op']['numero'] ?> (<?= e(Ordens::STATUS[$i['op']['status']][0]) ?>)</a>
            <?php else: ?>
              <a class="btn-primary btn-sm" href="<?= e(url('/producao/ordens/nova', ['venda_id' => (int) $venda['id'], 'item_id' => (int) $i['id']])) ?>">Abrir OP</a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</div>
