<?php
/** @var \Erp\Core\View $this */

use Erp\Core\Session;
use Erp\Core\Settings;
use Erp\Core\View;
use Erp\Platform\Auth;
use Erp\Platform\Menu;
use Erp\Platform\Notificacoes;

$user = Auth::user();
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$menu = $user ? Menu::visivel($path) : [];
$empresa = View::shared('empresaAtual');
$empresas = (array) View::shared('empresasAcessiveis', []);
$notifs = $user ? Notificacoes::recentes((int) $user['id'], 8) : [];
$naoLidas = $user ? Notificacoes::naoLidas((int) $user['id']) : 0;
$flash = Session::getFlash('message');
$brand = Settings::get('cor_primaria', '#4338ca');
$logo = Settings::get('logo');
$criar = $user ? Menu::criarRapido() : [];
$paletteItems = [];
foreach ($menu as $g) {
    foreach ($g['itens'] as $i) {
        $paletteItems[] = ['t' => $i['rotulo'], 'g' => $g['grupo'] ?: 'Geral', 'u' => $i['url'], 'i' => $i['icone']];
    }
}
foreach ($criar as $c) {
    $paletteItems[] = ['t' => 'Novo: ' . $c['rotulo'], 'g' => 'Criar', 'u' => $c['url'], 'i' => 'plus'];
}
$initials = $user ? mb_strtoupper(implode('', array_map(static fn ($p) => mb_substr($p, 0, 1), array_slice(preg_split('/\s+/u', trim((string) $user['nome'])) ?: [], 0, 2)))) : '';
?>
<!doctype html>
<html lang="pt-BR" class="h-full">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(($title ?? '') !== '' ? $title . ' · ' . app_name() : app_name()) ?></title>
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="robots" content="noindex, nofollow">
<link rel="preload" href="<?= e(asset('fonts/inter-latin-wght-normal.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23<?= e(ltrim($brand, '#')) ?>'/%3E%3Cpath d='M9 23V9l14 14V9' stroke='white' stroke-width='3' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
<style>:root{--brand-50:<?= e(Settings::rgbShade($brand, 1.92, '#4338ca')) ?>;--brand-100:<?= e(Settings::rgbShade($brand, 1.85, '#4338ca')) ?>;--brand-200:<?= e(Settings::rgbShade($brand, 1.68, '#4338ca')) ?>;--brand-500:<?= e(Settings::rgbShade($brand, 1.18, '#4338ca')) ?>;--brand-600:<?= e(Settings::rgb($brand, '#4338ca')) ?>;--brand-700:<?= e(Settings::rgbShade($brand, 0.84, '#4338ca')) ?>;--brand-800:<?= e(Settings::rgbShade($brand, 0.7, '#4338ca')) ?>}</style>
<?= $this->section('head') ?>
</head>
<body class="h-full">
<a href="#conteudo" class="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-[60] focus:rounded-lg focus:bg-surface focus:px-3 focus:py-2 focus:shadow-pop">Pular para o conteúdo</a>

