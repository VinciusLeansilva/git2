<?php
/**
 * Baixas do título, com estorno (justificativa obrigatória).
 * @var list<array<string,mixed>> $baixas @var bool $receber
 */
use Erp\Support\Dec;

$podeEstornar = can('financeiro.estornar');
?>
<?php if (!$baixas): ?>
  <p class="p-6 text-center text-sm text-ink-muted">Nenhum <?= $receber ? 'recebimento' : 'pagamento' ?> registrado ainda. Use o botão “<?= $receber ? 'Receber' : 'Pagar' ?>” para baixar total ou parcialmente.</p>
<?php else: ?>
  <div class="table-wrap">
    <table class="table table-compact">
      <thead><tr><th>Data</th><th>Conta / forma</th><th class="text-right">Valor</th><th class="text-right">Acréscimos / descontos</th><th class="text-right"><?= $receber ? 'Entrou' : 'Saiu' ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($baixas as $b):
          $est = (int) $b['estornada'] === 1;
          $ajustes = [];
          foreach (['juros' => 'juros', 'multa' => 'multa', 'desconto' => 'desc.', 'taxa' => 'taxa'] as $k => $rot) {
              if (Dec::cents((string) $b[$k]) !== 0) {
                  $ajustes[] = $rot . ' ' . money($b[$k]);
              }
          }
      ?>
        <tr class="<?= $est ? 'text-ink-faint' : '' ?>">
          <td class="whitespace-nowrap">
            <div class="tnum <?= $est ? 'line-through' : '' ?>"><?= e(d($b['data_pagamento'])) ?></div>
            <div class="text-xs text-ink-muted"><?= e($b['usuario'] ?? 'Sistema') ?><?= $b['lote'] ? ' · em lote' : '' ?><?= (int) $b['conciliado'] ? ' · conciliada' : '' ?></div>
          </td>
          <td><?= e($b['conta']) ?><div class="text-xs text-ink-muted"><?= e($b['forma'] ?? '—') ?><?= $b['observacao'] ? ' · ' . e($b['observacao']) : '' ?></div></td>
          <td class="whitespace-nowrap text-right tnum <?= $est ? 'line-through' : '' ?>"><?= e(money($b['valor'])) ?></td>
          <td class="text-right text-xs text-ink-soft"><?= e(implode(' · ', $ajustes) ?: '—') ?></td>
          <td class="whitespace-nowrap text-right tnum font-medium <?= $est ? 'line-through' : '' ?>"><?= e(money($b['valor_movimentado'])) ?></td>
          <td class="whitespace-nowrap text-right">
            <?php if ($est): ?>
              <span class="badge badge-gray" title="<?= e((string) $b['estorno_obs']) ?>">Estornada <?= e(d($b['estorno_data'])) ?></span>
            <?php elseif ($podeEstornar && !(int) $b['conciliado']): ?>
              <form method="post" action="<?= e(url('/financeiro/baixas/' . (int) $b['id'] . '/estornar')) ?>" data-motivo="Estornar a baixa de <?= e(money($b['valor'])) ?>" data-confirm-text="O valor volta para o saldo do título e sai do saldo da conta."><?= csrf_field() ?>
                <button class="btn-ghost btn-xs"><?= icon('reply', 'h-3.5 w-3.5') ?>Estornar</button>
              </form>
            <?php elseif ((int) $b['conciliado']): ?>
              <span class="text-xs text-ink-muted" data-tip="Desfaça a conciliação antes de estornar">Conciliada</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
