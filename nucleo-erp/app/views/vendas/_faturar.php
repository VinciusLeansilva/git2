<?php
/**
 * Diálogo de faturamento da venda.
 * @var array<string,mixed> $v
 * @var list<array<string,mixed>> $formas
 * @var list<array<string,mixed>> $plano sugestão (marcos do cronograma ou forma habitual do cliente)
 */
use Erp\Support\Dec;

$formaOpts = static function (?int $sel) use ($formas): string {
    $h = '<option value="">Escolha…</option>';
    foreach ($formas as $f) {
        $h .= sprintf('<option value="%d" data-tipo="%s" data-parcelas="%d" data-imediata="%d"%s>%s</option>', (int) $f['id'], e($f['tipo']), (int) $f['parcelas_max'],
            (int) $f['liquidacao_imediata'], $sel === (int) $f['id'] ? ' selected' : '', e($f['nome']));
    }
    return $h;
};
$linha = static function (array $p) use ($formaOpts): string {
    ob_start(); ?>
  <tr class="align-top" data-pag>
    <td class="min-w-[160px]"><select class="select input-sm" data-g="forma_pagamento_id" aria-label="Forma de pagamento"><?= $formaOpts($p['forma_pagamento_id'] !== null ? (int) $p['forma_pagamento_id'] : null) ?></select>
      <?php if (!empty($p['descricao'])): ?><p class="help"><?= e($p['descricao']) ?></p><?php endif; ?></td>
    <td class="w-36"><input class="input input-sm input-num" data-g="valor" data-mask="money" value="<?= e((string) $p['valor']) ?>" aria-label="Valor"></td>
    <td class="w-24"><select class="select input-sm" data-g="parcelas" aria-label="Parcelas"><option value="1">1x</option></select></td>
    <td class="w-40"><input type="date" class="input input-sm" data-g="vencimento" value="<?= e((string) $p['vencimento']) ?>" aria-label="Vencimento"></td>
    <td class="w-10 text-right"><button type="button" class="btn-icon btn-sm hover:text-bad" data-pag-remover title="Remover pagamento"><?= icon('x', 'h-4 w-4') ?></button></td>
  </tr>
<?php return (string) ob_get_clean();
};
$total = Dec::cents((string) $v['total']);
?>
<dialog id="faturar-dialog" class="modal modal-lg" aria-labelledby="faturar-title">
  <form method="post" action="<?= e(url('/vendas/' . (int) $v['id'] . '/faturar')) ?>" data-faturar data-total="<?= $total ?>" novalidate>
    <?= csrf_field() ?>
    <div class="modal-header">
      <div>
        <h2 class="modal-title" id="faturar-title">Faturar venda nº <?= e((string) $v['numero']) ?> · <?= e(money($total)) ?></h2>
        <p class="mt-1 text-sm text-ink-muted">Gera os títulos a receber, baixa o estoque e lança receita e custos no resultado. Depois, emita a NF-e.</p>
      </div>
      <button type="button" class="btn-icon btn-sm" data-dialog-close aria-label="Fechar"><?= icon('x', 'h-4 w-4') ?></button>
    </div>
    <div class="modal-body space-y-4">
      <div class="table-wrap rounded-lg border border-line">
        <table class="table table-compact min-w-[620px]">
          <thead><tr><th>Forma</th><th class="text-right">Valor</th><th>Parcelas</th><th>Vencimento</th><th><span class="sr-only">Remover</span></th></tr></thead>
          <tbody data-pags><?php foreach ($plano as $p) { echo $linha($p); } ?></tbody>
        </table>
      </div>
      <template data-pag-tpl><?= $linha(['forma_pagamento_id' => null, 'valor' => '', 'vencimento' => '', 'descricao' => '']) ?></template>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <button type="button" class="btn-ghost btn-sm" data-pag-add><?= icon('plus', 'h-4 w-4') ?>Adicionar forma</button>
        <p class="text-sm tnum" data-pag-soma aria-live="polite"></p>
      </div>
      <div class="grid gap-4 sm:grid-cols-2">
        <div data-dinheiro hidden>
          <label class="label" for="fat-recebido">Recebido em dinheiro</label>
          <input class="input input-num" id="fat-recebido" data-mask="money" placeholder="0,00">
          <p class="help tnum" data-troco></p>
          <input type="hidden" name="troco" value="0">
        </div>
        <div>
          <label class="label" for="fat-data">Data do faturamento</label>
          <input type="date" class="input" id="fat-data" name="data" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>">
        </div>
      </div>
      <p class="field-error" data-err-for="geral" role="alert" hidden></p>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn-secondary" data-dialog-close>Voltar</button>
      <button type="submit" class="btn-primary" data-faturar-ok><?= icon('receipt', 'h-4 w-4') ?>Faturar <?= e(money($total)) ?></button>
    </div>
  </form>
</dialog>
