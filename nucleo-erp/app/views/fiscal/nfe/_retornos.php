<?php
/**
 * Saldo a retornar de uma remessa e registro do retorno (NF-e do terceiro).
 * @var array<string,mixed> $n
 * @var list<array<string,mixed>> $saldo
 * @var list<array<string,mixed>> $retornos
 */
$aberto = array_sum(array_column($saldo, 'saldo')) > 0;
?>
<section class="card mb-6 scroll-mt-4" id="retornos" aria-labelledby="t-ret">
  <div class="card-header">
    <h2 id="t-ret" class="card-title">Saldo a retornar</h2>
    <span class="text-sm <?= $aberto && $n['retorno_previsto'] && $n['retorno_previsto'] < date('Y-m-d') ? 'font-medium text-bad' : 'text-ink-muted' ?>">
      <?= $aberto ? 'retorno previsto ' . e(d($n['retorno_previsto'])) : 'todo o material voltou' ?></span>
  </div>
  <form method="post" action="<?= e(url('/fiscal/nfe/' . (int) $n['id'] . '/retornos')) ?>" data-once>
    <?= csrf_field() ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr><th>Item</th><th class="text-right">Enviado</th><th class="text-right">Voltou</th><th class="text-right">Falta</th><?php if ($aberto && $podeEmitir): ?><th class="w-36">Voltou agora</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($saldo as $s): ?>
          <tr>
            <td class="text-sm"><?= e($s['descricao']) ?></td>
            <td class="text-right tnum"><?= e(qty($s['enviado'])) ?> <span class="text-xs text-ink-muted"><?= e($s['unidade']) ?></span></td>
            <td class="text-right tnum"><?= e(qty($s['retornado'])) ?></td>
            <td class="text-right tnum font-medium <?= $s['saldo'] > 0 ? 'text-warn' : 'text-good' ?>"><?= e(qty($s['saldo'])) ?></td>
            <?php if ($aberto && $podeEmitir): ?>
              <td><?php if ($s['saldo'] > 0): ?><input class="<?= field_class('quantidades.' . $s['item_id'], 'input input-sm') ?> input-num" name="quantidades[<?= (int) $s['item_id'] ?>]" inputmode="decimal" aria-label="Quantidade que voltou de <?= e($s['descricao']) ?>"><?= error_for('quantidades.' . $s['item_id']) ?><?php endif; ?></td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($aberto && $podeEmitir): ?>
      <div class="grid gap-3 border-t border-line p-4 sm:grid-cols-4">
        <div><label class="label" for="data_retorno">Chegou em</label><input class="<?= field_class('data_retorno') ?>" type="date" id="data_retorno" name="data_retorno" max="<?= date('Y-m-d') ?>" value="<?= e((string) old('data_retorno', date('Y-m-d'))) ?>" <?= field_aria('data_retorno') ?>><?= error_for('data_retorno') ?></div>
        <div class="sm:col-span-2"><label class="label" for="chave_nfe_retorno">Chave da NF-e de retorno do fornecedor</label><input class="<?= field_class('chave_nfe_retorno') ?> font-mono" id="chave_nfe_retorno" name="chave_nfe_retorno" inputmode="numeric" maxlength="54" value="<?= e((string) old('chave_nfe_retorno', '')) ?>" placeholder="44 dígitos (5902/5916)" <?= field_aria('chave_nfe_retorno') ?>><?= error_for('chave_nfe_retorno') ?></div>
        <div><label class="label" for="numero_nfe_retorno">ou nº da nota</label><input class="input" id="numero_nfe_retorno" name="numero_nfe_retorno" maxlength="20" value="<?= e((string) old('numero_nfe_retorno', '')) ?>"></div>
        <div class="sm:col-span-3"><label class="label" for="observacao">Observação</label><input class="input" id="observacao" name="observacao" maxlength="500" value="<?= e((string) old('observacao', '')) ?>" placeholder="Ex.: dureza 52 HRC conferida"></div>
        <div class="flex items-end"><button class="btn-primary w-full justify-center"><?= icon('reply', 'h-4 w-4') ?>Registrar retorno</button></div>
        <?= error_for('quantidades') ?>
        <p class="text-xs text-ink-soft sm:col-span-4">Voltou sem nota do fornecedor (pessoa física ou quem não emite NF-e)?
          <a class="link" href="<?= e(url('/fiscal/remessas/nova?remessa=' . (int) $n['id'])) ?>">Emita a NF-e de entrada de retorno</a> — ela baixa este saldo ao ser autorizada.</p>
      </div>
    <?php endif; ?>
  </form>
  <?php if ($retornos): ?>
    <ul class="divide-y divide-line border-t border-line text-sm">
      <?php foreach ($retornos as $rt): ?>
        <li class="flex flex-wrap justify-between gap-2 px-4 py-2">
          <span><?= e(d($rt['data_retorno'])) ?> · <?= e(qty($rt['quantidade'])) ?> de <?= e($rt['descricao']) ?></span>
          <span class="text-xs text-ink-muted"><?= $rt['retorno_nfe_id'] ? '<a class="link" href="' . e(url('/fiscal/nfe/' . (int) $rt['retorno_nfe_id'])) . '">NF-e de entrada nº ' . e((string) $rt['numero_nfe_retorno']) . '</a>' : ($rt['chave_nfe_retorno'] ? 'NF-e ' . e(\Erp\Domain\Fiscal\Chave::formatar($rt['chave_nfe_retorno'])) : 'NF ' . e((string) $rt['numero_nfe_retorno'])) ?> · <?= e($rt['usuario'] ?? '') ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>
