<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Dre;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$meses = $dre['meses'];
$multi = count($meses) > 1;
$temOrcado = $dre['orcado'] !== null;
$t = $dre['totais'];
$ta = $dre['anterior']['totais'];
$ind = $dre['indicadores'];
$num = static fn (?int $v): string => $v === null ? '—' : Dec::format($v, 2, 2);
$pctTxt = static fn (?int $v): string => $v === null ? '—' : Dec::format($v, 4, 1, 1) . '%';
$varCel = static function (?int $v): string {
    if ($v === null) {
        return '<span class="text-ink-faint">—</span>';
    }
    $cls = abs($v) < 500 ? 'delta-flat' : ($v > 0 ? 'delta-up' : 'delta-down');
    $seta = abs($v) < 500 ? '' : ($v > 0 ? '▲ ' : '▼ ');
    return '<span class="' . $cls . '">' . $seta . e(Dec::format(abs($v), 4, 1, 1)) . '%</span>';
};
$escopoQs = ['regime' => $f['regime'], 'empresa' => $esc['empresa_id'] ?: null, 'cc' => $esc['cc'] ?: null, 'unidade' => $esc['unidade_id'] ?: null];
$drill = static fn (int $conta, string $de, string $ate): string => url('/controladoria/dre/lancamentos', $escopoQs + ['conta' => $conta, 'periodo' => 'intervalo', 'de' => $de, 'ate' => $ate]);
$vazio = true;
foreach ($dre['linhas'] as $l) {
    if ($l['tipo'] === 'grupo' && ($l['valor'] !== 0 || $l['anterior'] !== 0)) {
        $vazio = false;
    }
}
$nomeEmpresa = 'Consolidado';
foreach ($empresas as $em) {
    if ((int) $em['id'] === $esc['empresa_id']) {
        $nomeEmpresa = $em['nome'];
    }
}
$acoes = '<a class="btn-secondary" href="' . e(url('/controladoria/dre/exportar.csv') . qs()) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>'
    . '<button type="button" class="btn-secondary" data-print>' . icon('printer', 'h-4 w-4') . 'Imprimir</button>';
$tile = static function (string $rot, int $valor, int $anterior, ?string $extra, string $tip) use ($varCel): string {
    $v = $anterior !== 0 ? Dec::mulDiv($valor - $anterior, 1_000_000, abs($anterior)) : null;
    return '<div class="stat"><div class="stat-label">' . e($rot) . ' <span class="text-ink-faint" data-tip="' . e($tip) . '" tabindex="0">' . icon('help', 'h-3.5 w-3.5') . '</span></div>'
        . '<div class="stat-value tnum ' . ($valor < 0 ? 'text-bad' : '') . '">' . e(money($valor)) . '</div>'
        . '<div class="stat-foot">' . $varCel($v) . '<span>vs. ' . e(money($anterior)) . '</span>' . ($extra !== null ? '<span class="ml-auto">' . e($extra) . '</span>' : '') . '</div></div>';
};
?>
<?php $this->insert('components/page-header', [
    'title' => 'DRE gerencial',
    'desc' => sprintf('%s · regime de %s · %s', $per['rotulo'], $f['regime'] === 'caixa' ? 'caixa' : 'competência', $nomeEmpresa),
    'crumbs' => [['Controladoria'], ['DRE gerencial']],
    'actions' => $acoes,
]) ?>

