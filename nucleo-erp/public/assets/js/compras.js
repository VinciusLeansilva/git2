/* Núcleo ERP — Compras: filtros da lista, pedido de compra (itens, prévia, parcelas) e ficha. */
(() => {
  'use strict';

  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const erp = () => window.erp;

  /* ---------------- Lista: fornecedor escolhido no autocompletar aplica o filtro ---------------- */
  function initFiltros(form) {
    const submit = () => (form.requestSubmit ? form.requestSubmit() : form.submit());
    const busca = $('[data-filtro-fornecedor]', form);
    const hidden = $('#fornecedor_id', form);
    if (!busca || !hidden) return;
    hidden.dataset.inicial = hidden.value;
    busca.addEventListener('erp:select', submit);
    busca.addEventListener('input', erp().debounce(() => {
      if (busca.value.trim() === '' && hidden.dataset.inicial) { hidden.value = ''; submit(); }
    }, 500));
  }

  /* ---------------- Peso sugerido pelas medidas (blocos e barras de aço, cobre, grafite) ----------------
   * Conta em inteiros (décimos de mm e BigInt): o resultado é só uma sugestão; a quantidade é confirmada pelo usuário. */
  function densidade(nome) {
    const n = String(nome || '').toLowerCase();
    if (n.includes('cobre')) return [8960n, 'cobre 8,96 g/cm³'];
    if (n.includes('grafite')) return [1850n, 'grafite 1,85 g/cm³'];
    if (n.includes('alumín') || n.includes('alumin')) return [2700n, 'alumínio 2,70 g/cm³'];
    if (n.includes('latão') || n.includes('latao')) return [8500n, 'latão 8,50 g/cm³'];
    return [7850n, 'aço 7,85 g/cm³'];
  }
  function pesoPorMedidas(texto, nome) {
    const t = String(texto || '').toLowerCase().replace(/,/g, '.');
    const n = '(\\d{1,5}(?:\\.\\d)?)';
    const x = '\\s*(?:mm)?\\s*[x×*]\\s*';
    const dec = (s) => BigInt(Math.round(Number(s) * 10));
    let vol = null;
    let m = t.match(new RegExp('(?:ø|⌀|di[aâ]m(?:etro)?\\.?)\\s*' + n + x + n));
    if (m) vol = (355n * dec(m[1]) * dec(m[1]) * dec(m[2])) / 452n;
    else if ((m = t.match(new RegExp(n + x + n + x + n)))) vol = dec(m[1]) * dec(m[2]) * dec(m[3]);
    if (vol === null || vol <= 0n) return null;
    const [dens, rotulo] = densidade(nome);
    const gramas = (vol * dens + 500000000n) / 1000000000n;
    return gramas > 0n ? { milli: Number(gramas), rotulo } : null;
  }

  /* ---------------- Pedido de compra ---------------- */
  function initPedido(form) {
    const E = erp();
    const num = E.num;
    const esc = E.esc;
    const verCustos = form.dataset.verCustos === '1';
    const corpo = $('[data-itens]', form);
    const vazio = $('[data-itens-vazio]', form);
    const tplItem = $('#tpl-item');
    const tplParcela = $('#tpl-parcela');
    const busca = $('[data-busca-produto]', form);
    const lista = $('[data-busca-lista]', form);
    const fornecedor = $('#fornecedor_id', form);
    const deposito = $('#deposito_id', form);
    const estado = $('[data-calc-estado]', form);
    const corpoParcelas = $('[data-parcelas]', form);
    const destino = () => (form.querySelector('input[name="destino"]:checked') || {}).value || 'estoque';
    const qtd = (milli) => num.format(milli, 3, 0, 3);
    const custoTxt = (e4) => 'R$ ' + num.format(e4, 4, 2, 4);
    const dataBr = (ymd) => (ymd ? ymd.slice(8, 10) + '/' + ymd.slice(5, 7) + '/' + ymd.slice(0, 4) : '');
    const produto = (tr) => { try { return JSON.parse(tr.dataset.produto || 'null'); } catch (e) { return null; } };
    let ultimoTotal = null;

    /* --- linhas de itens --- */
    const renumerar = () => {
      $$('tr[data-item]', corpo).forEach((tr, i) => {
        $('[data-n]', tr).textContent = String(i + 1);
        $$('[name^="itens["]', tr).forEach((el) => { el.name = el.name.replace(/^itens\[[^\]]*\]/, 'itens[' + i + ']'); });
        $$('[id^="it-"]', tr).forEach((el) => { el.id = el.id.replace(/-(?:\d+|__i__)$/, '-' + i); });
        $$('label[for^="it-"]', tr).forEach((l) => { l.htmlFor = l.htmlFor.replace(/-(?:\d+|__i__)$/, '-' + i); });
      });
      vazio.classList.toggle('hidden', $$('tr[data-item]', corpo).length > 0);
    };

    const renderInfo = (tr) => {
      const p = produto(tr);
      if (!p) return;
      const partes = ['<span class="font-mono">' + esc(p.codigo) + '</span>', esc(p.unidade)];
      if (p.controla_estoque) {
        partes.push('estoque ' + qtd(p.estoque) + (p.minimo > 0 ? ' · mín. ' + qtd(p.minimo) : ''));
        if (p.minimo > 0 && p.estoque < p.minimo) partes.push('<span class="font-medium text-bad">abaixo do mínimo</span>');
      } else {
        partes.push(p.tipo === 'SERVICO' ? 'serviço' : 'sem controle de estoque');
        if (destino() === 'estoque') partes.push('<span class="font-medium text-bad">não entra no estoque — use "Serviço ou consumo"</span>');
      }
      $('[data-info]', tr).innerHTML = partes.join(' · ');
      $('[data-un]', tr).textContent = p.unidade;
      const dicas = [];
      const c = p.custos || {};
      if (verCustos) {
        if (c.fornecedor) dicas.push('último deste fornecedor ' + custoTxt(c.fornecedor) + (c.fornecedor_em ? ' em ' + dataBr(c.fornecedor_em) : ''));
        else if (c.geral) dicas.push('último pago ' + custoTxt(c.geral) + (c.geral_fornecedor ? ' (' + c.geral_fornecedor + ')' : ''));
        if (p.custo_medio) dicas.push('médio ' + custoTxt(p.custo_medio));
      }
      $('[data-dicas]', tr).textContent = dicas.join(' · ');
      sugerirPeso(tr);
    };

    const sugerirPeso = (tr) => {
      const p = produto(tr);
      const alvo = $('[data-peso]', tr);
      const desc = $('[data-f="descricao"]', tr);
      const s = p && String(p.unidade).toUpperCase() === 'KG' ? pesoPorMedidas(desc.value, p.nome) : null;
      if (!s) { alvo.classList.add('hidden'); alvo.textContent = ''; return; }
      alvo.innerHTML = '≈ <b class="tnum">' + qtd(s.milli) + ' kg</b> pelas medidas (' + esc(s.rotulo) + ') · '
        + '<button type="button" class="link" data-usar-peso="' + s.milli + '">usar</button>';
      alvo.classList.remove('hidden');
    };

    const enriquecer = async (trs) => {
      const ids = trs.map((tr) => $('[data-f="produto_id"]', tr).value).filter(Boolean);
      if (!ids.length) return;
      try {
        const data = await E.api('/api/compras/custos?produtos=' + ids.join(',') + '&fornecedor_id=' + encodeURIComponent(fornecedor.value || '')
          + '&deposito_id=' + encodeURIComponent(deposito ? deposito.value : ''));
        trs.forEach((tr) => {
          const p = produto(tr);
          const it = p && data.items[String(p.id)];
          if (!it) return;
          Object.assign(p, { estoque: it.estoque, minimo: it.minimo, custo_medio: it.custo_medio, custos: it.custos });
          tr.dataset.produto = JSON.stringify(p);
          const cf = $('[data-f="codigo_fornecedor"]', tr);
          if (!cf.value && it.custos && it.custos.codigo_fornecedor) cf.value = it.custos.codigo_fornecedor;
          const custo = $('[data-f="custo_unitario"]', tr);
          const sugerido = it.custos ? (it.custos.fornecedor || it.custos.geral || p.ultimo_custo || null) : null;
          if (!custo.value && verCustos && sugerido) custo.value = num.format(sugerido, 4, 2, 4);
          renderInfo(tr);
        });
        agendar();
      } catch (e) { /* sem dicas de custo: segue */ }
    };

    const adicionar = (item) => {
      const existente = $$('tr[data-item]', corpo).find((tr) => $('[data-f="produto_id"]', tr).value === String(item.id));
      if (existente) {
        $('[data-f="quantidade"]', existente).focus();
        E.toast('info', '"' + item.label + '" já está no pedido. Ajuste a quantidade na linha ' + $('[data-n]', existente).textContent + '.');
        return;
      }
      const tr = tplItem.content.firstElementChild.cloneNode(true);
      const p = {
        id: item.id, codigo: item.codigo, nome: item.label, unidade: item.unidade, tipo: item.tipo, controla_estoque: !!item.controla_estoque,
        fracionavel: !!item.fracionavel, estoque: item.estoque || 0, minimo: item.estoque_minimo || 0,
        custo_medio: verCustos ? item.custo_medio : null, ultimo_custo: verCustos ? (item.ultimo_custo || null) : null, custos: null,
      };
      tr.dataset.produto = JSON.stringify(p);
      $('[data-f="produto_id"]', tr).value = String(item.id);
      $('[data-nome]', tr).textContent = item.label;
      corpo.appendChild(tr);
      renumerar();
      E.init(tr);
      renderInfo(tr);
      tr.classList.add('animate-rise');
      $('[data-f="quantidade"]', tr).focus();
      enriquecer([tr]);
    };

    /* --- busca de produtos (/api/produtos) com teclado e leitor de código de barras --- */
    let achados = [];
    let ativo = -1;
    let ctrl = null;
    const fechar = () => { lista.classList.add('hidden'); busca.setAttribute('aria-expanded', 'false'); };
    const renderLista = () => {
      lista.innerHTML = achados.length
        ? achados.map((it, i) => '<button type="button" role="option" class="menu-item' + (i === ativo ? ' bg-canvas' : '') + '" data-i="' + i + '" aria-selected="' + (i === ativo) + '">'
          + '<span class="min-w-0 flex-1"><span class="block truncate font-medium text-ink">' + esc(it.label) + '</span>'
          + '<span class="block truncate text-xs text-ink-muted">' + esc(it.sub || it.codigo) + '</span></span></button>').join('')
        : '<div class="px-3 py-2 text-sm text-ink-muted">Nenhum produto encontrado' + (destino() === 'estoque' ? '. Serviços e itens sem estoque aparecem em "Serviço ou consumo".' : '.') + '</div>';
      lista.classList.remove('hidden');
      busca.setAttribute('aria-expanded', 'true');
    };
    const escolher = (item) => { busca.value = ''; fechar(); adicionar(item); };
    const buscar = E.debounce(async () => {
      const q = busca.value.trim();
      if (!q) { fechar(); return; }
      if (ctrl) ctrl.abort();
      ctrl = new AbortController();
      try {
        const data = await E.api('/api/produtos?limit=12&q=' + encodeURIComponent(q) + (destino() === 'estoque' ? '&tipo=PRODUTO' : '')
          + '&deposito_id=' + encodeURIComponent(deposito ? deposito.value : ''), { signal: ctrl.signal });
        achados = (data.items || []).filter((it) => destino() !== 'estoque' || it.controla_estoque);
        ativo = achados.length ? 0 : -1;
        renderLista();
      } catch (e) {
        if (e.name === 'AbortError') return;
        lista.innerHTML = '<div class="px-3 py-2 text-sm text-bad">Não foi possível buscar agora. Tente de novo.</div>';
        lista.classList.remove('hidden');
      }
    }, 180);
    busca.addEventListener('input', buscar);
    busca.addEventListener('keydown', async (e) => {
      const aberto = !lista.classList.contains('hidden');
      if (e.key === 'ArrowDown' && aberto) { e.preventDefault(); ativo = Math.min(achados.length - 1, ativo + 1); renderLista(); }
      else if (e.key === 'ArrowUp' && aberto) { e.preventDefault(); ativo = Math.max(0, ativo - 1); renderLista(); }
      else if (e.key === 'Escape') { fechar(); }
      else if (e.key === 'Enter') {
        e.preventDefault();
        if (aberto && achados[ativo]) { escolher(achados[ativo]); return; }
        const q = busca.value.trim();
        if (!q) return;
        try {
          const r = await E.api('/api/produtos/codigo/' + encodeURIComponent(q) + '?deposito_id=' + encodeURIComponent(deposito ? deposito.value : ''));
          if (destino() === 'estoque' && !r.item.controla_estoque) { E.toast('warning', '"' + r.item.label + '" não controla estoque: marque "Serviço ou consumo".'); return; }
          escolher(r.item);
        } catch (err) { E.toast('warning', 'Nenhum produto com o código "' + q + '".'); }
      }
    });
    lista.addEventListener('mousedown', (e) => { const b = e.target.closest('[data-i]'); if (b) { e.preventDefault(); escolher(achados[Number(b.dataset.i)]); } });
    busca.addEventListener('blur', () => setTimeout(fechar, 150));

    /* --- prévia calculada pelo servidor (Compras::calcular) --- */
    let completas = [];
    const coletar = () => {
      const body = { itens: [] };
      completas = [];
      $$('tr[data-item]', corpo).forEach((tr) => {
        const o = {};
        $$('[data-f]', tr).forEach((el) => { o[el.dataset.f] = el.value; });
        // Linhas incompletas ficam fora da prévia (sem acusar erro enquanto o usuário digita).
        const ok = !!(o.produto_id && o.quantidade.trim() && o.custo_unitario.trim());
        if (ok) completas.push(tr);
        body.itens.push(ok ? o : {});
      });
      ['frete', 'seguro', 'outras_despesas', 'desconto_extra'].forEach((k) => { const el = form.querySelector('[name="' + k + '"]'); body[k] = el ? el.value : ''; });
      return body;
    };
    const set = (k, v) => { const el = $('[data-r="' + k + '"]', form); if (el) el.textContent = v; };
    const limparErros = () => {
      $$('[data-erro-vivo]', form).forEach((el) => el.remove());
      $$('[data-invalido-vivo]', form).forEach((el) => { el.classList.remove('is-invalid'); delete el.dataset.invalidoVivo; });
    };
    const mostrarErros = (errors) => {
      limparErros();
      const trs = $$('tr[data-item]', corpo);
      Object.entries(errors).forEach(([chave, msg]) => {
        let campo = null;
        const m = chave.match(/^itens\.(\d+)\.(\w+)$/);
        if (m && trs[Number(m[1])]) campo = $('[data-f="' + m[2] + '"]', trs[Number(m[1])]) || $('[data-f="produto_id"]', trs[Number(m[1])]);
        else campo = form.querySelector('[name="' + chave + '"]');
        if (!campo) return;
        if (campo.type !== 'hidden') { campo.classList.add('is-invalid'); campo.dataset.invalidoVivo = '1'; }
        const p = document.createElement('p');
        p.className = 'field-error';
        p.dataset.erroVivo = '1';
        p.textContent = msg;
        (campo.closest('.input-group') || campo).insertAdjacentElement('afterend', p);
      });
    };
    let calcCtrl = null;
    const calcular = async () => {
      if (calcCtrl) calcCtrl.abort();
      calcCtrl = new AbortController();
      estado.textContent = 'Calculando…';
      try {
        const r = await E.api('/api/compras/calcular', { method: 'POST', body: coletar(), signal: calcCtrl.signal });
        limparErros();
        // Erros vindos do servidor somem só nas linhas que a prévia validou.
        completas.forEach((tr) => {
          $$('.field-error', tr).forEach((el) => el.remove());
          $$('.is-invalid', tr).forEach((el) => el.classList.remove('is-invalid'));
        });
        const trs = $$('tr[data-item]', corpo);
        trs.forEach((tr) => { $('[data-total]', tr).textContent = '—'; $('[data-entrada]', tr).textContent = ''; });
        r.itens.forEach((it) => {
          const tr = trs[it.linha];
          if (!tr) return;
          $('[data-total]', tr).textContent = num.money(it.total);
          const p = produto(tr);
          if (p && p.controla_estoque && destino() === 'estoque') {
            $('[data-entrada]', tr).textContent = 'entra a ' + custoTxt(it.custo_entrada) + '/' + String(p.unidade).toLowerCase();
          }
        });
        set('itens', String(r.itens.length));
        set('subtotal', num.money(r.subtotal));
        set('desconto', r.desconto ? '−' + num.money(r.desconto) : num.money(0));
        set('acessorios', num.money(r.frete + r.seguro + r.outras_despesas));
        set('impostos', num.money(r.ipi + r.icms_st));
        set('total', num.money(r.total));
        set('peso_kg', qtd(r.peso_kg) + ' kg');
        $('[data-r-wrap="peso"]', form).hidden = !(r.peso_kg > 0);
        ultimoTotal = r.total;
        estado.textContent = r.itens.length ? 'Calculado pelo servidor' : '';
        somaParcelas();
      } catch (e) {
        if (e.name === 'AbortError') return;
        if (e.status === 422 && e.data && e.data.errors) { mostrarErros(e.data.errors); estado.textContent = 'Corrija os campos destacados'; }
        else estado.textContent = 'Não foi possível calcular agora';
      }
    };
    const agendar = E.debounce(calcular, 350);

    form.addEventListener('input', (e) => {
      const tr = e.target.closest('tr[data-item]');
      if (tr || e.target.matches('[data-calc]')) agendar();
      if (tr && e.target.matches('[data-f="descricao"]')) sugerirPeso(tr);
      if (e.target.closest('tr[data-parcela]')) somaParcelas();
    });
    form.addEventListener('click', (e) => {
      const rem = e.target.closest('[data-remover]');
      if (rem) { rem.closest('tr').remove(); renumerar(); agendar(); busca.focus(); return; }
      const usar = e.target.closest('[data-usar-peso]');
      if (usar) {
        const campo = $('[data-f="quantidade"]', usar.closest('tr'));
        campo.value = qtd(Number(usar.dataset.usarPeso));
        campo.dispatchEvent(new Event('input', { bubbles: true }));
        campo.focus();
      }
      const remP = e.target.closest('[data-remover-parcela]');
      if (remP) { remP.closest('tr').remove(); renumerarParcelas(); }
    });
    // Enter não envia o pedido por engano (só os botões enviam): nas linhas, quantidade → custo → busca do próximo item;
    // na condição de pagamento, gera as parcelas.
    form.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter' || !e.target.matches('input') || e.target === busca) return;
      e.preventDefault();
      const tr = e.target.closest('tr[data-item]');
      if (tr) {
        if (e.target.dataset.f === 'quantidade') $('[data-f="custo_unitario"]', tr).focus();
        else busca.focus();
      } else if (e.target.id === 'condicao_pagamento') {
        $('[data-gerar-parcelas]', form).click();
      }
    });
    fornecedor.addEventListener('change', () => enriquecer($$('tr[data-item]', corpo)));
    if (deposito) deposito.addEventListener('change', () => enriquecer($$('tr[data-item]', corpo)));
    $$('input[name="destino"]', form).forEach((r) => r.addEventListener('change', () => { $$('tr[data-item]', corpo).forEach(renderInfo); agendar(); }));

    /* --- parcelas --- */
    const renumerarParcelas = () => {
      $$('tr[data-parcela]', corpoParcelas).forEach((tr, i) => {
        $('[data-n]', tr).textContent = String(i + 1);
        $$('[name^="parcelas["]', tr).forEach((el) => { el.name = el.name.replace(/^parcelas\[[^\]]*\]/, 'parcelas[' + i + ']'); });
        $$('[id^="pc-"]', tr).forEach((el) => { el.id = el.id.replace(/-(?:\d+|__i__)$/, '-' + i); });
        $$('label[for^="pc-"]', tr).forEach((l) => { l.htmlFor = l.htmlFor.replace(/-(?:\d+|__i__)$/, '-' + i); });
      });
      $('[data-parcelas-wrap]', form).classList.toggle('hidden', !$$('tr[data-parcela]', corpoParcelas).length);
      somaParcelas();
    };
    const addParcela = (venc, centavos) => {
      const tr = tplParcela.content.firstElementChild.cloneNode(true);
      if (venc) $('[data-f="vencimento"]', tr).value = venc;
      if (centavos !== undefined && centavos !== null) $('[data-f="valor"]', tr).value = num.format(centavos, 2, 2);
      corpoParcelas.appendChild(tr);
      E.init(tr);
      renumerarParcelas();
      return tr;
    };
    const somaDias = (ymd, dias) => {
      const [y, m, d] = ymd.split('-').map(Number);
      return new Date(Date.UTC(y, m - 1, d + dias)).toISOString().slice(0, 10);
    };
    const somaParcelas = () => {
      const trs = $$('tr[data-parcela]', corpoParcelas);
      const soma = trs.reduce((s, tr) => s + (num.parse($('[data-f="valor"]', tr).value, 2) || 0), 0);
      $('[data-parcelas-soma]', form).textContent = trs.length ? num.money(soma) : '—';
      const dif = $('[data-parcelas-dif]', form);
      if (!trs.length || ultimoTotal === null) { dif.textContent = ''; return; }
      const d = ultimoTotal - soma;
      dif.className = 'text-xs ' + (d === 0 ? 'text-good' : 'text-bad');
      dif.textContent = d === 0 ? 'confere com o total' : (d > 0 ? 'faltam ' + num.money(d) : 'passa ' + num.money(-d) + ' do total');
    };
    $('[data-add-parcela]', form).addEventListener('click', () => {
      const base = $('#data_emissao', form).value || new Date().toISOString().slice(0, 10);
      $('[data-f="vencimento"]', addParcela(somaDias(base, 30 * ($$('tr[data-parcela]', corpoParcelas).length + 1)), null)).focus();
    });
    $('[data-gerar-parcelas]', form).addEventListener('click', () => {
      const cond = $('#condicao_pagamento', form).value.toLowerCase();
      let dias = (cond.match(/\d+/g) || []).map(Number).filter((n) => n >= 0 && n <= 720);
      if (!dias.length && cond.includes('vista')) dias = [0];
      if (!dias.length) { E.toast('warning', 'Informe a condição de pagamento, por exemplo "28/56/84 dias" ou "à vista".'); $('#condicao_pagamento', form).focus(); return; }
      if (!ultimoTotal) { E.toast('warning', 'Inclua os itens com quantidade e custo para gerar as parcelas.'); return; }
      const base = $('#data_emissao', form).value || new Date().toISOString().slice(0, 10);
      const n = dias.length;
      const parte = Math.floor(ultimoTotal / n);
      const resto = ultimoTotal - parte * n;
      corpoParcelas.innerHTML = '';
      dias.forEach((d, i) => addParcela(somaDias(base, d), parte + (i < resto ? 1 : 0)));
      E.toast('success', n === 1 ? 'Parcela única gerada.' : n + ' parcelas geradas (soma exata do total).');
    });

    // Estado inicial: linhas vindas do servidor.
    const linhas = $$('tr[data-item]', corpo);
    linhas.forEach(renderInfo);
    renumerar();
    if (linhas.length) enriquecer(linhas.filter((tr) => !(produto(tr) || {}).custos)).finally(agendar);
    somaParcelas();
  }


  /* ---------------- Importação de XML: envio (arrastar e soltar) ---------------- */
  function initUpload(form) {
    const input = $('input[type=file]', form);
    const zona = $('[data-dropzone]', form);
    const rotulo = $('[data-arquivos]', form);
    const mostrar = () => {
      const n = input.files.length;
      rotulo.textContent = n === 0 ? '' : n === 1 ? input.files[0].name : n + ' arquivos selecionados';
    };
    input.addEventListener('change', mostrar);
    ['dragenter', 'dragover'].forEach((ev) => zona.addEventListener(ev, (e) => { e.preventDefault(); zona.classList.add('border-brand-500', 'bg-canvas'); }));
    ['dragleave', 'drop'].forEach((ev) => zona.addEventListener(ev, (e) => { e.preventDefault(); zona.classList.remove('border-brand-500', 'bg-canvas'); }));
    zona.addEventListener('drop', (e) => {
      const xmls = Array.from(e.dataTransfer.files).filter((f) => /\.xml$/i.test(f.name));
      if (!xmls.length) { erp().toast('error', 'Solte arquivos .xml da NF-e (o PDF/DANFE não serve).'); return; }
      const dt = new DataTransfer();
      xmls.forEach((f) => dt.items.add(f));
      input.files = dt.files;
      mostrar();
    });
  }

  /* ---------------- Importação de XML: conferência dos itens ---------------- */
  function initConferencia(form) {
    const E = erp();
    const num = E.num;
    const destino = $('[data-destino]', form);
    const resumo = $('[data-resumo-destino]', form);
    const linhas = $$('[data-item-nfe]', form);
    const produto = (li) => { try { return JSON.parse(li.dataset.produto || 'null'); } catch (e) { return null; } };
    const estoqueDe = (li) => {
      if ($('[data-novo]', li).checked) return $('[data-novo-tipo]', li).value === 'PRODUTO';
      const p = produto(li);
      return p ? p.tipo === 'PRODUTO' && Number(p.controla_estoque) === 1 : null;
    };
    const unidadeDe = (li) => ($('[data-novo]', li).checked ? $('[data-novo-unidade]', li).value : (produto(li) || {}).unidade || '');

    const converter = (li) => {
      const trib = $('[data-base]', li).value === 'trib';
      const q = Number(trib ? li.dataset.qtrib : li.dataset.qcom); // escala 4
      const fator = num.parse($('[data-fator]', li).value, 4);
      const alvo = $('[data-conversao]', li);
      const un = unidadeDe(li);
      const aviso = $('[data-aviso-unidade]', li);
      if (!fator || fator <= 0) { alvo.textContent = 'Fator inválido'; alvo.className = 'pb-2 text-sm text-red-700'; return; }
      // milésimos = q(e4) × fator(e4) ÷ 10^5, arredondado (mesma conta do servidor).
      const milli = Number((BigInt(q) * BigInt(fator) + 50000n) / 100000n);
      let txt = '= ' + num.format(milli, 3, 0, 3) + (un ? ' ' + un : '') + ' no estoque';
      if (form.dataset.verCustos === '1' && milli > 0) {
        const custo = Number((BigInt(li.dataset.vprod) * 100n * 1000n * 2n + BigInt(milli)) / (2n * BigInt(milli)));
        txt += ' · R$ ' + num.format(custo, 4, 2, 4) + '/' + (un || 'un') + ' antes do frete';
      }
      alvo.textContent = txt;
      alvo.className = 'pb-2 text-sm font-medium text-ink';
      const unNota = trib ? li.dataset.utrib : li.dataset.ucom;
      if (aviso) aviso.hidden = !(un && unNota !== un && fator === 10000);
    };

    const atualizarDestino = () => {
      const tipos = linhas.map(estoqueDe);
      const definidos = tipos.filter((t) => t !== null);
      const todosEstoque = definidos.length > 0 && definidos.every((t) => t);
      const nenhum = definidos.length > 0 && definidos.every((t) => !t);
      destino.value = nenhum ? 'consumo' : 'estoque';
      destino.dispatchEvent(new Event('change', { bubbles: true }));
      if (!definidos.length) resumo.textContent = 'Vincule os itens para ver o destino da nota.';
      else if (todosEstoque) resumo.textContent = 'Os itens entram no estoque pelo custo da nota (com frete e impostos rateados).';
      else if (nenhum) resumo.textContent = 'Nota de serviço/consumo: não entra no estoque; vira despesa na conta escolhida.';
      else resumo.textContent = 'Atenção: a nota mistura itens de estoque e serviço. Vincule todos a produtos de estoque ou lance o serviço numa compra separada.';
      resumo.className = 'text-sm ' + (todosEstoque || nenhum || !definidos.length ? 'text-ink-muted' : 'text-amber-700');
    };

    const escolher = (li, p) => {
      li.dataset.produto = JSON.stringify(p);
      const como = $('[data-como]', li);
      if (como) { como.textContent = 'Escolhido manualmente — o vínculo será aprendido.'; como.className = 'help text-ink-muted'; }
      // Produto em kg e nota com unidade tributável em kg: usa a quantidade tributável.
      const base = $('[data-base]', li);
      if (p.unidade && li.dataset.ucom !== p.unidade && li.dataset.utrib === p.unidade) base.value = 'trib';
      else if (p.unidade && li.dataset.ucom === p.unidade) base.value = 'com';
      converter(li);
      atualizarDestino();
    };

    linhas.forEach((li) => {
      const busca = $('[data-busca-item]', li);
      busca.addEventListener('erp:select', (e) => escolher(li, e.detail));
      busca.addEventListener('input', () => { if (!$('input[type=hidden][name$="[produto_id]"]', li).value) { li.dataset.produto = 'null'; atualizarDestino(); } });
      $$('[data-candidato]', li).forEach((b) => b.addEventListener('click', () => {
        const p = JSON.parse(b.dataset.candidato);
        busca.value = p.label;
        $('input[type=hidden][name$="[produto_id]"]', li).value = p.id;
        escolher(li, p);
      }));
      ['[data-base]', '[data-fator]', '[data-novo-unidade]'].forEach((sel) => { const el = $(sel, li); if (el) { el.addEventListener('input', () => converter(li)); el.addEventListener('change', () => converter(li)); } });
      [$('[data-novo]', li), $('[data-novo-tipo]', li)].forEach((el) => el.addEventListener('change', () => { converter(li); atualizarDestino(); }));
      converter(li);
    });
    // Enter num campo não confirma a nota por engano.
    form.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('input')) e.preventDefault(); });
    atualizarDestino();
  }

  document.addEventListener('DOMContentLoaded', () => {
    $$('form[data-filtros-compras]').forEach(initFiltros);
    $$('form[data-pedido-compra]').forEach(initPedido);
    $$('form[data-upload-nfe]').forEach(initUpload);
    $$('form[data-conferencia-nfe]').forEach(initConferencia);
    $$('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));
    // Erro de validação num diálogo (ex.: recebimento): reabre o diálogo com os campos destacados.
    $$('[data-abrir-dialogo]').forEach((m) => { const d = $(m.dataset.abrirDialogo); if (d && d.showModal) d.showModal(); });
  });
})();
