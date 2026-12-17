<?php
use Loja\Core\Settings;
$name = store_name();
$coupon = setting('newsletter_coupon_code');
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($name) ?> — em breve</title>
<meta name="robots" content="noindex">
<meta name="description" content="<?= e(setting('prelaunch_text')) ?>">
<link rel="icon" href="/assets/img/favicon.svg">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<style nonce="<?= e(nonce()) ?>">:root{--c-primary:<?= e(Settings::rgb(setting('color_primary'), '#12243f')) ?>;--c-primary-dark:<?= e(Settings::rgbShade(setting('color_primary'), 0.7, '#12243f')) ?>;--c-primary-light:<?= e(Settings::rgbShade(setting('color_primary'), 1.35, '#12243f')) ?>;--c-accent:<?= e(Settings::rgb(setting('color_accent'), '#059669')) ?>;--c-accent-dark:<?= e(Settings::rgbShade(setting('color_accent'), 0.8, '#059669')) ?>}</style>
</head>
<body class="min-h-screen bg-primary">
<main class="relative flex min-h-screen items-center overflow-hidden px-5 py-16">
  <div class="absolute -left-24 -top-24 h-96 w-96 rounded-full bg-white/5"></div>
  <div class="absolute -bottom-40 right-0 h-[28rem] w-[28rem] rounded-full bg-accent/25 blur-3xl"></div>
  <div class="relative mx-auto w-full max-w-xl text-center text-white">
    <?php if (setting('logo')): ?><img src="<?= e(img_url(setting('logo'), 400)) ?>" alt="<?= e($name) ?>" class="mx-auto h-14 w-auto rounded-xl bg-white p-2"><?php else: ?><span class="mx-auto grid h-14 w-14 place-items-center rounded-2xl bg-white font-display text-2xl font-extrabold text-primary"><?= e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span><?php endif; ?>
    <p class="mt-6 text-sm font-semibold uppercase tracking-[0.2em] text-white/70"><?= e($name) ?></p>
    <h1 class="mt-3 font-display text-4xl font-extrabold leading-tight text-white text-balance sm:text-5xl"><?= e(setting('prelaunch_headline')) ?></h1>
    <p class="mx-auto mt-4 max-w-md text-lg text-white/80"><?= e(setting('prelaunch_text')) ?></p>
    <div class="mx-auto mt-8 max-w-md rounded-2xl bg-white/10 p-4 text-left ring-1 ring-white/15 backdrop-blur">
      <?= $this->partial('partials/newsletter-form', ['source' => 'prelancamento', 'dark' => true]) ?>
      <?php if ($coupon): ?><p class="mt-3 text-sm text-white/80">🎁 Quem se inscreve ganha um cupom para usar no lançamento.</p><?php endif; ?>
    </div>
    <div class="mt-10 flex flex-wrap justify-center gap-4 text-sm text-white/70">
      <?php if ($wa = whatsapp_link(setting('whatsapp_message'))): ?><a href="<?= e($wa) ?>" target="_blank" rel="noopener" class="hover:text-white">WhatsApp</a><?php endif; ?>
      <?php if (setting('social_instagram')): ?><a href="<?= e(setting('social_instagram')) ?>" target="_blank" rel="noopener" class="hover:text-white">Instagram</a><?php endif; ?>
      <a href="/pagina/politica-de-privacidade" class="hover:text-white">Privacidade</a>
      <a href="/admin/login" class="hover:text-white" rel="nofollow">Área da loja</a>
    </div>
  </div>
</main>
<script nonce="<?= e(nonce()) ?>">window.LOJA = <?= json_script(['csrf' => csrf_token(), 'events' => []]) ?>;</script>
<script src="<?= e(asset('js/app.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
</body>
</html>
