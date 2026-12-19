<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Dfc;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$num = static fn (int $v): string => Dec::format($v, 2, 2);
$rotPer = static function (array $x, string $agrupar): string {
    return match ($agrupar) {
        'dia' => date('d/m', (int) strtotime($x['inicio'])),
        'semana' => date('d/m', (int) strtotime($x['inicio'])) . '–' . date('d/m', (int) strtotime($x['fim'])),
        default => competencia($x['inicio']),
    };
};
$acoes = '<a class="btn-secondary" href="' . e(url('/controladoria/dfc/exportar.csv') . qs()) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>'
    . '<button type="button" class="btn-secondary" data-print>' . icon('printer', 'h-4 w-4') . 'Imprimir</button>';
$base = ['empresa' => $esc['empresa_id'] ?: null];
?>
<?php $this->insert('components/page-header', [
    'title' => 'Fluxo de caixa (DFC)',
    'desc' => $aba === 'realizado' ? 'Realizado pelo método direto: recebimentos e pagamentos efetivos, por atividade.' : 'Projetado: saldo de hoje + títulos em aberto pelo vencimento + recorrências ainda não geradas.',
    'crumbs' => [['Controladoria'], ['Fluxo de caixa']],
    'actions' => $acoes,
]) ?>

<div class="tabs mb-4 no-print" role="tablist">
  <a class="tab <?= $aba === 'realizado' ? 'tab-active' : '' ?>" role="tab" aria-selected="<?= $aba === 'realizado' ? 'true' : 'false' ?>" href="<?= e(url('/controladoria/dfc', $base)) ?>">Realizado</a>
  <a class="tab <?= $aba === 'projetado' ? 'tab-active' : '' ?>" role="tab" aria-selected="<?= $aba === 'projetado' ? 'true' : 'false' ?>" href="<?= e(url('/controladoria/dfc', $base + ['aba' => 'projetado'])) ?>">Projetado</a>
</div>

<div class="card mb-6 no-print">
  <form method="get" class="flex flex-wrap items-end gap-3 p-4" data-autosubmit aria-label="Filtros do fluxo de caixa">
    <input type="hidden" name="aba" value="<?= e($aba) ?>">
    <?php if ($aba === 'realizado'): ?>
      <?php $this->insert('controladoria/_filtros-periodo', ['per' => $per]) ?>
    <?php else: ?>
      <div>
        <label class="label" for="f-horizonte">Horizonte</label>
        <select class="select" id="f-horizonte" name="horizonte"><?= options($horizontes, (string) $horizonte) ?></select>
      </div>
      <div>
        <label class="label" for="f-vencidos">Títulos vencidos</label>
        <select class="select" id="f-vencidos" name="vencidos"><?= options(['1' => 'Considerar hoje', '0' => 'Desconsiderar'], $vencidos ? '1' : '0') ?></select>
      </div>
    <?php endif; ?>
    <div>
      <span class="label" id="lbl-agrupar">Agrupar por</span>
      <div class="segmented" role="radiogroup" aria-labelledby="lbl-agrupar">
        <?php foreach (Dfc::AGRUPAMENTOS as $k => $rot): ?>
          <label><input type="radio" class="sr-only" name="agrupar" value="<?= e($k) ?>"<?= $agrupar === $k ? ' checked' : '' ?>><?= e($rot) ?></label>
        <?php endforeach; ?>
      </div>
    </div>
    <?php if (count($empresas) > 1): ?>
      <div>
        <label class="label" for="f-empresa">Empresa/filial</label>
        <select class="select" id="f-empresa" name="empresa">
          <option value="">Consolidado</option>
          <?php foreach ($empresas as $em): ?><option value="<?= (int) $em['id'] ?>"<?= (int) $em['id'] === $esc['empresa_id'] ? ' selected' : '' ?>><?= e($em['nome']) ?></option><?php endforeach; ?>
        </select>
      </div>
    <?php endif; ?>
    <noscript><button class="btn-secondary">Aplicar</button></noscript>
  </form>
