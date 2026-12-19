<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\PlanoContas;
use Erp\Domain\Titulos;

$this->layout('layouts/app', ['title' => $title]);
$conta = $r['conta'];
$caixa = $f['regime'] === 'caixa';
$voltar = url('/controladoria/dre', ['periodo' => 'intervalo', 'de' => $f['de'], 'ate' => $f['ate'], 'regime' => $f['regime'],
    'empresa' => $esc['empresa_id'] ?: null, 'cc' => $esc['cc'] ?: null, 'unidade' => $esc['unidade_id'] ?: null]);
$link = static function (array $l) use ($podeTitulos): ?string {
    if (!$podeTitulos) {
        return null;
    }
    $alvo = $l['tipo'] !== 'PROVISAO' ? ($l['sinal'] === -1 && $l['estorno_de_id'] ? $l['estorno_de_id'] : $l['id']) : null;
    return $alvo !== null ? url('/financeiro/' . ($l['tipo'] === 'RECEBER' ? 'receber' : 'pagar') . '/' . $alvo) : null;
};
?>
<?php $this->insert('components/page-header', [
    'title' => $conta['codigo'] . ' ' . $conta['nome'],
    'desc' => sprintf('%s · %s a %s · regime de %s', PlanoContas::TIPOS[$conta['tipo']] ?? $conta['tipo'], d($f['de']), d($f['ate']), $caixa ? 'caixa' : 'competência'),
    'crumbs' => [['Controladoria'], ['DRE gerencial', $voltar], ['Lançamentos']],
    'actions' => '<a class="btn-secondary" href="' . e($voltar) . '">' . icon('arrow-left', 'h-4 w-4') . 'Voltar à DRE</a>',
]) ?>

<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="stat">
    <div class="stat-label">Valor na DRE</div>
    <div class="stat-value tnum <?= $r['total'] < 0 ? 'text-bad' : '' ?>"><?= e(money($r['total'])) ?></div>
    <div class="stat-foot">Soma exata das linhas abaixo (receitas +, custos e despesas −)</div>
  </div>
  <div class="stat">
    <div class="stat-label"><?= $caixa ? 'Baixas e ajustes' : 'Lançamentos' ?></div>
    <div class="stat-value tnum"><?= number_format($lista['total'], 0, ',', '.') ?></div>
    <div class="stat-foot"><?= $caixa ? 'Pela data do pagamento/recebimento' : 'Pela data de competência' ?></div>
  </div>
  <div class="stat">
    <div class="stat-label">Filtro de centro de custo</div>
    <div class="stat-value text-base"><?= $esc['cc'] ? 'Um centro e seus subcentros' : 'Todos os centros visíveis' ?></div>
    <div class="stat-foot">Valores pela parte rateada a cada centro</div>
  </div>
</div>

<div class="card">
  <?php if (!$linhas): ?>
    <?php $this->insert('components/empty', ['icon' => 'search', 'title' => 'Nenhum lançamento nesta conta', 'text' => 'Não há valores desta conta no período e filtros escolhidos.',
        'action' => '<a class="btn-secondary" href="' . e($voltar) . '">Voltar à DRE</a>']) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead>
          <tr>
            <th><?= $caixa ? 'Pagamento' : 'Competência' ?></th>
            <th>Descrição</th>
            <th>Cliente/fornecedor</th>
            <th>Centro(s) de custo</th>
            <th>Origem</th>
            <th class="num">Valor</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($linhas as $l): $href = $link($l); $orig = $origens[$l['id']] ?? null; ?>
          <tr<?= $href ? ' class="row-link" data-href="' . e($href) . '"' : '' ?>>
            <td class="whitespace-nowrap"><?= e(d($l['data'])) ?></td>
            <td class="max-w-[360px]">
              <?php if ($href): ?><a class="font-medium text-ink hover:underline" href="<?= e($href) ?>"><?= e($l['descricao']) ?></a><?php else: ?><span class="font-medium text-ink"><?= e($l['descricao']) ?></span><?php endif; ?>
              <div class="flex flex-wrap gap-1.5 text-xs text-ink-muted">
                <span>#<?= (int) $l['id'] ?> · <?= e(Titulos::TIPOS[$l['tipo']] ?? $l['tipo']) ?></span>
                <?php if ($l['documento']): ?><span>· doc. <?= e($l['documento']) ?></span><?php endif; ?>
                <?php if ($l['sinal'] === -1): ?><span class="badge badge-orange">Estorno</span><?php endif; ?>
                <?php if ($l['liquidacao_id']): ?><span>· baixa #<?= (int) $l['liquidacao_id'] ?></span><?php endif; ?>
              </div>
            </td>
            <td class="text-sm"><?= e($l['parceiro'] ?? '—') ?></td>
            <td class="text-xs text-ink-soft"><?= e(implode(', ', $l['centros'])) ?></td>
            <td class="text-sm">
              <?php if ($orig && $orig['url']): ?><a class="link" href="<?= e(url($orig['url'])) ?>"><?= e($orig['rotulo']) ?></a>
              <?php elseif ($orig): ?><?= e($orig['rotulo']) ?>
              <?php else: ?><span class="text-ink-faint"><?= e(Titulos::origemRotulo($l['origem'])) ?></span><?php endif; ?>
            </td>
            <td class="num whitespace-nowrap font-medium <?= $l['valor'] < 0 ? 'money-neg' : '' ?>"><?= e(money($l['valor'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="5">Total da conta no período</td><td class="num whitespace-nowrap"><?= e(money($r['total'])) ?></td></tr></tfoot>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
