<?php
/** @var \Erp\Core\View $this */
use Erp\Core\Validator;
use Erp\Domain\Parceiros;

$this->layout('layouts/app', ['title' => $title]);
$novo = empty($p['id']);
$action = $novo ? url('/cadastros/' . $visao) : url('/cadastros/parceiros/' . (int) $p['id']);
$voltar = $novo ? url('/cadastros/' . $visao) : url('/cadastros/parceiros/' . (int) $p['id']);
$tipo = (string) old('tipo_pessoa', $p['tipo_pessoa'] ?? 'J');
$val = static fn (string $k, string $fmt = '') => old($k, match ($fmt) {
    'doc' => doc_fmt($p[$k] ?? null),
    'phone' => phone_fmt($p[$k] ?? null),
    'cep' => cep_fmt($p[$k] ?? null),
    'money' => money_input($p[$k] ?? null),
    default => (string) ($p[$k] ?? ''),
});
$origens = array_combine(Parceiros::ORIGENS, Parceiros::ORIGENS);
if (!empty($p['origem']) && !isset($origens[$p['origem']])) {
    $origens[$p['origem']] = $p['origem'];
}
?>
<?php $this->insert('components/page-header', [
    'title' => $novo ? 'Novo ' . $v['um'] : 'Editar cadastro',
    'desc' => $novo ? 'Com o CNPJ, os dados da Receita Federal são preenchidos automaticamente.' : $p['nome'],
    'crumbs' => [[$v['titulo'], '/cadastros/' . $visao], [$novo ? 'Novo' : $p['nome']]],
]) ?>

