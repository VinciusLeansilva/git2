/* Núcleo ERP — Compras: filtros da lista, pedido de compra (itens, prévia, parcelas) e ficha. */
(() => {
  'use strict';

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  /* ---------------- Lista: fornecedor escolhido no autocompletar aplica o filtro ---------------- */
  function initFiltros(form) {
    const submit = () => (form.requestSubmit ? form.requestSubmit() : form.submit());
    const busca = $('[data-filtro-fornecedor]', form);
    const hidden = $('#fornecedor_id', form);
    if (!busca || !hidden) return;
    busca.addEventListener('erp:select', submit);
    busca.addEventListener('input', window.erp.debounce(() => {
      if (busca.value.trim() === '' && hidden.dataset.inicial) { hidden.value = ''; submit(); }
    }, 500));
    hidden.dataset.inicial = hidden.value;
  }

  document.addEventListener('DOMContentLoaded', () => {
    $$('form[data-filtros-compras]').forEach(initFiltros);
    $$('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));
  });
})();
