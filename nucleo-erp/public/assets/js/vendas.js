/* Vendas: filtros da lista e formulário de proposta técnica / pedido (prévia ao vivo calculada pelo servidor). */
(() => {
  'use strict';
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  /* ---------------- Lista ---------------- */
  function initLista(form) {
    const hidden = $('#filtro-cliente-id', form);
    const input = $('#filtro-cliente', form);
    if (!hidden || !input) return;
    const enviar = () => (form.requestSubmit ? form.requestSubmit() : form.submit());
    input.addEventListener('erp:select', enviar);
    input.addEventListener('change', () => { if (input.value.trim() === '' && hidden.value !== '') { hidden.value = ''; enviar(); } });
  }

  /* ---------------- Formulário ---------------- */
  function initForm(form) {
    const E = window.erp;
    const { num, esc } = E;
    const estado = JSON.parse(($('#venda-estado') || {}).textContent || '{}');
    const money = (c) => num.money(c);
    const pctFmt = (e4) => num.format(e4, 4, 0, 2) + '%';
    const dataBr = (iso) => (iso ? iso.split('-').reverse().join('/') : '');
    const tplItem = $('#tpl-item');
    const tplParcela = $('#tpl-parcela');
    const tabela = $('[data-itens-tabela]', form);
    const vazio = $('[data-itens-vazio]', form);
    const parcelasBody = $('[data-parcelas]', form);
    const previsao = $('#previsao_entrega', form);
    const descGeral = $('#desconto-geral', form);
    const descGeralModo = $('[data-desconto-geral-modo]', form);
    const statusEl = $('[data-previa-status]', form);
    const clienteId = $('#cliente_id', form);
    const clienteBusca = $('#cliente-busca', form);
    const condicao = $('#condicao_pagamento', form);

    let itens = [];
    let parcelas = [];
    let uidSeq = 0;
    let ultima = null; // última prévia
    let tentouSalvar = false;
    let previsaoManual = !!estado.previsaoManual;
    let condicaoAuto = false;
    let formaCliente = null;
    let modoGeral = 'R$';
    let enviando = false;

    /* ---- itens ---- */
    function addItem(d, foco) {
      const uid = 'i' + (++uidSeq);
      const frag = tplItem.content.cloneNode(true);
      const tb = frag.querySelector('[data-item]');
      tb.dataset.uid = uid;
      const it = {
        uid, tb, id: d.id || null, produto_id: d.produto_id, codigo: d.codigo || '', unidade: d.unidade || 'UN',
        sob: !!d.sob_encomenda, fracionavel: d.fracionavel !== false, manual: !!d.manual, descModo: d.descModo === 'R$' ? 'R$' : '%',
      };
      const f = (k) => $('[data-f="' + k + '"]', tb);
      $$('[data-f]', tb).forEach((el) => { el.id = 'item-' + uid + '-' + el.dataset.f; });
      $$('[data-label]', tb).forEach((l) => { l.htmlFor = 'item-' + uid + '-' + l.dataset.label; });
      $('[data-codigo]', tb).textContent = it.codigo;
      $('[data-badge-encomenda]', tb).hidden = !it.sob;
      $('[data-unidade]', tb).textContent = it.unidade;
      f('descricao').value = d.descricao || '';
      f('quantidade').value = d.quantidade || '1';
      f('preco').value = d.preco || '';
      f('desconto').value = d.desconto || '';
      f('especificacao').value = d.especificacao || '';
      f('prazo').value = d.prazo || '';
      f('desconto').dataset.mask = it.descModo === '%' ? 'pct' : 'money';
      $('[data-desc-modo]', tb).textContent = it.descModo;
      tabela.appendChild(frag);
      E.init(tb);
      if (it.sob && (!d.id || d.especificacao || d.prazo)) mostrarDetalhes(it, true);
      itens.push(it);
      numerar();
      if (foco) { const q = f('quantidade'); q.focus(); q.select(); }
      return it;
    }

    function mostrarDetalhes(it, abrir) {
      const det = $('[data-detalhe]', it.tb);
      det.hidden = !abrir;
      $('[data-detalhes]', it.tb).setAttribute('aria-expanded', abrir ? 'true' : 'false');
    }

    function numerar() {
      itens.forEach((it, i) => { $('[data-n]', it.tb).textContent = (i + 1) + '.'; });
      vazio.hidden = itens.length > 0;
      tabela.closest('.table-wrap').hidden = itens.length === 0;
    }

    function removerItem(it) {
      const esp = $('[data-f="especificacao"]', it.tb).value.trim();
      if (esp && !window.confirm('Remover o item ' + it.codigo + '? A especificação técnica digitada será perdida.')) return;
      it.tb.remove();
      itens = itens.filter((x) => x !== it);
      numerar();
      marcarAlterado();
      agendar();
    }

    tabela.addEventListener('click', (e) => {
      const tb = e.target.closest('[data-item]');
      if (!tb) return;
      const it = itens.find((x) => x.tb === tb);
      if (!it) return;
      if (e.target.closest('[data-remover]')) { removerItem(it); return; }
      if (e.target.closest('[data-detalhes]')) {
        const abrir = $('[data-detalhe]', tb).hidden;
        mostrarDetalhes(it, abrir);
        if (abrir) $('[data-f="especificacao"]', tb).focus();
        return;
      }
      if (e.target.closest('[data-preco-tabela]')) {
        it.manual = false;
        const p = ultimaDoItem(it);
        if (p) $('[data-f="preco"]', tb).value = num.format(p.preco_tabela, 2, 2);
        marcarAlterado();
        agendar();
        return;
      }
      const modo = e.target.closest('[data-desc-modo]');
      if (modo) {
        const inp = $('[data-f="desconto"]', tb);
        const p = ultimaDoItem(it);
        const novo = it.descModo === '%' ? 'R$' : '%';
        if (inp.value.trim() !== '' && p) {
          inp.value = novo === '%' ? num.format(p.desconto_percentual, 4, 0, 2) : num.format(p.desconto_valor, 2, 2);
        }
        it.descModo = novo;
        modo.textContent = novo;
        inp.focus();
        agendar();
      }
    });
    tabela.addEventListener('input', (e) => {
      const el = e.target.closest('[data-f]');
      if (!el) return;
      const it = itens.find((x) => x.tb === el.closest('[data-item]'));
      if (el.dataset.f === 'preco' && it) it.manual = true;
      if (el.dataset.f === 'prazo') el.value = el.value.replace(/\D/g, '');
      agendar();
    });
    tabela.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter' || e.target.tagName === 'TEXTAREA' || !e.target.closest('[data-f]')) return;
      e.preventDefault();
      e.target.blur();
      busca.focus();
    });

    function ultimaDoItem(it) {
      if (!ultima || !ultima.enviados) return null;
      const i = ultima.enviados.indexOf(it);
      return i < 0 ? null : (ultima.itens || []).find((x) => x.indice === i) || null;
    }

    /* ---- busca de produtos ---- */
    const busca = $('#busca-produto', form);
    const lista = $('#busca-produto-lista', form);
    let achados = []; let ativo = -1; let ctrlBusca = null; let pendente = null; let enterPendente = false;

    const fechar = () => { lista.classList.add('hidden'); busca.setAttribute('aria-expanded', 'false'); };
    function desenhar() {
      if (!achados.length) {
        lista.innerHTML = '<div class="px-3 py-3 text-sm text-ink-muted">Nenhum item ativo com “' + esc(busca.value.trim()) + '”. Confira o código ou cadastre o produto em Cadastros › Produtos.</div>';
      } else {
        lista.innerHTML = achados.map((p, i) => {
          const est = p.sob_encomenda ? '<span class="badge badge-indigo">Sob encomenda</span>'
            : '<span class="text-xs tnum ' + (p.estoque > 0 ? 'text-ink-muted' : 'text-bad') + '">' + esc(num.format(p.estoque || 0, 3, 0)) + ' ' + esc(p.unidade) + ' em estoque</span>';
          return '<button type="button" role="option" id="bp-' + i + '" aria-selected="' + (i === ativo) + '" class="menu-item ' + (i === ativo ? 'bg-canvas' : '') + '" data-i="' + i + '">'
            + '<span class="min-w-0 flex-1"><span class="block truncate font-medium text-ink">' + esc(p.label) + '</span>'
            + '<span class="flex items-center gap-2 text-xs text-ink-muted"><span class="font-mono">' + esc(p.codigo) + '</span>' + est + '</span></span>'
            + '<span class="tnum text-sm text-ink">' + esc(money(p.preco)) + '</span></button>';
        }).join('');
      }
      lista.classList.remove('hidden');
      busca.setAttribute('aria-expanded', 'true');
      if (ativo >= 0) busca.setAttribute('aria-activedescendant', 'bp-' + ativo); else busca.removeAttribute('aria-activedescendant');
    }
    async function buscar() {
      const q = busca.value.trim();
      if (q === '') { achados = []; fechar(); return; }
      if (ctrlBusca) ctrlBusca.abort();
      ctrlBusca = new AbortController();
      const params = new URLSearchParams({ q, limit: '8' });
      const tab = $('#tabela_preco_id', form); if (tab && tab.value) params.set('tabela_id', tab.value);
      const dep = form.elements.deposito_id; if (dep && dep.value) params.set('deposito_id', dep.value);
      pendente = E.api('/api/produtos?' + params.toString(), { signal: ctrlBusca.signal });
      try {
        const data = await pendente;
        if (busca.value.trim() !== q) return; // resposta de uma busca já superada (ou item já escolhido)
        achados = data.items || []; ativo = achados.length ? 0 : -1; desenhar();
        if (enterPendente) { enterPendente = false; if (achados.length) escolher(achados[0]); }
      } catch (err) {
        if (err.name !== 'AbortError') { lista.innerHTML = '<div class="px-3 py-3 text-sm text-bad">Não foi possível buscar produtos agora. Tente de novo.</div>'; lista.classList.remove('hidden'); }
      } finally { pendente = null; }
    }
    const buscarDep = E.debounce(buscar, 180);
    function escolher(p) {
      const igual = !p.sob_encomenda && p.tipo !== 'SERVICO' && itens.find((x) => x.produto_id === p.id);
      if (ctrlBusca) ctrlBusca.abort();
      enterPendente = false;
      busca.value = ''; achados = []; fechar();
      if (igual) {
        const q = $('[data-f="quantidade"]', igual.tb);
        const atual = num.parse(q.value, 3) || 0;
        q.value = num.format(atual + 1000, 3, 0);
        q.focus(); q.select();
        E.toast('info', p.codigo + ' já está na proposta: quantidade somada.');
      } else {
        addItem({ produto_id: p.id, codigo: p.codigo, descricao: p.label.replace(/\s*\(sob encomenda\)\s*$/i, ''), unidade: p.unidade,
          quantidade: '1', preco: num.format(p.preco, 2, 2), sob_encomenda: p.sob_encomenda, fracionavel: p.fracionavel, manual: false }, true);
      }
      marcarAlterado();
      agendar();
    }
    busca.addEventListener('input', buscarDep);
    busca.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown' && achados.length) { e.preventDefault(); ativo = Math.min(achados.length - 1, ativo + 1); desenhar(); }
      else if (e.key === 'ArrowUp' && achados.length) { e.preventDefault(); ativo = Math.max(0, ativo - 1); desenhar(); }
      else if (e.key === 'Escape') { fechar(); }
      else if (e.key === 'Enter') {
        e.preventDefault();
        if (busca.value.trim() === '') return;
        if (!lista.classList.contains('hidden') && ativo >= 0 && achados[ativo]) escolher(achados[ativo]);
        else { enterPendente = true; if (!pendente) buscar(); }
      }
    });
    lista.addEventListener('mousedown', (e) => { const b = e.target.closest('[data-i]'); if (b) { e.preventDefault(); escolher(achados[Number(b.dataset.i)]); } });
    busca.addEventListener('blur', () => setTimeout(fechar, 150));

    /* ---- cronograma (marcos) ---- */
    const GAT_TEXTO = { PEDIDO: 'no pedido', TRY_OUT: 'no try-out', ENTREGA: 'na entrega', DATA: 'em data definida' };
    function formaPadrao() {
      const formas = estado.formas || [];
      if (formaCliente && formas.some((f) => f.id === formaCliente)) return formaCliente;
      const boleto = formas.find((f) => f.tipo === 'BOLETO');
      return boleto ? boleto.id : (formas[0] ? formas[0].id : '');
    }
    function addParcela(d) {
      const frag = tplParcela.content.cloneNode(true);
      const tr = frag.querySelector('[data-parcela]');
      const g = (k) => $('[data-p="' + k + '"]', tr);
      g('gatilho').value = d.gatilho || 'ENTREGA';
      g('descricao').value = d.descricao || '';
      g('percentual').value = d.percentual || '';
      g('valor').value = d.valor || '';
      g('forma_pagamento_id').value = String(d.forma_pagamento_id || formaPadrao());
      g('vencimento').value = d.vencimento || '';
      parcelasBody.appendChild(frag);
      E.init(tr);
      const p = { tr };
      parcelas.push(p);
      ajustarParcela(p);
      return p;
    }
    function ajustarParcela(p) {
      const g = (k) => $('[data-p="' + k + '"]', p.tr);
      const data = g('gatilho').value === 'DATA';
      g('vencimento').readOnly = !data;
      g('vencimento').tabIndex = data ? 0 : -1;
      g('valor').readOnly = g('percentual').value.trim() !== '';
      g('descricao').placeholder = (estado.gatilhos || {})[g('gatilho').value] || '';
    }
    function textoCondicao() {
      const linhas = parcelas.map((p) => {
        const pc = $('[data-p="percentual"]', p.tr).value.trim();
        const gat = $('[data-p="gatilho"]', p.tr).value;
        return pc ? pc.replace(/,00$/, '') + '% ' + GAT_TEXTO[gat] : null;
      }).filter(Boolean);
      if (!linhas.length) return '';
      return linhas.length === 1 ? linhas[0] : linhas.slice(0, -1).join(', ') + ' e ' + linhas[linhas.length - 1];
    }
    const PRESETS = {
      '100E': [['ENTREGA', '100']],
      '50P50E': [['PEDIDO', '50'], ['ENTREGA', '50']],
      '40P30T30E': [['PEDIDO', '40'], ['TRY_OUT', '30'], ['ENTREGA', '30']],
    };
    $$('[data-preset]', form).forEach((b) => b.addEventListener('click', () => {
      parcelas.forEach((p) => p.tr.remove());
      parcelas = [];
      PRESETS[b.dataset.preset].forEach(([gat, pc]) => addParcela({ gatilho: gat, percentual: num.format(num.parse(pc, 4), 4, 2) }));
      if (condicao.value.trim() === '' || condicaoAuto) { condicao.value = textoCondicao(); condicaoAuto = true; }
      marcarAlterado();
      agendar();
    }));
    $('[data-parcela-add]', form).addEventListener('click', () => {
      const p = addParcela({ gatilho: parcelas.length ? 'ENTREGA' : 'PEDIDO' });
      $('[data-p="percentual"]', p.tr).focus();
      marcarAlterado();
    });
    parcelasBody.addEventListener('click', (e) => {
      if (!e.target.closest('[data-parcela-remover]')) return;
      const tr = e.target.closest('[data-parcela]');
      parcelas = parcelas.filter((p) => p.tr !== tr);
      tr.remove();
      if (condicaoAuto) condicao.value = textoCondicao();
      marcarAlterado();
      agendar();
    });
    const aoMudarParcela = (e) => {
      const tr = e.target.closest('[data-parcela]');
      const p = parcelas.find((x) => x.tr === tr);
      if (!p) return;
      if (e.target.dataset.p === 'percentual' && e.target.value.trim() !== '') $('[data-p="valor"]', tr).value = '';
      ajustarParcela(p);
      if (condicaoAuto) condicao.value = textoCondicao();
      agendar();
    };
    parcelasBody.addEventListener('input', aoMudarParcela);
    parcelasBody.addEventListener('change', aoMudarParcela);
    condicao.addEventListener('input', () => { condicaoAuto = false; });

    /* ---- cliente ---- */
    const painel = $('[data-cliente-painel]', form);
    const livre = $('[data-cliente-livre]', form);
    async function carregarCliente(id, aplicarTabela) {
      painel.hidden = false;
      painel.innerHTML = '<div class="skeleton h-16 w-full rounded-lg"></div>';
      try {
        const c = await E.api('/vendas/clientes/' + encodeURIComponent(id) + '/situacao');
        formaCliente = c.forma_pagamento_id;
        const tab = $('#tabela_preco_id', form);
        if (aplicarTabela && tab && String(c.tabela_preco_id || '') !== tab.value && [...tab.options].some((o) => o.value === String(c.tabela_preco_id || ''))) {
          tab.value = String(c.tabela_preco_id || '');
          if (itens.length) E.toast('info', 'Tabela de preço do cliente aplicada: ' + (c.tabela_nome || 'preço padrão') + '.');
        }
        const kv = (rot, val, cls) => '<div><dt class="text-xs text-ink-muted">' + esc(rot) + '</dt><dd class="tnum font-medium ' + (cls || 'text-ink') + '">' + val + '</dd></div>';
        const alertas = (c.alertas || []).map((a) => '<div class="alert alert-' + (a.tipo === 'error' ? 'error' : 'warning') + ' mt-3 text-sm" role="alert">' + esc(a.texto) + '</div>').join('');
        painel.innerHTML = '<div class="panel-muted rounded-lg p-4">'
          + '<div class="flex flex-wrap items-baseline justify-between gap-2"><div class="min-w-0"><p class="truncate font-medium text-ink">' + esc(c.nome) + '</p>'
          + '<p class="truncate text-xs text-ink-muted">' + esc(c.sub || '') + '</p></div>'
          + '<a class="link text-xs" href="' + esc(c.url) + '" target="_blank" rel="noopener">Ficha do cliente</a></div>'
          + '<dl class="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">'
          + kv('Em aberto', esc(c.receber)) + kv('Vencido', esc(c.vencido || 'R$ 0,00'), c.vencido ? 'text-bad' : 'text-ink')
          + kv('Limite disponível', c.limite ? esc(c.disponivel) + ' <span class="text-xs font-normal text-ink-faint">de ' + esc(c.limite) + '</span>' : 'Sem limite definido')
          + kv('Compras em 12 meses', esc(c.compras_12m)) + '</dl>'
          + '<p class="mt-2 text-xs text-ink-muted">' + [
            c.ultima ? 'Última compra: nº ' + esc(c.ultima.numero) + ' em ' + esc(c.ultima.data) + ' (' + esc(c.ultima.total) + ')' : 'Nenhuma compra faturada ainda',
            c.abertas ? esc(c.abertas) + (c.abertas === 1 ? ' proposta/pedido em aberto' : ' propostas/pedidos em aberto') : null,
            c.forma_nome ? 'Forma habitual: ' + esc(c.forma_nome) : null,
            c.tabela_nome ? 'Tabela: ' + esc(c.tabela_nome) : null,
          ].filter(Boolean).join(' · ') + '</p>' + alertas + '</div>';
        if (aplicarTabela) agendar();
      } catch (err) {
        painel.innerHTML = '<p class="text-sm text-bad">Não foi possível carregar a situação do cliente (' + esc(err.message) + ').</p>';
      }
    }
    clienteBusca.addEventListener('erp:select', (e) => { livre.hidden = true; carregarCliente(e.detail.id, true); });
    clienteId.addEventListener('change', () => { if (!clienteId.value) { painel.hidden = true; painel.innerHTML = ''; formaCliente = null; } });
    clienteBusca.addEventListener('blur', () => setTimeout(() => { livre.hidden = !(clienteBusca.value.trim() !== '' && !clienteId.value); }, 200));

    /* ---- desconto geral, previsão ---- */
    descGeralModo.addEventListener('click', () => {
      const novo = modoGeral === 'R$' ? '%' : 'R$';
      if (descGeral.value.trim() !== '' && ultima && ultima.totais) {
        const liquido = ultima.totais.subtotal - ultima.totais.desconto_itens;
        descGeral.value = novo === '%'
          ? (liquido > 0 ? num.format(Math.round(ultima.totais.desconto * 1000000 / liquido), 4, 0, 2) : '')
          : num.format(ultima.totais.desconto, 2, 2);
      }
      modoGeral = novo;
      descGeralModo.textContent = novo;
      descGeral.focus();
      agendar();
    });
    previsao.addEventListener('input', () => { previsaoManual = previsao.value !== ''; agendar(); });
    const prazoInfo = $('[data-prazo-info]', form);
    prazoInfo.addEventListener('click', (e) => {
      if (!e.target.closest('[data-usar-previsao]') || !ultima) return;
      previsaoManual = false;
      previsao.value = ultima.previsao_sugerida || '';
      agendar();
    });

    /* ---- coleta de dados ---- */
    function coletar(paraSalvar) {
      const fd = new FormData(form);
      if (!clienteId.value && clienteBusca.value.trim() !== '') fd.set('cliente_nome', clienteBusca.value.trim());
      if (descGeral.value.trim() !== '') fd.set(modoGeral === '%' ? 'desconto_percentual' : 'desconto', descGeral.value.trim());
      if (!paraSalvar && !previsaoManual) fd.delete('previsao_entrega');
      const enviados = [];
      itens.forEach((it) => {
        const v = (k) => $('[data-f="' + k + '"]', it.tb).value.trim();
        const i = enviados.length;
        enviados.push(it);
        const pre = 'itens[' + i + ']';
        if (it.id) fd.set(pre + '[id]', it.id);
        fd.set(pre + '[produto_id]', it.produto_id);
        fd.set(pre + '[descricao]', v('descricao'));
        fd.set(pre + '[especificacao]', $('[data-f="especificacao"]', it.tb).value);
        fd.set(pre + '[prazo_dias_uteis]', v('prazo'));
        fd.set(pre + '[quantidade]', v('quantidade'));
        if (it.manual) fd.set(pre + '[preco_unitario]', v('preco'));
        if (v('desconto') !== '') fd.set(pre + (it.descModo === '%' ? '[desconto_percentual]' : '[desconto_valor]'), v('desconto'));
      });
      const pEnviadas = [];
      parcelas.forEach((p) => {
        const v = (k) => $('[data-p="' + k + '"]', p.tr).value.trim();
        if (!v('percentual') && !v('valor') && !v('forma_pagamento_id')) return;
        const pre = 'parcelas[' + pEnviadas.length + ']';
        pEnviadas.push(p);
        ['descricao', 'gatilho', 'percentual', 'forma_pagamento_id'].forEach((k) => fd.set(pre + '[' + k + ']', v(k)));
        if (!v('percentual')) fd.set(pre + '[valor]', v('valor'));
        if (v('gatilho') === 'DATA') fd.set(pre + '[vencimento]', v('vencimento'));
      });
      return { fd, enviados, pEnviadas };
    }

    /* ---- erros ---- */
    function limparErros() {
      $$('[data-err-for],[data-err]', form).forEach((el) => { el.hidden = true; el.textContent = ''; });
      $$('.is-invalid', form).forEach((el) => el.classList.remove('is-invalid'));
    }
    function mostrarErro(el, msg, campo) {
      if (!el) return false;
      el.textContent = msg; el.hidden = false;
      if (campo) campo.classList.add('is-invalid');
      return true;
    }
    function aplicarErros(erros, enviados, pEnviadas, todos) {
      limparErros();
      let primeiro = null;
      const marca = (el) => { if (el && !primeiro) primeiro = el; };
      Object.entries(erros || {}).forEach(([k, msg]) => {
        let m = k.match(/^itens\.(\d+)\.(\w+)$/);
        if (m) {
          const it = enviados[Number(m[1])];
          if (!it) return;
          const campo = { quantidade: 'quantidade', preco_unitario: 'preco', desconto: 'desconto', prazo_dias_uteis: 'prazo', produto_id: 'descricao' }[m[2]];
          if (m[2] === 'prazo_dias_uteis') mostrarDetalhes(it, true);
          const inp = campo ? $('[data-f="' + campo + '"]', it.tb) : null;
          if (mostrarErro($('[data-err="' + m[2] + '"]', it.tb), msg, inp)) marca(inp || it.tb);
          return;
        }
        m = k.match(/^parcelas\.(\d+)\.(\w+)$/);
        if (m) {
          if (!todos) return;
          const p = pEnviadas[Number(m[1])];
          const inp = p ? $('[data-p="' + m[2] + '"]', p.tr) : null;
          if (p && mostrarErro($('[data-err="' + m[2] + '"]', p.tr), msg, inp)) marca(inp);
          return;
        }
        if (!todos || k === 'itens' && Object.keys(erros).some((x) => x.startsWith('itens.'))) return;
        const alvo = $('[data-err-for="' + k + '"]', form);
        const campo = { cliente_id: clienteBusca, desconto: descGeral }[k] || form.elements[k] || null;
        if (mostrarErro(alvo, msg, campo instanceof Element ? campo : null)) marca(campo instanceof Element ? campo : alvo);
        else if (todos) E.toast('error', msg);
      });
      return primeiro;
    }

    /* ---- prévia ---- */
    let ctrlPrevia = null; let seq = 0;
    async function previa() {
      if (!itens.length) { ultima = null; renderVazio(); return; }
      const { fd, enviados, pEnviadas } = coletar(false);
      if (ctrlPrevia) ctrlPrevia.abort();
      ctrlPrevia = new AbortController();
      const meu = ++seq;
      statusEl.textContent = 'calculando…';
      try {
        const r = await E.api('/vendas/previa', { method: 'POST', body: fd, signal: ctrlPrevia.signal });
        if (meu !== seq) return;
        r.enviados = enviados;
        ultima = r;
        render(r, enviados, pEnviadas);
        statusEl.textContent = '';
      } catch (err) {
        if (err.name === 'AbortError' || meu !== seq) return;
        statusEl.innerHTML = '<span class="text-bad">' + esc(err.status === 403 || err.status === 404 ? err.message : 'sem conexão — os totais podem estar desatualizados') + '</span>';
      }
    }
    const agendar = E.debounce(previa, 260);

    function setT(chave, texto) {
      const el = $('[data-t="' + chave + '"]', form);
      if (el && el.textContent !== texto) {
        el.textContent = texto;
        el.classList.add('text-brand-700');
        setTimeout(() => el.classList.remove('text-brand-700'), 350);
      }
    }
    function renderVazio() {
      ['subtotal', 'desconto_itens', 'total', 'total-barra'].forEach((k) => setT(k, money(0)));
      setT('desconto', '−' + money(0));
      $('[data-avisos]', form).hidden = true;
      $('[data-desconto-info]', form).textContent = '';
      $('[data-margem-info]', form).hidden = true;
      $('[data-parcelas-soma]', form).textContent = parcelas.length ? 'Adicione itens para calcular os valores dos marcos.' : '';
      prazoInfo.textContent = 'Defina o prazo nos itens sob encomenda.';
    }

    function render(r, enviados, pEnviadas) {
      const t = r.totais;
      setT('subtotal', money(t.subtotal));
      setT('desconto_itens', t.desconto_itens ? '−' + money(t.desconto_itens) : money(0));
      setT('desconto', '−' + money(t.desconto));
      setT('total', money(t.total));
      setT('total-barra', money(t.total));
      $('[data-desconto-info]', form).textContent = t.desconto_total_pct > 0
        ? 'Desconto total ' + pctFmt(t.desconto_total_pct) + (r.limite_desconto !== null ? ' · seu limite ' + pctFmt(r.limite_desconto) : '') : '';

      // itens
      let custoConhecido = 0; let receitaConhecida = 0; let encomendaSemCusto = 0;
      enviados.forEach((it, i) => {
        const p = r.itens.find((x) => x.indice === i);
        const tb = it.tb;
        if (!p) { $('[data-total]', tb).textContent = '—'; return; }
        $('[data-total]', tb).textContent = money(p.total);
        const preco = $('[data-f="preco"]', tb);
        if (!it.manual && document.activeElement !== preco) preco.value = num.format(p.preco_unitario, 2, 2);
        const tabBtn = $('[data-preco-tabela]', tb);
        tabBtn.hidden = !(it.manual && p.preco_tabela !== p.preco_unitario);
        tabBtn.textContent = 'Tabela ' + money(p.preco_tabela) + ' · usar';
        const eq = $('[data-desc-eq]', tb);
        eq.textContent = p.desconto_valor > 0 ? (it.descModo === '%' ? '−' + money(p.desconto_valor) : pctFmt(p.desconto_percentual)) : '';
        const est = $('[data-estoque]', tb);
        est.textContent = p.controla_estoque && p.estoque !== null ? 'disp. ' + num.format(Math.max(0, p.estoque), 3, 0) + ' ' + p.unidade : '';
        const av = $('[data-aviso]', tb);
        av.hidden = !p.aviso; av.textContent = p.aviso || '';
        const desc = $('[data-f="desconto"]', tb);
        desc.classList.toggle('border-amber-500', r.limite_desconto !== null && p.desconto_percentual > r.limite_desconto);
        const mg = $('[data-margem]', tb);
        if (estado.verCustos) {
          if (p.margem !== null && p.margem !== undefined) {
            mg.textContent = 'margem ' + pctFmt(p.margem);
            custoConhecido += p.total - Math.round(p.total * p.margem / 1000000);
            receitaConhecida += p.total;
          } else {
            mg.textContent = p.sob_encomenda ? 'custo na produção' : '';
            if (p.sob_encomenda) encomendaSemCusto++;
          }
        }
        const pz = $('[data-prazo-item]', tb);
        pz.textContent = p.prazo_dias_uteis ? (p.prazo_dias_uteis === r.prazo_dias_uteis ? 'Define a previsão de entrega' : '') : (it.sob ? 'Informe o prazo de fabricação' : '');
      });
      const mInfo = $('[data-margem-info]', form);
      if (estado.verCustos && (receitaConhecida > 0 || encomendaSemCusto)) {
        mInfo.hidden = false;
        mInfo.textContent = (receitaConhecida > 0 ? 'Margem dos itens de estoque ' + pctFmt(Math.round((receitaConhecida - custoConhecido) * 1000000 / receitaConhecida)) : '')
          + (encomendaSemCusto ? (receitaConhecida > 0 ? ' · ' : '') + encomendaSemCusto + (encomendaSemCusto === 1 ? ' item sob encomenda' : ' itens sob encomenda') + ' com custo apurado na produção' : '');
      } else { mInfo.hidden = true; }

      // avisos
      const avisos = $('[data-avisos]', form);
      avisos.hidden = !r.avisos.length;
      avisos.innerHTML = r.avisos.map((a) => '<p class="flex gap-2 ' + (a.tipo === 'desconto' ? 'text-bad' : 'text-amber-700') + '"><span aria-hidden="true">•</span><span>' + esc(a.texto) + '</span></p>').join('');

      // prazo e previsão
      if (r.prazo_dias_uteis) {
        if (!previsaoManual && r.previsao_sugerida) previsao.value = r.previsao_sugerida;
        const base = r.aprovado ? 'da aprovação (' + dataBr(r.base_prazo) + ')' : (estado.vendaId ? 'da emissão; recalculado ao aprovar' : 'de hoje; recalculado ao aprovar');
        prazoInfo.innerHTML = 'Maior prazo dos itens: <b class="tnum">' + esc(r.prazo_dias_uteis) + ' dias úteis</b> → ' + esc(dataBr(r.previsao_sugerida)) + ', contados ' + esc(base) + '.'
          + (previsaoManual && previsao.value !== r.previsao_sugerida ? ' <button type="button" class="link" data-usar-previsao>Usar ' + esc(dataBr(r.previsao_sugerida)) + '</button>' : '');
      } else {
        prazoInfo.textContent = 'Defina o prazo em dias úteis nos itens sob encomenda para calcular a previsão.';
      }

      // marcos
      pEnviadas.forEach((p, i) => {
        const l = r.parcelas[i];
        if (!l) return;
        const val = $('[data-p="valor"]', p.tr);
        if (l.percentual !== null && document.activeElement !== val) val.value = l.valor !== null ? num.format(l.valor, 2, 2) : '';
        const venc = $('[data-p="vencimento"]', p.tr);
        if (l.gatilho !== 'DATA') venc.value = l.vencimento || '';
        $('[data-venc-info]', p.tr).textContent = l.gatilho === 'TRY_OUT' || l.gatilho === 'ENTREGA' ? 'previsto' : '';
      });
      const soma = $('[data-parcelas-soma]', form);
      if (!pEnviadas.length) {
        soma.className = 'text-xs text-ink-muted tnum';
        soma.textContent = 'Sem cronograma: as parcelas são definidas no faturamento.';
      } else {
        const somaPct = pEnviadas.reduce((acc, p) => acc + (num.parse($('[data-p="percentual"]', p.tr).value, 4) || 0), 0);
        const todosPct = pEnviadas.every((p) => $('[data-p="percentual"]', p.tr).value.trim() !== '');
        const ok = r.parcelas_soma === t.total && (!todosPct || somaPct === 1000000);
        soma.className = 'text-xs tnum ' + (ok ? 'text-ink-muted' : 'font-medium text-amber-700');
        soma.textContent = ok ? 'Soma dos marcos: ' + money(r.parcelas_soma) + ' — confere com o total.'
          : (todosPct ? 'Os marcos somam ' + pctFmt(somaPct) + '; faltam ' + pctFmt(1000000 - somaPct) + ' para 100%.'
            : 'Os marcos somam ' + money(r.parcelas_soma) + ' de ' + money(t.total) + '.');
      }
      aplicarErros(r.erros, enviados, pEnviadas, tentouSalvar);
    }

    /* ---- salvar ---- */
    // Enter num campo não envia o formulário (evita salvar como pedido sem querer).
    form.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target.type !== 'submit' && e.target.type !== 'button') e.preventDefault();
    });
    let dirty = false;
    function marcarAlterado() { dirty = true; }
    form.addEventListener('input', marcarAlterado);
    window.addEventListener('beforeunload', (e) => { if (dirty && !enviando) { e.preventDefault(); e.returnValue = ''; } });

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (enviando) return;
      const botao = e.submitter || $('[data-principal]', form);
      const { fd, enviados, pEnviadas } = coletar(true);
      if (botao && botao.hasAttribute('data-salvar-tipo')) fd.set('tipo', botao.value);
      tentouSalvar = true;
      if (!itens.length) {
        limparErros();
        mostrarErro($('[data-err-for="itens"]', form), 'Adicione ao menos um item: busque pelo código ou pela descrição.', busca);
        busca.focus();
        return;
      }
      enviando = true;
      const botoes = $$('button[type="submit"]', form);
      botoes.forEach((b) => { b.disabled = true; });
      const rotulo = botao ? botao.innerHTML : '';
      if (botao) botao.textContent = 'Salvando…';
      form.setAttribute('aria-busy', 'true');
      try {
        const r = await E.api(form.action, { method: 'POST', body: fd });
        dirty = false;
        window.location.assign(r.redirect);
        return;
      } catch (err) {
        enviando = false;
        if (err.status === 422 && err.data && err.data.errors) {
          const alvo = aplicarErros(err.data.errors, enviados, pEnviadas, true);
          E.toast('error', err.message);
          if (alvo) { alvo.scrollIntoView({ behavior: 'smooth', block: 'center' }); if (alvo.focus) alvo.focus({ preventScroll: true }); }
        } else if (err.status === 409) {
          E.toast('error', err.message, 10000);
        } else {
          E.toast('error', err.status ? err.message : 'Sem conexão com o servidor. Seus dados continuam na tela; tente salvar de novo.');
        }
      } finally {
        if (!enviando) {
          botoes.forEach((b) => { b.disabled = false; });
          if (botao) botao.innerHTML = rotulo;
          form.removeAttribute('aria-busy');
        }
      }
    });

    /* ---- carga inicial ---- */
    (estado.itens || []).forEach((d) => addItem(d, false));
    (estado.parcelas || []).forEach((d) => addParcela(d));
    numerar();
    if (estado.clienteId) carregarCliente(estado.clienteId, false);
    ['#tabela_preco_id', '#deposito_id', '#vendedor_id'].forEach((s) => { const el = $(s, form); if (el) el.addEventListener('change', () => { agendar(); if (s !== '#vendedor_id' && busca.value.trim()) buscarDep(); }); });
    descGeral.addEventListener('input', agendar);
    $('#frete', form).addEventListener('input', agendar);
    if (itens.length) previa(); else renderVazio();
  }

  /* ---------------- Faturar (ficha) ---------------- */
  function initFaturar(form) {
    const E = window.erp;
    const { num } = E;
    const money = (c) => num.money(c);
    const total = Number(form.dataset.total);
    const body = $('[data-pags]', form);
    const tpl = $('[data-pag-tpl]', form);
    const somaEl = $('[data-pag-soma]', form);
    const ok = $('[data-faturar-ok]', form);
    const din = $('[data-dinheiro]', form);
    const recebido = $('#fat-recebido', form);
    const trocoEl = $('[data-troco]', form);
    const erroEl = $('[data-err-for="geral"]', form);
    const linhas = () => $$('[data-pag]', body);
    const g = (tr, k) => $('[data-g="' + k + '"]', tr);
    let troco = 0;

    function ajustar(tr) {
      const opt = g(tr, 'forma_pagamento_id').selectedOptions[0];
      const max = opt && opt.value ? Math.max(1, Number(opt.dataset.parcelas) || 1) : 1;
      const parc = g(tr, 'parcelas');
      const atual = Math.min(Number(parc.value) || 1, max);
      parc.innerHTML = Array.from({ length: max }, (_, i) => '<option value="' + (i + 1) + '">' + (i + 1) + 'x</option>').join('');
      parc.value = String(atual);
      parc.disabled = max <= 1;
      const venc = g(tr, 'vencimento');
      const semData = (opt && opt.dataset.imediata === '1') || atual > 1;
      venc.disabled = semData;
      venc.title = semData ? (atual > 1 ? 'Parcelas mensais a partir do faturamento' : 'Recebido no ato') : '';
    }
    function recalcular() {
      let soma = 0; let dinheiro = 0; let invalido = false;
      linhas().forEach((tr) => {
        const bruto = g(tr, 'valor').value.trim();
        const v = num.parse(bruto, 2);
        if (v === null) { if (bruto !== '') invalido = true; return; }
        soma += v;
        const opt = g(tr, 'forma_pagamento_id').selectedOptions[0];
        if (opt && opt.dataset.tipo === 'DINHEIRO') dinheiro += v;
        if (!opt || !opt.value) invalido = true;
      });
      const falta = total - soma;
      somaEl.className = 'text-sm tnum ' + (falta === 0 ? 'font-medium text-good' : 'font-medium text-bad');
      somaEl.textContent = falta === 0 ? 'Soma confere: ' + money(soma)
        : (falta > 0 ? 'Faltam ' + money(falta) : 'Passou ' + money(-falta)) + ' · soma ' + money(soma) + ' de ' + money(total);
      din.hidden = dinheiro === 0;
      troco = 0;
      if (dinheiro > 0) {
        const rec = num.parse(recebido.value, 2);
        if (rec !== null && rec > 0) {
          troco = rec - dinheiro;
          trocoEl.className = 'help tnum ' + (troco < 0 ? 'font-medium text-bad' : 'font-medium text-ink');
          trocoEl.textContent = troco >= 0 ? 'Troco: ' + money(troco) : 'Recebido menor que o valor em dinheiro (faltam ' + money(-troco) + ').';
        } else {
          trocoEl.className = 'help';
          trocoEl.textContent = 'Opcional: informe quanto o cliente entregou para calcular o troco.';
        }
      }
      form.elements.troco.value = num.format(Math.max(0, troco), 2, 2);
      ok.disabled = falta !== 0 || invalido || troco < 0 || !linhas().length;
    }
    body.addEventListener('change', (e) => { const tr = e.target.closest('[data-pag]'); if (tr) ajustar(tr); recalcular(); });
    body.addEventListener('input', recalcular);
    recebido.addEventListener('input', recalcular);
    body.addEventListener('click', (e) => {
      if (!e.target.closest('[data-pag-remover]')) return;
      e.target.closest('[data-pag]').remove();
      recalcular();
    });
    $('[data-pag-add]', form).addEventListener('click', () => {
      const tr = tpl.content.firstElementChild.cloneNode(true);
      body.appendChild(tr);
      E.init(tr);
      let soma = 0;
      linhas().forEach((l) => { if (l !== tr) soma += num.parse(g(l, 'valor').value, 2) || 0; });
      if (total - soma > 0) g(tr, 'valor').value = num.format(total - soma, 2, 2);
      ajustar(tr);
      recalcular();
      g(tr, 'forma_pagamento_id').focus();
    });
    form.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault(); });
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (ok.disabled) return;
      const fd = new FormData();
      fd.set('_csrf', form.elements._csrf.value);
      fd.set('data', form.elements.data.value);
      fd.set('troco', form.elements.troco.value);
      linhas().forEach((tr, i) => {
        ['forma_pagamento_id', 'valor', 'parcelas', 'vencimento'].forEach((k) => {
          const el = g(tr, k);
          if (!el.disabled) fd.set('pagamentos[' + i + '][' + k + ']', el.value);
        });
      });
      ok.disabled = true;
      const rotulo = ok.innerHTML;
      ok.textContent = 'Faturando…';
      erroEl.hidden = true;
      try {
        const r = await E.api(form.action, { method: 'POST', body: fd });
        window.location.assign(r.redirect);
      } catch (err) {
        const extras = err.data && err.data.errors ? Object.values(err.data.errors).filter((m) => m !== err.message) : [];
        erroEl.textContent = (err.status ? err.message : 'Sem conexão com o servidor; nada foi faturado. Tente de novo.') + (extras.length ? ' ' + extras.join(' ') : '');
        erroEl.hidden = false;
        ok.innerHTML = rotulo;
        recalcular();
      }
    });
    linhas().forEach(ajustar);
    recalcular();
  }

  document.addEventListener('DOMContentLoaded', () => {
    const filtros = $('[data-vendas-filtros]');
    if (filtros) initLista(filtros);
    const venda = $('[data-venda-form]');
    if (venda && window.erp) initForm(venda);
    const fat = $('[data-faturar]');
    if (fat && window.erp) initFaturar(fat);
    $$('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));
  });
})();
