<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Fmt;
use Erp\Domain\Producao\Ordens;

$this->layout('layouts/app', ['title' => $title]);
?>
<div class="no-print mb-4 flex flex-wrap items-center justify-between gap-2">
  <a class="btn-ghost" href="<?= e(url('/producao/ordens/' . (int) $o['id'])) ?>"><?= icon('arrow-left', 'h-4 w-4') ?>Voltar à OP</a>
  <button type="button" class="btn-primary" data-print><?= icon('printer', 'h-4 w-4') ?>Imprimir</button>
</div>
<article class="print-sheet card">
  <header class="flex items-start justify-between gap-4 border-b-2 border-black pb-3">
    <div>
      <div class="text-[11px] uppercase tracking-wide">Ficha de processo · <?= e(empresa_atual()['nome'] ?? 'TechMold\'s') ?></div>
      <h1 class="text-2xl font-bold">OP <?= (int) $o['numero'] ?></h1>
      <div class="text-sm font-medium"><?= e($o['descricao']) ?></div>
    </div>
    <div class="text-center">
      <img src="<?= e($qr) ?>" alt="QR code para apontar horas na OP <?= (int) $o['numero'] ?>" class="h-28 w-28">
      <div class="text-[10px]">Aponte lendo o código</div>
    </div>
  </header>
  <dl class="mt-3 grid grid-cols-2 gap-x-6 gap-y-1 text-[12px] sm:grid-cols-4">
    <div><dt class="text-[10px] uppercase text-gray-600">Cliente</dt><dd class="font-medium"><?= e($o['cliente_nome'] ?: 'Produção interna') ?></dd></div>
    <div><dt class="text-[10px] uppercase text-gray-600">Pedido</dt><dd class="font-medium"><?= $o['venda_numero'] ? (int) $o['venda_numero'] : '—' ?></dd></div>
    <div><dt class="text-[10px] uppercase text-gray-600">Quantidade</dt><dd class="font-medium"><?= e(qty($o['quantidade'])) ?></dd></div>
    <div><dt class="text-[10px] uppercase text-gray-600">Prioridade</dt><dd class="font-medium"><?= e(Ordens::PRIORIDADES[$o['prioridade']]) ?></dd></div>
    <div><dt class="text-[10px] uppercase text-gray-600">Abertura</dt><dd class="font-medium"><?= e(d($o['data_abertura'])) ?></dd></div>
    <div><dt class="text-[10px] uppercase text-gray-600">Prazo de entrega</dt><dd class="font-medium"><?= $o['prazo_entrega'] ? e(d($o['prazo_entrega'])) : '—' ?></dd></div>
    <div><dt class="text-[10px] uppercase text-gray-600">Responsável</dt><dd class="font-medium"><?= e($o['responsavel_nome'] ?: '—') ?></dd></div>
    <div><dt class="text-[10px] uppercase text-gray-600">Situação</dt><dd class="font-medium"><?= e(Ordens::STATUS[$o['status']][0]) ?></dd></div>
  </dl>

  <h2 class="mt-4 border-b border-black text-sm font-bold uppercase">Etapas</h2>
  <table class="mt-1 w-full border-collapse text-[11px]">
    <thead><tr class="border-b border-black text-left"><th class="py-1 pr-2">#</th><th class="pr-2">Operação</th><th class="pr-2">Máquina / posto</th><th class="pr-2">Programado</th><th class="pr-2 text-right">Previsto</th><th class="pr-2">Operador</th><th class="pr-2">Início</th><th class="pr-2">Fim</th><th>Visto</th></tr></thead>
    <tbody>
    <?php foreach ($etapas as $e): ?>
      <tr class="border-b border-gray-400 align-top">
        <td class="py-2 pr-2 tnum"><?= (int) $e['sequencia'] ?></td><td class="pr-2 font-medium"><?= e($e['operacao']) ?></td>
        <td class="pr-2"><?= e($e['recurso_codigo'] ?? '—') ?></td>
        <td class="pr-2 tnum"><?= $e['inicio_prog'] ? e(d($e['inicio_prog'])) . ' a ' . e(d($e['fim_prog'])) : '—' ?></td>
        <td class="pr-2 text-right tnum"><?= e(Fmt::horas((int) $e['minutos_previstos'])) ?></td>
        <td class="w-24 pr-2"><div class="h-5 border-b border-gray-500"></div></td><td class="w-16 pr-2"><div class="h-5 border-b border-gray-500"></div></td><td class="w-16 pr-2"><div class="h-5 border-b border-gray-500"></div></td>
        <td class="w-10"><div class="h-5 border-b border-gray-500"></div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <h2 class="mt-4 border-b border-black text-sm font-bold uppercase">Materiais previstos</h2>
  <?php if (!$materiais): ?><p class="py-2 text-[11px]">Sem materiais previstos.</p><?php else: ?>
    <table class="mt-1 w-full border-collapse text-[11px]"><thead><tr class="border-b border-black text-left"><th class="py-1">Código</th><th>Material</th><th class="text-right">Quantidade</th></tr></thead><tbody>
      <?php foreach ($materiais as $m): ?><tr class="border-b border-gray-400"><td class="py-1 font-mono"><?= e($m['codigo']) ?></td><td><?= e($m['nome']) ?></td><td class="text-right tnum"><?= e(qty($m['quantidade'])) ?> <?= e($m['unidade']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
  <?php if ($o['observacoes']): ?><h2 class="mt-4 border-b border-black text-sm font-bold uppercase">Observações</h2><p class="whitespace-pre-line py-1 text-[11px]"><?= e($o['observacoes']) ?></p><?php endif; ?>
  <footer class="mt-6 flex justify-between text-[10px] text-gray-600"><span>Impresso em <?= e(date('d/m/Y H:i')) ?></span><span class="break-all"><?= e($urlQr) ?></span></footer>
</article>
<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/producao.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
