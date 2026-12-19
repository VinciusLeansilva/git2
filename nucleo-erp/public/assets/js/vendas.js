/* Núcleo ERP — Vendas: lista, proposta/pedido com prévia ao vivo e ficha. Sem dependências (usa window.erp). */
(() => {
  'use strict';

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  /* ---------------- Lista: filtro de cliente aplica sozinho ---------------- */
  function initLista(form) {
    const hidden = $('#filtro-cliente-id', form);
    const input = $('#filtro-cliente', form);
    if (!hidden || !input) return;
    const enviar = () => (form.requestSubmit ? form.requestSubmit() : form.submit());
    input.addEventListener('erp:select', enviar);
    input.addEventListener('change', () => { if (input.value.trim() === '' && hidden.value !== '') { hidden.value = ''; enviar(); } });
  }

  document.addEventListener('DOMContentLoaded', () => {
    const filtros = $('[data-vendas-filtros]');
    if (filtros) initLista(filtros);
  });
})();