<div class="card mb-6 no-print">
  <form method="get" class="flex flex-wrap items-end gap-3 p-4" data-autosubmit aria-label="Filtros da DRE">
    <?php $this->insert('controladoria/_filtros-periodo', ['per' => $per]) ?>
    <div>
      <span class="label" id="lbl-regime">Regime</span>
      <div class="segmented" role="radiogroup" aria-labelledby="lbl-regime">
        <?php foreach (Dre::REGIMES as $k => $rot): ?>
          <label data-tip="<?= $k === 'caixa' ? 'Pela data do recebimento/pagamento. Provisões sem caixa (CPV, depreciação, requisições de material) não entram.' : 'Pelo fato gerador (data de competência).' ?>"><input type="radio" class="sr-only" name="regime" value="<?= e($k) ?>"<?= $f['regime'] === $k ? ' checked' : '' ?>><?= e($rot) ?></label>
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
    <div>
      <label class="label" for="f-cc">Centro de custo</label>
      <select class="select max-w-[260px]" id="f-cc" name="cc"><?= options($centros, $esc['cc'] ?: '', $restrito ? 'Todos os meus centros' : 'Todos') ?></select>
    </div>
    <?php if (count($unidades) > 1): ?>
      <div>
        <label class="label" for="f-unidade">Unidade</label>
        <select class="select" id="f-unidade" name="unidade">
          <option value="">Todas</option>
          <?php foreach ($unidades as $u): ?><option value="<?= (int) $u['id'] ?>"<?= (int) $u['id'] === $esc['unidade_id'] ? ' selected' : '' ?>><?= e($u['nome']) ?></option><?php endforeach; ?>
        </select>
      </div>
    <?php endif; ?>
    <div>
      <label class="label" for="f-comparar">Comparar com</label>
      <select class="select" id="f-comparar" name="comparar"><?= options(['anterior' => 'Período anterior', 'ano_anterior' => 'Mesmo período do ano anterior'], $f['comparar']) ?></select>
    </div>
    <noscript><button class="btn-secondary"><?= icon('filter', 'h-4 w-4') ?>Aplicar</button></noscript>
  </form>
</div>

<?php if ($per['aviso']): ?>
  <div class="alert alert-warning mb-4 no-print" role="status"><?= icon('alert') ?><div><?= e($per['aviso']) ?></div></div>
<?php endif; ?>
<?php if ($restrito): ?>
  <div class="alert alert-info mb-4" role="note"><?= icon('info') ?><div>Seu perfil vê só os centros de custo que você gerencia. Os valores abaixo consideram apenas esses centros.</div></div>
<?php endif; ?>

<div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?= $tile('Receita líquida', $t['receita_liquida'], $ta['receita_liquida'], null, 'Receita bruta menos impostos sobre vendas e devoluções.') ?>
  <?= $tile('Margem de contribuição', $t['margem_contribuicao'], $ta['margem_contribuicao'], $ind['margem_contribuicao_pct'] !== null ? $pctTxt($ind['margem_contribuicao_pct']) . ' da receita' : null, 'Receita líquida menos custos de produção, CPV e despesas variáveis: o que sobra para pagar a estrutura fixa.') ?>
  <?= $tile('EBITDA', $t['ebitda'], $ta['ebitda'], $ind['margem_ebitda'] !== null ? 'margem ' . $pctTxt($ind['margem_ebitda']) : null, 'Resultado operacional antes de depreciação, juros e impostos sobre o lucro: a geração de caixa da operação.') ?>
  <?= $tile('Lucro líquido', $t['lucro_liquido'], $ta['lucro_liquido'], $ind['margem_liquida'] !== null ? 'margem ' . $pctTxt($ind['margem_liquida']) : null, 'Resultado final depois de despesas financeiras e IR/CSLL.') ?>
</div>

