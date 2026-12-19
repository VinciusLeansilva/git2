/* CRM — funil em kanban: arrastar e soltar (mouse/toque), teclado e menu "Mover para…".
 * Sem dependências; usa window.erp (api, toast, esc). Valores em centavos (inteiros). */
(function () {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));

  // Diálogo que voltou com erro de validação (ex.: perda sem motivo) reabre sozinho.
  const reabrir = $('[data-abrir-dialogo]');
  if (reabrir) { const d = $(reabrir.dataset.abrirDialogo); if (d && d.showModal) d.showModal(); }

  const board = $('[data-kanban]');
  if (!board) return;
  const editavel = board.dataset.editavel === '1';
  const live = $('[data-live]');
  const sugestoes = (() => { try { return JSON.parse(($('#crm-sugestoes') || {}).textContent || '{}'); } catch (e) { return {}; } })();
  const moneyFmt = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
  const money = (c) => moneyFmt.format(c / 100);
  const announce = (t) => { if (live) { live.textContent = ''; setTimeout(() => { live.textContent = t; }, 30); } };

  const cols = () => $$('[data-col]', board);
  const listOf = (col) => $('[data-list]', col);
  const cardsOf = (col) => $$('[data-card]', listOf(col));
  const colOf = (card) => card.closest('[data-col]');
  const nomeCol = (col) => col.dataset.nome;

  /** Recalcula quantidade, total e ponderado das colunas e o resumo do topo. */
  function recalcular() {
    let total = 0; let pond = 0;
    cols().forEach((col) => {
      const prob = parseInt(col.dataset.prob, 10) || 0;
      let t = 0; let p = 0;
      const cards = cardsOf(col);
      cards.forEach((c) => { const v = parseInt(c.dataset.valor, 10) || 0; t += v; p += Math.round(v * prob / 100); });
      $('[data-col-qtd]', col).textContent = String(cards.length);
      $('[data-col-total]', col).textContent = money(t);
      $('[data-col-ponderado]', col).textContent = money(p);
      const vazia = $('[data-col-vazia]', col);
      if (vazia) vazia.hidden = cards.length > 0;
      total += t; pond += p;
    });
    const rt = $('[data-resumo="total"]'); if (rt) rt.textContent = money(total);
    const rp = $('[data-resumo="ponderado"]'); if (rp) rp.textContent = money(pond);
  }

  let reposicionando = false; // mover o nó no DOM tira o foco; ignora esse focusout
  function colocar(card, col, index) {
    reposicionando = true;
    setTimeout(() => { reposicionando = false; }, 0);
    const list = listOf(col);
    const others = cardsOf(col).filter((c) => c !== card);
    const ref = others[index] || $('[data-col-vazia]', list);
    list.insertBefore(card, ref || null);
  }

  /* ---------- Próxima atividade (diálogo) ---------- */
  const dlg = $('#proxima-dialog');
  function pedirProxima(etapaId) {
    return new Promise((resolve) => {
      if (!dlg || typeof dlg.showModal !== 'function') { resolve(null); return; }
      const s = sugestoes[etapaId] || {};
      const form = $('[data-proxima-form]', dlg);
      form.tipo.value = s.tipo || 'LIGACAO';
      form.titulo.value = s.titulo || '';
      form.vencimento.value = (s.vencimento || '').replace(' ', 'T').slice(0, 16);
      $$('[data-erro]', form).forEach((el) => { el.classList.add('hidden'); el.textContent = ''; });
      $('[data-proxima-texto]', dlg).textContent = 'Para mover para "' + (s.etapa || 'a nova etapa') + '", agende o próximo passo deste negócio.';
      const onSubmit = (ev) => {
        if (ev.submitter && ev.submitter.value === 'ok') {
          let ok = true;
          [['titulo', 'Descreva a próxima atividade.'], ['vencimento', 'Informe quando fazer.']].forEach(([k, msg]) => {
            const err = $('[data-erro="' + k + '"]', form);
            if (!form[k].value.trim()) { ok = false; err.textContent = msg; err.classList.remove('hidden'); form[k].classList.add('is-invalid'); } else { err.classList.add('hidden'); form[k].classList.remove('is-invalid'); }
          });
          if (!ok) { ev.preventDefault(); return; }
        }
      };
      const onClose = () => {
        form.removeEventListener('submit', onSubmit);
        dlg.removeEventListener('close', onClose);
        if (dlg.returnValue === 'ok') resolve({ tipo: form.tipo.value, titulo: form.titulo.value.trim(), vencimento: form.vencimento.value });
        else resolve(null);
      };
      form.addEventListener('submit', onSubmit);
      dlg.addEventListener('close', onClose);
      dlg.returnValue = '';
      dlg.showModal();
      setTimeout(() => form.titulo.focus(), 30);
    });
  }

  /* ---------- Persistência ---------- */
  async function persistir(card, origem, indexOrigem, proxima) {
    const col = colOf(card);
    const etapa = parseInt(col.dataset.etapa, 10);
    const posicao = cardsOf(col).indexOf(card);
    const body = { etapa_id: etapa, posicao, versao: parseInt(card.dataset.versao, 10) };
    if (proxima) body.proxima = proxima;
    card.setAttribute('aria-busy', 'true');
    try {
      const r = await window.erp.api(board.dataset.moverUrl + '/' + card.dataset.id + '/mover', { method: 'POST', body });
      card.dataset.versao = String(r.versao);
      if (r.proxima) atualizarProxima(card, r.proxima);
      if (origem !== col) {
        window.erp.toast('success', '"' + card.dataset.titulo + '" movida para ' + nomeCol(col) + '.');
        announce('Movida para ' + nomeCol(col) + ', posição ' + (posicao + 1) + '.');
      }
    } catch (err) {
      const errors = (err.data && err.data.errors) || {};
      if (err.status === 422 && errors.proxima && !proxima) {
        const px = await pedirProxima(etapa);
        if (px) { card.removeAttribute('aria-busy'); return persistir(card, origem, indexOrigem, px); }
        window.erp.toast('info', 'Movimento cancelado: o negócio continua em ' + nomeCol(origem) + '.');
      } else if (err.status === 422) {
        window.erp.toast('error', Object.values(errors)[0] || err.message);
      } else {
        window.erp.toast('error', err.message + (err.status === 409 ? ' Recarregue a página (F5).' : ''));
      }
      colocar(card, origem, indexOrigem);
      announce('Movimento desfeito.');
    } finally {
      card.removeAttribute('aria-busy');
      recalcular();
    }
    return null;
  }

  function atualizarProxima(card, p) {
    const box = $('[data-card-proxima]', card);
    if (!box) return;
    box.innerHTML = '<p class="flex items-start gap-1.5 ' + (p.atrasada ? 'text-bad' : 'text-ink-soft') + '"><span class="min-w-0"><span class="line-clamp-2">'
      + window.erp.esc(p.titulo) + '</span><span class="' + (p.atrasada ? 'font-semibold' : 'text-ink-muted') + '">'
      + (p.atrasada ? 'Atrasada · ' : '') + window.erp.esc(p.quando || 'sem data') + '</span></span></p>';
  }

  function mover(card, col, index) {
    const origem = colOf(card);
    const indexOrigem = cardsOf(origem).indexOf(card);
    if (origem === col && indexOrigem === index) return;
    colocar(card, col, index);
    recalcular();
    persistir(card, origem, indexOrigem, null);
  }

  if (!editavel) return;

  /* ---------- Arrastar e soltar (API nativa) ---------- */
  let arrastando = null; let origemDrag = null; let indexDrag = 0;
  board.addEventListener('dragstart', (e) => {
    const card = e.target.closest && e.target.closest('[data-card]');
    if (!card) return;
    arrastando = card; origemDrag = colOf(card); indexDrag = cardsOf(origemDrag).indexOf(card);
    card.classList.add('is-dragging');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', card.dataset.id);
  });
  board.addEventListener('dragend', () => {
    if (arrastando) arrastando.classList.remove('is-dragging');
    cols().forEach((c) => c.classList.remove('is-over'));
    arrastando = null;
  });
  function indiceNaPosicao(col, y) {
    const cards = cardsOf(col).filter((c) => c !== arrastando);
    for (let i = 0; i < cards.length; i++) {
      const r = cards[i].getBoundingClientRect();
      if (y < r.top + r.height / 2) return i;
    }
    return cards.length;
  }
  board.addEventListener('dragover', (e) => {
    const col = e.target.closest && e.target.closest('[data-col]');
    if (!col || !arrastando) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    cols().forEach((c) => c.classList.toggle('is-over', c === col));
  });
  board.addEventListener('drop', (e) => {
    const col = e.target.closest && e.target.closest('[data-col]');
    if (!col || !arrastando) return;
    e.preventDefault();
    const card = arrastando;
    const index = indiceNaPosicao(col, e.clientY);
    card.classList.remove('is-dragging');
    col.classList.remove('is-over');
    const origem = origemDrag; const idx = indexDrag;
    arrastando = null;
    if (origem === col && idx === index) return;
    colocar(card, col, index);
    recalcular();
    persistir(card, origem, idx, null);
  });

  /* ---------- Teclado: Espaço pega, setas movem, Espaço/Enter solta, Esc cancela ---------- */
  let pego = null; // {card, origem, index}
  board.addEventListener('keydown', (e) => {
    const card = e.target.closest && e.target.closest('[data-card]');
    if (!card || e.target !== card) return;
    const key = e.key;
    if (!pego && (key === ' ' || key === 'Enter' && e.ctrlKey)) {
      e.preventDefault();
      pego = { card, origem: colOf(card), index: cardsOf(colOf(card)).indexOf(card) };
      card.classList.add('ring-2', 'ring-brand-500');
      card.setAttribute('aria-grabbed', 'true');
      announce('"' + card.dataset.titulo + '" pego em ' + nomeCol(pego.origem) + '. Use as setas para mover e Espaço para soltar.');
      return;
    }
    if (!pego || pego.card !== card) {
      if (key === 'ArrowDown' || key === 'ArrowUp') {
        e.preventDefault();
        const lista = cardsOf(colOf(card)); const i = lista.indexOf(card);
        const alvo = lista[i + (key === 'ArrowDown' ? 1 : -1)]; if (alvo) alvo.focus();
      } else if (key === 'ArrowRight' || key === 'ArrowLeft') {
        e.preventDefault();
        const cs = cols(); const ci = cs.indexOf(colOf(card));
        const alvoCol = cs[ci + (key === 'ArrowRight' ? 1 : -1)];
        const alvo = alvoCol && cardsOf(alvoCol)[0]; if (alvo) alvo.focus();
      }
      return;
    }
    const col = colOf(card); const cs = cols(); const ci = cs.indexOf(col); const idx = cardsOf(col).indexOf(card);
    if (key === 'ArrowRight' || key === 'ArrowLeft') {
      e.preventDefault();
      const alvo = cs[ci + (key === 'ArrowRight' ? 1 : -1)];
      if (!alvo) return;
      colocar(card, alvo, Math.min(idx, cardsOf(alvo).length));
      card.focus();
      announce(nomeCol(alvo) + ', posição ' + (cardsOf(alvo).indexOf(card) + 1) + ' de ' + cardsOf(alvo).length + '.');
    } else if (key === 'ArrowUp' || key === 'ArrowDown') {
      e.preventDefault();
      const ni = idx + (key === 'ArrowDown' ? 1 : -1);
      if (ni < 0 || ni >= cardsOf(col).length) return;
      colocar(card, col, ni);
      card.focus();
      announce('Posição ' + (ni + 1) + ' de ' + cardsOf(col).length + '.');
    } else if (key === ' ' || key === 'Enter') {
      e.preventDefault();
      const p = pego; pego = null;
      card.classList.remove('ring-2', 'ring-brand-500'); card.removeAttribute('aria-grabbed');
      recalcular();
      if (colOf(card) !== p.origem || cardsOf(p.origem).indexOf(card) !== p.index) persistir(card, p.origem, p.index, null).then(() => card.focus());
      else announce('Solto no mesmo lugar.');
    } else if (key === 'Escape') {
      e.preventDefault();
      const p = pego; pego = null;
      card.classList.remove('ring-2', 'ring-brand-500'); card.removeAttribute('aria-grabbed');
      colocar(card, p.origem, p.index); card.focus();
      recalcular();
      announce('Movimento cancelado.');
    }
  });
  board.addEventListener('focusout', (e) => {
    if (pego && !reposicionando && e.target === pego.card && !board.contains(e.relatedTarget)) {
      const p = pego; pego = null;
      p.card.classList.remove('ring-2', 'ring-brand-500');
      colocar(p.card, p.origem, p.index); recalcular();
    }
  });

  /* ---------- Menu "Mover para…" ---------- */
  let menu = null;
  function fecharMenu() { if (menu) { menu.remove(); menu = null; } }
  document.addEventListener('click', (e) => {
    const btn = e.target.closest && e.target.closest('[data-mover-menu]');
    if (!btn) { if (menu && !menu.contains(e.target)) fecharMenu(); return; }
    e.preventDefault(); e.stopPropagation();
    const card = btn.closest('[data-card]');
    const atual = colOf(card);
    fecharMenu();
    menu = document.createElement('div');
    menu.className = 'menu right-0 top-8';
    menu.setAttribute('role', 'menu');
    menu.innerHTML = '<div class="menu-label">Mover para…</div>' + cols().map((c) => '<button type="button" role="menuitem" class="menu-item" data-alvo="' + c.dataset.etapa + '"'
      + (c === atual ? ' disabled aria-disabled="true"' : '') + '>' + window.erp.esc(nomeCol(c)) + (c === atual ? ' <span class="ml-auto text-xs text-ink-faint">atual</span>' : '') + '</button>').join('');
    card.appendChild(menu);
    const first = menu.querySelector('[data-alvo]:not([disabled])'); if (first) first.focus();
    menu.addEventListener('click', (ev) => {
      const it = ev.target.closest('[data-alvo]');
      if (!it || it.disabled) return;
      const alvo = cols().find((c) => c.dataset.etapa === it.dataset.alvo);
      fecharMenu();
      mover(card, alvo, 0);
      card.focus();
    });
    menu.addEventListener('keydown', (ev) => {
      const itens = $$('[data-alvo]:not([disabled])', menu); const i = itens.indexOf(document.activeElement);
      if (ev.key === 'Escape') { ev.preventDefault(); fecharMenu(); btn.focus(); }
      if (ev.key === 'ArrowDown') { ev.preventDefault(); (itens[i + 1] || itens[0]).focus(); }
      if (ev.key === 'ArrowUp') { ev.preventDefault(); (itens[i - 1] || itens[itens.length - 1]).focus(); }
    });
  });
})();
