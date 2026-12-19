<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Patrimonio;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $b['id'];
$baixado = $b['status'] === 'BAIXADO';
$aq = Dec::cents((string) $b['valor_aquisicao']);
$acum = Dec::cents((string) $b['depreciacao_acumulada']);
$contabil = Patrimonio::valorContabil($b);
$base = $cron['base'];
$pctDep = $base > 0 ? min(100, (int) floor($acum * 100 / $base)) : 0;
$aberto = array_values(array_filter($emprestimos, static fn (array $x): bool => $x['devolvido_em'] === null))[0] ?? null;
$agora = date('Y-m-d H:i:s');
$condicoes = Patrimonio::CONDICOES;
$acoes = '<a class="btn-secondary" href="' . e(url('/patrimonio/bens/' . $id . '/etiqueta')) . '">' . icon('qrcode', 'h-4 w-4') . 'Etiqueta QR</a>';
if ($podeEditar && !$baixado) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/patrimonio/bens/' . $id . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
}
$rotulos = [
    'codigo' => 'Código', 'nome' => 'Descrição', 'categoria' => 'Categoria', 'marca' => 'Marca', 'modelo' => 'Modelo', 'numero_serie' => 'Nº de série',
    'localizacao' => 'Localização', 'centro_custo_id' => 'Centro de custo (código)', 'fornecedor_id' => 'Fornecedor (código)', 'data_aquisicao' => 'Data de aquisição',
    'valor_aquisicao' => 'Valor de aquisição', 'valor_residual' => 'Valor residual', 'vida_util_meses' => 'Vida útil (meses)', 'depreciacao_acumulada' => 'Depreciação acumulada',
    'status' => 'Situação', 'condicao' => 'Condição', 'observacoes' => 'Observações', 'baixado_em' => 'Baixado em', 'motivo_baixa' => 'Motivo da baixa', 'mes' => 'Mês',
    'empresa_id' => 'Empresa',
];
$operacoes = ['REMESSA_CONSERTO' => 'Remessa para conserto', 'RETORNO_CONSERTO' => 'Retorno de conserto', 'REMESSA_INDUSTRIALIZACAO' => 'Remessa p/ industrialização',
    'RETORNO_INDUSTRIALIZACAO' => 'Retorno de industrialização', 'VENDA' => 'Venda'];
?>
<?php $this->insert('components/page-header', [
    'title' => $b['nome'],
    'desc' => implode(' · ', array_filter([$b['codigo'], Patrimonio::CATEGORIAS[$b['categoria']] ?? null, trim(($b['marca'] ?? '') . ' ' . ($b['modelo'] ?? '')) ?: null, $b['localizacao']])),
    'crumbs' => [['Patrimônio', '/patrimonio'], [$b['codigo']]],
    'actions' => $acoes,
]) ?>

<div class="mb-4 flex flex-wrap items-center gap-2">
  <?= badge($b['status'], Patrimonio::STATUS) ?>
  <span class="badge badge-gray">Condição: <?= e($condicoes[$b['condicao']] ?? $b['condicao']) ?></span>
  <?= demo_badge($b) ?>
  <?php foreach ($recursos as $rc): ?>
    <a class="badge badge-indigo" href="<?= e(url('/producao/recursos/' . (int) $rc['id'])) ?>"><?= icon('cog', 'h-3 w-3') ?>Recurso de produção <?= e($rc['codigo']) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($baixado): ?>
  <div class="alert alert-warning mb-4" role="status"><?= icon('archive', 'h-5 w-5 shrink-0') ?>
    <div><p class="font-medium">Baixado em <?= e(d($b['baixado_em'])) ?>.</p><p class="text-sm">Motivo: <?= e($b['motivo_baixa']) ?></p></div></div>
