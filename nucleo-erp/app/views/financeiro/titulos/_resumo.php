<?php
/**
 * Números do topo da lista e, em contas a pagar, o cartão do financiamento.
 * @var array<string,mixed> $resumo @var bool $receber @var string $base
 */
$fin = $resumo['financiamento'];
?>
<div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
  <a class="stat hover:border-brand-300" href="<?= e(url($base)) ?>">
    <div class="stat-label"><?= icon('clock', 'h-4 w-4') ?>Em aberto</div>
    <div class="stat-value"><?= e(money($resumo['aberto'])) ?></div>
    <div class="stat-foot"><?= e(plural($resumo['qtd'], 'título', 'títulos')) ?></div>
  </a>
  <a class="stat hover:border-brand-300" href="<?= e(url($base . '?situacao=vencidos')) ?>">
    <div class="stat-label"><?= icon('alert', 'h-4 w-4') ?>Vencido</div>
    <div class="stat-value <?= $resumo['vencido'] > 0 ? 'text-bad' : '' ?>"><?= e(money($resumo['vencido'])) ?></div>
    <div class="stat-foot">
      <?php if ($resumo['qtd_vencido'] > 0): ?><?= e(plural($resumo['qtd_vencido'], 'título', 'títulos')) ?> · mais antigo de <?= e(d($resumo['mais_antigo'])) ?>
      <?php else: ?><?= $receber ? 'Nenhum cliente em atraso' : 'Nenhuma conta atrasada' ?><?php endif; ?>
    </div>
  </a>
  <a class="stat hover:border-brand-300" href="<?= e(url($base . '?situacao=proximos')) ?>">
    <div class="stat-label"><?= icon('calendar', 'h-4 w-4') ?>Próximos 7 dias</div>
    <div class="stat-value"><?= e(money($resumo['proximos'])) ?></div>
    <div class="stat-foot"><?= e(plural($resumo['qtd_proximos'], 'título', 'títulos')) ?> a <?= $receber ? 'receber' : 'pagar' ?></div>
  </a>
  <a class="stat hover:border-brand-300" href="<?= e(url($base . '?situacao=liquidados&data=pagamento&de=' . date('Y-m-01'))) ?>">
    <div class="stat-label"><?= icon('check-circle', 'h-4 w-4') ?><?= $receber ? 'Recebido no mês' : 'Pago no mês' ?></div>
    <div class="stat-value text-good"><?= e(money($resumo['mes'])) ?></div>
    <div class="stat-foot"><?= e(plural($resumo['qtd_mes'], 'título', 'títulos')) ?> em <?= e(mes_nome((int) date('n'))) ?></div>
  </a>
</div>

<?php if ($fin): ?>
  <section class="card mb-4 border-l-4 border-l-warn" aria-label="Financiamentos">
    <div class="flex flex-wrap items-center gap-x-8 gap-y-3 p-4">
      <div class="min-w-[200px]">
        <div class="flex items-center gap-1.5 text-sm font-semibold text-ink"><?= icon('bank', 'h-4 w-4') ?>Financiamento de máquinas</div>
        <div class="text-xs text-ink-muted">Amortização (empréstimos) + juros, parcela a parcela</div>
      </div>
      <div>
        <div class="text-xs text-ink-muted">Próxima parcela · <?= e(d($fin['proximo_vencimento'])) ?></div>
        <div class="text-lg font-semibold tnum"><?= e(money($fin['proximo_valor'])) ?></div>
        <div class="text-xs text-ink-soft tnum">amortização <?= e(money($fin['proximo_amortizacao'])) ?> + juros <?= e(money($fin['proximo_juros'])) ?></div>
      </div>
      <div>
        <div class="text-xs text-ink-muted">Saldo devedor lançado</div>
        <div class="text-lg font-semibold tnum"><?= e(money($fin['saldo_devedor'])) ?></div>
        <div class="text-xs text-ink-soft"><?= e(plural($fin['parcelas'], 'parcela de amortização', 'parcelas de amortização')) ?> em aberto</div>
      </div>
      <?php if ($fin['vencido'] > 0): ?>
        <div><div class="text-xs text-ink-muted">Em atraso</div><div class="text-lg font-semibold text-bad tnum"><?= e(money($fin['vencido'])) ?></div></div>
      <?php endif; ?>
      <a class="btn-secondary btn-sm ml-auto" href="<?= e(url($base . '?financiamentos=1')) ?>">Ver parcelas<?= icon('arrow-right', 'h-4 w-4') ?></a>
    </div>
  </section>
<?php endif; ?>
