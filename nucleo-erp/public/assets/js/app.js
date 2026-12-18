/* Núcleo ERP — comportamento da interface (sem dependências). */
(() => {
  'use strict';

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const csrf = () => (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  const debounce = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  /* ---------------- Números pt-BR (inteiros escalados, nunca float para dinheiro) ---------------- */
  const num = {
    /** "1.234,56" | "1234.56" | "R$ 10" -> inteiro na escala (2 = centavos). null se inválido. */
    parse(input, scale = 2) {
      let s = String(input ?? '').trim().replace(/R\$\s?/i, '').replace(/\s+/g, '');
      if (s === '') return null;
      let neg = false;
      if (s.startsWith('-')) { neg = true; s = s.slice(1); }
      if (s.startsWith('(') && s.endsWith(')')) { neg = true; s = s.slice(1, -1); }
      const lastComma = s.lastIndexOf(',');
      const lastDot = s.lastIndexOf('.');
      let intPart; let frac = '';
      if (lastComma >= 0) {
        intPart = s.slice(0, lastComma).replace(/\./g, '');
        frac = s.slice(lastComma + 1);
      } else if (lastDot >= 0) {
        const after = s.slice(lastDot + 1);
        const dots = (s.match(/\./g) || []).length;
        if (dots === 1 && after.length !== 3) { intPart = s.slice(0, lastDot); frac = after; } else { intPart = s.replace(/\./g, ''); }
      } else { intPart = s; }
      if (!/^\d*$/.test(intPart) || !/^\d*$/.test(frac) || (intPart === '' && frac === '')) return null;
      const scaleMul = 10 ** scale;
      let fracDigits = frac.padEnd(scale + 1, '0');
      let value = Number(intPart || '0') * scaleMul + Number(fracDigits.slice(0, scale) || '0');
      if (Number(fracDigits[scale]) >= 5) value += 1;
      if (!Number.isSafeInteger(value)) return null;
      return neg ? -value : value;
    },
    format(value, scale = 2, minDec = 2, maxDec = null) {
      if (value === null || value === undefined || Number.isNaN(value)) return '';
      maxDec = maxDec ?? scale;
      const neg = value < 0;
      let v = Math.abs(Math.trunc(value));
      if (maxDec < scale) {
        const div = 10 ** (scale - maxDec);
        v = Math.floor((v + div / 2) / div);
        scale = maxDec;
      }
      const s = String(v).padStart(scale + 1, '0');
      let int = s.slice(0, s.length - scale) || '0';
      let frac = scale > 0 ? s.slice(-scale) : '';
      while (frac.length > minDec && frac.endsWith('0')) frac = frac.slice(0, -1);
      int = int.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
      return (neg ? '-' : '') + int + (frac ? ',' + frac : '');
    },
    money(cents) { return (cents < 0 ? '-R$ ' : 'R$ ') + num.format(Math.abs(cents), 2, 2); },
  };

  /* ---------------- API ---------------- */
  async function api(url, { method = 'GET', body = null, signal } = {}) {
    const opts = { method, headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' }, credentials: 'same-origin', signal };
    if (body !== null) {
      if (body instanceof FormData) { opts.body = body; } else { opts.body = JSON.stringify(body); opts.headers['Content-Type'] = 'application/json'; }
    }
    if (method !== 'GET') opts.headers['X-CSRF-Token'] = csrf();
    const res = await fetch(url, opts);
    let data = null;
    try { data = await res.json(); } catch (e) { data = null; }
    if (!res.ok || (data && data.ok === false)) {
      const err = new Error((data && (data.error || data.message)) || ('Falha na comunicação (' + res.status + ').'));
      err.status = res.status; err.data = data;
      throw err;
    }
    return data;
  }

  /* ---------------- Toasts ---------------- */
  function toast(type, text, ms) {
    const wrap = $('[data-toasts]');
    if (!wrap) { window.alert(text); return; }
    const icons = { success: '✓', error: '!', warning: '!', info: 'i' };
    const colors = { success: 'bg-good', error: 'bg-bad', warning: 'bg-warn', info: 'bg-brand-600' };
    const el = document.createElement('div');
    el.className = 'toast';
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    el.innerHTML = '<span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-bold text-white ' + (colors[type] || colors.info) + '">' + (icons[type] || 'i') + '</span>'
      + '<div class="flex-1 pt-0.5 text-ink-soft">' + esc(text) + '</div>'
      + '<button type="button" class="text-ink-faint hover:text-ink" data-toast-close aria-label="Fechar">✕</button>';
    wrap.appendChild(el);
    armToast(el, ms ?? (type === 'error' ? 9000 : 5000));
  }
  function armToast(el, ms) {
    const close = () => { el.style.transition = 'opacity .2s, transform .2s'; el.style.opacity = '0'; el.style.transform = 'translateX(16px)'; setTimeout(() => el.remove(), 220); };
    el.querySelector('[data-toast-close]')?.addEventListener('click', close);
    let t = setTimeout(close, ms);
    el.addEventListener('mouseenter', () => clearTimeout(t));
    el.addEventListener('mouseleave', () => { t = setTimeout(close, 2500); });
  }

  /* ---------------- Máscaras ---------------- */
  const onlyDigits = (s) => String(s || '').replace(/\D/g, '');
  const maskers = {
    cpf(v) { const d = onlyDigits(v).slice(0, 11); return d.replace(/^(\d{3})(\d)/, '$1.$2').replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d{1,2})$/, '.$1-$2'); },
    cnpj(v) { const d = onlyDigits(v).slice(0, 14); return d.replace(/^(\d{2})(\d)/, '$1.$2').replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d)/, '.$1/$2').replace(/(\d{4})(\d{1,2})$/, '$1-$2'); },
    doc(v) { return onlyDigits(v).length > 11 ? maskers.cnpj(v) : maskers.cpf(v); },
    cep(v) { const d = onlyDigits(v).slice(0, 8); return d.length > 5 ? d.slice(0, 5) + '-' + d.slice(5) : d; },
    phone(v) {
      const d = onlyDigits(v).slice(0, 11);
      if (d.length <= 2) return d.length ? '(' + d : '';
      if (d.length <= 6) return '(' + d.slice(0, 2) + ') ' + d.slice(2);
      if (d.length <= 10) return '(' + d.slice(0, 2) + ') ' + d.slice(2, 6) + '-' + d.slice(6);
      return '(' + d.slice(0, 2) + ') ' + d.slice(2, 7) + '-' + d.slice(7);
    },
  };
  const decimalMasks = { money: [2, 2], qty: [3, 0], pct: [4, 2], cost: [4, 2] };

  function bindMask(input) {
    const kind = input.dataset.mask;
    if (input.dataset.maskBound) return;
    input.dataset.maskBound = '1';
    if (maskers[kind]) {
      input.addEventListener('input', () => { const pos = input.value.length; input.value = maskers[kind](input.value); if (document.activeElement === input) input.setSelectionRange(input.value.length, input.value.length); void pos; });
      if (input.value) input.value = maskers[kind](input.value);
      return;
    }
    if (decimalMasks[kind]) {
      const [scale, minDec] = decimalMasks[kind];
      input.setAttribute('inputmode', 'decimal');
      input.setAttribute('autocomplete', 'off');
      input.addEventListener('input', () => {
        const allowNeg = input.dataset.negative === '1';
        let v = input.value.replace(allowNeg ? /[^\d.,-]/g : /[^\d.,]/g, '');
        if (allowNeg) v = v.replace(/(?!^)-/g, '');
        if (v !== input.value) input.value = v;
      });
      const normalize = () => {
        if (input.value.trim() === '') return;
        const parsed = num.parse(input.value, scale);
        if (parsed === null) { input.classList.add('is-invalid'); return; }
        input.classList.remove('is-invalid');
        input.value = num.format(parsed, scale, minDec);
        input.dispatchEvent(new Event('erp:normalized', { bubbles: true }));
      };
      input.addEventListener('blur', normalize);
      input.addEventListener('focus', () => { setTimeout(() => input.select(), 0); });
    }
  }

  /* CEP -> ViaCEP (preenche campos do mesmo formulário pelos nomes) */
  function bindCep(input) {
    if (input.dataset.cepBound) return;
    input.dataset.cepBound = '1';
    let last = '';
    input.addEventListener('input', async () => {
      const cep = onlyDigits(input.value);
      if (cep.length !== 8 || cep === last) return;
      last = cep;
      const form = input.form || document;
      const prefix = input.dataset.cepPrefix || '';
      const set = (name, val) => { const f = form.querySelector('[name="' + prefix + name + '"]'); if (f && val && (!f.value || f.dataset.autofilled)) { f.value = val; f.dataset.autofilled = '1'; f.dispatchEvent(new Event('change', { bubbles: true })); } };
      input.classList.add('opacity-60');
      try {
        const res = await fetch('https://viacep.com.br/ws/' + cep + '/json/');
        const j = await res.json();
        if (j.erro) { toast('warning', 'CEP não encontrado. Preencha o endereço manualmente.'); return; }
        set('logradouro', j.logradouro); set('bairro', j.bairro); set('cidade', j.localidade); set('uf', j.uf); set('codigo_municipio', j.ibge);
        const numero = form.querySelector('[name="' + prefix + 'numero"]');
        if (numero && !numero.value) numero.focus();
      } catch (e) { /* sem internet: segue manual */ } finally { input.classList.remove('opacity-60'); }
    });
  }

  /* CNPJ -> BrasilAPI */
  function bindCnpjLookup(btn) {
    btn.addEventListener('click', async () => {
      const form = btn.closest('form') || document;
      const field = form.querySelector(btn.dataset.cnpjLookup);
      const cnpj = onlyDigits(field && field.value);
      if (cnpj.length !== 14) { toast('warning', 'Digite um CNPJ com 14 dígitos para consultar.'); return; }
      btn.disabled = true;
      const old = btn.innerHTML; btn.textContent = 'Consultando…';
      try {
        const res = await fetch('https://brasilapi.com.br/api/cnpj/v1/' + cnpj);
        if (!res.ok) throw new Error('não encontrado');
        const j = await res.json();
        const map = {
          nome: j.razao_social, razao_social: j.razao_social, fantasia: j.nome_fantasia, cep: maskers.cep(j.cep), logradouro: [j.descricao_tipo_de_logradouro, j.logradouro].filter(Boolean).join(' '),
          numero: j.numero, complemento: j.complemento, bairro: j.bairro, cidade: j.municipio, uf: j.uf, codigo_municipio: j.codigo_municipio_ibge ? String(j.codigo_municipio_ibge) : '',
          telefone: j.ddd_telefone_1 ? maskers.phone(j.ddd_telefone_1) : '', email: (j.email || '').toLowerCase(),
        };
        Object.entries(map).forEach(([k, v]) => { const f = form.querySelector('[name="' + k + '"]'); if (f && v && !f.value) { f.value = v; f.dispatchEvent(new Event('change', { bubbles: true })); } });
        if (j.descricao_situacao_cadastral && j.descricao_situacao_cadastral !== 'ATIVA') toast('warning', 'Atenção: situação cadastral na Receita: ' + j.descricao_situacao_cadastral + '.');
        else toast('success', 'Dados da Receita Federal preenchidos. Confira antes de salvar.');
      } catch (e) {
        toast('error', 'Não foi possível consultar o CNPJ agora. Preencha manualmente.');
      } finally { btn.disabled = false; btn.innerHTML = old; }
    });
  }

  /* ---------------- Confirmação e justificativa ---------------- */
  const motivoDialog = () => $('#motivo-dialog');
  function askMotivo({ title, text, needMotivo, confirmLabel, danger = true }) {
    return new Promise((resolve) => {
      const dlg = motivoDialog();
      if (!dlg || typeof dlg.showModal !== 'function') {
        if (!needMotivo) { resolve(window.confirm(title) ? '' : null); return; }
        const m = window.prompt(title + '\nJustificativa (mínimo 10 caracteres):');
        resolve(m && m.trim().length >= 10 ? m.trim() : null);
        return;
      }
      $('[data-motivo-title]', dlg).textContent = title || 'Confirmar';
      $('[data-motivo-text]', dlg).textContent = text || (needMotivo ? 'Esta ação fica registrada na trilha de auditoria.' : 'Deseja continuar?');
      const ta = $('[data-motivo-input]', dlg);
      const body = ta.closest('.modal-body');
      body.hidden = !needMotivo;
      ta.required = !!needMotivo;
      ta.value = '';
      const btn = $('[data-motivo-confirm]', dlg);
      btn.textContent = confirmLabel || 'Confirmar';
      btn.className = danger ? 'btn-danger' : 'btn-primary';
      const onClose = () => {
        dlg.removeEventListener('close', onClose);
        if (dlg.returnValue === 'ok') {
          const v = ta.value.trim();
          if (needMotivo && v.length < 10) { resolve(null); return; }
          resolve(v);
        } else { resolve(null); }
      };
      dlg.addEventListener('close', onClose);
      dlg.returnValue = '';
      dlg.showModal();
      if (needMotivo) setTimeout(() => ta.focus(), 30);
    });
  }

  document.addEventListener('submit', async (ev) => {
    const form = ev.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.dataset.motivoForm !== undefined) {
      const ta = $('[data-motivo-input]', form);
      if (ev.submitter && ev.submitter.value === 'ok' && ta.required && ta.value.trim().length < 10) {
        ev.preventDefault();
        ta.classList.add('is-invalid');
        ta.focus();
      }
      return;
    }
    const needs = form.dataset.motivo !== undefined || form.dataset.confirm !== undefined;
    if (needs && !form.dataset.confirmed) {
      ev.preventDefault();
      const m = await askMotivo({
        title: form.dataset.motivo || form.dataset.confirm,
        text: form.dataset.confirmText,
        needMotivo: form.dataset.motivo !== undefined,
        confirmLabel: form.dataset.confirmLabel,
        danger: form.dataset.confirmTone !== 'primary',
      });
      if (m === null) return;
      if (form.dataset.motivo !== undefined) {
        let hidden = form.querySelector('input[name="motivo"]');
        if (!hidden) { hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = 'motivo'; form.appendChild(hidden); }
        hidden.value = m;
      }
      form.dataset.confirmed = '1';
      if (ev.submitter && ev.submitter.name) {
        const h = document.createElement('input'); h.type = 'hidden'; h.name = ev.submitter.name; h.value = ev.submitter.value; form.appendChild(h);
      }
      form.requestSubmit ? form.requestSubmit() : form.submit();
      return;
    }
    if (form.dataset.once !== undefined) {
      if (form.dataset.submitting) { ev.preventDefault(); return; }
      form.dataset.submitting = '1';
      $$('button[type="submit"], button:not([type])', form).forEach((b) => { b.disabled = true; b.classList.add('opacity-70'); });
      if (ev.submitter && ev.submitter.name) {
        const h = document.createElement('input'); h.type = 'hidden'; h.name = ev.submitter.name; h.value = ev.submitter.value; form.appendChild(h);
      }
      setTimeout(() => { delete form.dataset.submitting; $$('button', form).forEach((b) => { b.disabled = false; b.classList.remove('opacity-70'); }); }, 10000);
    }
  });

  /* ---------------- Paleta de comandos (Ctrl+K) ---------------- */
  function initPalette() {
    const dlg = $('#cmdk');
    if (!dlg) return;
    const input = $('[data-cmdk-input]', dlg);
    const out = $('[data-cmdk-results]', dlg);
    let staticItems = [];
    try { staticItems = JSON.parse(($('#cmdk-data') || {}).textContent || '{}').items || []; } catch (e) { staticItems = []; }
    let results = [];
    let active = 0;
    let ctrl = null;
    const norm = (s) => String(s).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

    const render = (groups) => {
      results = [];
      let html = '';
      groups.forEach((g) => {
        if (!g.itens.length) return;
        html += '<div class="px-2 pb-1 pt-3 text-[11px] font-semibold uppercase tracking-wide text-ink-faint">' + esc(g.grupo) + '</div>';
        g.itens.forEach((it) => {
          const idx = results.length;
          results.push(it);
          html += '<a href="' + esc(it.u) + '" class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm text-ink-soft" role="option" data-idx="' + idx + '">'
            + '<span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-canvas text-ink-muted">' + (it.i === 'plus' ? '+' : '›') + '</span>'
            + '<span class="min-w-0 flex-1"><span class="block truncate font-medium text-ink">' + esc(it.t) + '</span>'
            + (it.s ? '<span class="block truncate text-xs text-ink-muted">' + esc(it.s) + '</span>' : '') + '</span></a>';
        });
      });
      out.innerHTML = html || '<div class="px-4 py-10 text-center text-sm text-ink-muted">Nada encontrado. Tente outro termo.</div>';
      active = 0;
      highlight();
    };
    const highlight = () => {
      $$('[data-idx]', out).forEach((el) => {
        const on = Number(el.dataset.idx) === active;
        el.classList.toggle('bg-brand-50', on);
        el.setAttribute('aria-selected', on ? 'true' : 'false');
        if (on) el.scrollIntoView({ block: 'nearest' });
      });
    };
    const localGroups = (q) => {
      const nq = norm(q.replace(/^>/, '').trim());
      const items = staticItems.filter((i) => !nq || norm(i.t + ' ' + i.g).includes(nq)).slice(0, nq ? 8 : 12)
        .map((i) => ({ t: i.t, s: i.g, u: i.u, i: i.i }));
      return items.length ? [{ grupo: nq ? 'Telas e ações' : 'Ir para', itens: items }] : [];
    };
    const search = debounce(async (q) => {
      const local = localGroups(q);
      if (q.startsWith('>') || q.trim().length < 2) { render(local); return; }
      if (ctrl) ctrl.abort();
      ctrl = new AbortController();
      try {
        const data = await api('/api/busca?q=' + encodeURIComponent(q.trim()), { signal: ctrl.signal });
        render(local.concat(data.groups || []));
      } catch (e) { if (e.name !== 'AbortError') render(local); }
    }, 160);

    const open = () => { if (dlg.open) return; dlg.showModal(); input.value = ''; render(localGroups('')); setTimeout(() => input.focus(), 10); };
    $$('[data-cmdk-open]').forEach((b) => b.addEventListener('click', (e) => { e.preventDefault(); $$('details[data-dropdown][open]').forEach((d) => d.removeAttribute('open')); open(); }));
    document.addEventListener('keydown', (e) => {
      const typing = /^(INPUT|TEXTAREA|SELECT)$/.test((e.target && e.target.tagName) || '') || (e.target && e.target.isContentEditable);
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); open(); }
      else if (e.key === '/' && !typing && !dlg.open) { e.preventDefault(); open(); }
    });
    input.addEventListener('input', () => search(input.value));
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(results.length - 1, active + 1); highlight(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(0, active - 1); highlight(); }
      else if (e.key === 'Enter') { e.preventDefault(); const it = results[active]; if (it) window.location.href = it.u; }
    });
    out.addEventListener('mousemove', (e) => { const a = e.target.closest('[data-idx]'); if (a && Number(a.dataset.idx) !== active) { active = Number(a.dataset.idx); highlight(); } });
    dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
  }

  /* ---------------- Autocompletar (clientes, produtos, contas...) ---------------- */
  function bindAutocomplete(input) {
    if (input.dataset.acBound) return;
    input.dataset.acBound = '1';
    const url = input.dataset.autocomplete;
    const hidden = input.dataset.target ? document.querySelector(input.dataset.target) : null;
    const wrap = document.createElement('div');
    wrap.className = 'relative';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    const list = document.createElement('div');
    list.className = 'menu left-0 right-0 hidden max-h-72 w-full overflow-y-auto';
    list.setAttribute('role', 'listbox');
    wrap.appendChild(list);
    input.setAttribute('autocomplete', 'off');
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-expanded', 'false');
    let items = []; let active = -1; let ctrl = null; let chosenLabel = input.value;

    const close = () => { list.classList.add('hidden'); input.setAttribute('aria-expanded', 'false'); };
    const choose = (it) => {
      input.value = it.label; chosenLabel = it.label;
      if (hidden) { hidden.value = it.id; hidden.dispatchEvent(new Event('change', { bubbles: true })); }
      close();
      input.dispatchEvent(new CustomEvent('erp:select', { bubbles: true, detail: it }));
    };
    const render = () => {
      if (!items.length) { list.innerHTML = '<div class="px-3 py-2 text-sm text-ink-muted">Nenhum resultado</div>'; }
      else {
        list.innerHTML = items.map((it, i) => '<button type="button" class="menu-item ' + (i === active ? 'bg-canvas' : '') + '" data-i="' + i + '" role="option">'
          + '<span class="min-w-0 flex-1"><span class="block truncate font-medium text-ink">' + esc(it.label) + '</span>'
          + (it.sub ? '<span class="block truncate text-xs text-ink-muted">' + esc(it.sub) + '</span>' : '') + '</span>'
          + (it.right ? '<span class="tnum text-xs text-ink-muted">' + esc(it.right) + '</span>' : '') + '</button>').join('');
      }
      list.classList.remove('hidden');
      input.setAttribute('aria-expanded', 'true');
    };
    const fetchItems = debounce(async () => {
      const q = input.value.trim();
      if (q.length < (Number(input.dataset.minChars) || 1)) { close(); return; }
      if (ctrl) ctrl.abort();
      ctrl = new AbortController();
      try {
        const sep = url.includes('?') ? '&' : '?';
        const data = await api(url + sep + 'q=' + encodeURIComponent(q), { signal: ctrl.signal });
        items = data.items || []; active = items.length ? 0 : -1; render();
      } catch (e) { /* ignora */ }
    }, 180);
    input.addEventListener('input', () => { if (hidden && input.value !== chosenLabel) { hidden.value = ''; hidden.dispatchEvent(new Event('change', { bubbles: true })); } fetchItems(); });
    input.addEventListener('focus', () => { if (input.dataset.openOnFocus === '1') fetchItems(); });
    input.addEventListener('keydown', (e) => {
      if (list.classList.contains('hidden')) return;
      if (e.key === 'ArrowDown') { e.preventDefault(); active = Math.min(items.length - 1, active + 1); render(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(0, active - 1); render(); }
      else if (e.key === 'Enter') { if (active >= 0 && items[active]) { e.preventDefault(); choose(items[active]); } }
      else if (e.key === 'Escape') { close(); }
    });
    list.addEventListener('mousedown', (e) => { const b = e.target.closest('[data-i]'); if (b) { e.preventDefault(); choose(items[Number(b.dataset.i)]); } });
    input.addEventListener('blur', () => setTimeout(close, 120));
  }

  /* ---------------- Dicas de gráficos ---------------- */
  function initChartTips() {
    const tip = $('[data-chart-tip]');
    if (!tip) return;
    const show = (el, x, y) => { tip.textContent = el.dataset.tip; tip.classList.remove('hidden'); const r = tip.getBoundingClientRect(); tip.style.left = Math.min(window.innerWidth - r.width - 8, Math.max(8, x - r.width / 2)) + 'px'; tip.style.top = Math.max(8, y - r.height - 12) + 'px'; };
    document.addEventListener('mousemove', (e) => { const el = e.target.closest && e.target.closest('[data-tip]'); if (el) show(el, e.clientX, e.clientY); else tip.classList.add('hidden'); });
    document.addEventListener('focusin', (e) => { const el = e.target.closest && e.target.closest('[data-tip]'); if (el) { const r = el.getBoundingClientRect(); show(el, r.left + r.width / 2, r.top); } });
    document.addEventListener('focusout', () => tip.classList.add('hidden'));
  }

  /* ---------------- Campos condicionais ----------------
   * data-show-if="campo=valor1|valor2" mostra o elemento só quando o campo (radio, select,
   * checkbox ou input) do mesmo formulário tem um dos valores. "campo" sozinho = marcado/preenchido.
   * Campos dentro de um bloco escondido ficam desabilitados para não irem no POST. */
  function fieldValue(form, name) {
    const els = $$('[name="' + name + '"]', form);
    if (!els.length) return '';
    const el = els[0];
    if (el.type === 'radio') { const c = els.find((x) => x.checked); return c ? c.value : ''; }
    if (el.type === 'checkbox') { const c = els.find((x) => x.type === 'checkbox'); return c && c.checked ? (c.value || '1') : ''; }
    return el.value;
  }
  function applyConditionals(root = document) {
    $$('[data-show-if]', root).forEach((el) => {
      const form = el.closest('form') || document;
      const [name, vals] = el.dataset.showIf.split('=');
      const v = fieldValue(form, name.trim());
      const show = vals === undefined ? v !== '' && v !== '0' : vals.split('|').includes(v);
      el.hidden = !show;
      // Ordem do documento: o bloco de fora já foi avaliado quando chegamos no de dentro.
      const visible = show && !(el.parentElement && el.parentElement.closest('[data-show-if][hidden]'));
      $$('input, select, textarea, button', el).forEach((f) => { if (f.dataset.keepDisabled === undefined) f.disabled = !visible; });
    });
  }

  /* ---------------- Inicialização ---------------- */
  function init(root = document) {
    $$('[data-mask]', root).forEach(bindMask);
    $$('[data-cep-lookup]', root).forEach(bindCep);
    $$('[data-cnpj-lookup]', root).forEach(bindCnpjLookup);
    $$('[data-autocomplete]', root).forEach(bindAutocomplete);
    applyConditionals(root);
  }

  document.addEventListener('DOMContentLoaded', () => {
    init();
    initPalette();
    initChartTips();
    $$('[data-toast]').forEach((t) => armToast(t, t.getAttribute('role') === 'alert' ? 9000 : 5000));

    // Menu lateral (celular)
    const side = $('[data-sidebar]');
    const backdrop = $('[data-sidebar-backdrop]');
    const toggleSide = (open) => { if (!side) return; side.classList.toggle('-translate-x-full', !open); backdrop && backdrop.classList.toggle('hidden', !open); };
    $$('[data-sidebar-toggle]').forEach((b) => b.addEventListener('click', () => toggleSide(side.classList.contains('-translate-x-full'))));
    backdrop && backdrop.addEventListener('click', () => toggleSide(false));

    // Menus suspensos: fecha os outros e ao clicar fora
    document.addEventListener('click', (e) => {
      $$('details[data-dropdown][open]').forEach((d) => { if (!d.contains(e.target)) d.removeAttribute('open'); });
    });
    $$('details[data-dropdown]').forEach((d) => d.addEventListener('toggle', () => {
      if (d.open) $$('details[data-dropdown][open]').forEach((o) => { if (o !== d) o.removeAttribute('open'); });
    }));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') $$('details[data-dropdown][open]').forEach((d) => d.removeAttribute('open')); });

    // Diálogos genéricos
    document.addEventListener('click', (e) => {
      const opener = e.target.closest('[data-dialog-open]');
      if (opener) { e.preventDefault(); const dlg = $(opener.dataset.dialogOpen); if (dlg && dlg.showModal) { dlg.showModal(); init(dlg); const f = $('[autofocus], input:not([type=hidden]), select, textarea', dlg); f && setTimeout(() => f.focus(), 20); } }
      const closer = e.target.closest('[data-dialog-close]');
      if (closer) { e.preventDefault(); closer.closest('dialog')?.close(); }
      const back = e.target.closest('[data-back]');
      if (back && window.history.length > 1 && document.referrer && document.referrer.startsWith(window.location.origin)) { e.preventDefault(); window.history.back(); }
      const copy = e.target.closest('[data-copy]');
      if (copy) { e.preventDefault(); navigator.clipboard && navigator.clipboard.writeText(copy.dataset.copy).then(() => toast('success', 'Copiado.')); }
      const tp = e.target.closest('[data-toggle-password]');
      if (tp) { const f = document.getElementById(tp.dataset.togglePassword); if (f) { f.type = f.type === 'password' ? 'text' : 'password'; tp.setAttribute('aria-label', f.type === 'password' ? 'Mostrar senha' : 'Ocultar senha'); } }
    });
    $$('dialog.modal').forEach((dlg) => dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); }));

    // Campos condicionais reagem a qualquer mudança
    document.addEventListener('change', (e) => { const f = e.target.closest('form'); if (f && $('[data-show-if]', f)) applyConditionals(f); });

    // Linhas clicáveis: <tr data-href="..."> (Ctrl/Cmd ou botão do meio abre em nova aba)
    const rowNav = (e) => {
      const tr = e.target.closest('tr[data-href]');
      if (!tr || e.target.closest('a, button, input, select, textarea, label, summary, [data-no-row-link]')) return;
      if (window.getSelection && String(window.getSelection()).length > 0) return;
      if (e.type === 'auxclick' && e.button !== 1) return;
      if (e.ctrlKey || e.metaKey || e.button === 1) { window.open(tr.dataset.href, '_blank', 'noopener'); return; }
      window.location.href = tr.dataset.href;
    };
    document.addEventListener('click', rowNav);
    document.addEventListener('auxclick', rowNav);

    // Filtros que se aplicam sozinhos
    $$('form[data-autosubmit]').forEach((form) => {
      const submit = debounce(() => form.requestSubmit ? form.requestSubmit() : form.submit(), 450);
      form.addEventListener('change', (e) => { if (e.target.matches('select, input[type=date], input[type=checkbox], input[type=radio], input[type=month]')) submit(); });
      form.addEventListener('input', (e) => { if (e.target.matches('input[type=search], input[data-live]')) submit(); });
    });

    // Marcar todos
    $$('[data-check-all]').forEach((all) => all.addEventListener('change', () => {
      $$('input[type=checkbox][name="' + all.dataset.checkAll + '"]').forEach((c) => { c.checked = all.checked; c.dispatchEvent(new Event('change', { bubbles: true })); });
    }));

    // Força da senha
    $$('[data-strength]').forEach((inp) => {
      const bar = inp.parentElement.querySelector('[data-strength-bar]') || inp.closest('div').querySelector('[data-strength-bar]');
      inp.addEventListener('input', () => {
        const v = inp.value; let s = 0;
        if (v.length >= 10) s++; if (v.length >= 14) s++; if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++; if (/\d/.test(v)) s++; if (/[^\w\s]/.test(v)) s++;
        const pct = [8, 25, 45, 65, 85, 100][s];
        if (bar) { bar.style.width = pct + '%'; bar.className = 'h-full rounded-full transition-all ' + (s <= 1 ? 'bg-bad' : s <= 3 ? 'bg-warn' : 'bg-good'); }
      });
    });

    // Aviso ao sair com alterações não salvas
    $$('form[data-dirty-warn]').forEach((form) => {
      let dirty = false;
      form.addEventListener('input', () => { dirty = true; });
      form.addEventListener('submit', () => { dirty = false; });
      window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    });

    // Abas no cliente
    $$('[data-tabs]').forEach((tabs) => {
      const buttons = $$('[data-tab]', tabs);
      const show = (id) => {
        buttons.forEach((b) => { const on = b.dataset.tab === id; b.classList.toggle('tab-active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
        $$('[data-tab-panel]').forEach((p) => { if (buttons.some((b) => b.dataset.tab === p.dataset.tabPanel)) p.hidden = p.dataset.tabPanel !== id; });
      };
      buttons.forEach((b) => b.addEventListener('click', (e) => { e.preventDefault(); show(b.dataset.tab); history.replaceState(null, '', '#' + b.dataset.tab); }));
      const initial = window.location.hash.slice(1);
      show(buttons.some((b) => b.dataset.tab === initial) ? initial : (buttons[0] && buttons[0].dataset.tab));
    });
  });

  window.erp = { api, toast, num, init, askMotivo, esc, debounce };
})();