<?php elseif ($aberto): $atr = $aberto['previsao_devolucao'] && $aberto['previsao_devolucao'] < $agora; ?>
  <div class="alert <?= $atr ? 'alert-error' : 'alert-info' ?> mb-4" role="status"><?= icon('user', 'h-5 w-5 shrink-0') ?>
    <div><p class="font-medium">Com <?= e($aberto['colaborador']) ?> desde <?= e(dt($aberto['retirada_em'])) ?>.</p>
      <p class="text-sm"><?= $aberto['previsao_devolucao'] ? ($atr ? 'Devolução atrasada — previsão era ' : 'Devolução prevista para ') . e(dt($aberto['previsao_devolucao'])) : 'Sem previsão de devolução' ?><?= $aberto['observacao'] ? ' · ' . e($aberto['observacao']) : '' ?></p></div></div>
<?php elseif ($b['status'] === 'EM_MANUTENCAO'): ?>
  <div class="alert alert-warning mb-4" role="status"><?= icon('wrench', 'h-5 w-5 shrink-0') ?><p>Em manutenção: indisponível para empréstimo e para a programação da produção.</p></div>
<?php endif; ?>

<div class="mb-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
  <div class="stat"><div class="stat-label">Valor contábil</div><div class="stat-value tnum"><?= e(money($contabil)) ?></div><div class="stat-foot">aquisição <?= e(money($aq)) ?> em <?= e(d($b['data_aquisicao']) ?: '—') ?></div></div>
  <div class="stat"><div class="stat-label">Depreciação acumulada</div><div class="stat-value tnum"><?= e(money($acum)) ?></div>
    <div class="stat-foot"><?= $base > 0 ? $pctDep . '% da base depreciável (' . e(money($base)) . ')' : 'Bem não depreciável' ?></div>
    <?php if ($base > 0): ?><div class="mt-2 h-1.5 overflow-hidden rounded-full bg-ink/10" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $pctDep ?>" aria-label="Percentual depreciado"><div class="h-full rounded-full bg-chart-1" style="width: <?= $pctDep ?>%"></div></div><?php endif; ?></div>
  <div class="stat"><div class="stat-label">Quota mensal</div><div class="stat-value tnum"><?= e(money($cron['quota'])) ?></div>
    <div class="stat-foot"><?= (int) $b['vida_util_meses'] > 0 ? '(' . e(money($aq)) . ' − ' . e(money($b['valor_residual'])) . ') ÷ ' . (int) $b['vida_util_meses'] . ' meses' : 'Sem vida útil cadastrada' ?></div></div>
  <div class="stat"><div class="stat-label">Custo de manutenção</div><div class="stat-value tnum"><?= e(money($custoManut)) ?></div><div class="stat-foot"><?= e(plural(count($manutencoes), 'manutenção registrada', 'manutenções registradas')) ?></div></div>
