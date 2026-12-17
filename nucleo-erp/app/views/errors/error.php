<?php
/** @var \Erp\Core\View $this */
$logged = \Erp\Platform\Auth::check();
$this->layout($logged ? 'layouts/app' : 'layouts/auth', ['title' => $title ?? 'Erro']);
$icons = [403 => 'lock', 404 => 'search', 419 => 'clock', 409 => 'alert', 422 => 'alert'];
$titles = [403 => 'Acesso não permitido', 404 => 'Página não encontrada', 405 => 'Ação não permitida', 409 => 'Não foi possível concluir', 419 => 'Sessão expirada', 422 => 'Verifique os dados', 429 => 'Muitas tentativas', 503 => 'Em manutenção'];
?>
<div class="<?= $logged ? 'card mx-auto mt-10 max-w-xl' : '' ?>">
  <div class="empty">
    <div class="empty-icon <?= $status >= 500 ? 'bg-bad-soft text-bad' : '' ?>"><?= icon($icons[$status] ?? 'alert') ?></div>
    <p class="text-xs font-semibold uppercase tracking-wider text-ink-faint">Erro <?= (int) $status ?></p>
    <h1 class="empty-title mt-1 text-lg"><?= e($titles[$status] ?? 'Algo deu errado') ?></h1>
    <p class="empty-text"><?= e($message) ?></p>
    <div class="mt-6 flex gap-2">
      <a href="<?= e(url('/')) ?>" class="btn-secondary" data-back><?= icon('arrow-left') ?>Voltar</a>
      <a href="<?= e(url('/')) ?>" class="btn-primary"><?= icon('home') ?>Ir para o início</a>
    </div>
    <?php if (!empty($debug)): ?>
      <pre class="mt-6 max-h-80 w-full overflow-auto rounded-lg bg-ink p-4 text-left text-xs text-white"><?= e($debug) ?></pre>
    <?php endif; ?>
  </div>
</div>