<div class="min-h-full">
  <div class="fixed inset-0 z-30 hidden bg-ink/40 lg:hidden" data-sidebar-backdrop></div>
  <aside class="fixed inset-y-0 left-0 z-40 flex w-[252px] -translate-x-full flex-col bg-side transition-transform duration-200 lg:translate-x-0" data-sidebar aria-label="Menu principal">
    <div class="flex h-14 shrink-0 items-center gap-2.5 border-b border-side-line px-4">
      <a href="<?= e(url('/')) ?>" class="flex min-w-0 items-center gap-2.5">
        <?php if ($logo !== ''): ?>
          <img src="<?= e(url($logo)) ?>" alt="" class="h-8 w-8 rounded-lg bg-white object-contain p-0.5">
        <?php else: ?>
          <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-brand-600 text-white shadow-sm">
            <svg viewBox="0 0 32 32" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M9 23V9l14 14V9"/></svg>
          </span>
        <?php endif; ?>
        <span class="truncate text-[15px] font-semibold tracking-tight text-white"><?= e(app_name()) ?></span>
      </a>
    </div>
    <nav class="scrollbar-thin flex-1 overflow-y-auto px-2.5 pb-6 pt-2">
      <?php foreach ($menu as $g): ?>
        <?php if ($g['grupo'] !== ''): ?>
          <div class="side-group-title"><?= e($g['grupo']) ?></div>
        <?php endif; ?>
        <ul class="space-y-0.5">
          <?php foreach ($g['itens'] as $item): ?>
            <li>
              <a href="<?= e(url($item['url'])) ?>" class="side-link<?= $item['is_active'] ? ' is-active' : '' ?>"<?= $item['is_active'] ? ' aria-current="page"' : '' ?>>
                <?= icon($item['icone']) ?><span class="truncate"><?= e($item['rotulo']) ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endforeach; ?>
    </nav>
    <div class="border-t border-side-line px-4 py-3 text-[11px] leading-relaxed text-side-muted">
      <div class="flex items-center gap-1.5"><span class="dot bg-emerald-400"></span> Trilha de auditoria ativa</div>
    </div>
  </aside>

  <div class="flex min-h-full min-w-0 flex-col lg:pl-[252px]">
    <header class="topbar sticky top-0 z-20 flex h-14 items-center gap-2 border-b border-line bg-surface/90 px-3 backdrop-blur sm:gap-3 lg:px-6">
      <button type="button" class="btn-icon lg:hidden" data-sidebar-toggle aria-label="Abrir menu"><?= icon('menu') ?></button>

      <?php if ($empresa): ?>
        <details class="relative" data-dropdown>
          <summary class="flex max-w-[260px] items-center gap-2 rounded-lg px-2 py-1.5 text-left hover:bg-ink/5">
            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-brand-50 text-brand-700"><?= icon('building', 'h-4 w-4') ?></span>
            <span class="min-w-0">
              <span class="block truncate text-[13px] font-semibold leading-tight text-ink"><?= e($empresa['nome']) ?></span>
              <span class="block truncate text-[11px] leading-tight text-ink-muted"><?= e($empresa['tipo'] === 'FILIAL' ? 'Filial' : 'Matriz') ?><?= $empresa['cnpj'] ? ' · ' . e(doc_fmt($empresa['cnpj'])) : '' ?></span>
            </span>
            <?php if (count($empresas) > 1): ?><?= icon('selector', 'h-4 w-4 shrink-0 text-ink-faint') ?><?php endif; ?>
          </summary>
          <?php if (count($empresas) > 1): ?>
            <div class="menu left-0 w-72">
              <div class="menu-label">Trocar de empresa</div>
              <?php foreach ($empresas as $emp): ?>
                <form method="post" action="<?= e(url('/empresa/trocar')) ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="empresa_id" value="<?= (int) $emp['id'] ?>">
                  <button class="menu-item" type="submit">
                    <?= icon($emp['tipo'] === 'FILIAL' ? 'map-pin' : 'building') ?>
                    <span class="min-w-0 flex-1">
                      <span class="block truncate font-medium text-ink"><?= e($emp['nome']) ?></span>
                      <span class="block truncate text-xs text-ink-muted"><?= $emp['tipo'] === 'FILIAL' ? 'Filial de ' . e((string) $emp['matriz_nome']) : 'Matriz' ?></span>
                    </span>
                    <?php if ((int) $emp['id'] === (int) $empresa['id']): ?><?= icon('check', 'h-4 w-4 text-brand-600') ?><?php endif; ?>
                  </button>
                </form>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </details>
      <?php endif; ?>

      <button type="button" class="ml-1 hidden h-9 w-full max-w-md items-center gap-2 rounded-lg border border-line bg-canvas/70 px-3 text-left text-sm text-ink-faint transition-colors hover:border-ink/20 hover:bg-surface md:flex" data-cmdk-open>
        <?= icon('search', 'h-4 w-4') ?><span class="flex-1">Buscar clientes, produtos, vendas, telas…</span><span class="kbd">Ctrl</span><span class="kbd">K</span>
      </button>
      <button type="button" class="btn-icon md:hidden" data-cmdk-open aria-label="Buscar"><?= icon('search') ?></button>

      <div class="ml-auto flex items-center gap-1 sm:gap-2">
        <?php if ($criar): ?>
          <details class="relative" data-dropdown>
            <summary class="btn-primary btn-sm cursor-pointer"><?= icon('plus') ?><span class="hidden sm:inline">Novo</span></summary>
            <div class="menu right-0 w-64">
              <div class="menu-label">Criar</div>
              <?php foreach ($criar as $c): ?>
                <a class="menu-item" href="<?= e(url($c['url'])) ?>"><?= icon($c['icone']) ?><?= e($c['rotulo']) ?></a>
              <?php endforeach; ?>
            </div>
          </details>
        <?php endif; ?>

        <details class="relative" data-dropdown>
          <summary class="btn-icon relative cursor-pointer" aria-label="Notificações<?= $naoLidas ? ' (' . $naoLidas . ' não lidas)' : '' ?>">
            <?= icon('bell') ?>
            <?php if ($naoLidas > 0): ?><span class="absolute right-1.5 top-1.5 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-bad px-1 text-[10px] font-bold text-white"><?= $naoLidas > 9 ? '9+' : $naoLidas ?></span><?php endif; ?>
          </summary>
          <div class="menu right-0 w-[min(380px,calc(100vw-1.5rem))] p-0">
            <div class="flex items-center justify-between border-b border-line px-4 py-3">
              <span class="text-sm font-semibold">Notificações</span>
              <?php if ($naoLidas > 0): ?>
                <form method="post" action="<?= e(url('/notificacoes/lidas')) ?>"><?= csrf_field() ?><button class="text-xs font-medium text-brand-700 hover:underline">Marcar todas como lidas</button></form>
              <?php endif; ?>
            </div>
            <div class="max-h-[360px] overflow-y-auto">
              <?php if (!$notifs): ?>
                <div class="px-4 py-10 text-center text-sm text-ink-muted"><?= icon('inbox', 'mx-auto mb-2 h-6 w-6 text-ink-faint') ?>Tudo em dia por aqui.</div>
              <?php endif; ?>
              <?php foreach ($notifs as $n): ?>
                <a href="<?= e(url('/notificacoes/' . (int) $n['id'])) ?>" class="flex gap-3 border-b border-line/60 px-4 py-3 last:border-0 hover:bg-canvas">
                  <span class="mt-1.5 dot <?= $n['lida_em'] ? 'bg-transparent' : 'bg-brand-600' ?>"></span>
                  <span class="min-w-0 flex-1">
                    <span class="block text-sm <?= $n['lida_em'] ? 'text-ink-soft' : 'font-medium text-ink' ?>"><?= e($n['titulo']) ?></span>
                    <?php if ($n['mensagem']): ?><span class="mt-0.5 block text-xs text-ink-muted"><?= e($n['mensagem']) ?></span><?php endif; ?>
                    <span class="mt-1 block text-[11px] text-ink-faint"><?= e(date_br($n['criado_em'])) ?></span>
                  </span>
                </a>
              <?php endforeach; ?>
            </div>
          </div>
        </details>

        <?php if ($user): ?>
          <details class="relative" data-dropdown>
            <summary class="flex cursor-pointer items-center gap-2 rounded-lg p-1 hover:bg-ink/5" aria-label="Menu do usuário">
              <span class="avatar h-8 w-8 text-xs"><?= e($initials) ?></span>
              <span class="hidden text-left xl:block">
                <span class="block max-w-[140px] truncate text-[13px] font-medium leading-tight"><?= e($user['nome']) ?></span>
                <span class="block text-[11px] leading-tight text-ink-muted"><?= e($user['perfil_nome']) ?></span>
              </span>
            </summary>
            <div class="menu right-0 w-64">
              <div class="px-2.5 py-2">
                <div class="truncate text-sm font-semibold"><?= e($user['nome']) ?></div>
                <div class="truncate text-xs text-ink-muted"><?= e($user['email']) ?></div>
              </div>
              <div class="menu-sep"></div>
              <a class="menu-item" href="<?= e(url('/conta')) ?>"><?= icon('user') ?>Minha conta</a>
              <a class="menu-item" href="<?= e(url('/conta/seguranca')) ?>"><?= icon('shield') ?>Segurança e 2FA<?php if (!(int) $user['tem_2fa']): ?><span class="badge badge-yellow ml-auto">Ativar</span><?php endif; ?></a>
              <button type="button" class="menu-item" data-cmdk-open><?= icon('command') ?>Atalhos e busca<span class="ml-auto flex gap-1"><span class="kbd">Ctrl</span><span class="kbd">K</span></span></button>
              <div class="menu-sep"></div>
              <form method="post" action="<?= e(url('/sair')) ?>"><?= csrf_field() ?><button class="menu-item text-bad" type="submit"><?= icon('logout', 'h-4 w-4 text-bad') ?>Sair</button></form>
            </div>
          </details>
        <?php endif; ?>
      </div>
    </header>

    <main id="conteudo" class="mx-auto w-full max-w-[1600px] flex-1 px-4 py-6 sm:px-6 lg:px-8" tabindex="-1">
      <?= $this->section('content') ?>
    </main>
    <footer class="no-print px-4 pb-6 text-center text-[11px] text-ink-faint sm:px-8"><?= e(app_name()) ?> · Valores em reais (R$) · Horário de Brasília</footer>
  </div>