</div>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="min-w-0 xl:col-span-2">
    <div class="card">
      <div class="tabs px-4" role="tablist" data-tabs>
        <button type="button" class="tab" role="tab" data-tab="depreciacao">Depreciação</button>
        <button type="button" class="tab" role="tab" data-tab="emprestimos">Empréstimos <span class="count"><?= count($emprestimos) ?></span></button>
        <button type="button" class="tab" role="tab" data-tab="manutencoes">Manutenções <span class="count"><?= count($manutencoes) ?></span></button>
        <?php if ($remessas): ?><button type="button" class="tab" role="tab" data-tab="remessas">Remessas <span class="count"><?= count($remessas) ?></span></button><?php endif; ?>
        <button type="button" class="tab" role="tab" data-tab="historico">Histórico</button>
      </div>

      <div data-tab-panel="depreciacao" role="tabpanel">
        <?php if (!$cron['linhas']): ?>
          <?php $this->insert('components/empty', ['icon' => 'calculator', 'title' => (int) $b['vida_util_meses'] > 0 ? 'Nenhuma depreciação calculada' : 'Bem sem vida útil',
              'text' => (int) $b['vida_util_meses'] > 0 ? 'Informe a data de aquisição para calcular a depreciação mês a mês.' : 'Cadastre vida útil e residual para depreciar este bem.']) ?>
        <?php else: ?>
          <?php
          $lancadas = array_values(array_filter($cron['linhas'], static fn (array $l): bool => $l['lancado']));
          $proj = array_values(array_filter($cron['linhas'], static fn (array $l): bool => !$l['lancado']));
          $mostrar = array_merge(array_slice($lancadas, -12), array_slice($proj, 0, 12));
          ?>
          <p class="border-b border-line px-4 py-2 text-xs text-ink-muted">
            <?= count($lancadas) ? e(plural(count($lancadas), 'mês lançado', 'meses lançados')) : 'Nenhum mês lançado ainda' ?><?= $cron['saldo_inicial'] > 0 ? ' · saldo de implantação ' . e(money($cron['saldo_inicial'])) : '' ?>
            · <?= $cron['restantes'] ? e(plural($cron['restantes'], 'mês a depreciar', 'meses a depreciar')) : 'totalmente depreciado' ?>. Os meses previstos são lançados no fechamento de cada mês.
          </p>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>Mês</th><th>Situação</th><th class="text-right">Quota</th><th class="text-right">Acumulada</th><th class="text-right">Valor contábil</th></tr></thead>
              <tbody>
              <?php foreach ($mostrar as $l): ?>
                <tr class="<?= $l['lancado'] ? '' : 'text-ink-muted' ?>">
                  <td class="whitespace-nowrap"><?= e(mes_nome($l['mes'], true)) ?>/<?= $l['ano'] ?></td>
                  <td><?= $l['lancado'] ? '<span class="badge badge-green">Lançada</span>' : '<span class="badge badge-gray">Prevista</span>' ?></td>
                  <td class="text-right tnum"><?= e(money($l['valor'])) ?></td>
                  <td class="text-right tnum"><?= e(money($l['acumulado'])) ?></td>
                  <td class="text-right tnum"><?= e(money($l['contabil'])) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php if (count($cron['linhas']) > count($mostrar)): ?>
            <details class="border-t border-line">
              <summary class="cursor-pointer px-4 py-2 text-sm text-brand-700">Ver todos os <?= count($cron['linhas']) ?> meses</summary>
              <div class="table-wrap max-h-[420px] overflow-y-auto">
                <table class="table table-compact">
                  <thead><tr><th>Mês</th><th>Situação</th><th class="text-right">Quota</th><th class="text-right">Acumulada</th><th class="text-right">Valor contábil</th></tr></thead>
                  <tbody>
                  <?php foreach ($cron['linhas'] as $l): ?>
                    <tr class="<?= $l['lancado'] ? '' : 'text-ink-muted' ?>"><td><?= e(mes_nome($l['mes'], true)) ?>/<?= $l['ano'] ?></td><td><?= $l['lancado'] ? 'Lançada' : 'Prevista' ?></td>
                      <td class="text-right tnum"><?= e(money($l['valor'])) ?></td><td class="text-right tnum"><?= e(money($l['acumulado'])) ?></td><td class="text-right tnum"><?= e(money($l['contabil'])) ?></td></tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </details>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <div data-tab-panel="emprestimos" role="tabpanel" hidden>
        <?php if (!$emprestimos): ?>
          <?php $this->insert('components/empty', ['icon' => 'users', 'title' => 'Nunca foi emprestado', 'text' => 'As retiradas e devoluções deste bem aparecem aqui, com a condição em cada uma.']) ?>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>Colaborador</th><th>Retirada</th><th>Devolução</th><th>Condição</th></tr></thead>
              <tbody>
              <?php foreach ($emprestimos as $em): $atr = $em['devolvido_em'] === null && $em['previsao_devolucao'] && $em['previsao_devolucao'] < $agora; ?>
                <tr>
                  <td><span class="font-medium"><?= e($em['colaborador']) ?></span><?php if ($em['observacao']): ?><div class="text-xs text-ink-muted"><?= e($em['observacao']) ?></div><?php endif; ?></td>
                  <td class="whitespace-nowrap text-sm"><?= e(dt($em['retirada_em'])) ?></td>
                  <td class="whitespace-nowrap text-sm">
                    <?php if ($em['devolvido_em']): ?><?= e(dt($em['devolvido_em'])) ?>
                    <?php else: ?><span class="<?= $atr ? 'font-semibold text-bad' : 'text-ink-muted' ?>"><?= $atr ? 'Atrasado · previsto ' : 'Em uso · previsto ' ?><?= $em['previsao_devolucao'] ? e(dt($em['previsao_devolucao'])) : '—' ?></span><?php endif; ?>
                  </td>
                  <td class="whitespace-nowrap text-sm"><?= e($condicoes[$em['condicao_retirada']] ?? '') ?><?= $em['condicao_devolucao'] ? ' → ' . e($condicoes[$em['condicao_devolucao']] ?? '') : '' ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <div data-tab-panel="manutencoes" role="tabpanel" hidden>
        <?php if (!$manutencoes): ?>
          <?php $this->insert('components/empty', ['icon' => 'wrench', 'title' => 'Nenhuma manutenção registrada', 'text' => 'Preventivas e corretivas deste bem, com custo e fornecedor, aparecem aqui.']) ?>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>Início</th><th>Tipo</th><th>Descrição</th><th>Situação</th><th class="text-right">Custo</th></tr></thead>
              <tbody>
              <?php foreach ($manutencoes as $m): ?>
                <tr>
                  <td class="whitespace-nowrap text-sm"><?= e(d($m['data_inicio'])) ?></td>
                  <td><span class="badge <?= $m['tipo'] === 'PREVENTIVA' ? 'badge-teal' : 'badge-orange' ?>"><?= $m['tipo'] === 'PREVENTIVA' ? 'Preventiva' : 'Corretiva' ?></span></td>
                  <td class="max-w-[300px] text-sm"><?= e($m['descricao']) ?><?php if ($m['fornecedor']): ?><div class="text-xs text-ink-muted"><?= e($m['fornecedor']) ?></div><?php endif; ?>
                    <?php if ($m['proxima_preventiva']): ?><div class="text-xs text-ink-muted">Próxima preventiva: <?= e(d($m['proxima_preventiva'])) ?></div><?php endif; ?></td>
                  <td class="whitespace-nowrap"><?= $m['status'] === 'ABERTA' ? '<span class="badge badge-yellow">Em andamento</span>' : '<span class="badge badge-green">Concluída ' . e(d($m['data_fim'])) . '</span>' ?></td>
                  <td class="whitespace-nowrap text-right tnum"><?= e(money($m['custo'])) ?><?php if ($m['lancamento_id']): ?><div><a class="link text-xs" href="<?= e(url('/financeiro/pagar/' . (int) $m['lancamento_id'])) ?>">título a pagar</a></div><?php endif; ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
              <tfoot><tr><td colspan="4" class="text-right text-sm font-medium">Total</td><td class="text-right tnum font-semibold"><?= e(money($custoManut)) ?></td></tr></tfoot>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <?php if ($remessas): ?>
        <div data-tab-panel="remessas" role="tabpanel" hidden>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>NF-e</th><th>Operação</th><th>Emissão</th><th>Retorno previsto</th><th class="text-right">Valor</th></tr></thead>
              <tbody>
              <?php foreach ($remessas as $n): ?>
                <tr class="row-link" data-href="<?= e(url('/fiscal/nfe/' . (int) $n['id'])) ?>">
                  <td class="whitespace-nowrap"><a class="font-medium hover:underline" href="<?= e(url('/fiscal/nfe/' . (int) $n['id'])) ?>"><?= $n['numero'] ? 'nº ' . e((string) $n['numero']) : 'Rascunho' ?></a> <span class="text-xs text-ink-muted"><?= e((string) $n['status']) ?></span></td>
                  <td class="text-sm"><?= e($operacoes[$n['operacao']] ?? $n['operacao']) ?></td>
                  <td class="whitespace-nowrap text-sm"><?= e(d($n['data_emissao'])) ?></td>
                  <td class="whitespace-nowrap text-sm"><?= e(d($n['retorno_previsto']) ?: '—') ?></td>
                  <td class="whitespace-nowrap text-right tnum"><?= e(money($n['valor_total'])) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endif; ?>

      <div data-tab-panel="historico" role="tabpanel" class="card-body" hidden>
        <?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?>
      </div>
    </div>
  </div>

  <aside class="space-y-6">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Dados do bem</h2></div>
      <dl class="card-body grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
        <div><dt class="text-ink-muted">Código</dt><dd class="font-mono text-xs"><?= e($b['codigo']) ?></dd></div>
        <div><dt class="text-ink-muted">Nº de série</dt><dd class="font-mono text-xs"><?= e($b['numero_serie'] ?: '—') ?></dd></div>
        <div><dt class="text-ink-muted">Marca / modelo</dt><dd><?= e(trim(($b['marca'] ?? '') . ' ' . ($b['modelo'] ?? '')) ?: '—') ?></dd></div>
        <div><dt class="text-ink-muted">Localização</dt><dd><?= e($b['localizacao'] ?: '—') ?></dd></div>
        <div class="col-span-2"><dt class="text-ink-muted">Centro de custo</dt><dd><?= $b['cc_nome'] ? e($b['cc_codigo'] . ' ' . $b['cc_nome']) : '—' ?></dd></div>
        <div class="col-span-2"><dt class="text-ink-muted">Fornecedor</dt><dd><?= $b['fornecedor_id'] ? '<a class="link" href="' . e(url('/cadastros/parceiros/' . (int) $b['fornecedor_id'])) . '">' . e($b['fornecedor_nome']) . '</a>' : '—' ?></dd></div>
        <div><dt class="text-ink-muted">Residual</dt><dd class="tnum"><?= e(money($b['valor_residual'])) ?></dd></div>
        <div><dt class="text-ink-muted">Vida útil</dt><dd><?= (int) $b['vida_util_meses'] ? e(plural((int) $b['vida_util_meses'], 'mês', 'meses')) : '—' ?></dd></div>
      </dl>
      <?php if ($b['observacoes']): ?><div class="border-t border-line px-5 py-4 text-sm"><div class="mb-1 text-ink-muted">Observações</div><p class="whitespace-pre-line"><?= e($b['observacoes']) ?></p></div><?php endif; ?>
    </div>

    <?php if ($podeEditar && !$baixado): ?>
      <div class="card card-body">
        <form method="post" action="<?= e(url('/patrimonio/bens/' . $id . '/baixar')) ?>" data-motivo="Dar baixa em <?= e($b['codigo']) ?>"
          data-confirm-text="O bem sai do patrimônio ativo e da depreciação, e não pode mais ser emprestado. Informe o motivo (venda, sucata, perda, furto…)." data-confirm-label="Dar baixa">
          <?= csrf_field() ?>
          <input type="hidden" name="versao" value="<?= (int) $b['versao'] ?>">
          <button class="btn-danger-soft w-full"<?= $aberto ? ' disabled title="Registre a devolução antes de dar baixa"' : '' ?>><?= icon('archive', 'h-4 w-4') ?>Dar baixa no bem</button>
          <?php if ($aberto): ?><p class="help mt-2">O bem está emprestado: registre a devolução antes da baixa.</p><?php endif; ?>
        </form>
      </div>
    <?php endif; ?>
  </aside>
</div>
