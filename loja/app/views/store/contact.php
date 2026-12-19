<?php $this->layout('layouts/store', ['title' => 'Fale conosco', 'canonical' => abs_url('/contato')]); $wa = whatsapp_link(setting('whatsapp_message')); ?>
<div class="container-site max-w-3xl pt-8">
  <h1 class="text-2xl font-extrabold sm:text-3xl">Fale conosco</h1>
  <p class="mt-2 text-ink-muted">Estamos aqui para ajudar. <?= e(setting('business_hours')) ?>.</p>
  <div class="mt-6 grid gap-4 sm:grid-cols-2">
    <?php if ($wa): ?><a href="<?= e($wa) ?>" target="_blank" rel="noopener" class="card card-pad flex items-center gap-4 transition hover:shadow-lift"><span class="grid h-12 w-12 place-items-center rounded-full bg-[#25D366] text-white"><?= icon('whatsapp', 'h-6 w-6') ?></span><span><span class="block font-semibold">WhatsApp</span><span class="text-sm text-ink-muted"><?= e(\Loja\Core\Str::formatPhone(setting('whatsapp_number'))) ?></span></span></a><?php endif; ?>
    <?php if (setting('store_email')): ?><a href="mailto:<?= e(setting('store_email')) ?>" class="card card-pad flex items-center gap-4 transition hover:shadow-lift"><span class="grid h-12 w-12 place-items-center rounded-full bg-primary text-white"><?= icon('mail', 'h-6 w-6') ?></span><span><span class="block font-semibold">E-mail</span><span class="text-sm text-ink-muted"><?= e(setting('store_email')) ?></span></span></a><?php endif; ?>
    <a href="/meus-pedidos" class="card card-pad flex items-center gap-4 transition hover:shadow-lift"><span class="grid h-12 w-12 place-items-center rounded-full bg-slate-100 text-primary"><?= icon('box', 'h-6 w-6') ?></span><span><span class="block font-semibold">Acompanhar pedido</span><span class="text-sm text-ink-muted">Status, Pix e rastreio</span></span></a>
    <a href="/pagina/perguntas-frequentes" class="card card-pad flex items-center gap-4 transition hover:shadow-lift"><span class="grid h-12 w-12 place-items-center rounded-full bg-slate-100 text-primary"><?= icon('info', 'h-6 w-6') ?></span><span><span class="block font-semibold">Perguntas frequentes</span><span class="text-sm text-ink-muted">Entrega, pagamento e trocas</span></span></a>
  </div>
  <?php if (setting('company_name') || setting('cnpj') || setting('address')): ?>
  <div class="card card-pad mt-6 text-sm text-ink-soft">
    <p class="font-semibold text-ink"><?= e(setting('company_name') ?: store_name()) ?></p>
    <?php if (setting('cnpj')): ?><p>CNPJ <?= e(setting('cnpj')) ?></p><?php endif; ?>
    <?php if (setting('address')): ?><p><?= e(setting('address')) ?></p><?php endif; ?>
  </div>
  <?php endif; ?>
</div>
