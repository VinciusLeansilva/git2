/* Loja — interações da vitrine. JavaScript puro, sem dependências.
 * Tudo funciona sem JS (formulários normais); aqui só melhoramos a experiência. */
(function () {
  'use strict';

  var CFG = window.LOJA || {};
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var BRL = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
  var money = function (cents) { return BRL.format((cents || 0) / 100); };
  var digits = function (s) { return String(s || '').replace(/\D+/g, ''); };
  var esc = function (s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  };
  var pctLabel = function (p) { return String(Math.round(p * 10) / 10).replace('.', ','); };
  var percentOf = function (cents, pct) { return Math.floor((cents * pct) / 100 + 1e-9); };
  var debounce = function (fn, ms) {
    var t;
    return function () { var a = arguments, self = this; clearTimeout(t); t = setTimeout(function () { fn.apply(self, a); }, ms); };
  };

  /* ---------- Requisições ---------- */
  function api(url, opts) {
    opts = opts || {};
    var headers = { 'Accept': 'application/json', 'X-Requested-With': 'fetch' };
    var body = opts.body;
    if (body && !(body instanceof FormData)) {
      var fd = new FormData();
      Object.keys(body).forEach(function (k) { fd.append(k, body[k]); });
      body = fd;
    }
    if (body) {
      headers['X-CSRF-Token'] = CFG.csrf || '';
      if (!body.has('_csrf')) { body.append('_csrf', CFG.csrf || ''); }
    }
    return fetch(url, { method: opts.method || (body ? 'POST' : 'GET'), headers: headers, body: body, credentials: 'same-origin' })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (data) {
          data = data || {};
          data._status = r.status;
          if (!r.ok && data.ok === undefined) { data.ok = false; }
          return data;
        });
      })
      .catch(function () { return { ok: false, error: 'Sem conexão. Verifique sua internet e tente de novo.', _status: 0 }; });
  }

  /* ---------- Avisos (toasts) ---------- */
  function toast(msg, type) {
    var box = $('[data-toasts]');
    if (!box || !msg) { return; }
    var el = document.createElement('div');
    var tone = type === 'error' ? 'bg-rose-600' : 'bg-ink';
    el.className = 'toast pointer-events-auto animate-pop rounded-xl px-4 py-3 text-sm font-medium text-white shadow-lift ' + tone;
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    el.textContent = msg;
    box.appendChild(el);
    setTimeout(function () { el.style.opacity = '0'; el.style.transition = 'opacity .3s'; }, 3200);
    setTimeout(function () { el.remove(); }, 3600);
  }

  /* ---------- Marketing (GA4 / Meta) — só com consentimento ---------- */
  var FB_MAP = { view_item: 'ViewContent', add_to_cart: 'AddToCart', begin_checkout: 'InitiateCheckout', purchase: 'Purchase', search: 'Search' };

  function track(ev) {
    if (!ev || !ev.name) { return; }
    var p = ev.params || {};
    if (ev.name === 'purchase' && p.transaction_id) {
      var key = 'loja_purchase_' + p.transaction_id;
      try { if (localStorage.getItem(key)) { return; } localStorage.setItem(key, '1'); } catch (e) { /* modo privado */ }
    }
    if (typeof window.gtag === 'function') { window.gtag('event', ev.name, p); }
    if (typeof window.fbq === 'function' && FB_MAP[ev.name]) {
      var items = p.items || [];
      var data = ev.name === 'search' ? { search_string: p.search_term } : {
        value: p.value, currency: p.currency || 'BRL', content_type: 'product',
        content_ids: items.map(function (i) { return i.item_id; }),
        num_items: items.reduce(function (n, i) { return n + (i.quantity || 1); }, 0)
      };
      window.fbq('track', FB_MAP[ev.name], data);
    }
  }

  function loadMarketing() {
    if (CFG.marketingLoaded) { return; }
    CFG.marketingLoaded = true;
    if (CFG.ga4 && typeof window.gtag !== 'function') {
      var s = document.createElement('script');
      s.async = true;
      s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(CFG.ga4);
      document.head.appendChild(s);
      window.dataLayer = window.dataLayer || [];
      window.gtag = function () { window.dataLayer.push(arguments); };
      window.gtag('js', new Date());
      window.gtag('config', CFG.ga4);
    }
    if (CFG.pixel && typeof window.fbq !== 'function') {
      var n = window.fbq = function () { n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments); };
      if (!window._fbq) { window._fbq = n; }
      n.push = n; n.loaded = true; n.version = '2.0'; n.queue = [];
      var f = document.createElement('script');
      f.async = true;
      f.src = 'https://connect.facebook.net/en_US/fbevents.js';
      document.head.appendChild(f);
      window.fbq('init', CFG.pixel);
      window.fbq('track', 'PageView');
    }
  }

  function initConsent() {
    $$('[data-consent]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var choice = btn.getAttribute('data-consent') === 'all' ? 'all' : 'essential';
        var banner = $('[data-cookie-banner]');
        if (banner) { banner.remove(); }
        api('/api/cookies', { body: { choice: choice } });
        if (choice === 'all') {
          loadMarketing();
          (CFG.events || []).forEach(track);
        }
      });
    });
  }

  /* ---------- Painéis (menu e carrinho) ---------- */
  var lastFocus = null;
  function openPanel(name) {
    var panel = $('[data-panel="' + name + '"]');
    if (!panel) { return; }
    lastFocus = document.activeElement;
    panel.classList.remove('hidden');
    document.documentElement.style.overflow = 'hidden';
    var f = $('[data-close]:not(div), a, button, input', panel);
    if (f) { setTimeout(function () { f.focus(); }, 30); }
    if (name === 'cart') { refreshCart(); }
  }
  function closePanels() {
    $$('[data-panel]').forEach(function (p) { p.classList.add('hidden'); });
    document.documentElement.style.overflow = '';
    if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
  }
  function initPanels() {
    $$('[data-open]').forEach(function (b) {
      b.addEventListener('click', function () { openPanel(b.getAttribute('data-open')); });
    });
    $$('[data-close]').forEach(function (b) { b.addEventListener('click', closePanels); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closePanels(); } });
  }

  /* ---------- Carrinho lateral ---------- */
  function setCount(n) {
    $$('[data-cart-count]').forEach(function (el) {
      el.textContent = n;
      el.classList.toggle('hidden', !n);
    });
  }

  function renderCart(c) {
    if (!c) { return; }
    setCount(c.count || 0);
    var box = $('[data-cart-lines]');
    var footer = $('[data-cart-footer]');
    if (!box) { return; }
    var lines = c.lines || [];
    if (!lines.length) {
      box.innerHTML = '<div class="py-16 text-center"><p class="font-semibold">Seu carrinho está vazio</p>' +
        '<p class="mt-1 text-sm text-ink-muted">Explore nossos produtos e encontre algo especial.</p>' +
        '<a href="/produtos" class="btn btn-primary mt-5">Ver produtos</a></div>';
      if (footer) { footer.classList.add('hidden'); }
    } else {
      if (footer) { footer.classList.remove('hidden'); }
      box.innerHTML = '<ul class="divide-y divide-slate-100">' + lines.map(function (l) {
        return '<li class="flex gap-3 py-4">' +
          '<a href="' + esc(l.url) + '" class="h-16 w-16 shrink-0 overflow-hidden rounded-lg bg-slate-100"><img src="' + esc(l.image) + '" alt="" class="h-full w-full object-cover" loading="lazy"></a>' +
          '<div class="min-w-0 flex-1">' +
            '<a href="' + esc(l.url) + '" class="line-clamp-2 text-sm font-medium hover:text-primary">' + esc(l.name) + '</a>' +
            (l.variant ? '<p class="text-xs text-ink-muted">' + esc(l.variant) + '</p>' : '') +
            (!l.available ? '<p class="text-xs font-medium text-rose-600">Indisponível</p>' : '') +
            '<div class="mt-2 flex items-center justify-between">' +
              '<div class="flex items-center rounded-lg border border-slate-300">' +
                '<button type="button" class="grid h-8 w-8 place-items-center" data-line-qty="' + (l.quantity - 1) + '" data-variant="' + l.variant_id + '" aria-label="Diminuir">−</button>' +
                '<span class="w-7 text-center text-sm font-semibold">' + l.quantity + '</span>' +
                '<button type="button" class="grid h-8 w-8 place-items-center disabled:opacity-40" data-line-qty="' + (l.quantity + 1) + '" data-variant="' + l.variant_id + '" aria-label="Aumentar"' + (l.quantity >= l.max_qty ? ' disabled' : '') + '>+</button>' +
              '</div>' +
              '<span class="text-sm font-semibold">' + esc(l.total_fmt) + '</span>' +
            '</div>' +
            '<button type="button" class="mt-1 text-xs text-ink-muted hover:text-rose-600" data-line-remove="' + l.variant_id + '">Remover</button>' +
          '</div></li>';
      }).join('') + '</ul>';
    }
    var sub = $('[data-cart-subtotal]');
    if (sub) { sub.textContent = c.total_fmt || c.subtotal_fmt; }
    var pix = $('[data-cart-pix]');
    if (pix) {
      var showPix = lines.length && c.pix_percent > 0;
      pix.classList.toggle('hidden', !showPix);
      if (showPix) { pix.textContent = c.pix_total_fmt + ' pagando com Pix (' + pctLabel(c.pix_percent) + '% off)'; }
    }
    var free = $('[data-cart-free]');
    if (free) {
      var showFree = lines.length && c.requires_shipping && c.free_shipping_enabled;
      free.classList.toggle('hidden', !showFree);
      if (showFree) {
        free.innerHTML = (c.free_shipping_missing_fmt
          ? 'Faltam <strong>' + esc(c.free_shipping_missing_fmt) + '</strong> para <strong class="text-emerald-700">frete grátis</strong>.'
          : '<strong class="text-emerald-700">🎉 Você ganhou frete grátis!</strong>') +
          '<div class="mt-2 h-1.5 overflow-hidden rounded-full bg-white"><div class="h-full rounded-full bg-accent" style="width:' + (c.free_shipping_progress || 0) + '%"></div></div>';
      }
    }
  }

  function refreshCart() {
    return api('/api/carrinho').then(function (c) { if (c && c._status === 200) { renderCart(c); } });
  }

  function initCartDrawer() {
    var box = $('[data-cart-lines]');
    if (!box) { return; }
    box.addEventListener('click', function (e) {
      var q = e.target.closest('[data-line-qty]');
      var r = e.target.closest('[data-line-remove]');
      if (q) {
        api('/carrinho/atualizar', { body: { variant_id: q.getAttribute('data-variant'), quantity: q.getAttribute('data-line-qty') } })
          .then(function (res) { if (res.error) { toast(res.error, 'error'); } renderCart(res.cart); });
      } else if (r) {
        api('/carrinho/remover', { body: { variant_id: r.getAttribute('data-line-remove') } })
          .then(function (res) { renderCart(res.cart); });
      }
    });
  }

  /* ---------- Adicionar ao carrinho (AJAX) ---------- */
  function initAjaxCart() {
    $$('form[data-ajax-cart]').forEach(function (form) {
      form.addEventListener('submit', function (e) {
        var submitter = e.submitter;
        if (submitter && submitter.name === 'buy_now') { return; } // "Comprar agora" segue direto para o checkout
        e.preventDefault();
        var btn = submitter || $('[type=submit]', form);
        if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
        api(form.action, { body: new FormData(form) }).then(function (res) {
          if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); }
          if (!res.ok) {
            toast(res.error || 'Não foi possível adicionar. Tente de novo.', 'error');
            return;
          }
          if (res.redirect) { window.location.href = res.redirect; return; }
          if (res.event) { track(res.event); }
          renderCart(res.cart);
          openPanel('cart');
          toast(res.message || 'Produto adicionado!');
        });
      });
    });
  }

  /* ---------- Página do produto: variações, preço, quantidade ---------- */
  function maxInstallments(total) {
    var n = Math.max(1, CFG.installmentsMax || 0);
    while (n > 1 && Math.floor(total / n) < 500) { n--; }
    return n;
  }

  function priceHtml(price, compare, pixPercent) {
    var h = '<div class="space-y-1">';
    if (compare && compare > price) {
      h += '<p class="text-sm text-ink-muted"><span class="line-through">' + money(compare) + '</span> <span class="badge badge-sale ml-1">-' + Math.floor(100 - (price * 100) / compare) + '%</span></p>';
    }
    h += '<p class="text-3xl font-extrabold tracking-tight text-ink" data-price>' + money(price) + '</p>';
    if (pixPercent > 0) {
      h += '<p class="text-base font-semibold text-emerald-700" data-pix-price>' + money(price - percentOf(price, pixPercent)) + ' no Pix <span class="font-normal text-emerald-600">(' + pctLabel(pixPercent) + '% off)</span></p>';
    }
    if (CFG.installmentsMax > 1) {
      var max = maxInstallments(price);
      var free = Math.min(max, CFG.installmentsFree || 1);
      if (max > 1) {
        h += '<p class="text-sm text-ink-muted" data-installments>' + (free > 1
          ? 'ou ' + free + 'x de ' + money(Math.ceil(price / free)) + ' sem juros'
          : 'ou em até ' + max + 'x no cartão') + '</p>';
      }
    }
    return h + '</div>';
  }

  function initProduct() {
    var form = $('form[data-product-form]');
    if (!form) { return; }
    var variants = [];
    try { variants = JSON.parse(form.getAttribute('data-variants') || '[]'); } catch (e) { variants = []; }
    var pixPercent = parseFloat(form.getAttribute('data-pix-percent') || '0') || 0;
    var input = $('[data-variant-input]', form);
    var addBtn = $('[data-add-button]', form);
    var addLabel = $('[data-add-label]', form);
    var buyNow = $('[data-buy-now]', form);
    var qtyInput = $('[data-qty-input]', form);
    var optionButtons = $$('[data-option]', form);
    var select = $('[data-variant-select]', form);
    var current = variants.find(function (v) { return String(v.id) === input.value; }) || variants[0];
    var selected = current ? (current.options || []).slice() : [];

    function apply(v) {
      current = v || null;
      var available = !!(v && v.available);
      if (v) { input.value = v.id; }
      var block = $('[data-price-block]');
      if (block && v) { block.innerHTML = priceHtml(v.price, v.compare, pixPercent); }
      var sticky = $('[data-sticky-price]');
      if (sticky && v) { sticky.textContent = money(v.price); }
      var sku = $('[data-sku]');
      if (sku && v && v.sku) { sku.textContent = v.sku; }
      var note = $('[data-stock-note]', form);
      if (note) {
        var low = v && v.available && v.low;
        note.classList.toggle('hidden', !low);
        note.classList.toggle('text-amber-700', !!low);
        note.textContent = low ? 'Restam apenas ' + v.stock + ' em estoque' : '';
      }
      if (addBtn) { addBtn.disabled = !available; }
      if (buyNow) { buyNow.disabled = !available; }
      if (addLabel) { addLabel.textContent = v ? (available ? 'Adicionar ao carrinho' : 'Esgotado') : 'Escolha uma opção'; }
      if (qtyInput) {
        var max = v && v.stock !== null && v.stock !== undefined ? Math.max(1, Math.min(99, v.stock)) : 99;
        qtyInput.max = String(max);
        if (+qtyInput.value > max) { qtyInput.value = String(max); }
      }
    }

    function matches(v, opts) {
      return opts.every(function (val, i) { return val == null || (v.options || [])[i] === val; });
    }

    function refreshButtons() {
      optionButtons.forEach(function (b) {
        var i = +b.getAttribute('data-option');
        var val = b.getAttribute('data-value');
        b.setAttribute('aria-pressed', selected[i] === val ? 'true' : 'false');
        var test = selected.slice(); test[i] = val;
        var possible = variants.some(function (v) { return v.available && matches(v, test); });
        b.setAttribute('data-unavailable', possible ? 'false' : 'true');
      });
      $$('[data-option-label]', form).forEach(function (l) {
        l.textContent = selected[+l.getAttribute('data-option-label')] || '';
      });
    }

    optionButtons.forEach(function (b) {
      b.addEventListener('click', function () {
        var i = +b.getAttribute('data-option');
        selected[i] = b.getAttribute('data-value');
        var exact = variants.find(function (v) { return matches(v, selected) && (v.options || []).length === selected.filter(function (x) { return x != null; }).length; });
        if (!exact || !exact.available) {
          // Ajusta as demais opções para a primeira combinação disponível com esta escolha.
          var alt = variants.find(function (v) { return v.available && (v.options || [])[i] === selected[i]; });
          if (alt) { selected = alt.options.slice(); exact = alt; }
        }
        apply(exact || null);
        refreshButtons();
      });
    });
    if (select) {
      select.addEventListener('change', function () {
        apply(variants.find(function (v) { return String(v.id) === select.value; }));
      });
    }
    if (optionButtons.length) { refreshButtons(); }

    // Barra fixa no celular: aparece quando o botão principal sai da tela.
    var bar = $('[data-sticky-buy]');
    var stickyAdd = $('[data-sticky-add]');
    if (bar && addBtn && 'IntersectionObserver' in window) {
      bar.style.transition = 'transform .25s';
      var io = new IntersectionObserver(function (entries) {
        bar.style.transform = entries[0].isIntersecting ? 'translateY(110%)' : 'translateY(0)';
      });
      io.observe(addBtn);
    }
    if (stickyAdd) {
      stickyAdd.addEventListener('click', function () {
        if (addBtn && !addBtn.disabled) {
          if (form.requestSubmit) { form.requestSubmit(addBtn); } else { addBtn.click(); }
        } else {
          form.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      });
    }

    var params = new URLSearchParams(window.location.search);
    if (params.get('v') && current) { apply(current); }
  }

  function initQty() {
    $$('[data-qty]').forEach(function (box) {
      var input = $('[data-qty-input]', box);
      if (!input) { return; }
      var clamp = function (n) { return Math.max(1, Math.min(+input.max || 99, n || 1)); };
      $('[data-qty-dec]', box).addEventListener('click', function () { input.value = clamp(+input.value - 1); });
      $('[data-qty-inc]', box).addEventListener('click', function () { input.value = clamp(+input.value + 1); });
      input.addEventListener('change', function () { input.value = clamp(parseInt(input.value, 10)); });
    });
  }

  /* ---------- Galeria e carrossel ---------- */
  function syncDots(track, dots) {
    var i = Math.round(track.scrollLeft / Math.max(1, track.clientWidth));
    dots.forEach(function (d, k) { d.setAttribute('aria-current', k === i ? 'true' : 'false'); });
    return i;
  }

  function initGallery() {
    $$('[data-gallery]').forEach(function (g) {
      var track = $('[data-gallery-track]', g);
      var thumbs = $$('[data-gallery-thumbs] [data-index]', g);
      if (!track || !thumbs.length) { return; }
      thumbs.forEach(function (t) {
        t.addEventListener('click', function () {
          track.scrollTo({ left: track.clientWidth * +t.getAttribute('data-index'), behavior: 'smooth' });
        });
      });
      track.addEventListener('scroll', debounce(function () { syncDots(track, thumbs); }, 60), { passive: true });
    });
  }

  function initCarousel() {
    $$('[data-carousel]').forEach(function (c) {
      var track = $('[data-carousel-track]', c);
      var dots = $$('[data-carousel-dots] [data-index]', c);
      if (!track || dots.length < 2) { return; }
      var go = function (i) { track.scrollTo({ left: track.clientWidth * i, behavior: 'smooth' }); };
      dots.forEach(function (d) { d.addEventListener('click', function () { go(+d.getAttribute('data-index')); }); });
      track.addEventListener('scroll', debounce(function () { syncDots(track, dots); }, 60), { passive: true });
      syncDots(track, dots);
      if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
      var paused = false;
      c.addEventListener('mouseenter', function () { paused = true; });
      c.addEventListener('mouseleave', function () { paused = false; });
      c.addEventListener('focusin', function () { paused = true; });
      setInterval(function () {
        if (paused || document.hidden) { return; }
        var i = syncDots(track, dots);
        go((i + 1) % dots.length);
      }, 6000);
    });
  }

  /* ---------- Máscaras ---------- */
  var masks = {
    cep: function (v) { v = digits(v).slice(0, 8); return v.length > 5 ? v.slice(0, 5) + '-' + v.slice(5) : v; },
    phone: function (v) {
      v = digits(v).slice(0, 11);
      if (v.length <= 2) { return v.length ? '(' + v : v; }
      if (v.length <= 6) { return '(' + v.slice(0, 2) + ') ' + v.slice(2); }
      if (v.length <= 10) { return '(' + v.slice(0, 2) + ') ' + v.slice(2, 6) + '-' + v.slice(6); }
      return '(' + v.slice(0, 2) + ') ' + v.slice(2, 7) + '-' + v.slice(7);
    },
    cpf: function (v) {
      v = digits(v).slice(0, 11);
      return v.replace(/^(\d{3})(\d)/, '$1.$2').replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d{1,2})$/, '.$1-$2');
    }
  };
  function initMasks() {
    [['[data-cep-mask]', 'cep'], ['[data-phone-mask]', 'phone'], ['[data-cpf-mask]', 'cpf']].forEach(function (m) {
      $$(m[0]).forEach(function (el) {
        var fn = masks[m[1]];
        if (el.value) { el.value = fn(el.value); }
        el.addEventListener('input', function () { el.value = fn(el.value); });
      });
    });
  }

  function validCpf(v) {
    v = digits(v);
    if (v.length !== 11 || /^(\d)\1{10}$/.test(v)) { return false; }
    for (var t = 9; t < 11; t++) {
      var s = 0;
      for (var i = 0; i < t; i++) { s += +v[i] * (t + 1 - i); }
      var d = ((10 * s) % 11) % 10;
      if (+v[t] !== d) { return false; }
    }
    return true;
  }

  /* ---------- Frete na página do produto ---------- */
  function shippingListHtml(res) {
    if (!res.ok) { return '<p class="text-rose-600">' + esc(res.error || 'Não foi possível calcular agora.') + '</p>'; }
    if (res.digital) { return '<p class="text-emerald-700">' + esc(res.message) + '</p>'; }
    if (!res.options.length) { return '<p class="text-ink-muted">' + esc(res.message) + '</p>'; }
    return res.options.map(function (o) {
      return '<div class="flex items-center justify-between gap-3 rounded-xl bg-slate-50 px-3 py-2">' +
        '<div><p class="font-medium">' + esc(o.name) + '</p><p class="text-xs text-ink-muted">' + esc(o.delivery) + (o.note ? ' · ' + esc(o.note) : '') + '</p></div>' +
        '<p class="font-semibold ' + (o.price_cents === 0 ? 'text-emerald-700' : '') + '">' + esc(o.price_fmt) + '</p></div>';
    }).join('');
  }

  function initShippingCalc() {
    var calc = $('[data-shipping-calc]');
    if (!calc) { return; }
    var form = $('[data-shipping-form]', calc);
    var out = $('[data-shipping-results]', calc);
    try { var saved = localStorage.getItem('loja_cep'); if (saved) { $('[name=cep]', form).value = masks.cep(saved); } } catch (e) { /* */ }
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var cep = digits($('[name=cep]', form).value);
      if (cep.length !== 8) { toast('Digite um CEP com 8 números.', 'error'); return; }
      try { localStorage.setItem('loja_cep', cep); } catch (err) { /* */ }
      var pf = $('form[data-product-form]');
      var vid = pf ? $('[data-variant-input]', pf).value : '';
      var qty = pf && $('[data-qty-input]', pf) ? $('[data-qty-input]', pf).value : 1;
      out.classList.remove('hidden');
      out.innerHTML = '<div class="skeleton h-12"></div>';
      api('/api/frete?cep=' + cep + '&variant_id=' + encodeURIComponent(vid) + '&qty=' + encodeURIComponent(qty))
        .then(function (res) { out.innerHTML = shippingListHtml(res); });
    });
  }

  /* ---------- Busca com sugestões ---------- */
  function initSearch() {
    $$('[data-search]').forEach(function (form) {
      var input = $('[data-search-input]', form);
      var box = $('[data-search-results]', form);
      if (!input || !box) { return; }
      var active = -1;
      var hide = function () { box.classList.add('hidden'); active = -1; };
      var run = debounce(function () {
        var q = input.value.trim();
        if (q.length < 2) { hide(); return; }
        api('/api/busca?q=' + encodeURIComponent(q)).then(function (res) {
          if (input.value.trim() !== q) { return; }
          var items = res.items || [];
          box.innerHTML = items.length ? items.map(function (p) {
            return '<a href="' + esc(p.url) + '" class="flex items-center gap-3 px-4 py-2.5 hover:bg-slate-50 aria-selected:bg-slate-50" role="option">' +
              '<img src="' + esc(p.image_url) + '" alt="" class="h-10 w-10 rounded-lg object-cover">' +
              '<span class="min-w-0 flex-1 truncate text-sm">' + esc(p.name) + '</span>' +
              '<span class="text-sm font-semibold">' + esc(p.price_fmt) + '</span></a>';
          }).join('') + '<a href="' + esc(res.all_url) + '" class="block border-t px-4 py-2.5 text-center text-sm font-semibold text-primary hover:bg-slate-50">Ver todos os resultados</a>'
            : '<p class="px-4 py-3 text-sm text-ink-muted">Nenhum produto encontrado para “' + esc(q) + '”.</p>';
          box.classList.remove('hidden');
          active = -1;
        });
      }, 220);
      input.addEventListener('input', run);
      input.addEventListener('keydown', function (e) {
        var links = $$('a', box);
        if (box.classList.contains('hidden') || !links.length) { return; }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
          e.preventDefault();
          active = (active + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length;
          links.forEach(function (l, i) { l.setAttribute('aria-selected', i === active ? 'true' : 'false'); });
        } else if (e.key === 'Enter' && active >= 0) {
          e.preventDefault();
          window.location.href = links[active].href;
        } else if (e.key === 'Escape') {
          hide();
        }
      });
      document.addEventListener('click', function (e) { if (!form.contains(e.target)) { hide(); } });
    });
  }

  /* ---------- Checkout ---------- */
  function initCheckout() {
    var form = $('form[data-checkout]');
    if (!form) { return; }
    var subtotal = +form.getAttribute('data-subtotal') || 0;
    var discount = +form.getAttribute('data-discount') || 0;
    var freeCoupon = form.getAttribute('data-free-coupon') === '1';
    var pixPercent = Math.min(50, parseFloat(form.getAttribute('data-pix-percent') || '0') || 0);
    var needsShipping = form.getAttribute('data-requires-shipping') === '1';
    var optsBox = $('[data-shipping-options]', form);
    var cepInput = $('[data-checkout-cep]', form);
    var cepStatus = $('[data-cep-status]', form);
    var lastCep = '';

    function method() { var r = $('input[name=payment_method]:checked', form); return r ? r.value : ''; }
    function shippingCents() {
      var r = $('input[name=shipping_option]:checked', form);
      return r ? (+r.getAttribute('data-price') || 0) : null;
    }

    function recalc() {
      var after = subtotal - discount;
      var isPix = method() === 'pix' || method() === 'pix_mp';
      var pix = isPix && pixPercent > 0 ? percentOf(after, pixPercent) : 0;
      var ship = needsShipping ? shippingCents() : 0;
      var shipEl = $('[data-sum-shipping]', form);
      if (shipEl) {
        if (ship === null) { shipEl.textContent = '—'; shipEl.className = 'text-ink-muted'; }
        else if (ship === 0 || freeCoupon) { shipEl.textContent = 'Grátis'; shipEl.className = 'font-semibold text-emerald-700'; }
        else { shipEl.textContent = money(ship); shipEl.className = ''; }
      }
      var effShip = freeCoupon ? 0 : (ship || 0);
      var row = $('[data-sum-pix-row]', form);
      if (row) {
        row.classList.toggle('hidden', !pix);
        row.classList.toggle('flex', !!pix);
        $('[data-sum-pix]', form).textContent = '-' + money(pix);
      }
      var total = Math.max(0, after - pix + effShip);
      $('[data-sum-total]', form).textContent = money(total);
      var inst = $('[data-sum-installments]', form);
      if (inst) {
        var n = method() === 'card_mp' && CFG.installmentsMax > 1 ? maxInstallments(total) : 1;
        var free = Math.min(n, CFG.installmentsFree || 1);
        inst.classList.toggle('hidden', n < 2);
        inst.textContent = n < 2 ? '' : (free > 1 ? 'ou ' + free + 'x de ' + money(Math.ceil(total / free)) + ' sem juros' : 'em até ' + n + 'x no cartão');
      }
    }

    function renderOptions(res) {
      if (!optsBox) { return; }
      if (!res.ok || !res.options || !res.options.length) {
        optsBox.innerHTML = '<p class="rounded-xl border border-dashed border-rose-300 bg-rose-50 px-4 py-3 text-sm text-rose-800">' + esc(res.error || res.message || 'Sem opções de entrega para este CEP.') + '</p>';
        recalc();
        return;
      }
      var want = optsBox.getAttribute('data-selected') || '';
      if (!res.options.some(function (o) { return o.id === want; })) { want = res.options[0].id; }
      optsBox.innerHTML = res.options.map(function (o) {
        return '<label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 p-4 transition hover:border-primary has-[:checked]:border-primary has-[:checked]:bg-primary/5">' +
          '<input type="radio" name="shipping_option" value="' + esc(o.id) + '" data-price="' + o.price_cents + '" class="radio"' + (o.id === want ? ' checked' : '') + '>' +
          '<span class="flex-1"><span class="block font-semibold">' + esc(o.name) + '</span><span class="block text-sm text-ink-muted">' + esc(o.delivery) + (o.note ? ' · ' + esc(o.note) : '') + '</span></span>' +
          '<span class="font-semibold ' + (o.price_cents === 0 ? 'text-emerald-700' : '') + '">' + esc(o.price_fmt) + '</span></label>';
      }).join('');
      optsBox.setAttribute('data-selected', want);
      recalc();
    }

    function quote(cep) {
      if (!needsShipping || !optsBox) { return; }
      optsBox.innerHTML = '<div class="skeleton h-16"></div><div class="skeleton h-16"></div>';
      api('/api/frete?cep=' + cep).then(renderOptions);
    }

    function fillAddress(cep) {
      if (cepStatus) { cepStatus.textContent = 'Buscando endereço…'; }
      var ctrl = 'AbortController' in window ? new AbortController() : null;
      if (ctrl) { setTimeout(function () { ctrl.abort(); }, 6000); }
      fetch('https://viacep.com.br/ws/' + cep + '/json/', { credentials: 'omit', signal: ctrl ? ctrl.signal : undefined })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || d.erro) {
            if (cepStatus) { cepStatus.textContent = 'CEP não encontrado. Preencha o endereço manualmente.'; }
            return;
          }
          var set = function (name, val) { var el = $('[name=' + name + ']', form); if (el && val) { el.value = val; el.classList.remove('is-invalid'); } };
          set('street', d.logradouro); set('district', d.bairro); set('city', d.localidade); set('uf', d.uf);
          if (cepStatus) { cepStatus.textContent = d.localidade ? d.localidade + '/' + d.uf : ''; }
          var next = $('[name=' + (d.logradouro ? 'number' : 'street') + ']', form);
          if (next && !next.value) { next.focus(); }
        })
        .catch(function () { if (cepStatus) { cepStatus.textContent = 'Preencha o endereço manualmente.'; } });
    }

    if (cepInput) {
      var onCep = function () {
        var cep = digits(cepInput.value);
        if (cep.length === 8 && cep !== lastCep) {
          lastCep = cep;
          var street = $('[name=street]', form);
          if (!street || !street.value || cepInput.dataset.touched) { fillAddress(cep); }
          quote(cep);
        }
      };
      cepInput.addEventListener('input', function () { cepInput.dataset.touched = '1'; onCep(); });
      if (digits(cepInput.value).length === 8) { onCep(); }
    }

    form.addEventListener('change', function (e) {
      if (e.target.name === 'shipping_option') {
        optsBox.setAttribute('data-selected', e.target.value);
        recalc();
      }
      if (e.target.name === 'payment_method') { recalc(); }
    });

    // Contato salvo cedo: permite lembrar o cliente se ele não concluir a compra.
    var saveContact = debounce(function () {
      var email = $('[name=email]', form).value.trim();
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { return; }
      var mk = $('[name=accepts_marketing]', form);
      api('/api/checkout/contato', { body: {
        email: email, name: $('[name=name]', form).value, phone: $('[name=phone]', form).value, accepts_marketing: mk && mk.checked ? '1' : ''
      } });
    }, 800);
    $$('[data-contact]', form).forEach(function (el) { el.addEventListener('change', saveContact); });

    // Validação amigável antes de enviar (o servidor valida tudo de novo).
    function mark(name, msg) {
      var el = $('[name=' + name + ']', form);
      if (!el) { return null; }
      var holder = el.closest('div') || el.parentNode;
      var old = $('.field-error[data-js]', holder);
      if (old) { old.remove(); }
      el.classList.toggle('is-invalid', !!msg);
      if (msg) {
        var p = document.createElement('p');
        p.className = 'field-error';
        p.setAttribute('data-js', '');
        p.textContent = msg;
        holder.appendChild(p);
      }
      return msg ? el : null;
    }

    form.addEventListener('submit', function (e) {
      var errs = [];
      var v = function (n) { var el = $('[name=' + n + ']', form); return el ? el.value.trim() : ''; };
      errs.push(mark('email', /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v('email')) ? '' : 'Informe um e-mail válido.'));
      errs.push(mark('name', v('name').indexOf(' ') > 0 && v('name').length >= 5 ? '' : 'Informe nome e sobrenome.'));
      errs.push(mark('phone', digits(v('phone')).length >= 10 ? '' : 'Informe um celular com DDD.'));
      if ($('[name=cpf]', form) && $('[name=cpf]', form).required) { errs.push(mark('cpf', validCpf(v('cpf')) ? '' : 'CPF inválido.')); }
      if (needsShipping) {
        var pickup = ($('input[name=shipping_option]:checked', form) || {}).value === 'pickup';
        errs.push(mark('cep', digits(v('cep')).length === 8 ? '' : 'Informe o CEP.'));
        if (!pickup) {
          errs.push(mark('street', v('street') ? '' : 'Informe a rua.'));
          errs.push(mark('number', v('number') ? '' : 'Informe o número (ou S/N).'));
          errs.push(mark('district', v('district') ? '' : 'Informe o bairro.'));
          errs.push(mark('city', v('city') ? '' : 'Informe a cidade.'));
          errs.push(mark('uf', v('uf') ? '' : 'Selecione o estado.'));
        }
        if (!$('input[name=shipping_option]:checked', form)) {
          errs.push(optsBox);
          toast('Escolha a forma de entrega.', 'error');
        }
      }
      if (!method()) { errs.push($('[data-payment]', form)); toast('Escolha a forma de pagamento.', 'error'); }
      var first = errs.filter(Boolean)[0];
      if (first) {
        e.preventDefault();
        first.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (first.focus) { setTimeout(function () { first.focus({ preventScroll: true }); }, 300); }
        return;
      }
      var btn = $('[data-place-order]', form);
      if (btn) {
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        var span = $('span', btn);
        if (span) { span.textContent = 'Processando…'; }
      }
    });

    recalc();
  }

  /* ---------- Página do pedido ---------- */
  function initOrder() {
    var box = $('[data-order]');
    $$('[data-copy]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var src = $('[data-copy-source]');
        if (!src) { return; }
        var done = function () {
          toast('Código Pix copiado! Agora cole no app do seu banco.');
          btn.classList.add('btn-buy');
        };
        if (navigator.clipboard && window.isSecureContext) {
          navigator.clipboard.writeText(src.value).then(done, function () { src.select(); document.execCommand('copy'); done(); });
        } else {
          src.select(); document.execCommand('copy'); done();
        }
      });
    });

    $$('[data-countdown]').forEach(function (el) {
      var end = +el.getAttribute('data-countdown') * 1000;
      var tick = function () {
        var left = end - Date.now();
        if (left <= 0) { el.textContent = '(prazo encerrado)'; return false; }
        var h = Math.floor(left / 3600000);
        var m = Math.floor((left % 3600000) / 60000);
        el.textContent = '(faltam ' + (h > 0 ? h + 'h ' : '') + m + 'min)';
        return true;
      };
      if (tick()) { var t = setInterval(function () { if (!tick()) { clearInterval(t); } }, 30000); }
    });

    if (!box || box.getAttribute('data-poll') !== '1') { return; }
    var token = box.getAttribute('data-token');
    var startStatus = box.getAttribute('data-status');
    var startPay = box.getAttribute('data-payment-status');
    var started = Date.now();
    var poll = function () {
      if (Date.now() - started > 30 * 60000) { return; }
      if (document.hidden) { setTimeout(poll, 5000); return; }
      api('/api/pedido/' + token + '/status').then(function (s) {
        if (s && (s.paid || (s.status && s.status !== startStatus) || (s.payment_status && s.payment_status !== startPay))) {
          window.location.reload();
          return;
        }
        setTimeout(poll, 6000);
      });
    };
    setTimeout(poll, 5000);
  }

  /* ---------- Newsletter e formulários auxiliares ---------- */
  function initNewsletter() {
    $$('form[data-newsletter]').forEach(function (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var msg = $('[data-newsletter-msg]', form);
        var btn = $('[type=submit]', form);
        if (btn) { btn.disabled = true; }
        api(form.action, { body: new FormData(form) }).then(function (res) {
          if (btn) { btn.disabled = false; }
          if (msg) {
            msg.classList.remove('hidden');
            msg.textContent = res.ok ? res.message : (res.error || 'Não foi possível inscrever agora.');
            msg.className = msg.className.replace(/text-(rose|emerald)-\d+/g, '') + (res.ok ? ' text-emerald-600' : ' text-rose-600');
          }
          if (res.ok) { form.reset(); }
        });
      });
    });
  }

  function initAutosubmit() {
    $$('form[data-autosubmit]').forEach(function (form) {
      $$('select', form).forEach(function (s) { s.addEventListener('change', function () { form.submit(); }); });
    });
  }

  /* ---------- Início ---------- */
  function init() {
    initPanels();
    initCartDrawer();
    initAjaxCart();
    initProduct();
    initQty();
    initGallery();
    initCarousel();
    initMasks();
    initShippingCalc();
    initSearch();
    initCheckout();
    initOrder();
    initNewsletter();
    initAutosubmit();
    initConsent();
    if (CFG.consent === 'all') { (CFG.events || []).forEach(track); }
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