</div>

<dialog id="cmdk" class="modal top-[12vh] m-0 mx-auto w-[min(640px,calc(100vw-1.5rem))] overflow-hidden p-0" aria-label="Busca rápida">
  <div class="flex items-center gap-3 border-b border-line px-4">
    <?= icon('search', 'h-5 w-5 text-ink-faint') ?>
    <input type="text" class="h-14 w-full border-0 bg-transparent p-0 text-[15px] focus:ring-0" placeholder="Buscar telas, clientes, produtos, vendas, notas…" autocomplete="off" spellcheck="false" data-cmdk-input aria-controls="cmdk-results">
    <span class="kbd">Esc</span>
  </div>
  <div id="cmdk-results" class="max-h-[56vh] overflow-y-auto p-2" role="listbox" data-cmdk-results></div>
  <div class="flex items-center gap-4 border-t border-line bg-canvas/60 px-4 py-2 text-[11px] text-ink-muted">
    <span class="flex items-center gap-1"><span class="kbd">↑</span><span class="kbd">↓</span> navegar</span>
    <span class="flex items-center gap-1"><span class="kbd">Enter</span> abrir</span>
    <span class="ml-auto">Dica: comece com <b>&gt;</b> para só telas</span>
  </div>
</dialog>
<script type="application/json" id="cmdk-data"><?= json_script(['items' => $paletteItems]) ?></script>

