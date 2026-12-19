/* Administração — matriz de permissões dos perfis (marcar grupo inteiro, contagem). Sem dependências. */
(function () {
  'use strict';
  // Configurações: seletor de cor sincronizado com o campo #RRGGBB.
  document.querySelectorAll('[data-cor-para]').forEach((picker) => {
    const campo = document.querySelector(picker.dataset.corPara);
    if (!campo) return;
    picker.addEventListener('input', () => { campo.value = picker.value; });
    campo.addEventListener('input', () => { if (/^#[0-9a-f]{6}$/i.test(campo.value)) picker.value = campo.value; });
  });

  // Auditoria: verificação da cadeia em blocos, com progresso.
  const btnCadeia = document.querySelector('[data-cadeia-verificar]');
  if (btnCadeia && window.erp) {
    const box = btnCadeia.closest('[data-cadeia]');
    const titulo = box.querySelector('[data-cadeia-titulo]');
    const texto = box.querySelector('[data-cadeia-texto]');
    const barra = box.querySelector('[data-cadeia-barra]');
    const prog = box.querySelector('[data-cadeia-progresso]');
    const icone = box.querySelector('[data-cadeia-icone]');
    const fmt = (n) => Number(n).toLocaleString('pt-BR');
    btnCadeia.addEventListener('click', async () => {
      btnCadeia.disabled = true;
      barra.hidden = false;
      titulo.classList.remove('text-bad');
      titulo.textContent = 'Verificando a cadeia…';
      let desde = 1; let feitos = 0;
      try {
        for (;;) {
          const { resultado: r } = await window.erp.api(btnCadeia.dataset.url, { method: 'POST', body: { desde } });
          feitos += r.verificados;
          const pct = r.total ? Math.min(100, Math.round((feitos * 100) / r.total)) : 100;
          prog.style.width = pct + '%';
          barra.setAttribute('aria-valuenow', String(pct));
          texto.textContent = fmt(feitos) + ' de ' + fmt(r.total) + ' registros conferidos…';
          if (r.concluido) {
            prog.style.width = '100%'; barra.setAttribute('aria-valuenow', '100');
            icone.className = icone.className.replace(/bg-\S+-soft|bg-canvas|text-good|text-bad|text-ink-muted/g, '').trim() + (r.ok ? ' bg-good-soft text-good' : ' bg-bad-soft text-bad');
            if (r.ok) {
              titulo.textContent = 'Cadeia íntegra';
              texto.textContent = fmt(r.verificados_total || feitos) + ' registros conferidos agora. Nenhuma alteração, inclusão ou exclusão fora do sistema.';
              window.erp.toast('success', 'Trilha de auditoria íntegra.');
            } else {
              titulo.classList.add('text-bad');
              titulo.textContent = 'Cadeia DIVERGENTE — primeiro problema no registro nº ' + r.primeiro_erro;
              texto.innerHTML = '';
              texto.append(document.createTextNode((r.detalhe || '') + ' '));
              const a = document.createElement('a');
              a.className = 'link'; a.href = btnCadeia.dataset.detalhe + r.primeiro_erro; a.textContent = 'Abrir o registro';
              texto.append(a);
              window.erp.toast('error', 'A trilha de auditoria foi adulterada a partir do registro nº ' + r.primeiro_erro + '.');
            }
            break;
          }
          desde = r.proximo;
        }
      } catch (e) {
        titulo.textContent = 'Não foi possível concluir a verificação';
        texto.textContent = e.message + ' Tente de novo.';
      } finally {
        btnCadeia.disabled = false;
      }
    });
  }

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
