/* Relatórios: botão de impressão (a folha de impressão esconde menus e filtros via CSS). */
(function () {
  'use strict';
  document.querySelectorAll('[data-imprimir]').forEach((b) => b.addEventListener('click', () => window.print()));
})();
