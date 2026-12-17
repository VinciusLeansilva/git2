<?php
/** @var \Loja\Core\View $this */
use Loja\Domain\Auth;

$title = $status === 404 ? 'Página não encontrada' : ($status === 403 ? 'Acesso negado' : 'Algo deu errado');
if (Auth::check()) {
    $this->layout('layouts/admin', ['title' => $title]);
} else {
    $this->layout('layouts/admin-auth', ['title' => $title]);
}
?>
<div class="mx-auto max-w-lg py-10 text-center">
  <p class="text-5xl font-bold text-slate-300"><?= (int) $status ?></p>
  <p class="mt-4 text-ink-soft"><?= e($message) ?></p>
  <div class="mt-6 flex justify-center gap-2">
    <a class="btn btn-primary" href="/admin">Ir para o painel</a>
  </div>
  <?php if (!empty($debug)): ?><pre class="mt-6 overflow-auto rounded-xl bg-slate-900 p-4 text-left text-xs text-slate-100"><?= e($debug) ?></pre><?php endif; ?>
</div>
