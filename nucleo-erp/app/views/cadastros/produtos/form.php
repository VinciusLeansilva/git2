<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Cadastros\ProdutosCadastro;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$novo = empty($p['id']);
$action = $novo ? url('/cadastros/produtos') : url('/cadastros/produtos/' . (int) $p['id']);
$voltar = $novo ? url('/cadastros/produtos') : url('/cadastros/produtos/' . (int) $p['id']);
$fmt = static function (mixed $v, string $tipo): string {
    if ($v === null || $v === '') {
        return '';
    }
    return match ($tipo) {
        'money' => money_input($v),
        'e4' => Dec::format(Dec::e4((string) $v), 4, 2, 4),
        'pct' => Dec::format(Dec::e4((string) $v), 4, 0, 2),
        'qty' => Dec::format(Dec::milli((string) $v), 3, 0, 3),
        'fator' => Dec::format(Dec::toScaled((string) $v, 6), 6, 0, 6),
        default => (string) $v,
    };
};
$val = static fn (string $k, string $tipo = '') => (string) old($k, $fmt($p[$k] ?? null, $tipo));
$tipo = (string) old('tipo', $p['tipo'] ?? 'PRODUTO');
$controla = (string) old('controla_estoque', (string) (int) ($p['controla_estoque'] ?? 1));
$unidadeAtual = $val('unidade');
$fracUnidade = [];
foreach ($unidades as $u) {
    $fracUnidade[$u['sigla']] = (int) $u['fracionavel'];
}
$siglas = [];
foreach ($unidades as $u) {
    $siglas[$u['sigla']] = $u['sigla'] . ' — ' . $u['descricao'] . ((int) $u['ativo'] ? '' : ' (inativa)');
}
$grupoOpcoes = [];
foreach ($grupos as $g) {
    $grupoOpcoes[$g['id']] = $g['nome'] . ' · CFOP ' . $g['cfop_interno'] . ((int) $g['ativo'] ? '' : ' (inativo)');
}
$linhasForn = old('fornecedores', null);
$linhasForn = is_array($linhasForn) ? array_values($linhasForn) : array_map(static fn (array $f): array => [
    'parceiro_id' => $f['parceiro_id'], 'parceiro_nome' => $f['parceiro_nome'], 'codigo_fornecedor' => $f['codigo_fornecedor'],
    'ultimo_custo' => $fmt($f['ultimo_custo'], 'e4'), 'prazo_entrega_dias' => $f['prazo_entrega_dias'],
], $fornecedores);
$fornRow = static function (int|string $i, array $f) use ($custos): string {
    $id = 'forn-' . $i;
    $h = '<tr data-forn-linha>';
    $h .= '<td><input type="hidden" name="fornecedores[' . $i . '][parceiro_id]" id="' . $id . '-id" value="' . e((string) ($f['parceiro_id'] ?? '')) . '">'
        . '<input class="input" name="fornecedores[' . $i . '][parceiro_nome]" value="' . e((string) ($f['parceiro_nome'] ?? '')) . '" placeholder="Buscar fornecedor pelo nome ou CNPJ"'
        . ' data-autocomplete="' . e(url('/api/parceiros', ['papel' => 'fornecedor'])) . '" data-target="#' . $id . '-id" aria-label="Fornecedor">'
        . (is_int($i) ? error_for('fornecedores.' . $i) : '') . '</td>';
    $h .= '<td><input class="input font-mono" name="fornecedores[' . $i . '][codigo_fornecedor]" value="' . e((string) ($f['codigo_fornecedor'] ?? '')) . '" maxlength="60" aria-label="Código no fornecedor"></td>';
    if ($custos) {
        $h .= '<td><input class="input input-num" name="fornecedores[' . $i . '][ultimo_custo]" value="' . e((string) ($f['ultimo_custo'] ?? '')) . '" data-mask="cost" aria-label="Último custo"></td>';
    }
    $h .= '<td><input class="input input-num" name="fornecedores[' . $i . '][prazo_entrega_dias]" value="' . e((string) ($f['prazo_entrega_dias'] ?? '')) . '" inputmode="numeric" maxlength="3" aria-label="Prazo de entrega em dias"></td>';
    $h .= '<td class="text-right"><button type="button" class="btn-ghost btn-sm" data-forn-remover aria-label="Remover fornecedor">' . icon('trash', 'h-4 w-4') . '</button></td></tr>';
    return $h;
};
?>
<?php $this->insert('components/page-header', [
    'title' => $novo ? 'Novo produto ou serviço' : 'Editar ' . $p['codigo'],
    'desc' => $novo ? 'Os dados fiscais vão direto para a NF-e: confira NCM, origem e grupo tributário.' : $p['nome'],
    'crumbs' => [['Produtos e serviços', '/cadastros/produtos'], [$novo ? 'Novo' : (string) $p['codigo']]],
]) ?>

