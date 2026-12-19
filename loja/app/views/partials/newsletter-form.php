<?php $dark = $dark ?? false; ?>
<form action="/newsletter" method="post" class="w-full" data-newsletter>
  <?= csrf_field() ?>
  <input type="hidden" name="source" value="<?= e($source ?? 'site') ?>">
  <div class="hidden" aria-hidden="true"><label>Não preencha<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
  <div class="flex flex-col gap-2 sm:flex-row">
    <label for="nl-<?= e($source ?? 'site') ?>" class="sr-only">Seu e-mail</label>
    <input id="nl-<?= e($source ?? 'site') ?>" type="email" name="email" required maxlength="190" autocomplete="email" placeholder="Seu melhor e-mail" class="input flex-1 <?= $dark ? 'border-white/20 bg-white text-ink' : '' ?>">
    <button type="submit" class="btn <?= $dark ? 'btn-buy' : 'btn-primary' ?> px-6">Quero receber</button>
  </div>
  <p class="mt-2 text-xs <?= $dark ? 'text-white/70' : 'text-ink-muted' ?>">Ao se inscrever, você concorda em receber e-mails da loja. Cancele quando quiser. Veja a <a href="/pagina/politica-de-privacidade" class="underline">política de privacidade</a>.</p>
  <p class="mt-2 hidden text-sm font-medium" data-newsletter-msg role="status"></p>
</form>