</div>

<?php if ($aviso): ?>
  <div class="alert alert-info mb-4 no-print" role="status"><?= icon('info') ?><div><?= e($aviso) ?></div></div>
<?php endif; ?>

<?php if ($aba === 'realizado'): ?>
  <?php
  $periodos = $r['periodos'];
  $temAjuste = $r['ajuste'] !== 0;
  $movimento = $r['entradas'] !== 0 || $r['saidas'] !== 0;
  ?>
  <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
    <div class="stat"><div class="stat-label">Saldo inicial</div><div class="stat-value tnum <?= $r['saldo_inicial'] < 0 ? 'text-bad' : '' ?>"><?= e(money($r['saldo_inicial'])) ?></div><div class="stat-foot">em <?= e(d(date('Y-m-d', (int) strtotime($r['de'] . ' -1 day')))) ?></div></div>
    <div class="stat"><div class="stat-label">Entradas</div><div class="stat-value tnum"><?= e(money($r['entradas'])) ?></div><div class="stat-foot">recebimentos no período</div></div>
    <div class="stat"><div class="stat-label">Saídas</div><div class="stat-value tnum"><?= e(money($r['saidas'])) ?></div><div class="stat-foot">pagamentos no período</div></div>
    <div class="stat"><div class="stat-label">Saldo final</div><div class="stat-value tnum <?= $r['saldo_final'] < 0 ? 'text-bad' : '' ?>"><?= e(money($r['saldo_final'])) ?></div>
      <div class="stat-foot">geração de <?= money_signed($r['geracao']) ?><?php if ($r['menor'] && $r['menor']['saldo'] < 0): ?><span class="ml-auto text-bad">ficou negativo</span><?php endif; ?></div></div>
  </div>

  <?php if (count($periodos) > 1): ?>
    <div class="card mb-6">
      <div class="card-header"><h2 class="card-title">Saldo de caixa no fim de cada período</h2></div>
      <div class="card-body">
        <?php $this->insert('controladoria/_saldo-chart', ['caption' => 'Saldo de caixa realizado por período', 'data' => array_map(static fn (array $x): array => [
            'label' => $rotPer($x, $agrupar), 'value' => $x['saldo_final'], 'tip' => $rotPer($x, $agrupar) . ': saldo ' . money($x['saldo_final']) . ($x['saldo_final'] < 0 ? ' (negativo)' : '') . ' · geração ' . money($x['geracao']),
        ], $periodos)]) ?>
      </div>
    </div>
  <?php endif; ?>

  <div class="card">
    <?php if (!$movimento): ?>
      <?php $this->insert('components/empty', ['icon' => 'arrows', 'title' => 'Nenhum recebimento ou pagamento no período', 'text' => 'Baixas de títulos aparecem aqui pela data do pagamento. Escolha outro período ou veja a aba Projetado.']) ?>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table table-compact" data-dre>
          <thead>
            <tr>
              <th class="sticky left-0 z-[2] min-w-[260px] bg-canvas">Atividade / conta</th>
              <?php foreach ($periodos as $x): ?><th class="num"><?= e($rotPer($x, $agrupar)) ?></th><?php endforeach; ?>
              <th class="num">Total</th>
            </tr>
          </thead>
          <tbody>
            <tr class="bg-canvas/70 font-medium">
              <td class="sticky left-0 z-[1] bg-canvas">Saldo inicial</td>
              <?php foreach ($periodos as $x): ?><td class="num whitespace-nowrap <?= $x['saldo_inicial'] < 0 ? 'money-neg' : '' ?>"><?= e($num($x['saldo_inicial'])) ?></td><?php endforeach; ?>
              <td class="num whitespace-nowrap"><?= e($num($r['saldo_inicial'])) ?></td>
            </tr>
            <?php foreach ($r['grupos'] as $gk => $g): ?>
              <tr>
                <td class="sticky left-0 z-[1] bg-surface">
                  <?php if ($g['contas']): ?>
                    <button type="button" class="inline-flex items-center gap-1.5 font-medium text-ink hover:text-brand-700" data-dre-toggle="dfc-<?= e(strtolower($gk)) ?>" aria-expanded="false"><span class="dre-chevron transition-transform"><?= icon('chevron-right', 'h-3.5 w-3.5') ?></span><?= e($g['rotulo']) ?></button>
                  <?php else: ?><span class="pl-5 text-ink-soft"><?= e($g['rotulo']) ?></span><?php endif; ?>
                </td>
                <?php foreach ($periodos as $x): $v = $g['periodos'][$x['chave']]; ?><td class="num whitespace-nowrap <?= $v < 0 ? 'money-neg' : '' ?>"><?= e($num($v)) ?></td><?php endforeach; ?>
                <td class="num whitespace-nowrap font-semibold <?= $g['total'] < 0 ? 'money-neg' : '' ?>"><?= e($num($g['total'])) ?></td>
              </tr>
              <?php foreach ($g['contas'] as $c): ?>
                <tr class="text-[13px]" data-dre-pai="dfc-<?= e(strtolower($gk)) ?>" hidden>
                  <td class="sticky left-0 z-[1] bg-surface pl-10"><span class="font-mono text-xs text-ink-muted"><?= e($c['codigo']) ?></span> <?= e($c['nome']) ?></td>
                  <?php foreach ($periodos as $x): $v = $c['periodos'][$x['chave']]; ?><td class="num whitespace-nowrap <?= $v === 0 ? 'text-ink-faint' : '' ?>"><?= e($num($v)) ?></td><?php endforeach; ?>
                  <td class="num whitespace-nowrap"><?= e($num($c['total'])) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
            <tr class="font-semibold text-ink">
              <td class="sticky left-0 z-[1] bg-surface">Geração de caixa do período</td>
              <?php foreach ($periodos as $x): ?><td class="num whitespace-nowrap <?= $x['geracao'] < 0 ? 'money-neg' : '' ?>"><?= e($num($x['geracao'])) ?></td><?php endforeach; ?>
              <td class="num whitespace-nowrap <?= $r['geracao'] < 0 ? 'money-neg' : '' ?>"><?= e($num($r['geracao'])) ?></td>
            </tr>
            <?php if ($temAjuste): ?>
              <tr class="text-ink-muted">
                <td class="sticky left-0 z-[1] bg-surface" data-tip="Saldo de abertura de contas cadastradas no período ou movimentos anteriores à data de saldo inicial da conta.">Ajustes de saldo inicial de contas</td>
                <?php foreach ($periodos as $x): ?><td class="num whitespace-nowrap"><?= e($num($x['ajuste'])) ?></td><?php endforeach; ?>
                <td class="num whitespace-nowrap"><?= e($num($r['ajuste'])) ?></td>
              </tr>
            <?php endif; ?>
            <tr class="bg-canvas/70 font-semibold text-ink">
              <td class="sticky left-0 z-[1] bg-canvas">Saldo final</td>
              <?php foreach ($periodos as $x): ?><td class="num whitespace-nowrap <?= $x['saldo_final'] < 0 ? 'money-neg' : '' ?>"><?= e($num($x['saldo_final'])) ?><?= $x['saldo_final'] < 0 ? ' <span class="sr-only">(negativo)</span>' : '' ?></td><?php endforeach; ?>
              <td class="num whitespace-nowrap <?= $r['saldo_final'] < 0 ? 'money-neg' : '' ?>"><?= e($num($r['saldo_final'])) ?></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="border-t border-line px-5 py-3 text-xs text-ink-muted">Valores em R$. Transferências entre contas da própria empresa não aparecem (não alteram o caixa total). Clique numa atividade para ver as contas.</p>
    <?php endif; ?>
  </div>

