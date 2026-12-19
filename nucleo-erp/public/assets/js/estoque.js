/* Núcleo ERP — Estoque: seleção de itens da posição para gerar pedido de compra. */
(() => {
  'use strict';
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  function initSelecao(box) {
    const barra = $('[data-barra-selecao]', box);
    if (!barra) return;
    const contagem = $('[data-contagem-selecao]', barra);
    const marcados = () => $$('input[data-check]:checked', box).map((c) => c.value);
    const atualizar = () => {
      const n = marcados().length;
      barra.hidden = n === 0;
      contagem.textContent = n === 1 ? '1 item selecionado' : n + ' itens selecionados';
    };
    box.addEventListener('change', (e) => { if (e.target.matches('input[type=checkbox]')) atualizar(); });
    $('[data-gerar-pedido]', barra).addEventListener('click', () => {
      const ids = marcados();
      if (ids.length) window.location.href = box.dataset.url + '?produtos=' + ids.join(',');
    });
    atualizar();
  }

  document.addEventListener('DOMContentLoaded', () => { $$('[data-selecao-estoque]').forEach(initSelecao); });
})();
