<?php
/**
 * Indicadores do painel. Cada bloco só aparece se o perfil tiver a permissão (Painel::dados() já filtra).
 * @var \Erp\Core\View $this
 * @var array<string,mixed> $d
 */
$meses = ['', 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
$curto = static function (string $data) use ($meses): string {
    $ts = strtotime($data);
    return date('j', $ts) . ' ' . $meses[(int) date('n', $ts)];
};
$barra = static function (?int $e4, string $cor = 'bg-chart-1'): string {
    $w = $e4 === null ? 0 : max(0, min(100, intdiv($e4, 10_000)));
    return '<div class="mt-2 h-1.5 overflow-hidden rounded-full bg-ink/10"><div class="h-full rounded-full ' . $cor . '" style="width:' . $w . '%"></div></div>';
};
$temVendas = isset($d['vendas_mes']);
$temFin = isset($d['receber']);
?>
<?php if (!empty($d['demo'])): ?>
  <div class="alert alert-info mb-6" role="status">
    <?= icon('sparkles', 'h-5 w-5 shrink-0') ?>
    <div class="text-sm">
      <span class="font-medium">Você está vendo dados de demonstração.</span>
      Clientes, produtos e movimentos marcados com <span class="badge badge-purple">Demonstração</span> são fictícios e servem para explorar o sistema.
      <?php if (can('admin.configuracoes')): ?>Quando quiser começar de verdade, remova-os em <a class="link" href="<?= e(url('/admin/configuracoes')) ?>">Configurações</a>.<?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php if ($temVendas): ?>
  <?php
  $vh = $d['vendas_hoje'];
  $vm = $d['vendas_mes'];
  $deltaHoje = delta_pct($vh['total'], $d['vendas_ontem']['total']);
  $deltaMes = delta_pct($vm['total'], $d['vendas_mes_anterior_parcial']['total']);
  ?>
  <section aria-label="Vendas" class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
    <a class="stat block transition hover:shadow-md" href="<?= e(url('/vendas?periodo=hoje')) ?>">
      <div class="stat-label">Vendas hoje</div>
      <div class="stat-value tnum"><?= e(money($vh['total'])) ?></div>
      <div class="stat-foot"><?= delta_badge($deltaHoje) ?> <span>vs. ontem (<?= e(money($d['vendas_ontem']['total'])) ?>) · <?= e(plural($vh['qtd'], 'venda', 'vendas')) ?></span></div>
    </a>
    <a class="stat block transition hover:shadow-md" href="<?= e(url('/vendas?periodo=mes')) ?>">
      <div class="stat-label">Vendas no mês</div>
      <div class="stat-value tnum"><?= e(money($vm['total'])) ?></div>
      <div class="stat-foot"><?= delta_badge($deltaMes) ?> <span>vs. mesmo período do mês anterior</span></div>
    </a>
    <div class="stat">
      <div class="stat-label">Margem bruta do mês</div>
      <div class="stat-value tnum"><?= $d['margem_pct'] !== null ? e(pct($d['margem_pct'], 1)) : '—' ?></div>
      <div class="stat-foot"><?= e(money($vm['margem'])) ?> sobre o custo · ticket médio <?= e(money($d['ticket_medio'])) ?></div>
    </div>
    <div class="stat">
      <div class="stat-label">Meta do mês</div>
      <?php if ($d['meta_mes']): ?>
        <div class="stat-value tnum"><?= e(pct($d['meta_pct'], 0)) ?></div>
        <div class="stat-foot">de <?= e(money($d['meta_mes'])) ?> · projeção <?= e(money($d['projecao_mes'])) ?></div>
        <?= $barra($d['meta_pct'], $d['projecao_mes'] >= $d['meta_mes'] ? 'bg-good' : 'bg-chart-1') ?>
      <?php else: ?>
        <div class="stat-value tnum"><?= e(money($d['projecao_mes'])) ?></div>
        <div class="stat-foot">projeção de fechamento · <?php if (can('vendas.todas')): ?><a class="link" href="<?= e(url('/vendas/metas')) ?>">definir meta</a><?php else: ?>sem meta definida<?php endif; ?></div>
      <?php endif; ?>
    </div>
  </section>

  <section class="mb-6 grid gap-6 xl:grid-cols-3">
    <div class="card xl:col-span-2">
      <div class="card-header">
        <div>
          <h2 class="card-title">Vendas dos últimos 30 dias</h2>
          <p class="card-subtitle">Faturamento por dia (pedidos faturados e entregues e vendas do PDV).</p>
        </div>
      </div>
      <div class="card-body">
        <?php
        $serie = array_map(static fn (array $p): array => [
            'label' => $curto($p['data']),
            'value' => (int) $p['total'],
            'tip' => date('d/m', strtotime($p['data'])) . ' · ' . money((int) $p['total']) . ' · ' . plural((int) $p['qtd'], 'venda', 'vendas'),
        ], $d['serie_30d']);
        $this->insert('components/bar-chart', ['data' => $serie, 'caption' => 'Faturamento diário nos últimos 30 dias', 'format' => 'money', 'height' => 220]);
        ?>
      </div>
    </div>
    <div class="card">
      <div class="card-header"><h2 class="card-title">Mais vendidos no mês</h2></div>
      <?php if (!$d['top_produtos']): ?>
        <?php $this->insert('components/empty', ['icon' => 'box', 'title' => 'Sem vendas no mês', 'text' => 'Os produtos mais vendidos aparecem aqui.']) ?>
      <?php else: ?>
        <?php $topMax = max(1, ...array_map(static fn (array $p): int => (int) $p['total'], $d['top_produtos'])); ?>
        <ol class="divide-y divide-line">
          <?php foreach ($d['top_produtos'] as $i => $tp): ?>
            <li class="px-5 py-3">
              <div class="flex items-baseline justify-between gap-3 text-sm">
                <a class="min-w-0 truncate hover:underline" href="<?= e(url('/cadastros/produtos/' . (int) $tp['id'])) ?>"><span class="mr-1.5 text-ink-faint tnum"><?= $i + 1 ?>.</span><?= e($tp['nome']) ?></a>
                <span class="shrink-0 font-medium tnum"><?= e(money($tp['total'])) ?></span>
              </div>
              <div class="mt-1.5 flex items-center gap-2">
                <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-ink/5"><div class="h-full rounded-full bg-chart-1" style="width: <?= max(2, intdiv((int) $tp['total'] * 100, $topMax)) ?>%"></div></div>
                <span class="w-24 shrink-0 text-right text-xs text-ink-muted tnum"><?= e(qty($tp['quantidade'])) ?> un.</span>
              </div>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </div>
  </section>
<?php endif; ?>

<?php if ($temFin): ?>
  <?php $rc = $d['receber']; $pg = $d['pagar']; $pc = $d['projecao_caixa']; ?>
  <section aria-label="Financeiro" class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
    <a class="stat block transition hover:shadow-md" href="<?= e(url('/financeiro/receber')) ?>">
      <div class="stat-label">A receber</div>
      <div class="stat-value tnum"><?= e(money($rc['total'])) ?></div>
      <div class="stat-foot flex-wrap">
        <?php if ($rc['vencido'] > 0): ?><span class="text-bad"><?= e(money($rc['vencido'])) ?> vencido (<?= (int) $rc['qtd_vencido'] ?>)</span> ·<?php endif; ?>
        <span>hoje <?= e(money($rc['hoje'])) ?> · 7 dias <?= e(money($rc['proximos_7d'])) ?></span>
      </div>
    </a>
    <a class="stat block transition hover:shadow-md" href="<?= e(url('/financeiro/pagar')) ?>">
      <div class="stat-label">A pagar</div>
      <div class="stat-value tnum"><?= e(money($pg['total'])) ?></div>
      <div class="stat-foot flex-wrap">
        <?php if ($pg['vencido'] > 0): ?><span class="text-bad"><?= e(money($pg['vencido'])) ?> vencido (<?= (int) $pg['qtd_vencido'] ?>)</span> ·<?php endif; ?>
        <span>hoje <?= e(money($pg['hoje'])) ?> · 7 dias <?= e(money($pg['proximos_7d'])) ?></span>
      </div>
    </a>
    <a class="stat block transition hover:shadow-md" href="<?= e(url('/financeiro/contas')) ?>">
      <div class="stat-label">Saldo em bancos e caixa</div>
      <div class="stat-value tnum <?= $d['saldo_total'] < 0 ? 'text-bad' : '' ?>"><?= e(money($d['saldo_total'])) ?></div>
      <div class="stat-foot"><?= e(implode(' · ', array_map(static fn (array $c): string => $c['nome'] . ' ' . money($c['saldo']), array_slice($d['contas'], 0, 2)))) ?></div>
    </a>
    <a class="stat block transition hover:shadow-md" href="<?= e(url('/controladoria/dfc')) ?>">
      <div class="stat-label">Caixa projetado em 30 dias</div>
      <div class="stat-value tnum <?= $pc['saldo_final'] < 0 ? 'text-bad' : '' ?>"><?= e(money($pc['saldo_final'])) ?></div>
      <div class="stat-foot">
        <?php if ($pc['menor'] && $pc['menor']['saldo'] < 0): ?>
          <span class="text-bad"><?= icon('alert', 'h-3.5 w-3.5') ?>fica negativo em <?= e(d($pc['menor']['data'])) ?> (<?= e(money($pc['menor']['saldo'])) ?>)</span>
        <?php elseif ($pc['menor']): ?>
          <span>menor saldo <?= e(money($pc['menor']['saldo'])) ?> em <?= e(d($pc['menor']['data'])) ?></span>
        <?php else: ?>
          <span>entradas <?= e(money($pc['entradas'])) ?> · saídas <?= e(money($pc['saidas'])) ?></span>
        <?php endif; ?>
      </div>
    </a>
  </section>
<?php endif; ?>

<section class="grid gap-6 xl:grid-cols-3">
  <?php if (isset($d['dre_mes'])): ?>
    <?php $t = $d['dre_mes']['totais']; $ind = $d['dre_mes']['indicadores']; ?>
    <div class="card xl:col-span-2">
      <div class="card-header">
        <div>
          <h2 class="card-title">Resultado do mês (DRE gerencial)</h2>
          <p class="card-subtitle">Competência de <?= e(mes_nome((int) date('n'))) ?>. O mês ainda está em andamento.</p>
        </div>
        <a class="btn-ghost btn-sm" href="<?= e(url('/controladoria/dre')) ?>">Abrir DRE<?= icon('arrow-right', 'h-4 w-4') ?></a>
      </div>
      <div class="table-wrap">
        <table class="table table-compact">
          <tbody>
            <?php foreach ([
                ['Receita líquida', $t['receita_liquida'], null, false],
                ['Margem de contribuição', $t['margem_contribuicao'], $ind['margem_contribuicao_pct'], true],
                ['Despesas fixas', $t['despesas_fixas'], null, false],
                ['EBITDA', $t['ebitda'], $ind['margem_ebitda'], true],
                ['Lucro líquido', $t['lucro_liquido'], $ind['margem_liquida'], true],
            ] as [$rot, $valor, $margem, $forte]): ?>
              <tr>
                <td class="<?= $forte ? 'font-medium' : 'text-ink-soft' ?>"><?= e($rot) ?></td>
                <td class="text-right"><?= money_signed($valor) ?></td>
                <td class="w-28 text-right text-xs text-ink-muted tnum"><?= $margem !== null ? e(pct($margem, 1)) . ' da receita' : '' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="card-footer flex flex-wrap gap-x-6 gap-y-1 text-sm text-ink-muted">
        <span>Ponto de equilíbrio: <strong class="text-ink tnum"><?= e(money($ind['ponto_equilibrio'])) ?></strong></span>
        <?php if (isset($d['orcamento_mes'])): ?>
          <span>Despesas orçadas: <strong class="text-ink tnum"><?= e(money($d['orcamento_mes']['realizado'])) ?></strong> de <?= e(money($d['orcamento_mes']['previsto'])) ?></span>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Precisa da sua atenção</h2></div>
    <ul class="divide-y divide-line text-sm">
      <?php
      $pend = [];
      if (!empty($d['receber']['qtd_vencido'])) {
          $pend[] = ['alert', 'text-bad', plural((int) $d['receber']['qtd_vencido'], 'título a receber vencido', 'títulos a receber vencidos'), '/financeiro/receber?situacao=vencidos'];
      }
      if (!empty($d['pagar']['qtd_vencido'])) {
          $pend[] = ['alert', 'text-bad', plural((int) $d['pagar']['qtd_vencido'], 'conta a pagar vencida', 'contas a pagar vencidas'), '/financeiro/pagar?situacao=vencidos'];
      }
      if (!empty($d['compras_aprovar'])) {
          $pend[] = ['truck', 'text-warn', plural((int) $d['compras_aprovar'], 'pedido de compra aguardando aprovação', 'pedidos de compra aguardando aprovação'), '/compras?status=AGUARDANDO_APROVACAO'];
      }
      if (!empty($d['aprovacoes_pendentes'])) {
          $pend[] = ['target', 'text-warn', plural((int) $d['aprovacoes_pendentes'], 'despesa acima do orçamento para aprovar', 'despesas acima do orçamento para aprovar'), '/controladoria/orcamento/solicitacoes'];
      }
      if (!empty($d['estoque_minimo'])) {
          $pend[] = ['box', 'text-warn', plural((int) $d['estoque_minimo'], 'produto abaixo do estoque mínimo', 'produtos abaixo do estoque mínimo'), '/estoque?filtro=abaixo_minimo'];
      }
      if (!empty($d['estoque_sem_giro'])) {
          $pend[] = ['layers', 'text-ink-muted', plural((int) $d['estoque_sem_giro'], 'produto sem venda há 90 dias', 'produtos sem venda há 90 dias'), '/estoque?filtro=sem_giro'];
      }
      if (!empty($d['orcamentos_abertos']['qtd'])) {
          $pend[] = ['doc', 'text-brand-700', plural((int) $d['orcamentos_abertos']['qtd'], 'orçamento em aberto', 'orçamentos em aberto') . ' · ' . money($d['orcamentos_abertos']['total'])
              . ($d['conversao_pct'] !== null ? ' · conversão ' . pct($d['conversao_pct'], 0) : ''), '/vendas?tipo=ORCAMENTO&status=ORCAMENTO'];
      }
      ?>
      <?php foreach ($pend as [$ic, $cor, $txt, $href]): ?>
        <li><a class="flex items-center gap-3 px-5 py-3 hover:bg-canvas" href="<?= e(url($href)) ?>"><span class="<?= e($cor) ?>"><?= icon($ic, 'h-4 w-4') ?></span><span class="flex-1"><?= e($txt) ?></span><?= icon('chevron-right', 'h-4 w-4 text-ink-faint') ?></a></li>
      <?php endforeach; ?>
      <?php if (!$pend): ?>
        <li class="flex items-center gap-3 px-5 py-4 text-ink-muted"><span class="text-good"><?= icon('check-circle', 'h-4 w-4') ?></span>Tudo em dia por aqui.</li>
      <?php endif; ?>
    </ul>
  </div>

  <?php if (!empty($d['ranking'])): ?>
    <div class="card xl:col-span-3">
      <div class="card-header"><h2 class="card-title">Vendedores no mês</h2></div>
      <div class="table-wrap">
        <table class="table table-compact">
          <thead><tr><th>Vendedor</th><th class="text-right">Vendas</th><th class="text-right">Faturado</th><th class="w-1/3">Meta</th></tr></thead>
          <tbody>
          <?php foreach ($d['ranking'] as $rk): ?>
            <?php $pm = !empty($rk['meta']) ? intdiv($rk['total'] * 1_000_000, (int) $rk['meta']) : null; ?>
            <tr>
              <td class="font-medium"><?= e($rk['nome']) ?></td>
              <td class="text-right tnum"><?= (int) $rk['qtd'] ?></td>
              <td class="text-right tnum"><?= e(money($rk['total'])) ?></td>
              <td>
                <?php if ($pm !== null): ?>
                  <div class="flex items-center gap-2">
                    <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-ink/10"><div class="h-full rounded-full <?= $pm >= 1_000_000 ? 'bg-good' : 'bg-chart-1' ?>" style="width: <?= min(100, intdiv($pm, 10_000)) ?>%"></div></div>
                    <span class="w-24 text-right text-xs text-ink-muted tnum"><?= e(pct($pm, 0)) ?> de <?= e(money((int) $rk['meta'])) ?></span>
                  </div>
                <?php else: ?><span class="text-xs text-ink-faint">sem meta</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>
</section>
