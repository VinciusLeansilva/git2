/* Produção: cronômetro de apontamento, formulário da OP (etapas e materiais) e arrastar na programação. */
(function () {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const pad = (n) => String(n).padStart(2, '0');

  /* ---------- Impressão da ficha ---------- */
  $$('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));

  /* ---------- Cronômetros ---------- */
  const raiz = $('[data-apontamentos]');
  if (raiz) {
    const servidor = Number(raiz.dataset.agora) || Math.floor(Date.now() / 1000);
    const carregou = Date.now();
    const tick = () => {
      const agora = servidor + Math.floor((Date.now() - carregou) / 1000);
      $$('[data-timer]').forEach((el) => {
        const s = Math.max(0, agora - Number(el.dataset.inicio));
        el.textContent = pad(Math.floor(s / 3600)) + ':' + pad(Math.floor((s % 3600) / 60)) + ':' + pad(s % 60);
      });
    };
    tick();
    setInterval(tick, 1000);

    const busca = $('[data-ordem-busca]');
    if (busca) {
      busca.addEventListener('erp:select', (e) => {
        window.location.href = '/producao/apontamentos?ordem=' + encodeURIComponent(e.detail.id);
      });
    }
    // Etapa escolhida sugere a máquina; o operador usado por último é lembrado neste aparelho.
    const etapa = $('[data-ap-etapa]');
    const recurso = $('[data-ap-recurso]');
    const colab = $('[data-ap-colab]');
    const sugerir = () => {
      if (!etapa || !recurso) return;
      const op = etapa.options[etapa.selectedIndex];
      const r = op && op.dataset.recurso;
      const alvo = r && r !== '0' ? $('option[value="' + r + '"]', recurso) : null;
      if (alvo && !alvo.disabled) recurso.value = r;
    };
    if (etapa && recurso) {
      etapa.addEventListener('change', sugerir);
      if (!recurso.value) sugerir();
    }
    if (colab) {
      try {
        const salvo = localStorage.getItem('producao.operador');
        if (salvo && !colab.value && $('option[value="' + salvo + '"]', colab)) colab.value = salvo;
        colab.addEventListener('change', () => localStorage.setItem('producao.operador', colab.value));
      } catch (e) { /* armazenamento indisponível */ }
    }
  }

  /* ---------- Formulário da OP ---------- */
  const form = $('[data-ordem-form]');
  if (form) {
    const dados = (() => { try { return JSON.parse($('#producao-dados').textContent); } catch (e) { return { roteiros: {}, recursos: [] }; } })();
    const corpo = $('[data-etapas-body]', form);
    const vazio = $('[data-etapas-vazio]', form);
    let seq = 1000;
    const atualizarVazio = () => { if (vazio) vazio.hidden = corpo.children.length > 0; };

    const novaLinha = (valores) => {
      const html = $('#tpl-etapa').innerHTML.replace(/__i__/g, String(seq++));
      const tbody = document.createElement('tbody');
      tbody.innerHTML = html.trim();
      const tr = tbody.firstElementChild;
      if (valores) {
        $('[name$="[operacao]"]', tr).value = valores.operacao || '';
        $('[name$="[recurso_id]"]', tr).value = valores.recurso_id || '';
        $('[name$="[horas]"]', tr).value = valores.minutos ? (valores.minutos / 60).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '';
      }
      corpo.appendChild(tr);
      if (window.erp) window.erp.init(tr);
      atualizarVazio();
      return tr;
    };
    $('[data-etapa-add]', form).addEventListener('click', () => {
      const tr = novaLinha();
      const campo = $('[name$="[operacao]"]', tr);
      if (campo) campo.focus();
    });
    const roteiro = $('[data-roteiro]', form);
    if (roteiro) {
      roteiro.addEventListener('change', () => {
        const etapas = dados.roteiros[roteiro.value];
        if (!etapas) return;
        if (corpo.children.length && !window.confirm('Substituir as etapas atuais pelas do roteiro?')) return;
        while (corpo.firstChild) corpo.removeChild(corpo.firstChild);
        etapas.forEach(novaLinha);
      });
    }
    corpo.addEventListener('click', (e) => {
      const tr = e.target.closest('[data-etapa-row]');
      if (!tr) return;
      if (e.target.closest('[data-etapa-del]')) { tr.remove(); atualizarVazio(); }
      else if (e.target.closest('[data-etapa-up]') && tr.previousElementSibling) tr.parentNode.insertBefore(tr, tr.previousElementSibling);
      else if (e.target.closest('[data-etapa-down]') && tr.nextElementSibling) tr.parentNode.insertBefore(tr.nextElementSibling, tr);
    });

    // Materiais previstos: autocompletar pelo produto com estoque.
    const matCorpo = $('[data-mat-body]', form);
    const ligarMat = (tr) => {
      const id = $('[data-mat-id]', tr);
      const busca = $('[data-mat-busca]', tr);
      if (!id.id) id.id = 'mat-id-' + (seq++);
      busca.dataset.autocomplete = '/api/producao/materiais';
      busca.dataset.target = '#' + id.id;
      if (window.erp) window.erp.init(tr);
    };
    $$('[data-mat-row]', form).forEach(ligarMat);
    $('[data-mat-add]', form).addEventListener('click', () => {
      const tbody = document.createElement('tbody');
      tbody.innerHTML = $('#tpl-mat').innerHTML.replace(/__i__/g, String(seq++)).trim();
      const tr = tbody.firstElementChild;
      matCorpo.appendChild(tr);
      ligarMat(tr);
      $('[data-mat-busca]', tr).focus();
    });
    matCorpo.addEventListener('click', (e) => {
      const b = e.target.closest('[data-mat-del]');
      if (b) b.closest('[data-mat-row]').remove();
    });
  }

  /* ---------- Programação: arrastar etapa para outro dia/máquina ---------- */
  const gantt = $('[data-gantt]');
  if (gantt && gantt.dataset.podeEditar === '1') {
    let arrastando = null;
    const limpar = () => $$('.ring-brand-500', gantt).forEach((c) => c.classList.remove('ring-2', 'ring-brand-500'));
    gantt.addEventListener('dragstart', (e) => {
      const a = e.target.closest('[data-etapa]');
      if (!a) return;
      arrastando = a;
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', a.dataset.etapa);
      a.classList.add('opacity-50');
    });
    gantt.addEventListener('dragend', () => {
      if (arrastando) arrastando.classList.remove('opacity-50');
      arrastando = null;
      limpar();
    });
    gantt.addEventListener('dragover', (e) => {
      const cel = e.target.closest('[data-dia]');
      if (!arrastando || !cel) return;
      e.preventDefault();
      limpar();
      cel.classList.add('ring-2', 'ring-brand-500');
    });
    gantt.addEventListener('drop', async (e) => {
      const cel = e.target.closest('[data-dia]');
      if (!arrastando || !cel) return;
      e.preventDefault();
      const fd = new FormData();
      fd.append('inicio', cel.dataset.dia);
      fd.append('recurso_id', cel.closest('[data-gantt-row]').dataset.recurso);
      const url = gantt.dataset.moverUrl.replace('__id__', arrastando.dataset.etapa);
      try {
        await window.erp.api(url, { method: 'POST', body: fd });
        window.erp.toast('success', 'Etapa reprogramada.');
        setTimeout(() => window.location.reload(), 350);
      } catch (err) {
        window.erp.toast('error', err.message || 'Não foi possível reprogramar.');
      }
    });
  }
})();
