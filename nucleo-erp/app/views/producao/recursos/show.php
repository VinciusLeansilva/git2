<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Calendario;
use Erp\Domain\Producao\Fmt;
use Erp\Domain\Producao\Recursos;

$this->layout('layouts/app', ['title' => $title]);
$acoes = '';
if ($podeEditar) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/producao/recursos/' . (int) $r['id'] . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
}
$ini = $segunda;
?>
<?php $this->insert('components/page-header', [
    'title' => $r['nome'],
    'desc' => $r['codigo'] . ' · ' . (Recursos::TIPOS[$r['tipo']] ?? ''),
    'crumbs' => [['Produção', '/producao'], ['Recursos', '/producao/recursos'], [$r['codigo']]],
    'actions' => $acoes,
]) ?>

<?php if ($r['indisponivel']): ?>
  <div class="alert alert-warning mb-4" role="status"><?= icon('wrench', 'h-4 w-4') ?><div><strong>Indisponível para programação:</strong> <?= e($r['indisponivel']) ?>. O apontamento neste recurso fica bloqueado até a máquina voltar.</div></div>
<?php endif; ?>

<div class="grid gap-6 lg:grid-cols-3">
  <div class="space-y-6 lg:col-span-2">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Dados do recurso</h2><?= demo_badge($r) ?></div>
      <dl class="card-body grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
        <div><dt class="text-ink-muted">Centro de custo</dt><dd><?= e(trim(($r['cc_codigo'] ?? '') . ' ' . ($r['cc_nome'] ?? ''))) ?: '—' ?></dd></div>
        <div><dt class="text-ink-muted">Patrimônio</dt><dd><?php if ($r['bem_id']): ?><a class="link" href="<?= e(url('/patrimonio/bens/' . (int) $r['bem_id'])) ?>"><?= e($r['bem_codigo'] . ' · ' . $r['bem_nome']) ?></a><?php else: ?>—<?php endif; ?></dd></div>
        <div><dt class="text-ink-muted">Capacidade</dt><dd class="tnum"><?= e(Fmt::horas((int) $r['capacidade_min_dia'])) ?> por dia · <?= e(implode(', ', array_map(static fn (string $d): string => Calendario::DIAS[(int) $d], str_split((string) $r['dias_trabalho'])))) ?></dd></div>
        <?php if ($verCustos): ?>
          <div><dt class="text-ink-muted">Custo-hora</dt><dd class="tnum font-medium"><?= e(money($r['custo_hora'])) ?> <span class="text-xs font-normal text-ink-muted">(<?= $r['custo_hora_origem'] === 'CALCULADO' ? 'calculado' : 'manual' ?>)</span></dd></div>
        <?php endif; ?>
        <?php if ($r['fornecedor_nome']): ?><div><dt class="text-ink-muted">Fornecedor habitual</dt><dd><?= e($r['fornecedor_nome']) ?></dd></div><?php endif; ?>
        <?php if ($r['observacoes']): ?><div class="sm:col-span-2"><dt class="text-ink-muted">Observações</dt><dd class="whitespace-pre-line"><?= e($r['observacoes']) ?></dd></div><?php endif; ?>
      </dl>
    </div>

    <?php if ($sugestao): ?>
      <div class="card" id="memoria">
        <div class="card-header">
          <div><h2 class="card-title">Custo-hora calculado</h2><p class="card-subtitle">Custos realizados do centro nos últimos 3 meses completos ÷ horas disponíveis (<?= e(d($sugestao['de'])) ?> a <?= e(d($sugestao['ate'])) ?>).</p></div>
        </div>
        <div class="card-body space-y-4">
          <?php if ($sugestao['custo_hora'] === null): ?>
            <p class="text-sm text-ink-soft"><?= e($sugestao['motivo']) ?></p>
          <?php else: ?>
            <div class="flex flex-wrap items-end justify-between gap-3">
              <div>
                <div class="stat-label">Sugestão</div>
                <div class="text-2xl font-semibold tnum"><?= e(money((int) $sugestao['custo_hora'])) ?><span class="text-sm font-normal text-ink-muted">/h</span></div>
                <div class="text-xs text-ink-muted tnum"><?= e(money((int) $sugestao['custos'])) ?> ÷ <?= e(number_format($sugestao['minutos'] / 60, 1, ',', '.')) ?> h disponíveis</div>
              </div>
              <?php if ($podeEditar && (int) $sugestao['custo_hora'] === \Erp\Support\Dec::cents((string) $r['custo_hora'])): ?>
                <span class="badge badge-green">Custo-hora atual já é esta sugestão</span>
              <?php elseif ($podeEditar): ?>
                <form method="post" action="<?= e(url('/producao/recursos/' . (int) $r['id'] . '/adotar-custo')) ?>" data-once
                      data-confirm="Adotar a sugestão de <?= e(money((int) $sugestao['custo_hora'])) ?>/h?" data-confirm-text="O custo-hora atual (<?= e(money($r['custo_hora'])) ?>) será substituído. Apontamentos já feitos mantêm o custo-hora da época." data-confirm-label="Adotar sugestão" data-confirm-tone="primary">
                  <?= csrf_field() ?><input type="hidden" name="versao" value="<?= (int) $r['versao'] ?>">
                  <button class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Adotar sugestão</button>
                </form>
              <?php endif; ?>
            </div>
            <div class="grid gap-4 md:grid-cols-2">
              <div>
                <h3 class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">Custos do centro (competência)</h3>
                <table class="table table-compact"><tbody>
                  <?php foreach ($sugestao['contas'] as $c): ?>
                    <tr><td><span class="font-mono text-xs text-ink-muted"><?= e($c['codigo']) ?></span> <?= e($c['nome']) ?></td><td class="text-right tnum"><?= e(money($c['valor'])) ?></td></tr>
                  <?php endforeach; ?>
                  <tr class="font-semibold"><td>Total</td><td class="text-right tnum"><?= e(money((int) $sugestao['custos'])) ?></td></tr>
                </tbody></table>
                <p class="help">Matéria-prima, ferramentas de corte e terceiros ficam fora: já são apropriados direto a cada ordem.</p>
              </div>
              <div>
                <h3 class="mb-1 text-xs font-semibold uppercase tracking-wide text-ink-muted">Horas disponíveis</h3>
                <table class="table table-compact"><tbody>
                  <?php foreach ($sugestao['recursos'] as $x): ?>
                    <tr><td><?= e($x['codigo']) ?> <span class="text-xs text-ink-muted"><?= (int) $x['dias'] ?> dias × <?= e(Fmt::horas((int) $x['minutos_dia'])) ?></span></td><td class="text-right tnum"><?= e(Fmt::horasDecimais((int) $x['minutos'])) ?></td></tr>
                  <?php endforeach; ?>
                  <tr class="font-semibold"><td>Total</td><td class="text-right tnum"><?= e(Fmt::horasDecimais((int) $sugestao['minutos'])) ?></td></tr>
                </tbody></table>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Próximas etapas programadas</h2><a class="link text-sm" href="<?= e(url('/producao/programacao')) ?>">Abrir programação</a></div>
      <?php if (!$proximas): ?>
        <p class="p-4 text-sm text-ink-muted">Nenhuma etapa programada neste recurso nos próximos 60 dias.</p>
      <?php else: ?>
        <div class="table-wrap"><table class="table table-compact">
          <thead><tr><th>OP</th><th>Operação</th><th>Programado</th><th class="text-right">Previsto</th></tr></thead>
          <tbody>
          <?php foreach ($proximas as $e): ?>
            <tr><td class="whitespace-nowrap"><a class="link" href="<?= e(url('/producao/ordens/' . (int) $e['ordem_id'])) ?>">OP <?= (int) $e['numero'] ?></a></td><td><?= e($e['operacao']) ?></td>
              <td class="whitespace-nowrap tnum"><?= e(d($e['inicio_prog'])) ?> a <?= e(d($e['fim_prog'])) ?></td><td class="text-right tnum"><?= e(Fmt::horas((int) $e['minutos_previstos'])) ?></td></tr>
          <?php endforeach; ?>
          </tbody></table></div>
      <?php endif; ?>
    </div>
  </div>

  <div class="space-y-6">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Semana de <?= e(d($segunda)) ?></h2></div>
      <div class="card-body">
        <?php if ($carga && $r['tipo'] !== 'TERCEIRO'): ?>
          <div class="flex items-baseline justify-between"><span class="text-2xl font-semibold tnum <?= $carga['sobrecarga'] ? 'text-bad' : '' ?>"><?= (int) $carga['pct'] ?>%</span><span class="text-xs text-ink-muted tnum"><?= e(Fmt::horas((int) $carga['programado'])) ?> de <?= e(Fmt::horas((int) $carga['capacidade'])) ?></span></div>
          <div class="mt-2 h-2 overflow-hidden rounded-full bg-canvas" role="img" aria-label="Ocupação de <?= (int) $carga['pct'] ?>%"><div class="h-2 rounded-full <?= $carga['sobrecarga'] ? 'bg-bad' : 'bg-chart-1' ?>" style="width: <?= min(100, (int) $carga['pct']) ?>%"></div></div>
          <?php if ($carga['sobrecarga']): ?><p class="mt-2 text-sm text-bad"><?= icon('alert', 'inline h-4 w-4') ?> Sobrecarga: há mais trabalho programado do que a máquina comporta.</p><?php endif; ?>
        <?php else: ?><p class="text-sm text-ink-muted">Sem carga para exibir.</p><?php endif; ?>
      </div>
    </div>

    <?php if ($podeEditar): ?>
      <div class="card"><div class="card-body">
        <?php if ((int) $r['ativo']): ?>
          <form method="post" action="<?= e(url('/producao/recursos/' . (int) $r['id'] . '/inativar')) ?>" data-motivo="Inativar recurso">
            <?= csrf_field() ?><button class="btn-danger-soft w-full"><?= icon('ban', 'h-4 w-4') ?>Inativar recurso</button>
          </form>
        <?php else: ?>
          <p class="mb-2 text-sm text-ink-soft">Inativado: <?= e($r['motivo_inativacao']) ?></p>
          <form method="post" action="<?= e(url('/producao/recursos/' . (int) $r['id'] . '/reativar')) ?>" data-motivo="Reativar recurso">
            <?= csrf_field() ?><button class="btn-secondary w-full"><?= icon('refresh', 'h-4 w-4') ?>Reativar</button>
          </form>
        <?php endif; ?>
      </div></div>
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Histórico</h2></div>
      <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => ['custo_hora' => 'Custo-hora', 'custo_hora_origem' => 'Origem do custo-hora', 'capacidade_min_dia' => 'Capacidade (min/dia)', 'dias_trabalho' => 'Dias de trabalho', 'centro_custo_id' => 'Centro de custo', 'bem_id' => 'Bem']]) ?></div>
    </div>
  </div>
</div>
