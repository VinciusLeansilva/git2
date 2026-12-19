<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Apontamentos;
use Erp\Domain\Producao\Fmt;
use Erp\Domain\Producao\Ordens;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$st = $o['status'];
$aberta = in_array($st, Ordens::ATIVAS, true);
$id = (int) $o['id'];
$pendentes = array_filter($etapas, static fn (array $e): bool => $e['status'] !== 'CONCLUIDA');
$post = static fn (string $acao): string => url('/producao/ordens/' . $id . '/' . $acao);
$btn = static function (string $acao, string $rotulo, string $icone, string $cls, array $attrs = []) use ($post): string {
    $a = '';
    foreach ($attrs as $k => $v) {
        $a .= ' ' . $k . '="' . e($v) . '"';
    }
    return '<form method="post" action="' . e($post($acao)) . '" data-once' . $a . '>' . csrf_field() . '<button class="' . $cls . '">' . icon($icone, 'h-4 w-4') . e($rotulo) . '</button></form>';
};
$acoes = '';
if ($podeApontar && $aberta && $st !== 'PAUSADA') {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/producao/apontamentos', ['ordem' => $id])) . '">' . icon('clock', 'h-4 w-4') . 'Apontar horas</a>';
}
$acoes .= '<a class="btn-secondary" href="' . e(url('/producao/ordens/' . $id . '/ficha')) . '" target="_blank" rel="noopener">' . icon('printer', 'h-4 w-4') . 'Ficha de processo</a>';
if ($podeEditar && $aberta) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/producao/ordens/' . $id . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
    if ($st === 'PLANEJADA') {
        $acoes .= $btn('liberar', 'Liberar', 'check', 'btn-primary', ['data-confirm' => 'Liberar a OP ' . $o['numero'] . '?', 'data-confirm-text' => 'O orçado é fixado com os custos-hora e custos médios de hoje e as etapas sem data são programadas em sequência.', 'data-confirm-label' => 'Liberar', 'data-confirm-tone' => 'primary']);
    }
    if ($st === 'PAUSADA') {
        $acoes .= $btn('retomar', 'Retomar', 'refresh', 'btn-primary');
    }
    if ($st === 'EM_TRY_OUT') {
        $acoes .= $btn('retomar', 'Voltar à produção', 'refresh', 'btn-secondary', ['data-confirm' => 'Devolver a OP à produção para correções?', 'data-confirm-label' => 'Voltar à produção', 'data-confirm-tone' => 'primary']);
    }
    if ($st === 'EM_PRODUCAO') {
        $acoes .= $btn('tryout', 'Enviar a try-out', 'target', 'btn-secondary', ['data-confirm' => 'Enviar a OP ' . $o['numero'] . ' a try-out?', 'data-confirm-label' => 'Enviar', 'data-confirm-tone' => 'primary']);
    }
    if (in_array($st, ['LIBERADA', 'EM_PRODUCAO', 'EM_TRY_OUT'], true)) {
        $acoes .= $btn('pausar', 'Pausar', 'minus', 'btn-secondary', ['data-motivo' => 'Pausar a OP ' . $o['numero']]);
        $acoes .= $pendentes
            ? $btn('concluir', 'Concluir', 'check-circle', 'btn-success', ['data-motivo' => 'Concluir com etapas pendentes (' . count($pendentes) . ')', 'data-motivo-text' => 'Há etapas não concluídas. Explique por que a OP pode ser encerrada assim.'])
            : $btn('concluir', 'Concluir', 'check-circle', 'btn-success', ['data-confirm' => 'Concluir a OP ' . $o['numero'] . '?', 'data-confirm-text' => 'O custo real será gravado no item do pedido.', 'data-confirm-label' => 'Concluir', 'data-confirm-tone' => 'primary']);
    }
    $acoes .= $btn('cancelar', 'Cancelar', 'x-circle', 'btn-danger-soft', ['data-motivo' => 'Cancelar a OP ' . $o['numero']]);
}
$desc = trim(($o['cliente_nome'] ?: 'Produção interna') . ' · ' . $o['descricao']);
$totalPrev = array_sum(array_column($etapas, 'minutos_previstos'));
$totalReal = array_sum(array_column($etapas, 'minutos_apontados'));
?>
<?php $this->insert('components/page-header', [
    'title' => 'OP ' . $o['numero'],
    'desc' => $desc,
    'crumbs' => [['Produção'], ['Ordens', '/producao'], ['OP ' . $o['numero']]],
    'actions' => $acoes,
]) ?>

