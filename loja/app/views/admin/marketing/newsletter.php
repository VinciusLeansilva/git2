<?php
/** @var \Loja\Core\View $this */

use Loja\Domain\Auth;

$this->layout('layouts/admin');
$active = (int) ($counts['active'] ?? 0);
$canEdit = Auth::can('manager');
?>
<?php $this->start('actions'); ?>
  <?php if ($canEdit): ?>
    <a class="btn btn-outline btn-sm" href="/admin/newsletter/exportar"><?= icon('download', 'h-4 w-4') ?>Exportar inscritos</a>
  <?php endif; ?>
<?php $this->end(); ?>

<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="stat"><p class="stat-label">Inscritos ativos</p><p class="stat-value"><?= number_format($active, 0, ',', '.') ?></p></div>
  <div class="stat"><p class="stat-label">Novos em 30 dias</p><p class="stat-value"><?= number_format((int) ($counts['last30'] ?? 0), 0, ',', '.') ?></p></div>
  <div class="stat"><p class="stat-label">Descadastrados</p><p class="stat-value"><?= number_format((int) ($counts['gone'] ?? 0), 0, ',', '.') ?></p></div>
</div>

<div class="grid gap-6 xl:grid-cols-5">
  <div class="space-y-6 xl:col-span-3">
    <?php if ($canEdit): ?>
    <section id="campanha" class="card card-pad scroll-mt-20" aria-labelledby="camp-title">
      <h2 id="camp-title" class="font-semibold">Enviar campanha</h2>
      <p class="help">Vai apenas para quem se inscreveu (no site ou marcando a opção no checkout). Todo e-mail inclui o link de descadastro.</p>
      <form method="post" action="/admin/newsletter/enviar" class="mt-4 space-y-4">
        <?= csrf_field() ?>
        <div>
          <label class="label" for="subject">Assunto</label>
          <input class="input" id="subject" name="subject" value="<?= e((string) old('subject')) ?>" maxlength="150" required placeholder="Ex.: Novos materiais para o 2º bimestre" data-count="150">
          <?= error_for('subject') ?>
        </div>
        <div>
          <label class="label" for="preheader">Texto de prévia <span class="font-normal text-ink-muted">(aparece ao lado do assunto)</span></label>
          <input class="input input-sm" id="preheader" name="preheader" value="<?= e((string) old('preheader')) ?>" maxlength="150" placeholder="Resumo em uma frase">
        </div>
        <div>
          <label class="label" for="body">Mensagem</label>
          <textarea class="input" id="body" name="body" rows="10" data-editor required><?= e((string) old('body')) ?></textarea>
          <?= error_for('body') ?>
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
          <div><label class="label" for="cta_label">Texto do botão</label><input class="input input-sm" id="cta_label" name="cta_label" value="<?= e((string) old('cta_label')) ?>" maxlength="60" placeholder="Ver novidades"></div>
          <div><label class="label" for="cta_url">Link do botão</label><input class="input input-sm" id="cta_url" name="cta_url" value="<?= e((string) old('cta_url')) ?>" maxlength="500" placeholder="/produtos ou https://..."><?= error_for('cta_url') ?></div>
        </div>
        <div class="rounded-lg border border-slate-200 p-3">
          <label class="flex items-start gap-2 text-sm"><input class="checkbox mt-0.5" type="checkbox" name="confirm" value="1"><span>Confirmo o envio para <strong><?= plural($active, 'inscrito ativo', 'inscritos ativos') ?></strong>. O envio é gradual, cerca de <?= (int) $perHour ?> e-mails por hora.</span></label>
          <?= error_for('confirm') ?>
        </div>
        <div class="flex flex-wrap gap-2">
          <button class="btn btn-outline btn-sm" name="action" value="test" formnovalidate><?= icon('mail', 'h-4 w-4') ?>Enviar teste para mim</button>
          <button class="btn btn-primary btn-sm" name="action" value="send" data-confirm-click="Enviar esta campanha para <?= e(plural($active, 'inscrito', 'inscritos')) ?>?" <?= $active === 0 ? 'disabled' : '' ?>><?= icon('megaphone', 'h-4 w-4') ?>Enviar campanha</button>
        </div>
        <p class="help">Boas práticas: no máximo 1 campanha por semana, assunto honesto (sem "URGENTE" ou promessas falsas) e conteúdo útil para professores.</p>
      </form>
    </section>
    <?php endif; ?>

    <?php if ($campaigns): ?>
    <section class="card overflow-hidden" aria-labelledby="hist-title">
      <h2 id="hist-title" class="px-5 pt-4 font-semibold">Campanhas recentes</h2>
      <div class="overflow-x-auto">
        <table class="adm-table mt-2">
          <thead><tr><th scope="col">Assunto</th><th scope="col">Data</th><th scope="col" class="text-right">Enviados</th><th scope="col" class="text-right">Na fila</th><th scope="col" class="text-right">Falhas</th></tr></thead>
          <tbody>
          <?php foreach ($campaigns as $c): ?>
            <tr>
              <td><?= e($c['subject']) ?></td>
              <td class="whitespace-nowrap text-sm"><?= e(dt($c['created_at'])) ?></td>
              <td class="text-right tabular-nums"><?= (int) $c['sent'] ?>/<?= (int) $c['total'] ?></td>
              <td class="text-right tabular-nums"><?= (int) $c['queued'] ?></td>
              <td class="text-right tabular-nums <?= (int) $c['failed'] > 0 ? 'text-rose-700' : '' ?>"><?= (int) $c['failed'] ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
    <?php endif; ?>
  </div>

  <div class="space-y-6 xl:col-span-2">
    <section class="card overflow-hidden" aria-labelledby="subs-title">
      <div class="flex items-center justify-between gap-3 px-5 pt-4">
        <h2 id="subs-title" class="font-semibold">Inscritos</h2>
        <div class="flex gap-1 text-sm">
          <a class="rounded-md px-2 py-1 <?= $filter !== 'sairam' ? 'bg-slate-100 font-medium' : 'text-ink-muted hover:bg-slate-50' ?>" href="/admin/newsletter">Ativos</a>
          <a class="rounded-md px-2 py-1 <?= $filter === 'sairam' ? 'bg-slate-100 font-medium' : 'text-ink-muted hover:bg-slate-50' ?>" href="/admin/newsletter?filtro=sairam">Saíram</a>
        </div>
      </div>
      <form method="get" action="/admin/newsletter" class="flex gap-2 px-5 pt-3" role="search">
        <?php if ($filter === 'sairam'): ?><input type="hidden" name="filtro" value="sairam"><?php endif; ?>
        <label class="sr-only" for="q">Buscar inscrito</label>
        <input class="input input-sm" id="q" name="q" value="<?= e($q) ?>" placeholder="Buscar e-mail ou nome">
        <button class="btn btn-outline btn-sm" aria-label="Buscar"><?= icon('search', 'h-4 w-4') ?></button>
      </form>
      <?php if (!$subscribers): ?>
        <p class="px-5 py-6 text-sm text-ink-muted">Ninguém por aqui ainda. O formulário de newsletter aparece no rodapé da loja e na página de pré-lançamento.</p>
      <?php else: ?>
        <ul class="mt-3 divide-y divide-slate-100">
          <?php foreach ($subscribers as $s): ?>
            <li class="flex items-center justify-between gap-3 px-5 py-2.5 text-sm">
              <span class="min-w-0"><span class="block truncate"><?= e($s['email']) ?></span><span class="text-xs text-ink-muted"><?= e((string) ($s['source'] ?: 'site')) ?></span></span>
              <span class="whitespace-nowrap text-xs text-ink-muted"><?= e(dt($s['unsubscribed_at'] ?: $s['consent_at'], 'd/m/Y')) ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
        <?= $this->partial('admin/partials/pagination', ['p' => $p]) ?>
      <?php endif; ?>
    </section>

    <?php if ($sources): ?>
    <section class="card card-pad" aria-labelledby="src-title">
      <h2 id="src-title" class="font-semibold">De onde vêm os inscritos</h2>
      <ul class="mt-3 space-y-1.5 text-sm">
        <?php foreach ($sources as $src): ?>
          <li class="flex justify-between"><span><?= e(['site' => 'Rodapé do site', 'prelaunch' => 'Pré-lançamento', 'checkout' => 'Checkout', 'popup' => 'Pop-up'][$src['source']] ?? $src['source']) ?></span><span class="tabular-nums text-ink-muted"><?= (int) $src['n'] ?></span></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </div>
</div>