<?php else: ?>
  <?php $neg = $p['primeiro_negativo']; ?>
  <?php if ($neg): ?>
    <div class="alert alert-error mb-4" role="alert"><?= icon('alert') ?>
      <div>
        <p class="font-semibold">O caixa fica negativo em <?= e(d($neg['data'])) ?> (<?= e(money($neg['saldo'])) ?>).</p>
        <p>O menor saldo previsto é <?= e(money($p['menor']['saldo'])) ?> em <?= e(d($p['menor']['data'])) ?>. Antecipe recebimentos, renegocie vencimentos ou programe capital de giro antes dessa data.</p>
        <p class="mt-1 flex flex-wrap gap-3">
          <?php if (can('financeiro.ver')): ?><a class="link" href="<?= e(url('/financeiro/pagar')) ?>">Ver contas a pagar</a><a class="link" href="<?= e(url('/financeiro/receber?situacao=vencidos')) ?>">Cobrar recebíveis vencidos</a><?php endif; ?>
        </p>
      </div>
    </div>
  <?php else: ?>
    <div class="alert alert-success mb-4" role="status"><?= icon('check-circle') ?><div>O saldo previsto fica positivo durante todo o horizonte de <?= (int) $p['dias'] ?> dias. Menor saldo: <?= e(money($p['menor']['saldo'])) ?> em <?= e(d($p['menor']['data'])) ?>.</div></div>
  <?php endif; ?>

  <div class="mb-6 grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-5">
    <div class="stat"><div class="stat-label">Saldo hoje</div><div class="stat-value tnum whitespace-nowrap text-lg sm:text-xl <?= $p['saldo_atual'] < 0 ? 'text-bad' : '' ?>"><?= e(money($p['saldo_atual'])) ?></div><div class="stat-foot">contas bancárias e caixas</div></div>
    <div class="stat"><div class="stat-label">Entradas previstas</div><div class="stat-value tnum whitespace-nowrap text-lg sm:text-xl"><?= e(money($p['entradas'])) ?></div><div class="stat-foot">a receber + recorrências</div></div>
    <div class="stat"><div class="stat-label">Saídas previstas</div><div class="stat-value tnum whitespace-nowrap text-lg sm:text-xl"><?= e(money($p['saidas'])) ?></div><div class="stat-foot">a pagar + recorrências</div></div>
    <div class="stat"><div class="stat-label">Saldo em <?= e(d($p['fim'])) ?></div><div class="stat-value tnum whitespace-nowrap text-lg sm:text-xl <?= $p['saldo_final'] < 0 ? 'text-bad' : '' ?>"><?= e(money($p['saldo_final'])) ?></div><div class="stat-foot">fim do horizonte</div></div>
    <div class="stat col-span-2 sm:col-span-1"><div class="stat-label">Vencidos em aberto</div><div class="stat-value tnum whitespace-nowrap text-lg sm:text-xl text-base"><?= e(money($p['vencidos']['receber'])) ?> <span class="text-xs font-normal text-ink-muted">a receber</span></div>
      <div class="stat-foot"><?= e(money($p['vencidos']['pagar'])) ?> a pagar · <?= $p['incluir_vencidos'] ? 'considerados hoje' : 'fora da projeção' ?></div></div>
  </div>

  <div class="card mb-6">
    <div class="card-header"><h2 class="card-title">Saldo previsto no fim de cada período</h2><span class="card-subtitle">Barras vermelhas = saldo negativo</span></div>
    <div class="card-body">
      <?php $this->insert('controladoria/_saldo-chart', ['caption' => 'Saldo de caixa projetado por período', 'data' => array_map(static fn (array $x): array => [
          'label' => $rotPer($x, $agrupar), 'value' => $x['saldo_final'],
          'tip' => $rotPer($x, $agrupar) . ': saldo ' . money($x['saldo_final']) . ($x['saldo_final'] < 0 ? ' (negativo)' : '') . ' · entradas ' . money($x['entradas']) . ' · saídas ' . money($x['saidas']),
      ], $p['periodos'])]) ?>
    </div>
  </div>

  <div class="card">
    <div class="table-wrap">
      <table class="table table-compact">
        <thead>
          <tr>
            <th>Período</th>
            <th class="num">Saldo inicial</th>
            <?php foreach (Dfc::GRUPOS as $gk => $rot): ?><th class="num" data-tip="<?= e($rot) ?>: entradas − saídas"><?= e(['OPERACIONAL' => 'Operacional', 'INVESTIMENTO' => 'Investimento', 'FINANCIAMENTO' => 'Financiamento'][$gk]) ?></th><?php endforeach; ?>
            <th class="num">Entradas</th>
            <th class="num">Saídas</th>
            <th class="num">Saldo final</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($p['periodos'] as $x): ?>
          <tr class="<?= $x['negativo'] ? 'bg-bad-soft/60' : '' ?>">
            <td class="whitespace-nowrap">
              <?= e($x['inicio'] === $x['fim'] ? d($x['inicio']) : d($x['inicio']) . ' a ' . d($x['fim'])) ?>
              <?php if ($neg && $neg['data'] >= $x['inicio'] && $neg['data'] <= $x['fim']): ?><span class="badge badge-red ml-1"><?= icon('alert', 'h-3 w-3') ?>Fica negativo em <?= e(date('d/m', (int) strtotime($neg['data']))) ?></span>
              <?php elseif ($x['negativo']): ?><span class="badge badge-red ml-1">Saldo negativo</span><?php endif; ?>
            </td>
            <td class="num whitespace-nowrap <?= $x['saldo_inicial'] < 0 ? 'money-neg' : '' ?>"><?= e($num($x['saldo_inicial'])) ?></td>
            <?php foreach (array_keys(Dfc::GRUPOS) as $gk): $gv = $x['grupos'][$gk]['entradas'] - $x['grupos'][$gk]['saidas']; ?>
              <td class="num whitespace-nowrap <?= $gv < 0 ? 'money-neg' : ($gv === 0 ? 'text-ink-faint' : '') ?>" data-tip="Entradas <?= e(money($x['grupos'][$gk]['entradas'])) ?> · saídas <?= e(money($x['grupos'][$gk]['saidas'])) ?>"><?= e($num($gv)) ?></td>
            <?php endforeach; ?>
            <td class="num whitespace-nowrap"><?= e($num($x['entradas'])) ?></td>
            <td class="num whitespace-nowrap"><?= e($num($x['saidas'])) ?></td>
            <td class="num whitespace-nowrap font-semibold <?= $x['saldo_final'] < 0 ? 'money-neg' : '' ?>"><?= e($num($x['saldo_final'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <td>Horizonte de <?= (int) $p['dias'] ?> dias</td>
            <td class="num"><?= e($num($p['saldo_atual'])) ?></td>
            <td colspan="3"></td>
            <td class="num"><?= e($num($p['entradas'])) ?></td>
            <td class="num"><?= e($num($p['saidas'])) ?></td>
            <td class="num <?= $p['saldo_final'] < 0 ? 'money-neg' : '' ?>"><?= e($num($p['saldo_final'])) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
    <p class="border-t border-line px-5 py-3 text-xs text-ink-muted">Valores em R$. <?= (int) $p['recorrencias'] > 0 ? e(plural((int) $p['recorrencias'], 'ocorrência', 'ocorrências')) . ' de despesas/receitas recorrentes ainda não geradas entram pelo vencimento previsto.' : 'Nenhuma recorrência pendente de geração no horizonte.' ?></p>
  </div>
<?php endif; ?>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/controladoria.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