<?php if ($copiaDe !== null): ?>
  <div class="alert alert-info mb-6"><?= icon('copy', 'h-5 w-5') ?><div>Cópia de <strong><?= e($copiaDe) ?></strong>. Código e EAN ficaram em branco: confira a descrição antes de salvar.</div></div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" class="space-y-6" data-produto-form data-once data-dirty-warn novalidate
      data-novo="<?= $novo ? '1' : '0' ?>" data-impostos="<?= (int) $impostos ?>"
      data-url-sugestoes="<?= e(url('/api/produtos/sugestoes')) ?>" data-url-preco="<?= e(url('/api/produtos/preco')) ?>">
  <?= csrf_field() ?>
  <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $p['versao'] ?>"><?php endif; ?>
  <input type="hidden" name="_fornecedores" value="1">
  <script type="application/json" id="unidades-fracionaveis" nonce="<?= e(nonce()) ?>"><?= json_encode($fracUnidade, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Identificação</h2><p class="card-subtitle">Como o item aparece em orçamentos, pedidos, OPs e notas.</p></div></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-4">
        <span class="label" id="lbl-tipo">Tipo</span>
        <div class="segmented" role="radiogroup" aria-labelledby="lbl-tipo">
          <?php foreach (\Erp\Domain\Produtos::TIPOS as $k => $rot): ?>
            <label><input type="radio" class="sr-only" name="tipo" value="<?= e($k) ?>"<?= $tipo === $k ? ' checked' : '' ?>><?= e($rot) ?></label>
          <?php endforeach; ?>
        </div>
        <?= error_for('tipo') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="categoria_id">Categoria</label>
        <select class="<?= e(field_class('categoria_id', 'select')) ?>" id="categoria_id" name="categoria_id"<?= field_aria('categoria_id') ?>><?= options($categorias, $val('categoria_id'), 'Sem categoria') ?></select>
        <?= error_for('categoria_id') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="codigo">Código</label>
        <input class="<?= e(field_class('codigo')) ?> font-mono uppercase" id="codigo" name="codigo" value="<?= e($val('codigo')) ?>" maxlength="40" autocomplete="off" data-codigo-sugerido="<?= e($novo ? $val('codigo') : '') ?>"<?= field_aria('codigo') ?>>
        <p class="help"><?= $novo ? 'Sugerido pela série da categoria; pode trocar.' : 'Mudar o código não altera documentos já emitidos.' ?></p>
        <?= error_for('codigo') ?>
      </div>
      <div class="lg:col-span-8">
        <label class="label" for="nome">Descrição <span class="text-bad">*</span></label>
        <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e($val('nome')) ?>" maxlength="160" required placeholder="Ex.: Pino extrator nitretado Ø6 × 200 mm"<?= field_aria('nome') ?>>
        <p class="help">Sai assim na NF-e (até 120 caracteres aparecem na nota).</p>
        <?= error_for('nome') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="marca">Marca / fabricante</label>
        <input class="<?= e(field_class('marca')) ?>" id="marca" name="marca" value="<?= e($val('marca')) ?>" maxlength="60"<?= field_aria('marca') ?>>
      </div>
      <div class="lg:col-span-4" data-show-if="tipo=PRODUTO">
        <label class="label" for="gtin">EAN / código de barras</label>
        <input class="<?= e(field_class('gtin')) ?> font-mono" id="gtin" name="gtin" value="<?= e($val('gtin')) ?>" inputmode="numeric" maxlength="14" autocomplete="off" placeholder="SEM GTIN" data-gtin<?= field_aria('gtin') ?>>
        <p class="help" data-gtin-status>Vazio sai como "SEM GTIN" na nota.</p>
        <?= error_for('gtin') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="unidade">Unidade comercial <span class="text-bad">*</span></label>
        <select class="<?= e(field_class('unidade', 'select')) ?>" id="unidade" name="unidade"<?= field_aria('unidade') ?>><?= options($siglas, $unidadeAtual) ?></select>
        <?= error_for('unidade') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="fracionavel">Aceita quantidade fracionada</label>
        <select class="select" id="fracionavel" name="fracionavel">
          <option value="" data-frac-padrao>Segue a unidade (<?= ($fracUnidade[$unidadeAtual] ?? 0) ? 'sim' : 'não' ?>)</option>
          <?= options(['1' => 'Sim — ex.: 2,5', '0' => 'Não — só inteiros'], $val('fracionavel')) ?>
        </select>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Dados fiscais da NF-e</h2><p class="card-subtitle">Sem NCM e grupo tributário a nota é rejeitada pela SEFAZ.</p></div></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-6">
        <label class="label" for="grupo_tributario_id">Grupo tributário (CST e CFOP)<span class="text-bad" data-show-if="tipo=PRODUTO"> *</span></label>
        <select class="<?= e(field_class('grupo_tributario_id', 'select')) ?>" id="grupo_tributario_id" name="grupo_tributario_id"<?= field_aria('grupo_tributario_id') ?>><?= options($grupoOpcoes, $val('grupo_tributario_id'), 'Escolha…') ?></select>
        <p class="help">Fabricação própria, revenda, industrialização por encomenda ou ST.</p>
        <?= error_for('grupo_tributario_id') ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="origem">Origem da mercadoria</label>
        <select class="<?= e(field_class('origem', 'select')) ?>" id="origem" name="origem"<?= field_aria('origem') ?>><?= options(ProdutosCadastro::ORIGENS, $val('origem')) ?></select>
        <?= error_for('origem') ?>
      </div>
      <div class="lg:col-span-3" data-show-if="tipo=PRODUTO">
        <label class="label" for="ncm">NCM <span class="text-bad">*</span></label>
        <input class="<?= e(field_class('ncm')) ?> font-mono" id="ncm" name="ncm" value="<?= e($val('ncm')) ?>" inputmode="numeric" maxlength="10" placeholder="0000.00.00" autocomplete="off" data-ncm<?= field_aria('ncm') ?>>
        <p class="help">8 dígitos. Moldes: 8480.71.00; aços: capítulo 72.</p>
        <?= error_for('ncm') ?>
      </div>
      <div class="lg:col-span-3" data-show-if="tipo=PRODUTO">
        <label class="label" for="cest">CEST</label>
        <input class="<?= e(field_class('cest')) ?> font-mono" id="cest" name="cest" value="<?= e($val('cest')) ?>" inputmode="numeric" maxlength="9" placeholder="00.000.00" autocomplete="off" data-cest<?= field_aria('cest') ?>>
        <p class="help">Obrigatório quando o grupo tem substituição tributária.</p>
        <?= error_for('cest') ?>
      </div>
      <div class="lg:col-span-3" data-show-if="tipo=PRODUTO">
        <label class="label" for="unidade_tributavel">Unidade tributável</label>
        <select class="<?= e(field_class('unidade_tributavel', 'select')) ?>" id="unidade_tributavel" name="unidade_tributavel"<?= field_aria('unidade_tributavel') ?>><?= options($siglas, $val('unidade_tributavel'), 'Mesma da comercial') ?></select>
        <?= error_for('unidade_tributavel') ?>
      </div>
      <div class="lg:col-span-3" data-show-if="unidade_tributavel">
        <label class="label" for="fator_tributavel">Fator de conversão</label>
        <input class="<?= e(field_class('fator_tributavel')) ?> input-num" id="fator_tributavel" name="fator_tributavel" value="<?= e($val('fator_tributavel', 'fator')) ?>" inputmode="decimal" autocomplete="off"<?= field_aria('fator_tributavel') ?>>
        <p class="help" data-fator-ajuda>Quantas unidades tributáveis há em 1 unidade comercial.</p>
        <?= error_for('fator_tributavel') ?>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Preço</h2><p class="card-subtitle"><?= $custos ? 'Informe o custo e a margem desejada para receber o preço sugerido.' : 'Preço de venda e promoção.' ?></p></div></div>
    <div class="card-body form-grid">
      <?php if ($custos): ?>
        <div class="lg:col-span-3">
          <label class="label" for="custo_referencia">Custo de referência</label>
          <div class="input-group"><span class="input-addon">R$</span>
            <input class="<?= e(field_class('custo_referencia')) ?> input-num" id="custo_referencia" name="custo_referencia" value="<?= e($val('custo_referencia', 'e4')) ?>" data-mask="cost" data-calc<?= field_aria('custo_referencia') ?>></div>
          <p class="help">Usado enquanto não há custo médio de estoque.</p>
          <?= error_for('custo_referencia') ?>
        </div>
        <div class="lg:col-span-3">
          <label class="label" for="margem_alvo_percentual">Margem desejada</label>
          <div class="input-group">
            <input class="<?= e(field_class('margem_alvo_percentual')) ?> input-num" id="margem_alvo_percentual" name="margem_alvo_percentual" value="<?= e($val('margem_alvo_percentual', 'pct')) ?>" data-mask="pct" data-calc<?= field_aria('margem_alvo_percentual') ?>>
            <span class="input-addon">%</span></div>
          <?= error_for('margem_alvo_percentual') ?>
        </div>
      <?php endif; ?>
      <div class="lg:col-span-3">
        <label class="label" for="preco_venda">Preço de venda</label>
        <div class="input-group"><span class="input-addon">R$</span>
          <input class="<?= e(field_class('preco_venda')) ?> input-num" id="preco_venda" name="preco_venda" value="<?= e($val('preco_venda', 'money')) ?>" data-mask="money" data-calc<?= field_aria('preco_venda') ?>></div>
        <?php if ($custos): ?><p class="help">Vazio com custo e margem = usa o sugerido.</p><?php endif; ?>
        <?= error_for('preco_venda') ?>
      </div>
      <?php if ($custos): ?>
        <div class="lg:col-span-3" aria-live="polite">
          <span class="label">Calculadora</span>
          <div class="rounded-md border border-line bg-canvas px-3 py-2 text-sm" data-calc-saida>
            <p class="text-ink-muted">Preencha custo e margem.</p>
          </div>
        </div>
      <?php endif; ?>
      <div class="lg:col-span-3">
        <label class="label" for="preco_promocional">Preço promocional</label>
        <div class="input-group"><span class="input-addon">R$</span>
          <input class="<?= e(field_class('preco_promocional')) ?> input-num" id="preco_promocional" name="preco_promocional" value="<?= e($val('preco_promocional', 'money')) ?>" data-mask="money"<?= field_aria('preco_promocional') ?>></div>
        <?= error_for('preco_promocional') ?>
      </div>
      <div class="lg:col-span-3" data-show-if="preco_promocional">
        <label class="label" for="promocao_inicio">Promoção de</label>
        <input type="date" class="<?= e(field_class('promocao_inicio')) ?>" id="promocao_inicio" name="promocao_inicio" value="<?= e($val('promocao_inicio')) ?>"<?= field_aria('promocao_inicio') ?>>
        <?= error_for('promocao_inicio') ?>
      </div>
      <div class="lg:col-span-3" data-show-if="preco_promocional">
        <label class="label" for="promocao_fim">até</label>
        <input type="date" class="<?= e(field_class('promocao_fim')) ?>" id="promocao_fim" name="promocao_fim" value="<?= e($val('promocao_fim')) ?>"<?= field_aria('promocao_fim') ?>>
        <?= error_for('promocao_fim') ?>
      </div>
    </div>
  </div>

  <div class="card" data-show-if="tipo=PRODUTO">
    <div class="card-header"><div><h2 class="card-title">Estoque e medidas</h2><p class="card-subtitle">Moldes e peças sob encomenda não ficam em estoque: o custo vem da ordem de produção.</p></div></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-6">
        <span class="label" id="lbl-estoque">Controle</span>
        <div class="segmented" role="radiogroup" aria-labelledby="lbl-estoque">
          <label><input type="radio" class="sr-only" name="controla_estoque" value="1"<?= $controla === '1' ? ' checked' : '' ?>>Mantém em estoque</label>
          <label><input type="radio" class="sr-only" name="controla_estoque" value="0"<?= $controla === '0' ? ' checked' : '' ?>>Sob encomenda</label>
        </div>
      </div>
      <div class="lg:col-span-6" data-show-if="controla_estoque=0">
        <p class="pt-6 text-sm text-ink-muted"><?= icon('info', 'h-4 w-4 inline') ?> Fabricado por OP para cada pedido; não entra em ponto de pedido nem em inventário.</p>
      </div>
      <div class="lg:col-span-2" data-show-if="controla_estoque=1">
        <label class="label" for="estoque_minimo">Ponto de pedido</label>
        <input class="<?= e(field_class('estoque_minimo')) ?> input-num" id="estoque_minimo" name="estoque_minimo" value="<?= e($val('estoque_minimo', 'qty')) ?>" data-mask="qty"<?= field_aria('estoque_minimo') ?>>
        <?= error_for('estoque_minimo') ?>
      </div>
      <div class="lg:col-span-2" data-show-if="controla_estoque=1">
        <label class="label" for="estoque_maximo">Estoque máximo</label>
        <input class="<?= e(field_class('estoque_maximo')) ?> input-num" id="estoque_maximo" name="estoque_maximo" value="<?= e($val('estoque_maximo', 'qty')) ?>" data-mask="qty"<?= field_aria('estoque_maximo') ?>>
        <?= error_for('estoque_maximo') ?>
      </div>
      <div class="lg:col-span-2" data-show-if="controla_estoque=1">
        <label class="label" for="localizacao">Localização</label>
        <input class="<?= e(field_class('localizacao')) ?>" id="localizacao" name="localizacao" value="<?= e($val('localizacao')) ?>" maxlength="40" placeholder="Ex.: A-03">
      </div>
      <?php foreach (['peso_bruto_kg' => 'Peso bruto (kg)', 'peso_liquido_kg' => 'Peso líquido (kg)', 'comprimento_mm' => 'Comprimento (mm)', 'largura_mm' => 'Largura (mm)', 'altura_mm' => 'Altura (mm)'] as $k => $rot): ?>
        <div class="lg:col-span-2">
          <label class="label" for="<?= $k ?>"><?= e($rot) ?></label>
          <input class="<?= e(field_class($k)) ?> input-num" id="<?= $k ?>" name="<?= $k ?>" value="<?= e($val($k, 'qty')) ?>" data-mask="qty"<?= field_aria($k) ?>>
          <?= error_for($k) ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <div><h2 class="card-title">Fornecedores</h2><p class="card-subtitle">O código no fornecedor liga o item da nota de entrada a este cadastro.</p></div>
      <button type="button" class="btn-secondary btn-sm" data-forn-adicionar><?= icon('plus', 'h-4 w-4') ?>Adicionar fornecedor</button>
    </div>
    <div class="overflow-x-auto">
      <table class="table table-compact">
        <thead><tr><th>Fornecedor</th><th class="w-44">Código no fornecedor</th><?php if ($custos): ?><th class="w-36 text-right">Último custo</th><?php endif; ?><th class="w-28 text-right">Prazo (dias)</th><th class="w-12"></th></tr></thead>
        <tbody data-forn-corpo>
          <?php foreach ($linhasForn as $i => $f): ?><?= $fornRow((int) $i, (array) $f) ?><?php endforeach; ?>
        </tbody>
      </table>
      <p class="px-4 py-3 text-sm text-ink-muted" data-forn-vazio<?= $linhasForn ? ' hidden' : '' ?>>Nenhum fornecedor vinculado. Itens fabricados aqui podem ficar sem.</p>
    </div>
    <template data-forn-modelo><?= $fornRow('__i__', []) ?></template>
  </div>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Textos</h2></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-6">
        <label class="label" for="descricao">Descrição complementar</label>
        <textarea class="textarea" id="descricao" name="descricao" rows="3" maxlength="2000" placeholder="Material, tratamento, tolerâncias…"><?= e($val('descricao')) ?></textarea>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="observacoes">Observações internas</label>
        <textarea class="textarea" id="observacoes" name="observacoes" rows="3" maxlength="5000" placeholder="Não sai em documentos."><?= e($val('observacoes')) ?></textarea>
      </div>
    </div>
  </div>

  <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6">
    <a class="btn-ghost" href="<?= e($voltar) ?>">Cancelar</a>
    <?php if ($novo): ?><button type="submit" class="btn-secondary" name="_depois" value="novo">Salvar e cadastrar outro</button><?php endif; ?>
    <button type="submit" class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Salvar</button>
  </div>
</form>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/produtos.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
