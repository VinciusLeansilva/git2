<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Apontamentos;
use Erp\Domain\Producao\Fmt;
use Erp\Domain\Producao\Ordens;

$this->layout('layouts/app', ['title' => $title]);
$oid = $ordem ? (int) $ordem['id'] : 0;
$aceita = $ordem && in_array($ordem['status'], ['PLANEJADA', 'LIBERADA', 'EM_PRODUCAO', 'EM_TRY_OUT'], true);
$etapaSel = $etapaSel ?: ($etapas ? (int) ($etapas[0]['id']) : 0);
$agoraLocal = date('Y-m-d\TH:i');
?>
<?php $this->insert('components/page-header', [
    'title' => 'Apontamentos',
    'desc' => 'Ligue o cronômetro ao começar e pare ao terminar. O horário é gravado no servidor.',
    'crumbs' => [['Produção'], ['Apontamentos']],
]) ?>

<div class="space-y-5" data-apontamentos data-agora="<?= (int) $agora ?>">
  <?php if ($emAndamento): ?>
    <section aria-label="Cronômetros em andamento" class="space-y-3">
      <?php foreach ($emAndamento as $a): ?>
        <div class="card border-l-4 border-l-brand-600">
          <div class="flex flex-wrap items-center gap-4 p-4">
            <div class="min-w-0 flex-1">
              <div class="text-xs font-medium uppercase tracking-wide text-ink-muted">Em andamento</div>
              <a class="block truncate text-base font-semibold text-ink hover:underline" href="<?= e(url('/producao/apontamentos', ['ordem' => (int) $a['ordem_id']])) ?>">OP <?= (int) $a['numero'] ?> · <?= e($a['operacao']) ?></a>
              <div class="truncate text-sm text-ink-soft"><?= e($a['recurso_codigo']) ?> · <?= e($a['colaborador_nome']) ?> · desde <?= e(dt($a['inicio'], 'H:i')) ?></div>
            </div>
            <div class="text-3xl font-semibold tnum" data-timer data-inicio="<?= (int) $a['inicio_ts'] ?>" role="timer" aria-label="Tempo decorrido">00:00:00</div>
            <?php if ($podeApontar): ?>
              <form method="post" action="<?= e(url('/producao/apontamentos/' . (int) $a['id'] . '/parar')) ?>" data-once class="w-full sm:w-auto">
                <?= csrf_field() ?><button class="btn-danger btn-lg w-full min-h-[52px] sm:w-auto"><?= icon('minus', 'h-5 w-5') ?>Parar</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>

  <?php if ($podeApontar): ?>
  <section class="card" aria-label="Novo apontamento">
    <div class="card-header"><h2 class="card-title">Novo apontamento</h2></div>
    <div class="card-body space-y-4">
      <div>
        <label class="label" for="ap_ordem_busca">1. Ordem de produção</label>
        <input class="input min-h-[48px] text-base" id="ap_ordem_busca" value="<?= $ordem ? e('OP ' . $ordem['numero'] . ' · ' . $ordem['descricao']) : '' ?>" data-autocomplete="/api/producao/ordens" data-ordem-busca
               placeholder="Digite o nº da OP, cliente ou descrição" autocomplete="off" inputmode="search">
        <p class="help">Ou abra pelo QR code impresso na ficha de processo.</p>
      </div>

      <?php if ($ordem && !$aceita): ?>
        <div class="alert alert-warning"><?= icon('alert', 'h-4 w-4') ?><div>A OP <?= (int) $ordem['numero'] ?> está <?= e(mb_strtolower(Ordens::STATUS[$ordem['status']][0])) ?> e não aceita apontamentos.<?= $ordem['status'] === 'PAUSADA' ? ' Peça a retomada ao PCP.' : '' ?></div></div>
      <?php elseif ($ordem && !$etapas): ?>
        <div class="alert alert-info"><?= icon('info', 'h-4 w-4') ?><div>Todas as etapas desta OP estão concluídas. <a class="link" href="<?= e(url('/producao/ordens/' . $oid)) ?>">Abrir a OP</a></div></div>
      <?php elseif ($ordem): ?>
        <form method="post" action="<?= e(url('/producao/apontamentos/iniciar')) ?>" class="space-y-4" data-once novalidate data-ap-form>
          <?= csrf_field() ?><input type="hidden" name="ordem_id" value="<?= $oid ?>">
          <div class="rounded-lg bg-canvas p-3 text-sm"><span class="font-semibold">OP <?= (int) $ordem['numero'] ?></span> · <?= e($ordem['cliente_nome'] ?: 'Produção interna') ?> · <?= e($ordem['descricao']) ?></div>
          <div>
            <label class="label" for="ap_etapa">2. Etapa</label>
            <select class="<?= e(field_class('etapa_id', 'select')) ?> min-h-[48px] text-base" id="ap_etapa" name="etapa_id" data-ap-etapa<?= field_aria('etapa_id') ?>>
              <?php foreach ($etapas as $e): ?>
                <option value="<?= (int) $e['id'] ?>" data-recurso="<?= (int) $e['recurso_id'] ?>"<?= (int) $e['id'] === $etapaSel ? ' selected' : '' ?>><?= e($e['sequencia'] . '. ' . $e['operacao'] . ' — ' . Fmt::horas((int) $e['minutos_apontados']) . ' de ' . Fmt::horas((int) $e['minutos_previstos'])) ?></option>
              <?php endforeach; ?>
            </select><?= error_for('etapa_id') ?>
          </div>
          <div class="grid gap-4 sm:grid-cols-2">
            <div>
              <label class="label" for="ap_recurso">3. Máquina ou posto</label>
              <select class="<?= e(field_class('recurso_id', 'select')) ?> min-h-[48px] text-base" id="ap_recurso" name="recurso_id" data-ap-recurso<?= field_aria('recurso_id') ?>>
                <option value="">Escolha…</option>
                <?php foreach ($recursos as $r): ?>
                  <option value="<?= (int) $r['id'] ?>"<?= $r['indisponivel'] ? ' disabled' : '' ?>><?= e($r['codigo'] . ' · ' . $r['nome'] . ($r['indisponivel'] ? ' — indisponível: ' . $r['indisponivel'] : '')) ?></option>
                <?php endforeach; ?>
              </select><?= error_for('recurso_id') ?>
            </div>
            <div>
              <label class="label" for="ap_colab">4. Operador</label>
              <select class="<?= e(field_class('colaborador_id', 'select')) ?> min-h-[48px] text-base" id="ap_colab" name="colaborador_id" data-ap-colab<?= field_aria('colaborador_id') ?>>
                <option value="">Escolha…</option>
                <?php foreach ($colaboradores as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['nome']) ?></option><?php endforeach; ?>
              </select><?= error_for('colaborador_id') ?>
            </div>
          </div>
          <div>
            <span class="label" id="lbl-tipo">Tipo</span>
            <div class="segmented" role="radiogroup" aria-labelledby="lbl-tipo">
              <?php foreach (Apontamentos::TIPOS as $k => $rot): ?><label><input type="radio" class="sr-only" name="tipo" value="<?= e($k) ?>"<?= $k === 'PRODUCAO' ? ' checked' : '' ?>><?= e($rot) ?></label><?php endforeach; ?>
            </div>
          </div>
          <button class="btn-primary btn-lg w-full min-h-[56px] text-lg"><?= icon('clock', 'h-5 w-5') ?>Iniciar</button>
        </form>

        <details class="rounded-lg border border-line" <?= has_error('inicio') || has_error('fim') ? 'open' : '' ?>>
          <summary class="cursor-pointer px-4 py-3 text-sm font-medium">Lançar um período já realizado (manual)</summary>
          <form method="post" action="<?= e(url('/producao/apontamentos/manual')) ?>" class="grid gap-3 border-t border-line p-4 sm:grid-cols-2" data-once novalidate>
            <?= csrf_field() ?><input type="hidden" name="ordem_id" value="<?= $oid ?>">
            <div><label class="label" for="m_etapa">Etapa</label>
              <select class="select" id="m_etapa" name="etapa_id"><?php foreach ($etapas as $e): ?><option value="<?= (int) $e['id'] ?>"<?= (int) $e['id'] === $etapaSel ? ' selected' : '' ?>><?= e($e['sequencia'] . '. ' . $e['operacao']) ?></option><?php endforeach; ?></select></div>
            <div><label class="label" for="m_tipo">Tipo</label><select class="select" id="m_tipo" name="tipo"><?= options(Apontamentos::TIPOS, 'PRODUCAO') ?></select></div>
            <div><label class="label" for="m_recurso">Máquina ou posto</label>
              <select class="select" id="m_recurso" name="recurso_id"><option value="">Escolha…</option><?php foreach ($recursos as $r): ?><option value="<?= (int) $r['id'] ?>"<?= $r['indisponivel'] ? ' disabled' : '' ?>><?= e($r['codigo'] . ' · ' . $r['nome']) ?></option><?php endforeach; ?></select></div>
            <div><label class="label" for="m_colab">Operador</label>
              <select class="select" id="m_colab" name="colaborador_id"><option value="">Escolha…</option><?php foreach ($colaboradores as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['nome']) ?></option><?php endforeach; ?></select></div>
            <div><label class="label" for="m_inicio">Início</label>
              <input type="datetime-local" class="<?= e(field_class('inicio')) ?>" id="m_inicio" name="inicio" value="<?= e((string) old('inicio', '')) ?>" max="<?= e($agoraLocal) ?>"<?= field_aria('inicio') ?>><?= error_for('inicio') ?></div>
            <div><label class="label" for="m_fim">Fim</label>
              <input type="datetime-local" class="<?= e(field_class('fim')) ?>" id="m_fim" name="fim" value="<?= e((string) old('fim', '')) ?>" max="<?= e($agoraLocal) ?>"<?= field_aria('fim') ?>><?= error_for('fim') ?></div>
            <div class="sm:col-span-2"><label class="label" for="m_obs">Observação</label><input class="input" id="m_obs" name="observacao" maxlength="255"></div>
            <div class="sm:col-span-2"><button class="btn-secondary w-full sm:w-auto"><?= icon('check', 'h-4 w-4') ?>Lançar apontamento</button></div>
          </form>
        </details>

        <details class="rounded-lg border border-line" <?= has_error('produto_id') || has_error('quantidade') ? 'open' : '' ?>>
          <summary class="cursor-pointer px-4 py-3 text-sm font-medium">Requisitar material para esta OP</summary>
          <div class="border-t border-line"><?php $this->insert('producao/_requisicao_form', ['ordemId' => $oid, 'etapas' => Ordens::etapas($oid)]) ?></div>
        </details>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <section class="card" aria-label="Apontamentos do dia">
    <div class="card-header">
      <div><h2 class="card-title">Apontamentos de <?= e(d($dia)) ?></h2><p class="card-subtitle">Total: <?= e(Fmt::horas((int) $totalDia)) ?></p></div>
      <form method="get" class="flex flex-wrap items-end gap-2" data-autosubmit>
        <?php if ($oid): ?><input type="hidden" name="ordem" value="<?= $oid ?>"><?php endif; ?>
        <div><label class="label" for="f_dia">Dia</label><input type="date" class="input input-sm" id="f_dia" name="dia" value="<?= e($dia) ?>"></div>
        <div><label class="label" for="f_op">Operador</label>
          <select class="select input-sm" id="f_op" name="operador"><option value="">Todos</option><?php foreach ($colaboradores as $c): ?><option value="<?= (int) $c['id'] ?>"<?= $operadorFiltro === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['nome']) ?></option><?php endforeach; ?></select></div>
      </form>
    </div>
    <?php if (!$doDia): ?>
      <?php $this->insert('components/empty', ['icon' => 'clock', 'title' => 'Nada apontado neste dia', 'text' => 'Escolha a OP acima e toque em Iniciar para começar.']) ?>
    <?php else: ?>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Horário</th><th>OP</th><th>Etapa</th><th>Recurso</th><th>Operador</th><th class="text-right">Tempo</th><?php if ($verCustos): ?><th class="text-right">Custo</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($doDia as $a): ?>
          <tr class="<?= (int) $a['estornado'] ? 'text-ink-faint line-through' : '' ?>">
            <td class="whitespace-nowrap tnum"><?= e(dt($a['inicio'], 'H:i')) ?><?= $a['fim'] ? '–' . e(dt($a['fim'], 'H:i')) : ' …' ?></td>
            <td class="whitespace-nowrap"><a class="link" href="<?= e(url('/producao/apontamentos', ['ordem' => (int) $a['ordem_id']])) ?>">OP <?= (int) $a['numero'] ?></a></td>
            <td><?= e($a['operacao']) ?></td><td><?= e($a['recurso_codigo']) ?></td><td><?= e($a['colaborador_nome']) ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= $a['fim'] ? e(Fmt::horas((int) $a['minutos'])) : '<span class="badge badge-indigo">rodando</span>' ?></td>
            <?php if ($verCustos): ?><td class="whitespace-nowrap text-right tnum"><?= $a['fim'] ? e(money($a['custo'])) : '—' ?></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/producao.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
