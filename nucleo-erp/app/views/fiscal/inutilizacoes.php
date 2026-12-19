<?php
/**
 * Inutilização de numeração: faixas de números que nunca serão usados (pulos, notas rejeitadas abandonadas).
 * @var \Erp\Core\View $this
 */
$this->layout('layouts/app', ['title' => $title]);
$v = static fn (string $k) => old($k, $sugestao[$k] ?? '');
?>
<?php $this->insert('components/page-header', [
    'title' => 'Inutilização de numeração',
    'desc' => 'A SEFAZ exige que todo número de NF-e seja autorizado ou inutilizado. Inutilize os números pulados ou de notas que não serão mais emitidas, até o dia 10 do mês seguinte.',
    'crumbs' => [['Notas fiscais', '/fiscal/nfe'], ['Inutilização']],
]) ?>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="min-w-0 space-y-6 xl:col-span-2">
    <?php if ($abandonadas): ?>
      <section class="card" aria-labelledby="t-aband">
        <div class="card-header"><h2 id="t-aband" class="card-title">Números parados há mais de 1 dia</h2><span class="text-sm text-ink-muted">prontos ou rejeitados, sem autorização</span></div>
        <ul class="divide-y divide-line">
          <?php foreach ($abandonadas as $a): ?>
            <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm">
              <span><a class="font-medium hover:underline" href="<?= e(url('/fiscal/nfe/' . (int) $a['id'])) ?>">NF-e <?= (int) $a['numero'] ?></a> · série <?= (int) $a['serie'] ?> · <?= e(mb_strtolower(\Erp\Domain\Fiscal\Emissor::rotulo($a['status']))) ?> desde <?= e(d($a['data_emissao'])) ?></span>
              <span class="text-xs text-ink-muted">Reemita na ficha da nota ou inutilize o número ao lado.</span>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
    <section class="card" aria-labelledby="t-hist">
      <div class="card-header"><h2 id="t-hist" class="card-title">Pedidos de inutilização</h2></div>
      <?php if (!$lista): ?>
        <?php $this->insert('components/empty', ['icon' => 'check-circle', 'title' => 'Nenhuma faixa inutilizada', 'text' => 'Numeração contínua: nenhum número precisou ser descartado.']) ?>
      <?php else: ?>
        <div class="table-wrap">
          <table class="table table-compact">
            <thead><tr><th>Quando</th><th>Série · faixa</th><th>Justificativa</th><th>SEFAZ</th></tr></thead>
            <tbody>
            <?php foreach ($lista as $i): ?>
              <tr>
                <td class="whitespace-nowrap text-sm"><?= e(dt($i['criado_em'])) ?><div class="text-xs text-ink-muted"><?= e($i['usuario'] ?? '') ?><?= (int) $i['ambiente'] === 2 ? ' · homologação' : '' ?></div></td>
                <td class="whitespace-nowrap font-mono text-sm"><?= (int) $i['serie'] ?> · <?= (int) $i['numero_inicial'] ?><?= $i['numero_final'] !== $i['numero_inicial'] ? '–' . (int) $i['numero_final'] : '' ?></td>
                <td class="max-w-[300px] text-sm"><?= e($i['justificativa']) ?></td>
                <td class="text-sm"><span class="badge <?= $i['status'] === 'HOMOLOGADA' ? 'badge-green' : 'badge-red' ?>"><?= $i['status'] === 'HOMOLOGADA' ? 'Homologada' : 'Rejeitada ' . (int) $i['cstat'] ?></span>
                  <div class="text-xs text-ink-muted"><?= e((string) $i['motivo']) ?><?= $i['protocolo'] ? ' · prot. ' . e($i['protocolo']) : '' ?></div></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <aside>
    <?php if ($podeInutilizar): ?>
      <form method="post" action="<?= e(url('/fiscal/inutilizacoes')) ?>" class="card card-body space-y-4" data-once data-confirm="Inutilizar esta faixa na SEFAZ?" data-confirm-text="Os números não poderão mais ser usados." data-confirm-label="Inutilizar">
        <?= csrf_field() ?>
        <h2 class="card-title">Inutilizar faixa</h2>
        <p class="text-xs text-ink-muted">Ambiente: <?= (int) $ambiente === 2 ? 'homologação' : 'produção' ?>. Números já autorizados, cancelados ou denegados não podem ser inutilizados.</p>
        <div class="grid grid-cols-3 gap-3">
          <div><label class="label" for="serie">Série</label><input class="<?= field_class('serie') ?> tnum" id="serie" name="serie" inputmode="numeric" required value="<?= e((string) $v('serie')) ?>" <?= field_aria('serie') ?>><?= error_for('serie') ?></div>
          <div><label class="label" for="numero_inicial">De nº</label><input class="<?= field_class('numero_inicial') ?> tnum" id="numero_inicial" name="numero_inicial" inputmode="numeric" required value="<?= e((string) $v('numero_inicial')) ?>" <?= field_aria('numero_inicial') ?>></div>
          <div><label class="label" for="numero_final">Até nº</label><input class="<?= field_class('numero_final') ?> tnum" id="numero_final" name="numero_final" inputmode="numeric" required value="<?= e((string) $v('numero_final')) ?>" <?= field_aria('numero_final') ?>></div>
        </div>
        <?= error_for('numero_inicial') ?><?= error_for('numero_final') ?>
        <div>
          <label class="label" for="justificativa">Justificativa (15 a 255 caracteres)</label>
          <textarea class="<?= field_class('justificativa', 'textarea') ?>" id="justificativa" name="justificativa" rows="3" minlength="15" maxlength="255" required placeholder="Ex.: Nota rejeitada e substituída por outra numeração" <?= field_aria('justificativa') ?>><?= e((string) old('justificativa')) ?></textarea>
          <?= error_for('justificativa') ?>
        </div>
        <button class="btn-primary w-full justify-center"><?= icon('ban', 'h-4 w-4') ?>Inutilizar na SEFAZ</button>
      </form>
    <?php endif; ?>
  </aside>
</div>
