/* Núcleo ERP — Controladoria: DRE expansível, impressão e grade do orçamento (sem dependências). */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));

  /* ---------- DRE: grupos expansíveis ---------- */
  function setGrupo(btn, aberto) {
    btn.setAttribute('aria-expanded', aberto ? 'true' : 'false');
    const chev = btn.querySelector('.dre-chevron');
    if (chev) chev.style.transform = aberto ? 'rotate(90deg)' : '';
    $$('tr[data-dre-pai="' + btn.dataset.dreToggle + '"]').forEach((tr) => { tr.hidden = !aberto; });
  }
  function initDre() {
    if (!$('[data-dre]')) return;
    const chave = 'erp.dre.abertos';
    let abertos = [];
    try { abertos = JSON.parse(sessionStorage.getItem(chave) || '[]'); } catch (e) { abertos = []; }
    const salvar = () => {
      try { sessionStorage.setItem(chave, JSON.stringify($$('[data-dre-toggle][aria-expanded="true"]').map((b) => b.dataset.dreToggle))); } catch (e) { /* sem armazenamento */ }
    };
    $$('[data-dre-toggle]').forEach((b) => {
      if (abertos.includes(b.dataset.dreToggle)) setGrupo(b, true);
      b.addEventListener('click', () => { setGrupo(b, b.getAttribute('aria-expanded') !== 'true'); salvar(); });
    });
    $$('[data-dre-expandir]').forEach((b) => b.addEventListener('click', () => {
      const abrir = b.dataset.dreExpandir === '1';
      $$('[data-dre-toggle]').forEach((t) => setGrupo(t, abrir));
      salvar();
    }));
    window.addEventListener('beforeprint', () => $$('[data-dre-toggle]').forEach((t) => setGrupo(t, true)));
  }

  /* ---------- Grade do orçamento ---------- */
  function initGrade() {
    const form = $('[data-grade]');
    if (!form || !window.erp) return;
    const num = window.erp.num;
    const cel = (conta, mes) => form.querySelector('input[data-conta="' + conta + '"][data-mes="' + mes + '"]');
    const ler = (inp) => { if (!inp) return 0; const v = num.parse(inp.value, 2); return v === null ? 0 : v; };
    const escrever = (inp, cents) => { if (!inp) return; inp.value = num.format(Math.max(0, cents), 2, 2); inp.classList.remove('is-invalid'); };
    const contas = Array.from(new Set($$('input[data-conta]', form).map((i) => i.dataset.conta)));
    let alterado = false;

    const recalcular = () => {
      const porGrupoMes = {};
      contas.forEach((c) => {
        let tot = 0;
        const grupo = cel(c, 1).dataset.grupo;
        porGrupoMes[grupo] = porGrupoMes[grupo] || Array(13).fill(0);
        for (let m = 1; m <= 12; m += 1) {
          const v = ler(cel(c, m));
          tot += v;
          porGrupoMes[grupo][m] += v;
          porGrupoMes[grupo][0] += v;
        }
        const out = form.querySelector('[data-total-conta="' + c + '"]');
        if (out) out.textContent = num.format(tot, 2, 2);
      });
      Object.keys(porGrupoMes).forEach((g) => {
        for (let m = 0; m <= 12; m += 1) {
          const o = form.querySelector('[data-total-grupo="' + g + '"][data-mes="' + m + '"]');
          if (o) o.textContent = num.format(porGrupoMes[g][m], 2, 2);
        }
      });
    };
    const marcar = () => {
      alterado = true;
      const aviso = $('[data-grade-alterada]');
      if (aviso) aviso.hidden = false;
    };

    form.addEventListener('input', (e) => { if (e.target.matches('input[data-conta]')) { marcar(); recalcular(); } });
    form.addEventListener('erp:normalized', recalcular);
    form.addEventListener('submit', () => { alterado = false; });
    window.addEventListener('beforeunload', (e) => { if (alterado) { e.preventDefault(); e.returnValue = ''; } });

    // Navegação de planilha: Enter desce (Shift+Enter sobe); Alt+setas andam entre meses.
    form.addEventListener('keydown', (e) => {
      const inp = e.target;
      if (!inp.matches || !inp.matches('input[data-conta]')) return;
      const idx = contas.indexOf(inp.dataset.conta);
      const mes = Number(inp.dataset.mes);
      let alvo = null;
      if (e.key === 'Enter') { e.preventDefault(); alvo = cel(contas[idx + (e.shiftKey ? -1 : 1)], mes); }
      else if (e.altKey && e.key === 'ArrowRight') alvo = cel(inp.dataset.conta, mes + 1);
      else if (e.altKey && e.key === 'ArrowLeft') alvo = cel(inp.dataset.conta, mes - 1);
      if (alvo) { e.preventDefault(); alvo.focus(); }
    });

    // Ações rápidas por linha (valores sempre em centavos inteiros).
    form.addEventListener('click', (e) => {
      const b = e.target.closest('[data-acao]');
      if (!b) return;
      e.preventDefault();
      const conta = b.dataset.linha;
      const acao = b.dataset.acao;
      b.closest('details') && b.closest('details').removeAttribute('open');
      if (acao === 'copiar') {
        let origem = 1;
        for (let m = 1; m <= 12; m += 1) { if (ler(cel(conta, m)) !== 0) { origem = m; break; } }
        const v = ler(cel(conta, origem));
        for (let m = origem + 1; m <= 12; m += 1) escrever(cel(conta, m), v);
        window.erp.toast('info', 'R$ ' + num.format(v, 2, 2) + ' copiado de ' + origem + '/12 para os meses seguintes.');
      } else if (acao === 'distribuir') {
        const txt = window.prompt('Valor anual a distribuir igualmente nos 12 meses (R$):', '');
        if (txt === null) return;
        const anual = num.parse(txt, 2);
        if (anual === null || anual < 0) { window.erp.toast('error', 'Valor anual inválido. Use, por exemplo, 120.000,00.'); return; }
        const base = Math.floor(anual / 12);
        let resto = anual - base * 12;
        for (let m = 1; m <= 12; m += 1) { escrever(cel(conta, m), base + (resto > 0 ? 1 : 0)); if (resto > 0) resto -= 1; }
      } else if (acao === 'crescer') {
        const txt = window.prompt('Crescimento ao mês (%), aplicado a partir do valor de janeiro. Ex.: 2 ou 1,5', '');
        if (txt === null) return;
        const pct = num.parse(txt, 4);
        if (pct === null || pct <= -1000000) { window.erp.toast('error', 'Percentual inválido.'); return; }
        let v = ler(cel(conta, 1));
        for (let m = 2; m <= 12; m += 1) {
          v = Math.round(v * (1000000 + pct) / 1000000);
          escrever(cel(conta, m), v);
        }
      } else if (acao === 'zerar') {
        for (let m = 1; m <= 12; m += 1) escrever(cel(conta, m), 0);
      }
      marcar();
      recalcular();
    });
    recalcular();
  }

  document.addEventListener('DOMContentLoaded', () => {
    initDre();
    initGrade();
    $$('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));
  });
})();