<form method="post" action="<?= e($action) ?>" class="space-y-6" data-once data-dirty-warn novalidate>
  <?= csrf_field() ?>
  <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $p['versao'] ?>"><?php endif; ?>

  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Identificação</h2>
        <p class="card-subtitle">O mesmo cadastro pode ser cliente, fornecedor e transportadora ao mesmo tempo.</p>
      </div>
    </div>
    <div class="card-body form-grid">
      <div class="lg:col-span-5">
        <span class="label" id="lbl-tipo">Tipo de pessoa</span>
        <div class="segmented" role="radiogroup" aria-labelledby="lbl-tipo">
          <?php foreach (Parceiros::TIPOS_PESSOA as $k => $rot): ?>
            <label><input type="radio" class="sr-only" name="tipo_pessoa" value="<?= e($k) ?>"<?= $tipo === $k ? ' checked' : '' ?>><?= e($rot) ?></label>
          <?php endforeach; ?>
        </div>
      </div>
      <fieldset class="lg:col-span-7">
        <legend class="label">Papéis</legend>
        <div class="flex flex-wrap gap-x-6 gap-y-2 pt-1.5">
          <?php foreach (Parceiros::PAPEIS as $k => $rot): ?>
            <label class="inline-flex items-center gap-2 text-sm">
              <input type="checkbox" class="checkbox" name="<?= e($k) ?>" value="1"<?= old_checked($k, !empty($p[$k])) ? ' checked' : '' ?>>
              <?= e($rot) ?>
            </label>
          <?php endforeach; ?>
        </div>
        <?= error_for('cliente') ?>
      </fieldset>

      <div class="lg:col-span-4" data-show-if="tipo_pessoa=J|F">
        <label class="label" for="documento">
          <span data-show-if="tipo_pessoa=J">CNPJ</span><span data-show-if="tipo_pessoa=F">CPF</span>
        </label>
        <div class="flex gap-2">
          <input class="<?= e(field_class('documento')) ?> font-mono" id="documento" name="documento" value="<?= e($val('documento', 'doc')) ?>" data-mask="doc" inputmode="numeric" autocomplete="off"<?= field_aria('documento') ?>>
          <span data-show-if="tipo_pessoa=J">
            <button type="button" class="btn-secondary whitespace-nowrap" data-cnpj-lookup="#documento" data-tip="Busca razão social, endereço e contato na Receita Federal"><?= icon('search', 'h-4 w-4') ?>Consultar</button>
          </span>
        </div>
        <?= error_for('documento') ?>
      </div>
      <div class="lg:col-span-8">
        <label class="label" for="nome">
          <span data-show-if="tipo_pessoa=J">Razão social</span><span data-show-if="tipo_pessoa=F|E">Nome completo</span> <span class="text-bad">*</span>
        </label>
        <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e($val('nome')) ?>" maxlength="160" required<?= field_aria('nome') ?>>
        <?= error_for('nome') ?>
      </div>
      <div class="lg:col-span-6" data-show-if="tipo_pessoa=J|E">
        <label class="label" for="fantasia">Nome fantasia</label>
        <input class="<?= e(field_class('fantasia')) ?>" id="fantasia" name="fantasia" value="<?= e($val('fantasia')) ?>" maxlength="120">
      </div>
      <div class="lg:col-span-3" data-show-if="tipo_pessoa=F">
        <label class="label" for="nascimento">Nascimento</label>
        <input type="date" class="<?= e(field_class('nascimento')) ?>" id="nascimento" name="nascimento" value="<?= e($val('nascimento')) ?>" max="<?= e(date('Y-m-d')) ?>"<?= field_aria('nascimento') ?>>
        <?= error_for('nascimento') ?>
      </div>
      <div class="lg:col-span-3" data-show-if="tipo_pessoa=J|F">
        <label class="label" for="ie_indicador">Situação no ICMS</label>
        <select class="select" id="ie_indicador" name="ie_indicador">
          <?= options(Parceiros::IE_INDICADOR, old('ie_indicador', (string) ($p['ie_indicador'] ?? 9))) ?>
        </select>
        <p class="help" data-show-if="tipo_pessoa=F">Pessoa física sai na NF-e como não contribuinte.</p>
      </div>
      <div class="lg:col-span-3" data-show-if="tipo_pessoa=J|F">
        <label class="label" for="ie">Inscrição estadual</label>
        <input class="<?= e(field_class('ie')) ?> font-mono" id="ie" name="ie" value="<?= e($val('ie')) ?>" maxlength="20" autocomplete="off"<?= field_aria('ie') ?>>
        <p class="help">Só números. Isento: escreva ISENTO.</p>
        <?= error_for('ie') ?>
      </div>
      <div class="lg:col-span-3" data-show-if="tipo_pessoa=J">
        <label class="label" for="im">Inscrição municipal</label>
        <input class="input font-mono" id="im" name="im" value="<?= e($val('im')) ?>" maxlength="20" autocomplete="off">
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Contato</h2></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-4">
        <label class="label" for="celular">Celular / WhatsApp</label>
        <input class="<?= e(field_class('celular')) ?>" id="celular" name="celular" value="<?= e($val('celular', 'phone')) ?>" data-mask="phone" inputmode="tel" autocomplete="off"<?= field_aria('celular') ?>>
        <?= error_for('celular') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="telefone">Telefone fixo</label>
        <input class="<?= e(field_class('telefone')) ?>" id="telefone" name="telefone" value="<?= e($val('telefone', 'phone')) ?>" data-mask="phone" inputmode="tel" autocomplete="off"<?= field_aria('telefone') ?>>
        <?= error_for('telefone') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="email">E-mail</label>
        <input type="email" class="<?= e(field_class('email')) ?>" id="email" name="email" value="<?= e($val('email')) ?>" maxlength="190" autocomplete="off"<?= field_aria('email') ?>>
        <?= error_for('email') ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="email_nfe">E-mail para envio da NF-e</label>
        <input type="email" class="<?= e(field_class('email_nfe')) ?>" id="email_nfe" name="email_nfe" value="<?= e($val('email_nfe')) ?>" maxlength="190" autocomplete="off"<?= field_aria('email_nfe') ?>>
        <p class="help">Se ficar em branco, a nota vai para o e-mail principal.</p>
        <?= error_for('email_nfe') ?>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Endereço</h2></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-3">
        <label class="label" for="cep">CEP</label>
        <input class="<?= e(field_class('cep')) ?>" id="cep" name="cep" value="<?= e($val('cep', 'cep')) ?>" data-mask="cep" data-cep-lookup inputmode="numeric" autocomplete="off"<?= field_aria('cep') ?>>
        <p class="help">O CEP preenche endereço e código IBGE. Cliente precisa do endereço completo para a NF-e.</p>
        <?= error_for('cep') ?>
      </div>
      <div class="lg:col-span-7">
        <label class="label" for="logradouro">Logradouro</label>
        <input class="<?= e(field_class('logradouro')) ?>" id="logradouro" name="logradouro" value="<?= e($val('logradouro')) ?>" maxlength="160">
        <?= error_for('logradouro') ?>
      </div>
      <div class="lg:col-span-2">
        <label class="label" for="numero">Número</label>
        <input class="<?= e(field_class('numero')) ?>" id="numero" name="numero" value="<?= e($val('numero')) ?>" maxlength="20">
        <?= error_for('numero') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="complemento">Complemento</label>
        <input class="input" id="complemento" name="complemento" value="<?= e($val('complemento')) ?>" maxlength="80">
      </div>
      <div class="lg:col-span-2">
        <label class="label" for="bairro">Bairro</label>
        <input class="<?= e(field_class('bairro')) ?>" id="bairro" name="bairro" value="<?= e($val('bairro')) ?>" maxlength="80">
        <?= error_for('bairro') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="cidade">Cidade</label>
        <input class="<?= e(field_class('cidade')) ?>" id="cidade" name="cidade" value="<?= e($val('cidade')) ?>" maxlength="80"<?= field_aria('cidade') ?>>
        <?= error_for('cidade') ?>
      </div>
      <div class="lg:col-span-2">
        <label class="label" for="codigo_municipio">Código IBGE</label>
        <input class="<?= e(field_class('codigo_municipio')) ?> font-mono" id="codigo_municipio" name="codigo_municipio" value="<?= e($val('codigo_municipio')) ?>" inputmode="numeric" maxlength="7" autocomplete="off"<?= field_aria('codigo_municipio') ?>>
        <?= error_for('codigo_municipio') ?>
      </div>
      <div class="lg:col-span-2">
        <label class="label" for="uf">UF</label>
        <select class="<?= e(field_class('uf', 'select')) ?>" id="uf" name="uf"<?= field_aria('uf') ?>>
          <?= options(array_combine(Validator::UFS, Validator::UFS), $val('uf'), '—') ?>
        </select>
        <?= error_for('uf') ?>
      </div>
    </div>
  </div>

  <div class="card" data-show-if="cliente">
    <div class="card-header">
      <div>
        <h2 class="card-title">Condições comerciais</h2>
        <p class="card-subtitle">Usadas como padrão nas vendas para este cliente.</p>
      </div>
    </div>
    <div class="card-body form-grid">
      <div class="lg:col-span-4">
        <label class="label" for="vendedor_id">Vendedor responsável</label>
        <select class="<?= e(field_class('vendedor_id', 'select')) ?>" id="vendedor_id" name="vendedor_id">
          <?= options(array_column($vendedores, 'nome', 'id'), $val('vendedor_id'), 'Nenhum') ?>
        </select>
        <?= error_for('vendedor_id') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="tabela_preco_id">Tabela de preço</label>
        <select class="<?= e(field_class('tabela_preco_id', 'select')) ?>" id="tabela_preco_id" name="tabela_preco_id">
          <?= options(array_column($tabelas, 'nome', 'id'), $val('tabela_preco_id'), 'Preço de venda padrão') ?>
        </select>
        <?= error_for('tabela_preco_id') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="forma_pagamento_id">Forma de pagamento preferida</label>
        <select class="<?= e(field_class('forma_pagamento_id', 'select')) ?>" id="forma_pagamento_id" name="forma_pagamento_id">
          <?= options(array_column($formas, 'nome', 'id'), $val('forma_pagamento_id'), 'Nenhuma') ?>
        </select>
        <?= error_for('forma_pagamento_id') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="limite_credito">Limite de crédito</label>
        <div class="input-group">
          <span class="input-addon">R$</span>
          <input class="<?= e(field_class('limite_credito')) ?> input-num" id="limite_credito" name="limite_credito" value="<?= e($val('limite_credito', 'money')) ?>" data-mask="money" inputmode="decimal" autocomplete="off"<?= field_aria('limite_credito') ?>>
        </div>
        <p class="help">Vale para boleto, crediário e cheque. Vazio = sem limite.</p>
        <?= error_for('limite_credito') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="prazo_padrao_dias">Prazo padrão</label>
        <div class="input-group">
          <input class="<?= e(field_class('prazo_padrao_dias')) ?> input-num" id="prazo_padrao_dias" name="prazo_padrao_dias" value="<?= e($val('prazo_padrao_dias')) ?>" inputmode="numeric" maxlength="3" autocomplete="off"<?= field_aria('prazo_padrao_dias') ?>>
          <span class="input-addon">dias</span>
        </div>
        <?= error_for('prazo_padrao_dias') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="origem">Como nos conheceu</label>
        <select class="select" id="origem" name="origem"><?= options($origens, $val('origem'), '—') ?></select>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="tags">Etiquetas</label>
        <input class="input" id="tags" name="tags" value="<?= e($val('tags')) ?>" maxlength="255" placeholder="Ex.: atacado, obra, VIP">
        <p class="help">Separe por vírgula.</p>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Observações</h2></div>
    <div class="card-body">
      <label class="sr-only" for="observacoes">Observações</label>
      <textarea class="textarea" id="observacoes" name="observacoes" rows="4" maxlength="5000" placeholder="Informações internas: referências, horários de entrega, preferências…"><?= e($val('observacoes')) ?></textarea>
    </div>
  </div>

  <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6">
    <a class="btn-ghost" href="<?= e($voltar) ?>">Cancelar</a>
    <?php if ($novo): ?>
      <button type="submit" class="btn-secondary" name="_depois" value="novo">Salvar e cadastrar outro</button>
    <?php endif; ?>
    <button type="submit" class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Salvar</button>
  </div>
</form>
