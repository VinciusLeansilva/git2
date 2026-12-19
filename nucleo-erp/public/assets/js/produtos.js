/* Núcleo ERP — produtos: lista e cadastro (sem dependências; usa window.erp de app.js). */
(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const digitos = (v) => String(v || '').replace(/\D/g, '');

  /* Lista: a busca recarrega a página sozinha; o cursor volta para o fim do texto digitado. */
  function initLista() {
    const q = $('[data-busca-lista]');
    if (q && q.value) { const n = q.value.length; q.focus(); q.setSelectionRange(n, n); }
  }

  /* GTIN/EAN: dígito verificador módulo 10 (pesos 3 e 1 a partir da direita). */
  function gtinValido(d) {
    if (![8, 12, 13, 14].includes(d.length) || /^0+$/.test(d)) return false;
    let soma = 0;
    for (let i = d.length - 2, peso = 3; i >= 0; i--, peso = peso === 3 ? 1 : 3) soma += Number(d[i]) * peso;
    return (10 - (soma % 10)) % 10 === Number(d[d.length - 1]);
  }

  function initForm(form) {
    const erp = window.erp;
    const novo = form.dataset.novo === '1';

    // Máscaras de NCM (0000.00.00) e CEST (00.000.00).
    const mascara = (el, fn) => { if (!el) return; const ap = () => { el.value = fn(digitos(el.value)); }; el.addEventListener('input', ap); ap(); };
    mascara($('[data-ncm]', form), (d) => d.slice(0, 8).replace(/^(\d{4})(\d)/, '$1.$2').replace(/^(\d{4})\.(\d{2})(\d)/, '$1.$2.$3'));
    mascara($('[data-cest]', form), (d) => d.slice(0, 7).replace(/^(\d{2})(\d)/, '$1.$2').replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3'));

    // EAN: confere o dígito verificador enquanto digita.
    const gtin = $('[data-gtin]', form);
    const gtinStatus = $('[data-gtin-status]', form);
    if (gtin && gtinStatus) {
      const padrao = gtinStatus.textContent;
      const conferir = () => {
        const d = digitos(gtin.value);
        gtinStatus.classList.remove('text-good', 'text-bad');
        if (!d) { gtinStatus.textContent = padrao; return; }
        if (![8, 12, 13, 14].includes(d.length)) { gtinStatus.textContent = d.length + ' dígitos — o EAN tem 8, 12, 13 ou 14.'; return; }
        const ok = gtinValido(d);
        gtinStatus.textContent = ok ? 'Dígito verificador confere.' : 'Dígito verificador não confere: confira o número.';
        gtinStatus.classList.add(ok ? 'text-good' : 'text-bad');
      };
      gtin.addEventListener('input', conferir);
      conferir();
    }

    // Fracionável: o texto de "segue a unidade" acompanha a unidade escolhida.
    const unidade = $('#unidade', form);
    const fracPadrao = $('[data-frac-padrao]', form);
    let fracs = {};
    try { fracs = JSON.parse(($('#unidades-fracionaveis') || {}).textContent || '{}'); } catch (e) { fracs = {}; }
    const uTrib = $('#unidade_tributavel', form);
    const fatorAjuda = $('[data-fator-ajuda]', form);
    const atualizarUnidade = () => {
      if (fracPadrao && unidade) fracPadrao.textContent = 'Segue a unidade (' + (fracs[unidade.value] ? 'sim' : 'não') + ')';
      if (fatorAjuda && unidade && uTrib) {
        fatorAjuda.textContent = uTrib.value ? 'Quantos ' + uTrib.value + ' há em 1 ' + unidade.value + '. Ex.: barra de 2,5 kg → 2,5.' : 'Quantas unidades tributáveis há em 1 unidade comercial.';
      }
    };
    if (unidade) unidade.addEventListener('change', atualizarUnidade);
    if (uTrib) uTrib.addEventListener('change', atualizarUnidade);
    atualizarUnidade();

    // Item novo: categoria/tipo sugerem código (se não foi mexido), NCM, grupo e unidade (se vazios).
    const codigo = $('#codigo', form);
    const categoria = $('#categoria_id', form);
    if (novo && codigo && categoria && form.dataset.urlSugestoes) {
      let unidadeMexida = false;
      if (unidade) unidade.addEventListener('change', () => { unidadeMexida = true; });
      const sugerir = async () => {
        const tipo = ($('input[name=tipo]:checked', form) || {}).value || 'PRODUTO';
        try {
          const s = await erp.api(form.dataset.urlSugestoes + '?tipo=' + encodeURIComponent(tipo) + '&categoria_id=' + encodeURIComponent(categoria.value));
          if (codigo.value.trim().toUpperCase() === (codigo.dataset.codigoSugerido || '').toUpperCase() || codigo.value.trim() === '') {
            codigo.value = s.codigo; codigo.dataset.codigoSugerido = s.codigo;
          }
          const ncm = $('#ncm', form);
          if (ncm && !digitos(ncm.value) && s.ncm) { ncm.value = s.ncm; ncm.dispatchEvent(new Event('input')); }
          const grupo = $('#grupo_tributario_id', form);
          if (grupo && !grupo.value && s.grupo_tributario_id) grupo.value = String(s.grupo_tributario_id);
          if (unidade && !unidadeMexida && s.unidade && $('option[value="' + CSS.escape(s.unidade) + '"]', unidade)) { unidade.value = s.unidade; atualizarUnidade(); }
        } catch (e) { /* sugestão é opcional */ }
      };
      categoria.addEventListener('change', sugerir);
      $$('input[name=tipo]', form).forEach((r) => r.addEventListener('change', sugerir));
    }

    // Calculadora: custo + margem → preço sugerido; preço digitado → margem real e markup.
    const saida = $('[data-calc-saida]', form);
    if (saida && form.dataset.urlPreco) {
      const custo = $('#custo_referencia', form);
      const margem = $('#margem_alvo_percentual', form);
      const preco = $('#preco_venda', form);
      const n = erp.num;
      const pct = (e4) => (e4 === null || e4 === undefined ? '—' : n.format(e4, 4, 0, 2) + '%');
      let ctrl = null;
      const calcular = erp.debounce(async () => {
        const q = new URLSearchParams({ custo: custo.value, margem: margem.value, preco: preco.value });
        if (!custo.value && !preco.value) { saida.innerHTML = '<p class="text-ink-muted">Preencha custo e margem.</p>'; return; }
        if (ctrl) ctrl.abort();
        ctrl = new AbortController();
        try {
          const r = await erp.api(form.dataset.urlPreco + '?' + q.toString(), { signal: ctrl.signal });
          const linhas = [];
          if (r.sugerido !== null && r.sugerido !== undefined) {
            linhas.push('<div class="flex flex-wrap items-center justify-between gap-x-2"><span class="whitespace-nowrap">Sugerido <strong class="tnum text-ink">' + erp.esc(n.money(r.sugerido)) + '</strong></span>'
              + '<button type="button" class="btn-ghost btn-sm" data-usar-sugerido="' + r.sugerido + '">Usar</button></div>');
          }
          if (r.margem !== null && r.margem !== undefined) {
            const cls = r.margem < 0 ? 'text-bad' : (r.margem < 150000 ? 'text-warn' : 'text-ink');
            linhas.push('<p>Margem real <strong class="tnum ' + cls + '">' + pct(r.margem) + '</strong>'
              + (r.markup ? ' · markup <span class="tnum">' + n.format(r.markup, 4, 2, 2) + '×</span>' : '') + '</p>');
            if (r.impostos) linhas.push('<p class="text-xs text-ink-muted">Após impostos (' + pct(r.impostos) + '): ' + pct(r.margem_liquida) + '</p>');
          }
          saida.innerHTML = linhas.join('') || '<p class="text-ink-muted">Preencha custo e margem.</p>';
        } catch (e) { if (e.name !== 'AbortError') saida.innerHTML = '<p class="text-bad">' + erp.esc(e.message) + '</p>'; }
      }, 300);
      [custo, margem, preco].forEach((el) => el && el.addEventListener('input', calcular));
      saida.addEventListener('click', (e) => {
        const b = e.target.closest('[data-usar-sugerido]');
        if (!b) return;
        preco.value = n.format(Number(b.dataset.usarSugerido), 2, 2);
        preco.dispatchEvent(new Event('input', { bubbles: true }));
        preco.focus();
      });
      calcular();
    }

    // Fornecedores: linhas repetíveis a partir do <template>.
    const corpo = $('[data-forn-corpo]', form);
    const modelo = form.parentNode.querySelector('[data-forn-modelo]') || $('[data-forn-modelo]');
    const vazio = $('[data-forn-vazio]', form);
    if (corpo && modelo) {
      let seq = Date.now() % 100000;
      const atualizarVazio = () => { if (vazio) vazio.hidden = corpo.children.length > 0; };
      $('[data-forn-adicionar]', form).addEventListener('click', () => {
        const html = modelo.innerHTML.replace(/__i__/g, 'n' + (seq++));
        const tmp = document.createElement('tbody');
        tmp.innerHTML = html;
        const linha = tmp.firstElementChild;
        corpo.appendChild(linha);
        erp.init(linha);
        atualizarVazio();
        const campo = $('input[data-autocomplete]', linha);
        if (campo) campo.focus();
      });
      corpo.addEventListener('click', (e) => {
        const b = e.target.closest('[data-forn-remover]');
        if (!b) return;
        b.closest('tr').remove();
        atualizarVazio();
        form.dispatchEvent(new Event('input', { bubbles: true }));
      });
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    initLista();
    $$('[data-produto-form]').forEach(initForm);
  });
})();
