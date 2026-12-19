<?php
/**
 * Cartão da oportunidade no funil.
 * @var array<string,mixed> $c @var bool $podeEditar @var list<array<string,mixed>> $colunas
 */
use Erp\Domain\Crm;

$id = (int) $c['id'];
$cliente = $c['cliente'] ?: ($c['contato_nome'] ? $c['contato_nome'] . ' (contato avulso)' : 'Sem cliente');
$prox = $c['proxima'];
$previsaoVencida = $c['previsao_fechamento'] && $c['previsao_fechamento'] < date('Y-m-d');
$dias = $c['etapa_desde'] ? max(0, (int) floor((time() - strtotime((string) $c['etapa_desde'])) / 86400)) : null;
$iniciais = '';
foreach (array_slice(preg_split('/\s+/', trim((string) ($c['responsavel'] ?? ''))) ?: [], 0, 2) as $parte) {
    $iniciais .= mb_strtoupper(mb_substr($parte, 0, 1));
}
?>
<article class="kanban-card group relative" role="listitem" data-card data-id="<?= $id ?>" data-versao="<?= (int) $c['versao'] ?>" data-valor="<?= (int) $c['valor'] ?>"
  data-titulo="<?= e($c['titulo']) ?>"<?= $podeEditar ? ' draggable="true" tabindex="0" aria-describedby="kanban-ajuda"' : '' ?>>
  <div class="flex items-start justify-between gap-2">
    <a class="min-w-0 text-sm font-medium leading-snug text-ink hover:underline" href="<?= e(url('/crm/oportunidades/' . $id)) ?>" draggable="false"><?= e($c['titulo']) ?></a>
    <?php if ($podeEditar): ?>
      <button type="button" class="btn-icon btn-xs -mr-1 -mt-1 shrink-0" data-mover-menu aria-haspopup="menu" aria-label="Mover para… (<?= e($c['titulo']) ?>)" title="Mover para…">
        <?= icon('dots', 'h-4 w-4') ?>
      </button>
    <?php endif; ?>
  </div>
  <p class="mt-0.5 truncate text-xs text-ink-muted" title="<?= e($cliente) ?>"><?= e($cliente) ?></p>
  <?php if (!empty($c['rfq_peca'])): ?>
    <p class="mt-0.5 truncate text-xs text-ink-faint" title="Peça da RFQ"><?= icon('box', 'inline h-3 w-3 align-[-2px]') ?> <?= e($c['rfq_peca']) ?></p>
  <?php endif; ?>
  <div class="mt-2 flex items-baseline justify-between gap-2">
    <span class="tnum text-sm font-semibold"><?= e(money($c['valor'])) ?></span>
    <?php if ($c['previsao_fechamento']): ?>
      <span class="whitespace-nowrap text-xs <?= $previsaoVencida ? 'font-medium text-bad' : 'text-ink-muted' ?>" title="Previsão de fechamento">
        <?= icon('calendar', 'inline h-3 w-3 align-[-2px]') ?> <?= e(d($c['previsao_fechamento'])) ?><?= $previsaoVencida ? ' · vencida' : '' ?>
      </span>
    <?php endif; ?>
  </div>
  <div class="mt-2 border-t border-line pt-2 text-xs" data-card-proxima>
    <?php if ($prox): ?>
      <p class="flex items-start gap-1.5 <?= $c['atrasada'] ? 'text-bad' : 'text-ink-soft' ?>">
        <?= icon(Crm::ICONES_ATIVIDADE[$prox['tipo']] ?? 'clock', 'mt-px h-3.5 w-3.5 shrink-0') ?>
        <span class="min-w-0">
          <span class="line-clamp-2"><?= e($prox['titulo']) ?></span>
          <span class="<?= $c['atrasada'] ? 'font-semibold' : 'text-ink-muted' ?>">
            <?= $c['atrasada'] ? 'Atrasada · ' : '' ?><?= $prox['vencimento'] ? e(dt($prox['vencimento'])) : 'sem data' ?>
          </span>
        </span>
      </p>
    <?php else: ?>
      <p class="flex items-center gap-1.5 font-medium text-warn"><?= icon('alert', 'h-3.5 w-3.5') ?>Sem próxima atividade</p>
    <?php endif; ?>
  </div>
  <div class="mt-2 flex items-center justify-between gap-2 text-[11px] text-ink-faint">
    <span class="flex items-center gap-1.5">
      <?php if ($iniciais !== ''): ?><span class="avatar h-5 w-5 text-[10px]" title="Responsável: <?= e($c['responsavel']) ?>"><?= e($iniciais) ?></span><?php endif; ?>
      <?= demo_badge($c) ?>
    </span>
    <?php if ($dias !== null): ?><span title="Tempo nesta etapa"><?= $dias === 0 ? 'entrou hoje' : e(plural($dias, 'dia', 'dias')) . ' na etapa' ?></span><?php endif; ?>
  </div>
</article>