<div class="pointer-events-none fixed bottom-4 right-4 z-50 flex flex-col items-end gap-2" data-toasts aria-live="polite">
  <?php if (is_array($flash) && ($flash['text'] ?? '') !== ''): ?>
    <?php $ft = (string) ($flash['type'] ?? 'info'); ?>
    <div class="toast" data-toast role="<?= $ft === 'error' ? 'alert' : 'status' ?>">
      <span class="<?= ['success' => 'text-good', 'error' => 'text-bad', 'warning' => 'text-warn'][$ft] ?? 'text-brand-600' ?>"><?= icon(['success' => 'check-circle', 'error' => 'x-circle', 'warning' => 'alert'][$ft] ?? 'info') ?></span>
      <div class="flex-1 pt-0.5 text-ink-soft"><?= e($flash['text']) ?></div>
      <button type="button" class="text-ink-faint hover:text-ink" data-toast-close aria-label="Fechar"><?= icon('x', 'h-4 w-4') ?></button>
    </div>
  <?php endif; ?>
</div>

<dialog id="motivo-dialog" class="modal" aria-labelledby="motivo-title">
  <form method="dialog" data-motivo-form>
    <div class="modal-header">
      <div>
        <h2 class="modal-title" id="motivo-title" data-motivo-title>Confirmar</h2>
        <p class="mt-1 text-sm text-ink-muted" data-motivo-text>Esta ação fica registrada na trilha de auditoria.</p>
      </div>
      <button value="cancel" class="btn-icon btn-sm" aria-label="Fechar"><?= icon('x', 'h-4 w-4') ?></button>
    </div>
    <div class="modal-body">
      <label class="label" for="motivo-input">Justificativa <span class="req">*</span></label>
      <textarea id="motivo-input" class="textarea" rows="3" minlength="10" maxlength="500" required placeholder="Descreva o motivo (mínimo 10 caracteres)" data-motivo-input></textarea>
      <p class="help">Obrigatória: fica gravada com seu usuário, data, hora e IP.</p>
    </div>
    <div class="modal-footer">
      <button value="cancel" class="btn-secondary">Voltar</button>
      <button value="ok" class="btn-danger" data-motivo-confirm>Confirmar</button>
    </div>
  </form>
</dialog>

<div class="chart-tip hidden" data-chart-tip role="tooltip"></div>
<script src="<?= e(asset('js/app.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?= $this->section('scripts') ?>
</body>
</html>
