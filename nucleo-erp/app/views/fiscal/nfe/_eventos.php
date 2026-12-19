<?php
/** Eventos registrados na nota (cancelamento, cartas de correção). @var list<array<string,mixed>> $eventos */
$tipos = ['CANCELAMENTO' => 'Cancelamento', 'CARTA_CORRECAO' => 'Carta de correção'];
?>
<?php if (!$eventos): ?>
  <?php $this->insert('components/empty', ['icon' => 'flag', 'title' => 'Nenhum evento', 'text' => 'Cancelamento e cartas de correção aparecem aqui, com o protocolo da SEFAZ e o XML do evento.']) ?>
<?php else: ?>
  <div class="table-wrap">
    <table class="table table-compact">
      <thead><tr><th>Quando</th><th>Evento</th><th>Texto</th><th>SEFAZ</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($eventos as $ev): ?>
        <tr>
          <td class="whitespace-nowrap text-sm"><?= e(dt($ev['criado_em'])) ?><div class="text-xs text-ink-muted"><?= e($ev['usuario'] ?? 'Sistema') ?></div></td>
          <td class="whitespace-nowrap text-sm"><?= e($tipos[$ev['tipo']] ?? $ev['tipo']) ?><?= $ev['tipo'] === 'CARTA_CORRECAO' ? ' nº ' . (int) $ev['sequencia'] : '' ?></td>
          <td class="min-w-[240px] max-w-[420px] text-sm"><?= e($ev['texto']) ?></td>
          <td class="text-sm">
            <span class="badge <?= in_array((int) $ev['cstat'], [135, 136, 155], true) ? 'badge-green' : 'badge-red' ?> font-mono"><?= e((string) ($ev['cstat'] ?? '—')) ?></span>
            <div class="text-xs text-ink-muted"><?= e((string) $ev['motivo']) ?><?= $ev['protocolo'] ? ' · prot. ' . e($ev['protocolo']) : '' ?></div>
          </td>
          <td class="whitespace-nowrap text-right"><?php if ($ev['xml_arquivo']): ?><a class="btn-ghost btn-xs" href="<?= e(url('/fiscal/nfe/' . (int) $n['id'] . '/eventos/' . (int) $ev['id'] . '/xml')) ?>"><?= icon('download', 'h-3.5 w-3.5') ?>XML</a><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