<div class="card">
  <div class="card-header">
    <div>
      <h2 class="card-title">Demonstração do resultado</h2>
      <p class="card-subtitle">Valores em R$. Comparação: <?= e(d($dre['anterior']['de'])) ?> a <?= e(d($dre['anterior']['ate'])) ?><?= $temOrcado ? ' · orçado da versão vigente' : ' · orçado só aparece em meses completos' ?>. Variação positiva melhora o resultado.</p>
    </div>
    <div class="flex gap-2 no-print">
      <button type="button" class="btn-ghost btn-sm" data-dre-expandir="1"><?= icon('chevron-down', 'h-3.5 w-3.5') ?>Expandir tudo</button>
      <button type="button" class="btn-ghost btn-sm" data-dre-expandir="0"><?= icon('chevron-up', 'h-3.5 w-3.5') ?>Recolher</button>
    </div>
  </div>
  <?php if ($vazio): ?>
    <?php $this->insert('components/empty', [
        'icon' => 'chart', 'title' => 'Nenhum lançamento de resultado neste período',
        'text' => $f['regime'] === 'caixa' ? 'Não houve recebimentos nem pagamentos no período com os filtros escolhidos. Experimente o regime de competência ou outro período.' : 'Não há receitas, custos ou despesas com competência no período e filtros escolhidos. Escolha outro mês ou remova o filtro de centro de custo.',
    ]) ?>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table table-compact dre-table" data-dre>
      <thead>
        <tr>
          <th class="sticky left-0 z-[2] min-w-[280px] bg-canvas">Linha</th>
          <?php if ($multi): foreach ($meses as $ym): ?><th class="num"><?= e(competencia($ym . '-01')) ?></th><?php endforeach; endif; ?>
          <th class="num"><?= $multi ? 'Total' : 'Valor' ?></th>
          <th class="num" data-tip="Análise vertical: participação na receita líquida">% RL</th>
          <th class="num"><?= $f['comparar'] === 'ano_anterior' ? 'Ano anterior' : 'Anterior' ?></th>
          <th class="num">Var.</th>
          <th class="num">Orçado</th>
          <th class="num">Var. orç.</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($dre['linhas'] as $l): ?>
        <?php $sub = $l['tipo'] === 'subtotal'; $temFilhos = $l['subgrupos'] !== []; ?>
        <tr class="<?= $sub ? 'dre-subtotal bg-canvas/70 font-semibold text-ink' : 'dre-grupo' ?>">
          <td class="sticky left-0 z-[1] <?= $sub ? 'bg-canvas' : 'bg-surface' ?>">
            <?php if ($temFilhos): ?>
              <button type="button" class="inline-flex items-center gap-1.5 text-left font-medium text-ink hover:text-brand-700" data-dre-toggle="<?= e($l['chave']) ?>" aria-expanded="false">
                <span class="dre-chevron transition-transform"><?= icon('chevron-right', 'h-3.5 w-3.5') ?></span><?= e($l['rotulo']) ?>
              </button>
            <?php else: ?>
              <span class="<?= $sub ? '' : 'pl-5 text-ink-soft' ?>"><?= e($l['rotulo']) ?></span>
            <?php endif; ?>
          </td>
          <?php if ($multi): foreach ($meses as $ym): ?><td class="num whitespace-nowrap <?= $sub && $l['meses'][$ym] < 0 ? 'money-neg' : '' ?>"><?= e($num($l['meses'][$ym])) ?></td><?php endforeach; endif; ?>
          <td class="num whitespace-nowrap font-semibold <?= $sub && $l['valor'] < 0 ? 'money-neg' : '' ?>"><?= e($num($l['valor'])) ?></td>
          <td class="num whitespace-nowrap text-ink-muted"><?= e($pctTxt($l['av'])) ?></td>
          <td class="num whitespace-nowrap text-ink-muted"><?= e($num($l['anterior'])) ?></td>
          <td class="num whitespace-nowrap text-xs"><?= $varCel($l['ah']) ?></td>
          <td class="num whitespace-nowrap text-ink-muted"><?= e($num($l['orcado'])) ?></td>
          <td class="num whitespace-nowrap text-xs"><?= $varCel($l['var_orcado']) ?></td>
        </tr>
        <?php foreach ($l['subgrupos'] as $sg): ?>
          <?php if ($sg['rotulo'] !== null): ?>
            <tr class="dre-filho" data-dre-pai="<?= e($l['chave']) ?>" hidden>
              <td class="sticky left-0 z-[1] bg-surface pl-8 text-[13px] font-medium text-ink-soft"><?= e($sg['rotulo']) ?></td>
              <?php if ($multi): foreach ($meses as $ym): ?><td class="num whitespace-nowrap text-ink-soft"><?= e($num($sg['meses'][$ym])) ?></td><?php endforeach; endif; ?>
              <td class="num whitespace-nowrap font-medium"><?= e($num($sg['valor'])) ?></td>
              <td class="num whitespace-nowrap text-ink-muted"><?= e($pctTxt($sg['av'])) ?></td>
              <td class="num whitespace-nowrap text-ink-muted"><?= e($num($sg['anterior'])) ?></td>
              <td class="num whitespace-nowrap text-xs"><?= $varCel($sg['ah']) ?></td>
              <td class="num whitespace-nowrap text-ink-muted"><?= e($num($sg['orcado'])) ?></td>
              <td class="num whitespace-nowrap text-xs"><?= $varCel($sg['var_orcado']) ?></td>
            </tr>
          <?php endif; ?>
          <?php foreach ($sg['contas'] as $c): ?>
            <tr class="dre-filho text-[13px]" data-dre-pai="<?= e($l['chave']) ?>" hidden>
              <td class="sticky left-0 z-[1] bg-surface <?= $sg['rotulo'] !== null ? 'pl-12' : 'pl-8' ?>">
                <a class="link font-normal" href="<?= e($drill($c['id'], $dre['de'], $dre['ate'])) ?>" title="Ver os lançamentos que compõem este valor"><span class="font-mono text-xs text-ink-muted"><?= e($c['codigo']) ?></span> <?= e($c['nome']) ?></a>
              </td>
              <?php if ($multi): foreach ($meses as $ym): ?>
                <td class="num whitespace-nowrap">
                  <?php if ($c['meses'][$ym] !== 0): ?><a class="hover:underline" href="<?= e($drill($c['id'], max($dre['de'], $ym . '-01'), min($dre['ate'], date('Y-m-t', (int) strtotime($ym . '-01'))))) ?>"><?= e($num($c['meses'][$ym])) ?></a><?php else: ?><span class="text-ink-faint">0,00</span><?php endif; ?>
                </td>
              <?php endforeach; endif; ?>
              <td class="num whitespace-nowrap"><a class="hover:underline" href="<?= e($drill($c['id'], $dre['de'], $dre['ate'])) ?>"><?= e($num($c['valor'])) ?></a></td>
              <td class="num whitespace-nowrap text-ink-muted"><?= e($pctTxt($c['av'])) ?></td>
              <td class="num whitespace-nowrap text-ink-muted"><?= e($num($c['anterior'])) ?></td>
              <td class="num whitespace-nowrap text-xs"><?= $varCel($c['ah']) ?></td>
              <td class="num whitespace-nowrap text-ink-muted"><?= e($num($c['orcado'])) ?></td>
              <td class="num whitespace-nowrap text-xs"><?= $varCel($c['var_orcado']) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="grid gap-4 border-t border-line px-5 py-4 text-sm sm:grid-cols-3">
    <div><span class="text-ink-muted">Ponto de equilíbrio contábil</span><div class="tnum font-semibold"><?= $ind['ponto_equilibrio'] !== null ? e(money($ind['ponto_equilibrio'])) : '—' ?></div><p class="help">Receita líquida que cobre despesas fixas e depreciação com a margem de contribuição atual.</p></div>
    <div><span class="text-ink-muted">Ponto de equilíbrio financeiro</span><div class="tnum font-semibold"><?= $ind['ponto_equilibrio_financeiro'] !== null ? e(money($ind['ponto_equilibrio_financeiro'])) : '—' ?></div><p class="help">Sem a depreciação (que não sai do caixa).</p></div>
    <div><span class="text-ink-muted">Margem de segurança</span><div class="tnum font-semibold <?= ($ind['margem_seguranca'] ?? 0) < 0 ? 'text-bad' : '' ?>"><?= e($pctTxt($ind['margem_seguranca'])) ?></div><p class="help">Quanto a receita pode cair antes de dar prejuízo operacional.</p></div>
  </div>
  <?php endif; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/controladoria.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