<?php if ($st === 'PAUSADA' && $o['motivo_pausa']): ?><div class="alert alert-warning mb-4"><?= icon('minus', 'h-4 w-4') ?><div><strong>Pausada:</strong> <?= e($o['motivo_pausa']) ?></div></div><?php endif; ?>
<?php if ($st === 'CANCELADA'): ?><div class="alert alert-error mb-4"><?= icon('x-circle', 'h-4 w-4') ?><div><strong>Cancelada:</strong> <?= e($o['motivo_cancelamento']) ?></div></div><?php endif; ?>
<?php if ($emAndamento): ?>
  <div class="alert alert-info mb-4"><?= icon('clock', 'h-4 w-4') ?><div><?= e(plural(count($emAndamento), 'cronômetro em andamento', 'cronômetros em andamento')) ?>:
    <?php foreach ($emAndamento as $a): ?><span class="font-medium"><?= e($a['colaborador_nome']) ?></span> em <?= e($a['recurso_codigo']) ?> (<?= e($a['operacao']) ?>) desde <?= e(dt($a['inicio'], 'd/m H:i')) ?>; <?php endforeach; ?></div></div>
<?php endif; ?>

<div class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
  <div class="stat"><div class="stat-label">Situação</div><div class="mt-1"><?= badge($st, Ordens::STATUS) ?> <?= demo_badge($o) ?></div>
    <div class="stat-foot">Prioridade <?= e(Ordens::PRIORIDADES[$o['prioridade']]) ?></div></div>
  <div class="stat"><div class="stat-label">Prazo de entrega</div>
    <div class="stat-value tnum"><?= $o['prazo_entrega'] ? e(d($o['prazo_entrega'])) : '—' ?></div>
    <div class="stat-foot <?= $o['atrasada'] ? 'font-medium text-bad' : '' ?>">
      <?php if ($o['atrasada']): ?><?= icon('alert', 'inline h-3.5 w-3.5') ?> <?= e(plural(abs((int) $o['dias_prazo']), 'dia', 'dias')) ?> de atraso
      <?php elseif ($aberta && $o['dias_prazo'] !== null): ?><?= $o['dias_prazo'] === 0 ? 'vence hoje' : 'faltam ' . e(plural((int) $o['dias_prazo'], 'dia', 'dias')) ?>
      <?php elseif ($st === 'CONCLUIDA'): ?>concluída em <?= e(d($o['concluida_em'])) ?><?php else: ?>&nbsp;<?php endif; ?></div></div>
  <div class="stat"><div class="stat-label">Progresso</div><div class="stat-value tnum"><?= (int) $o['progresso'] ?>%</div>
    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-canvas" role="img" aria-label="<?= (int) $o['progresso'] ?>% das horas previstas concluídas"><div class="h-1.5 rounded-full bg-chart-1" style="width: <?= (int) $o['progresso'] ?>%"></div></div></div>
  <div class="stat"><div class="stat-label">Origem</div>
    <div class="mt-1 text-sm"><?php if ($o['venda_id']): ?><a class="link" href="<?= e(url('/vendas/' . (int) $o['venda_id'])) ?>">Pedido <?= (int) $o['venda_numero'] ?></a><?php else: ?>OP avulsa<?php endif; ?>
      <?php if ($o['cliente_id']): ?> · <a class="link" href="<?= e(url('/cadastros/parceiros/' . (int) $o['cliente_id'])) ?>"><?= e($o['cliente_nome']) ?></a><?php endif; ?></div>
    <div class="stat-foot">Quantidade <?= e(qty($o['quantidade'])) ?><?= $o['responsavel_nome'] ? ' · ' . e($o['responsavel_nome']) : '' ?></div></div>
</div>

