/* Núcleo ERP — produtos: lista e cadastro (sem dependências; usa window.erp de app.js). */
(() => {
  'use strict';

  /* Lista: a busca recarrega a página sozinha; o cursor volta para o fim do texto digitado. */
  function initLista() {
    const q = document.querySelector('[data-busca-lista]');
    if (q && q.value) { const n = q.value.length; q.focus(); q.setSelectionRange(n, n); }
  }

  document.addEventListener('DOMContentLoaded', () => {
    initLista();
  });
})();
