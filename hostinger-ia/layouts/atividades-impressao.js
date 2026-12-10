/* =====================================================================
   atividades-impressao.js — liga os botões de impressão aos layouts
   ---------------------------------------------------------------------
   Arquivo separado de propósito, com nome novo: o atividades.js e o
   atividades-layouts.js já podem estar guardados em cache (CDN e service
   worker) numa versão antiga. Este chega sempre atual e faz os botões
   "Imprimir aluno" e "Imprimir gabarito" usarem os layouts ilustrados,
   seja qual for a cópia do atividades.js que o navegador tiver.
   Precisa do atividades-layouts.js (imprimirComLayout). Sem ele, não faz
   nada e a impressão segue no formato simples.
   ===================================================================== */
(function () {
  'use strict';
  if (typeof imprimirComLayout !== 'function') return;

  /* Os botões "Imprimir aluno" e "Imprimir gabarito" são assumidos AQUI,
     sem depender do atividades.js. Motivo: o atividades.js vive num
     endereço que o CDN e o service worker guardam (atividades.js?v=...),
     e uma cópia antiga dele não sabe chamar os layouts. Este arquivo é
     novo, então chega sempre atualizado. O material é lido do próprio
     formulário, que é o que o professor vê e revisou. */
  function valor(id) { const e = document.getElementById(id); return e ? e.value : ''; }
  function itemDoFormulario(titulo) {
    if (typeof ITENS === 'undefined' || !Array.isArray(ITENS)) return null;
    const sel = ITENS.find(x => x.cod === valor('atv-tema'));
    if (sel && titulo.indexOf(sel.titulo) >= 0) return sel;
    // material salvo, aberto da lista: o assunto vem do título
    const resto = titulo.replace(/^(Prova|Atividade)\s*[—-]\s*/, '');
    return ITENS.find(x => x.titulo === resto) || ITENS.find(x => resto.indexOf(x.titulo) >= 0) || sel || null;
  }
  function materialDoFormulario() {
    const titulo = valor('atv-titulo');
    const questoes = [];
    document.querySelectorAll('#atv-questoes .atv-questao').forEach(a => {
      const t = a.querySelectorAll('textarea'), n = a.querySelector('input[type="number"]');
      if (t.length < 2) return;
      questoes.push({enunciado: t[0].value, resposta: t[1].value, pontos: n ? Number(n.value) || 0 : 0});
    });
    const tipo = /^Prova\b/.test(titulo) ? 'prova' : /^Atividade\b/.test(titulo) ? 'atividade' : (valor('atv-tipo') || 'atividade');
    const item = itemDoFormulario(titulo);
    return {
      tipo, titulo, turma: valor('atv-turma'), tema: item ? item.titulo : '', serie: item ? item.serie : '',
      objetivos: valor('atv-objetivos'), instrucoes: valor('atv-instrucoes'), etapas: valor('atv-etapas'),
      criterios: valor('atv-criterios'), adaptacoes: valor('atv-adaptacoes'), questoes
    };
  }
  function assumirImpressao(e) {
    const b = e.target && e.target.closest ? e.target.closest('#atv-aluno, #atv-professor') : null;
    if (!b || b.disabled) return;
    const form = document.getElementById('atv-editor');
    // sem formulário válido, deixa o atividades.js mostrar os avisos de sempre
    if (!form || !form.checkValidity()) return;
    const m = materialDoFormulario();
    if (!m.questoes.length) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    window.imprimirComLayout(m, b.id === 'atv-professor');
  }
  document.addEventListener('click', assumirImpressao, true);

})();