<div class="space-y-6">
  <div class="card" id="roteiro">
    <div class="card-header"><div><h2 class="card-title">Roteiro</h2><p class="card-subtitle">Previsto <?= e(Fmt::horas((int) $totalPrev)) ?> · realizado <?= e(Fmt::horas((int) $totalReal)) ?></p></div></div>
    <?php if (!$etapas): ?>
      <p class="p-4 text-sm text-ink-muted">Esta OP ainda não tem etapas. <?php if ($podeEditar && $aberta): ?><a class="link" href="<?= e(url('/producao/ordens/' . $id . '/editar')) ?>">Monte o roteiro</a>.<?php endif; ?></p>
    <?php else: ?>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>#</th><th>Operação</th><th>Recurso</th><th>Programado</th><th class="text-right">Previsto</th><th class="text-right">Realizado</th><th>Situação</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($etapas as $e): ?>
          <?php $estouro = (int) $e['minutos_previstos'] > 0 && (int) $e['minutos_apontados'] > (int) $e['minutos_previstos']; ?>
          <tr>
            <td class="tnum text-ink-muted"><?= (int) $e['sequencia'] ?></td>
            <td class="font-medium"><?= e($e['operacao']) ?></td>
            <td class="text-sm"><?= $e['recurso_codigo'] ? e($e['recurso_codigo']) . ' <span class="text-ink-muted">' . e($e['recurso_nome']) . '</span>' : '<span class="text-ink-faint">Sem recurso</span>' ?></td>
            <td class="whitespace-nowrap text-sm tnum"><?= $e['inicio_prog'] ? e(d($e['inicio_prog'])) . ($e['fim_prog'] !== $e['inicio_prog'] ? ' a ' . e(d($e['fim_prog'])) : '') : '<span class="text-ink-faint">Não programada</span>' ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= e(Fmt::horas((int) $e['minutos_previstos'])) ?></td>
            <td class="whitespace-nowrap text-right tnum <?= $estouro ? 'font-medium text-bad' : '' ?>"><?= e(Fmt::horas((int) $e['minutos_apontados'])) ?><?= $estouro ? ' <span class="sr-only">acima do previsto</span>▲' : '' ?></td>
            <td class="whitespace-nowrap"><?= badge($e['status'], Ordens::STATUS_ETAPA) ?></td>
            <td class="whitespace-nowrap text-right">
              <?php if ($aberta && $podeApontar): ?>
                <?php if ($e['status'] !== 'CONCLUIDA'): ?>
                  <form method="post" action="<?= e(url('/producao/etapas/' . (int) $e['id'] . '/concluir')) ?>" class="inline" data-once><?= csrf_field() ?><button class="btn-ghost btn-xs"><?= icon('check', 'h-3.5 w-3.5') ?>Concluir etapa</button></form>
                <?php else: ?>
                  <form method="post" action="<?= e(url('/producao/etapas/' . (int) $e['id'] . '/reabrir')) ?>" class="inline" data-once><?= csrf_field() ?><button class="btn-ghost btn-xs">Reabrir</button></form>
                <?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>

  <?php if ($resumo): ?>
    <?php [$semKey, $semRot, $semCor] = $resumo['semaforo']; $semIcone = ['ok' => 'check-circle', 'atencao' => 'alert', 'estouro' => 'x-circle'][$semKey]; ?>
    <div class="card" id="custos">
      <div class="card-header">
        <div><h2 class="card-title">Orçado × realizado</h2><p class="card-subtitle">Horas apontadas × custo-hora da época, material requisitado e terceiros lançados.</p></div>
        <span class="badge badge-<?= e($semCor) ?>"><?= icon($semIcone, 'h-3.5 w-3.5') ?> <?= e($semRot) ?></span>
      </div>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Componente</th><th class="text-right">Orçado</th><th class="text-right">Realizado</th><th class="text-right">Desvio</th><th class="text-right">Desvio %</th></tr></thead>
        <tbody>
        <?php foreach ($resumo['linhas'] as $l): ?>
          <tr><td><?= e($l['rotulo']) ?></td><td class="text-right tnum"><?= e(money($l['orcado'])) ?></td><td class="text-right tnum"><?= e(money($l['realizado'])) ?></td>
            <td class="text-right tnum <?= $l['desvio'] > 0 ? 'text-bad' : '' ?>"><?= e(money($l['desvio'])) ?></td>
            <td class="text-right tnum"><?= $l['desvio_pct'] !== null ? e(pct($l['desvio_pct'], 1)) : '—' ?></td></tr>
        <?php endforeach; ?>
          <tr class="font-semibold"><td>Total</td><td class="text-right tnum"><?= e(money($resumo['orcado']['total'])) ?></td><td class="text-right tnum"><?= e(money($resumo['realizado']['total'])) ?></td>
            <td class="text-right tnum <?= $resumo['desvio'] > 0 ? 'text-bad' : '' ?>"><?= e(money($resumo['desvio'])) ?></td><td class="text-right tnum"><?= $resumo['desvio_pct'] !== null ? e(pct($resumo['desvio_pct'], 1)) : '—' ?></td></tr>
        </tbody>
      </table></div>
      <?php if ($resumo['valor_venda'] !== null): ?>
        <dl class="grid gap-4 border-t border-line p-4 text-sm sm:grid-cols-3">
          <div><dt class="text-ink-muted">Valor de venda</dt><dd class="text-lg font-semibold tnum"><?= e(money($resumo['valor_venda'])) ?></dd></div>
          <div><dt class="text-ink-muted">Margem com o custo real</dt><dd class="text-lg font-semibold tnum <?= $resumo['margem'] < 0 ? 'text-bad' : 'text-good' ?>"><?= e(money($resumo['margem'])) ?> <span class="text-sm font-normal text-ink-muted">(<?= e(pct((int) $resumo['margem_pct'], 1)) ?>)</span></dd></div>
          <div><dt class="text-ink-muted">Margem orçada</dt><dd class="text-lg font-semibold tnum"><?= e(money($resumo['margem_orcada'])) ?></dd></div>
        </dl>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="card" id="apontamentos">
    <div class="card-header"><h2 class="card-title">Apontamentos de horas</h2></div>
    <?php if (!$apontamentos): ?><p class="p-4 text-sm text-ink-muted">Nenhuma hora apontada ainda.</p>
    <?php else: ?>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Início</th><th>Etapa</th><th>Recurso</th><th>Operador</th><th>Tipo</th><th class="text-right">Tempo</th><?php if ($verCustos): ?><th class="text-right">Custo</th><?php endif; ?><th></th></tr></thead>
        <tbody>
        <?php foreach ($apontamentos as $a): ?>
          <tr class="<?= (int) $a['estornado'] ? 'text-ink-faint line-through' : '' ?>">
            <td class="whitespace-nowrap tnum"><?= e(dt($a['inicio'], 'd/m H:i')) ?><?= $a['fim'] ? '–' . e(dt($a['fim'], 'H:i')) : '' ?></td>
            <td><?= e($a['operacao']) ?></td><td><?= e($a['recurso_codigo']) ?></td><td><?= e($a['colaborador_nome']) ?></td>
            <td class="text-xs"><?= e(Apontamentos::TIPOS[$a['tipo']]) ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= $a['fim'] ? e(Fmt::horas((int) $a['minutos'])) : '<span class="badge badge-indigo">em andamento</span>' ?></td>
            <?php if ($verCustos): ?><td class="whitespace-nowrap text-right tnum"><?= $a['fim'] ? e(money($a['custo'])) : '—' ?></td><?php endif; ?>
            <td class="whitespace-nowrap text-right">
              <?php if ((int) $a['estornado']): ?><span class="no-underline badge badge-gray" title="<?= e($a['motivo_estorno']) ?>">Estornado</span>
              <?php elseif ($a['fim'] && $podeApontar && $aberta): ?>
                <form method="post" action="<?= e(url('/producao/apontamentos/' . (int) $a['id'] . '/estornar')) ?>" class="inline" data-motivo="Estornar apontamento"><?= csrf_field() ?><button class="btn-ghost btn-xs text-bad"><?= icon('reply', 'h-3.5 w-3.5') ?>Estornar</button></form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>

  <div class="card" id="requisicoes">
    <div class="card-header"><div><h2 class="card-title">Material requisitado</h2><p class="card-subtitle">Cada requisição dá saída no estoque (custo médio) e lança a provisão de consumo no centro de custo da etapa.</p></div></div>
    <?php if ($podeApontar && $aberta && $st !== 'PAUSADA'): ?>
      <div class="border-b border-line"><?php $this->insert('producao/_requisicao_form', ['ordemId' => $id, 'etapas' => $etapas]) ?></div>
    <?php endif; ?>
    <?php if (!$requisicoes): ?><p class="p-4 text-sm text-ink-muted">Nenhum material requisitado.</p>
    <?php else: ?>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Data</th><th>Material</th><th class="text-right">Quantidade</th><th>Centro de custo</th><th>Classificação</th><?php if ($verCustos): ?><th class="text-right">Custo</th><?php endif; ?><th></th></tr></thead>
        <tbody>
        <?php foreach ($requisicoes as $q): ?>
          <tr class="<?= (int) $q['estornado'] ? 'text-ink-faint line-through' : '' ?>">
            <td class="whitespace-nowrap tnum"><?= e(d($q['data'])) ?></td>
            <td><span class="font-mono text-xs"><?= e($q['codigo']) ?></span> <?= e($q['produto']) ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= e(qty($q['quantidade'])) ?> <?= e($q['unidade']) ?></td>
            <td class="whitespace-nowrap text-sm"><?= e($q['cc_codigo']) ?><?= $q['operacao'] ? ' · ' . e($q['operacao']) : '' ?></td>
            <td class="text-xs"><?= $q['classificacao'] === 'INSUMO' ? 'Insumo' : 'Matéria-prima' ?></td>
            <?php if ($verCustos): ?><td class="whitespace-nowrap text-right tnum"><?= e(money($q['custo'])) ?></td><?php endif; ?>
            <td class="whitespace-nowrap text-right">
              <?php if ((int) $q['estornado']): ?><span class="badge badge-gray" title="<?= e($q['motivo_estorno']) ?>">Estornada</span>
              <?php elseif ($podeApontar && $aberta): ?>
                <form method="post" action="<?= e(url('/producao/requisicoes/' . (int) $q['id'] . '/estornar')) ?>" class="inline" data-motivo="Estornar requisição de material"><?= csrf_field() ?><button class="btn-ghost btn-xs text-bad"><?= icon('reply', 'h-3.5 w-3.5') ?>Estornar</button></form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>

  <?php if ($verCustos): ?>
    <div class="card" id="terceiros">
      <div class="card-header"><div><h2 class="card-title">Terceiros</h2><p class="card-subtitle">Tratamento térmico, nitretação, calibração: viram título a pagar na conta de serviços de terceiros da produção.</p></div></div>
      <?php if ($podeEditar && $aberta): ?>
        <form method="post" action="<?= e(url('/producao/ordens/' . $id . '/terceiros')) ?>" class="grid gap-3 border-b border-line p-4 sm:grid-cols-2 lg:grid-cols-12" data-once novalidate>
          <?= csrf_field() ?>
          <div class="lg:col-span-3"><label class="label" for="t_forn">Fornecedor</label>
            <select class="<?= e(field_class('fornecedor_id', 'select')) ?>" id="t_forn" name="fornecedor_id"><?= options(array_column($fornecedores, 'nome', 'id'), old('fornecedor_id'), 'Escolha…') ?></select><?= error_for('fornecedor_id') ?></div>
          <div class="lg:col-span-3"><label class="label" for="t_desc">Serviço</label>
            <input class="<?= e(field_class('descricao')) ?>" id="t_desc" name="descricao" value="<?= e((string) old('descricao', '')) ?>" placeholder="Ex.: Tratamento térmico do bloco"><?= error_for('descricao') ?></div>
          <div class="lg:col-span-2"><label class="label" for="t_valor">Valor (R$)</label>
            <input class="<?= e(field_class('valor')) ?> tnum text-right" id="t_valor" name="valor" value="<?= e((string) old('valor', '')) ?>" data-mask="money" inputmode="decimal"><?= error_for('valor') ?></div>
          <div class="lg:col-span-2"><label class="label" for="t_etapa">Etapa</label>
            <select class="select" id="t_etapa" name="etapa_id"><option value="">—</option><?php foreach ($etapas as $e): ?><option value="<?= (int) $e['id'] ?>"><?= e($e['sequencia'] . '. ' . $e['operacao']) ?></option><?php endforeach; ?></select></div>
          <div class="lg:col-span-2"><label class="label" for="t_venc">Vencimento</label>
            <input type="date" class="<?= e(field_class('data_vencimento')) ?>" id="t_venc" name="data_vencimento" value="<?= e((string) old('data_vencimento', date('Y-m-d', strtotime('+30 days')))) ?>"><?= error_for('data_vencimento') ?></div>
          <div class="lg:col-span-12 flex justify-end"><button class="btn-primary"><?= icon('plus', 'h-4 w-4') ?>Lançar custo de terceiro</button></div>
        </form>
      <?php endif; ?>
      <?php if (!$terceiros): ?><p class="p-4 text-sm text-ink-muted">Nenhum custo de terceiro lançado.</p>
      <?php else: ?>
        <div class="table-wrap"><table class="table table-compact">
          <thead><tr><th>Serviço</th><th>Fornecedor</th><th>Vencimento</th><th>Situação</th><th class="text-right">Valor</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($terceiros as $t): $cancel = $t['status'] === 'CANCELADO' || (int) $t['estornado']; ?>
            <tr class="<?= $cancel ? 'text-ink-faint line-through' : '' ?>">
              <td><a class="link" href="<?= e(url('/financeiro/pagar/' . (int) $t['id'])) ?>"><?= e($t['descricao']) ?></a></td><td><?= e($t['fornecedor']) ?></td>
              <td class="whitespace-nowrap tnum"><?= e(d($t['data_vencimento'])) ?></td>
              <td><?= $cancel ? '<span class="badge badge-gray">Cancelado</span>' : badge(\Erp\Support\Status::titulo($t), \Erp\Support\Status::TITULO) ?></td>
              <td class="whitespace-nowrap text-right tnum"><?= e(money($t['valor_total'])) ?></td>
              <td class="text-right"><?php if (!$cancel && $podeEditar): ?>
                <form method="post" action="<?= e(url('/producao/ordens/' . $id . '/terceiros/' . (int) $t['id'] . '/cancelar')) ?>" class="inline" data-motivo="Cancelar custo de terceiro"><?= csrf_field() ?><button class="btn-ghost btn-xs text-bad">Cancelar</button></form>
              <?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if ($materiais): ?>
    <div class="card"><div class="card-header"><h2 class="card-title">Materiais previstos</h2></div>
      <div class="table-wrap"><table class="table table-compact"><thead><tr><th>Material</th><th class="text-right">Quantidade</th><?php if ($verCustos): ?><th class="text-right">Custo estimado</th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($materiais as $m): ?><tr><td><span class="font-mono text-xs"><?= e($m['codigo']) ?></span> <?= e($m['nome']) ?></td><td class="text-right tnum"><?= e(qty($m['quantidade'])) ?> <?= e($m['unidade']) ?></td>
          <?php if ($verCustos): ?><td class="text-right tnum"><?= e(money(Dec::lineTotal(Dec::milli((string) $m['quantidade']), Dec::e4((string) $m['custo_unitario']), 4))) ?></td><?php endif; ?></tr><?php endforeach; ?>
      </tbody></table></div></div>
  <?php endif; ?>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Histórico</h2></div>
    <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => [
        'status' => 'Situação', 'prazo_entrega' => 'Prazo', 'prioridade' => 'Prioridade', 'quantidade' => 'Quantidade', 'descricao' => 'Descrição', 'etapas' => 'Etapas', 'motivo_pausa' => 'Motivo da pausa',
        'orcado_horas_valor' => 'Orçado de horas', 'orcado_material' => 'Orçado de material', 'orcado_terceiros' => 'Orçado de terceiros', 'orcado_minutos' => 'Orçado (min)']]) ?></div>
  </div>
</div>
