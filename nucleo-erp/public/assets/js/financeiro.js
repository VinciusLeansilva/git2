/* Financeiro: baixa (individual e em lote), parcelamento e rateio do título. Sem dependências; usa window.erp (app.js). */
(function () {
  'use strict';
  const erp = window.erp;
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const cents = (v) => erp.num.parse(v, 2) || 0;
  const fmt = (c) => erp.num.format(c, 2, 2);
  const brl = (c) => (c < 0 ? '-R$ ' : 'R$ ') + fmt(Math.abs(c));

  /** Divide um total em centavos por pesos (maior resto; empate vai para os primeiros) — igual a Dec::allocate. */
  function allocate(total, weights) {
    const sum = weights.reduce((a, b) => a + b, 0);
    if (sum <= 0) return weights.map(() => 0);
    const raw = weights.map((w) => (total * w) / sum);
    const out = raw.map(Math.floor);
    let rest = total - out.reduce((a, b) => a + b, 0);
    const order = raw.map((r, i) => [r - Math.floor(r), i]).sort((a, b) => b[0] - a[0] || a[1] - b[1]);
    for (let k = 0; rest > 0 && k < order.length; k++, rest--) out[order[k][1]] += 1;
    return out;
  }

  /** Vencimento da parcela i: mensal mantém o dia (ou o último dia do mês); os demais somam dias. */
  function vencimento(primeiro, i, intervalo) {
    if (!primeiro || i === 0) return primeiro;
    const [y, m, d] = primeiro.split('-').map(Number);
    const dias = { quinzenal: 15, semanal: 7, 30: 30, 28: 28 }[intervalo] || 0;
    let dt;
    if (dias) { dt = new Date(Date.UTC(y, m - 1, d + dias * i)); } else {
      const ultimo = new Date(Date.UTC(y, m - 1 + i + 1, 0)).getUTCDate();
      dt = new Date(Date.UTC(y, m - 1 + i, Math.min(d, ultimo)));
    }
    return dt.toISOString().slice(0, 10);
  }

  /* ---------------- Baixa individual ---------------- */
  function initBaixa() {
    const dlg = $('[data-fin-dialogo-baixa]');
    if (!dlg) return;
    const form = $('[data-fin-form-baixa]', dlg);
    const receber = dlg.dataset.receber === '1';
    const f = (k) => $('[data-fin-b="' + k + '"]', form);
    const txt = (k, v) => { const el = $('[data-fin-txt="' + k + '"]', dlg); if (el) el.textContent = v; };
    const dica = $('[data-fin-taxa-dica]', dlg);
    let taxaSugerida = 0; let ctrl = null;

    const movimento = () => {
      const v = cents(f('valor').value); const j = cents(f('juros').value); const m = cents(f('multa').value);
      const d = cents(f('desconto').value); const t = cents(f('taxa').value);
      const mov = receber ? v + j + m - d - t : v + j + m + t - d;
      const out = $('[data-fin-movimento]', dlg);
      out.textContent = brl(mov);
      out.classList.toggle('text-bad', mov < 0);
    };
    const sugerirTaxa = async () => {
      dica.hidden = true;
      const opt = f('forma').selectedOptions[0];
      if (!receber || !opt || !/^CARTAO/.test(opt.dataset.tipo || '')) return;
      if (ctrl) ctrl.abort();
      ctrl = new AbortController();
      try {
        const r = await erp.api(dlg.dataset.taxaUrl + '?forma_id=' + encodeURIComponent(opt.value) + '&valor=' + encodeURIComponent(f('valor').value), { signal: ctrl.signal });
        taxaSugerida = r.taxa;
        if (taxaSugerida > 0) { $('[data-fin-taxa-valor]', dlg).textContent = brl(taxaSugerida); dica.hidden = false; }
      } catch (e) { if (e.name !== 'AbortError') dica.hidden = true; }
    };

    const abrir = (d) => {
      form.reset();
      form.action = d.url;
      f('url').value = d.url; f('rotulo').value = d.rotulo || ''; f('parceiro').value = d.parceiro || ''; f('saldo').value = d.saldo;
      txt('rotulo', d.rotulo || ''); txt('parceiro', d.parceiro || 'Sem parceiro'); txt('saldo', brl(d.saldo));
      f('valor').value = fmt(d.saldo);
      ['juros', 'multa', 'desconto', 'taxa'].forEach((k) => { f(k).value = ''; });
      if (d.forma) f('forma').value = String(d.forma);
      if (d.conta) f('conta').value = String(d.conta);
      $$('.field-error', dlg).forEach((el) => el.remove());
      $$('.is-invalid', dlg).forEach((el) => el.classList.remove('is-invalid'));
      movimento(); sugerirTaxa();
      dlg.showModal();
      setTimeout(() => f('valor').select(), 30);
    };

    document.addEventListener('click', (e) => {
      const b = e.target.closest('[data-fin-baixar]');
      if (!b) return;
      e.preventDefault();
      try { abrir(JSON.parse(b.dataset.finBaixar)); } catch (err) { erp.toast('error', 'Não foi possível abrir a baixa. Recarregue a página.'); }
    });
    form.addEventListener('input', movimento);
    form.addEventListener('erp:normalized', movimento);
    f('forma').addEventListener('change', () => {
      const opt = f('forma').selectedOptions[0];
      if (opt && opt.dataset.conta && opt.dataset.conta !== '0' && !f('conta').value) f('conta').value = opt.dataset.conta;
      sugerirTaxa();
    });
    f('valor').addEventListener('change', sugerirTaxa);
    $('[data-fin-taxa-usar]', dlg).addEventListener('click', () => { f('taxa').value = fmt(taxaSugerida); movimento(); });
    form.addEventListener('submit', (e) => {
      const v = cents(f('valor').value); const saldo = Number(f('saldo').value);
      if (v <= 0) { e.preventDefault(); erp.toast('error', 'Informe o valor baixado.'); f('valor').focus(); return; }
      if (saldo > 0 && v > saldo) { e.preventDefault(); erp.toast('error', 'O valor passa do saldo em aberto (' + brl(saldo) + ').'); f('valor').focus(); }
    });
    if (dlg.dataset.finReabrir) { movimento(); dlg.showModal(); }
  }

  /* ---------------- Baixa em lote ---------------- */
  function initLote() {
    const bar = $('[data-fin-lote-bar]');
    if (!bar) return;
    const caixas = () => $$('input[type=checkbox][name="ids[]"]');
    const atualizar = () => {
      const marcadas = caixas().filter((c) => c.checked);
      const total = marcadas.reduce((s, c) => s + Number(c.dataset.saldo || 0), 0);
      $$('[data-fin-lote-qtd]').forEach((el) => { el.textContent = String(marcadas.length); });
      $$('[data-fin-lote-total]').forEach((el) => { el.textContent = brl(total); });
      bar.hidden = marcadas.length === 0;
    };
    document.addEventListener('change', (e) => { if (e.target.matches('input[name="ids[]"], [data-check-all]')) atualizar(); });
    atualizar();
    const dlg = $('[data-fin-dialogo-lote]');
    if (dlg && dlg.dataset.finReabrir) dlg.showModal();
  }

  /* ---------------- Parcelamento ---------------- */
  function initParcelas() {
    const box = $('[data-fin-parcelas]');
    const form = $('[data-fin-titulo]');
    if (!box || !form) return;
    const qtd = $('[data-fin-qtd]', box);
    const intervalo = $('[data-fin-intervalo]', box);
    const corpo = $('[data-fin-parcelas-linhas]', box);
    const tabela = $('[data-fin-parcelas-tabela]', box);
    const total = () => cents($('#valor_total', form).value);
    const primeiro = () => $('#data_vencimento', form).value;
    let editadas = corpo.children.length > 0;

    const linha = (i, n, venc, valor, marco) => {
      const tr = document.createElement('tr');
      tr.innerHTML = '<td class="tnum text-ink-muted">' + (i + 1) + '/' + n + '</td>'
        + '<td><input class="input" type="date" name="parcelas[' + i + '][vencimento]" required aria-label="Vencimento da parcela ' + (i + 1) + '"></td>'
        + '<td><input class="input input-num text-right" name="parcelas[' + i + '][valor]" inputmode="decimal" data-mask="money" data-fin-parcela-valor required aria-label="Valor da parcela ' + (i + 1) + '"></td>'
        + '<td><input class="input" name="parcelas[' + i + '][descricao]" maxlength="80" aria-label="Marco da parcela ' + (i + 1) + '"></td>';
      const inputs = $$('input', tr);
      inputs[0].value = venc || ''; inputs[1].value = fmt(valor); inputs[2].value = marco || '';
      return tr;
    };
    const somar = () => {
      const soma = $$('[data-fin-parcela-valor]', corpo).reduce((s, el) => s + cents(el.value), 0);
      $('[data-fin-parcelas-soma]', box).textContent = brl(soma);
      const dif = total() - soma; const el = $('[data-fin-parcelas-dif]', box);
      el.textContent = dif === 0 ? 'Fecha com o total ✓' : (dif > 0 ? 'Faltam ' : 'Sobram ') + brl(Math.abs(dif));
      el.className = 'text-sm ' + (dif === 0 ? 'text-good' : 'text-bad');
    };
    const gerar = (pesos, marcos) => {
      const n = pesos ? pesos.length : Math.max(1, Math.min(Number(qtd.max) || 120, parseInt(qtd.value, 10) || 1));
      corpo.innerHTML = '';
      tabela.hidden = n < 2;
      if (n < 2) return;
      const valores = allocate(total(), pesos || Array(n).fill(1));
      for (let i = 0; i < n; i++) corpo.appendChild(linha(i, n, vencimento(primeiro(), i, intervalo.value), valores[i], marcos ? marcos[i] : ''));
      erp.init(corpo);
      editadas = false;
      somar();
    };
    qtd.addEventListener('change', () => gerar());
    intervalo.addEventListener('change', () => gerar());
    $('[data-fin-regerar]', box).addEventListener('click', () => gerar());
    ['#valor_total', '#data_vencimento'].forEach((s) => {
      const el = $(s, form);
      el.addEventListener('change', () => { if (!editadas && Number(qtd.value) > 1) gerar(); else somar(); });
      el.addEventListener('erp:normalized', () => { if (!editadas && Number(qtd.value) > 1) gerar(); });
    });
    corpo.addEventListener('input', () => { editadas = true; somar(); });
    corpo.addEventListener('erp:normalized', somar);
    const marcos = $('[data-fin-marcos]', box);
    if (marcos) {
      marcos.addEventListener('click', () => {
        if (total() <= 0) { erp.toast('warning', 'Informe primeiro o valor total do pedido.'); $('#valor_total', form).focus(); return; }
        const m = JSON.parse(marcos.dataset.finMarcos);
        qtd.value = String(m.length);
        gerar(m.map((x) => x[1]), m.map((x) => x[0]));
        erp.toast('info', 'Parcelas por marco criadas: ajuste os vencimentos de cada marco.');
      });
    }
    if (corpo.children.length) somar();
  }

  /* ---------------- Rateio ---------------- */
  function initRateio() {
    const box = $('[data-fin-rateio]');
    const form = $('[data-fin-titulo]');
    if (!box || !form) return;
    const linhas = $('[data-fin-rateio-linhas]', box);
    const status = $('[data-fin-rateio-status]', box);
    const modo = () => ($('[data-fin-rateio-modo]:checked', box) || {}).value || 'pct';
    const pct = (v) => erp.num.parse(v, 4) || 0; // escala 4: 100% = 1.000.000

    const renumerar = () => $$('[data-fin-rateio-linha]', linhas).forEach((l, i) => {
      $$('[name^="rateio["]', l).forEach((el) => { el.name = el.name.replace(/^rateio\[\d+\]/, 'rateio[' + i + ']'); });
    });
    const conferir = () => {
      const m = modo();
      box.dataset.modo = m;
      $$('[data-fin-so]', box).forEach((el) => { el.hidden = el.dataset.finSo !== m; });
      const usadas = $$('[data-fin-rateio-linha]', linhas).filter((l) => $('select', l).value);
      if (!usadas.length) { status.textContent = 'Sem rateio: 100% no centro padrão.'; status.className = 'text-sm text-ink-muted'; return; }
      if (m === 'pct') {
        const soma = usadas.reduce((s, l) => s + pct($('[data-fin-rateio-pct]', l).value), 0);
        const ok = soma === 1000000;
        status.textContent = 'Soma: ' + erp.num.format(soma, 4, 0, 4) + '%' + (ok ? ' ✓' : ' — precisa fechar 100%');
        status.className = 'text-sm font-medium ' + (ok ? 'text-good' : 'text-bad');
      } else {
        const soma = usadas.reduce((s, l) => s + cents($('[data-fin-rateio-valor]', l).value), 0);
        const dif = cents($('#valor_total', form).value) - soma;
        status.textContent = 'Soma: ' + brl(soma) + (dif === 0 ? ' ✓' : (dif > 0 ? ' — faltam ' : ' — sobram ') + brl(Math.abs(dif)));
        status.className = 'text-sm font-medium ' + (dif === 0 ? 'text-good' : 'text-bad');
      }
    };
    $('[data-fin-rateio-add]', box).addEventListener('click', () => {
      const base = $('[data-fin-rateio-linha]', linhas);
      const nova = base.cloneNode(true);
      $$('input', nova).forEach((el) => { el.value = ''; delete el.dataset.maskBound; });
      $('select', nova).value = '';
      linhas.appendChild(nova);
      renumerar(); erp.init(nova); conferir();
      $('select', nova).focus();
    });
    linhas.addEventListener('click', (e) => {
      const b = e.target.closest('[data-fin-rateio-remover]');
      if (!b) return;
      const todas = $$('[data-fin-rateio-linha]', linhas);
      const l = b.closest('[data-fin-rateio-linha]');
      if (todas.length === 1) { $$('input', l).forEach((el) => { el.value = ''; }); $('select', l).value = ''; } else { l.remove(); }
      renumerar(); conferir();
    });
    $('[data-fin-rateio-igual]', box).addEventListener('click', () => {
      const usadas = $$('[data-fin-rateio-linha]', linhas).filter((l) => $('select', l).value);
      if (!usadas.length) { erp.toast('warning', 'Escolha os centros de custo primeiro.'); return; }
      const pesos = Array(usadas.length).fill(1);
      if (modo() === 'pct') {
        allocate(1000000, pesos).forEach((p, i) => { $('[data-fin-rateio-pct]', usadas[i]).value = erp.num.format(p, 4, 0, 4); });
      } else {
        allocate(cents($('#valor_total', form).value), pesos).forEach((v, i) => { $('[data-fin-rateio-valor]', usadas[i]).value = fmt(v); });
      }
      conferir();
    });
    box.addEventListener('change', conferir);
    box.addEventListener('input', conferir);
    box.addEventListener('erp:normalized', conferir);
    $('#valor_total', form).addEventListener('change', conferir);
    conferir();
  }

  /* ---------------- Filtro por parceiro na lista ---------------- */
  function initFiltro() {
    const hidden = $('[data-fin-limpa-parceiro]');
    if (!hidden) return;
    const form = hidden.form;
    const nome = $('#parceiro_nome', form);
    const enviar = () => (form.requestSubmit ? form.requestSubmit() : form.submit());
    nome.addEventListener('erp:select', enviar);
    nome.addEventListener('input', () => { if (nome.value.trim() === '' && hidden.value) { hidden.value = ''; enviar(); } });
  }

  function init() { initBaixa(); initLote(); initParcelas(); initRateio(); initFiltro(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
