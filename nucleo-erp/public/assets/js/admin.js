/* Administração — matriz de permissões dos perfis (marcar grupo inteiro, contagem). Sem dependências. */
(function () {
  'use strict';
  const form = document.querySelector('[data-matriz]');
  if (!form) return;
  const perms = () => Array.from(form.querySelectorAll('[data-matriz-perm]'));
  const total = form.querySelector('[data-matriz-total]');

  function atualizar() {
    form.querySelectorAll('[data-matriz-grupo]').forEach((g) => {
      const itens = Array.from(g.querySelectorAll('[data-matriz-perm]'));
      const marcados = itens.filter((c) => c.checked).length;
      const toggle = g.querySelector('[data-matriz-grupo-toggle]');
      toggle.checked = marcados === itens.length && itens.length > 0;
      toggle.indeterminate = marcados > 0 && marcados < itens.length;
      const cont = g.querySelector('[data-matriz-contagem]');
      if (cont) cont.textContent = marcados + ' de ' + itens.length;
    });
    if (total) total.textContent = String(perms().filter((c) => c.checked).length);
  }

  function marcar(lista, valor) {
    lista.forEach((c) => { if (!c.disabled) c.checked = valor; });
    form.dispatchEvent(new Event('input', { bubbles: true }));
    atualizar();
  }

  form.addEventListener('change', (e) => {
    const t = e.target;
    if (t.matches('[data-matriz-grupo-toggle]')) {
      marcar(Array.from(t.closest('[data-matriz-grupo]').querySelectorAll('[data-matriz-perm]')), t.checked);
    } else if (t.matches('[data-matriz-perm]')) {
      atualizar();
    }
  });
  form.querySelectorAll('[data-matriz-todos]').forEach((b) => {
    b.addEventListener('click', () => marcar(perms(), b.dataset.matrizTodos === '1'));
  });
  atualizar();
})();
