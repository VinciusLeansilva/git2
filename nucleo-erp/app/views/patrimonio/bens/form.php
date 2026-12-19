<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Patrimonio;

$this->layout('layouts/app', ['title' => $title]);
$novo = empty($b['id']);
$id = (int) ($b['id'] ?? 0);
$action = $novo ? url('/patrimonio/bens') : url('/patrimonio/bens/' . $id);
$voltar = $novo ? url('/patrimonio') : url('/patrimonio/bens/' . $id);
$val = static fn (string $k, string $fmt = '') => old($k, match ($fmt) {
    'money' => isset($b[$k]) && $b[$k] !== null ? money_input($b[$k]) : '',
    default => (string) ($b[$k] ?? ''),
});
$centros = array_column(array_map(static fn (array $c): array => ['id' => $c['id'], 'r' => $c['codigo'] . ' ' . $c['nome']], $centros), 'r', 'id');
?>
<?php $this->insert('components/page-header', [
    'title' => $novo ? 'Novo bem' : 'Editar ' . $b['codigo'],
    'desc' => $novo ? 'Máquina, ferramenta, dispositivo ou instrumento. Com vida útil e residual, a depreciação mensal é calculada sozinha.' : $b['nome'],
    'crumbs' => [['Patrimônio', '/patrimonio'], ...($novo ? [['Novo bem']] : [[$b['codigo'], '/patrimonio/bens/' . $id], ['Editar']])],
]) ?>

<form method="post" action="<?= e($action) ?>" class="space-y-6" data-once data-dirty-warn novalidate>
  <?= csrf_field() ?>
  <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $b['versao'] ?>"><?php endif; ?>

  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Identificação</h2><p class="card-subtitle">O código é o da plaqueta/etiqueta patrimonial.</p></div></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-3">
        <label class="label" for="codigo">Código patrimonial</label>
        <input class="<?= e(field_class('codigo')) ?> font-mono uppercase" id="codigo" name="codigo" value="<?= e($val('codigo')) ?>" maxlength="40" placeholder="<?= e($sugestaoCodigo) ?>" autocomplete="off"<?= field_aria('codigo') ?>>
        <p class="help">Em branco = <?= e($sugestaoCodigo) ?> (próximo livre).</p>
        <?= error_for('codigo') ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="nome">Descrição do bem <span class="text-bad">*</span></label>
        <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e($val('nome')) ?>" maxlength="160" placeholder="Ex.: Micrômetro externo 25–50 mm"<?= $novo ? ' autofocus' : '' ?><?= field_aria('nome') ?>>
        <?= error_for('nome') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="categoria">Categoria <span class="text-bad">*</span></label>
        <select class="<?= e(field_class('categoria', 'select')) ?>" id="categoria" name="categoria"<?= field_aria('categoria') ?>><?= options(Patrimonio::CATEGORIAS, $val('categoria')) ?></select>
        <?= error_for('categoria') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="marca">Marca</label>
        <input class="input" id="marca" name="marca" value="<?= e($val('marca')) ?>" maxlength="60" placeholder="Ex.: Mitutoyo, Romi, Charmilles">
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="modelo">Modelo</label>
        <input class="input" id="modelo" name="modelo" value="<?= e($val('modelo')) ?>" maxlength="60">
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="numero_serie">Nº de série</label>
        <input class="input font-mono" id="numero_serie" name="numero_serie" value="<?= e($val('numero_serie')) ?>" maxlength="80" autocomplete="off">
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="condicao">Condição</label>
        <select class="<?= e(field_class('condicao', 'select')) ?>" id="condicao" name="condicao"><?= options(Patrimonio::CONDICOES, $val('condicao')) ?></select>
        <?= error_for('condicao') ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="localizacao">Localização</label>
        <input class="input" id="localizacao" name="localizacao" value="<?= e($val('localizacao')) ?>" maxlength="80" list="locais" placeholder="Ex.: Sala de metrologia, Usinagem — célula 1">
        <datalist id="locais"><?php foreach ($locais as $l): ?><option value="<?= e($l) ?>"></option><?php endforeach; ?></datalist>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="centro_custo_id">Centro de custo</label>
        <select class="<?= e(field_class('centro_custo_id', 'select')) ?>" id="centro_custo_id" name="centro_custo_id"<?= field_aria('centro_custo_id') ?>><?= options($centros, $val('centro_custo_id'), 'Sem centro (depreciação sem rateio)') ?></select>
        <p class="help">A depreciação mensal vai para este centro no DRE.</p>
        <?= error_for('centro_custo_id') ?>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Aquisição e depreciação</h2>
      <p class="card-subtitle">Depreciação linear: (custo − residual) ÷ vida útil, lançada todo mês no centro de custo do bem.</p></div></div>
    <div class="card-body form-grid">
      <?php if ($depreciado): ?>
        <div class="alert alert-info lg:col-span-12"><?= icon('info', 'h-4 w-4 shrink-0') ?>Este bem já tem depreciação lançada: custo e data de aquisição ficaram travados. Vida útil e residual valem daqui para a frente.</div>
      <?php endif; ?>
      <div class="lg:col-span-6">
        <label class="label" for="fornecedor-busca">Fornecedor</label>
        <input class="<?= e(field_class('fornecedor_id')) ?>" id="fornecedor-busca" name="fornecedor_busca" value="<?= e(old('fornecedor_busca', (string) ($b['fornecedor_nome'] ?? ''))) ?>" placeholder="Nome ou CNPJ do fornecedor"
          data-autocomplete="/api/parceiros?papel=fornecedor" data-target="#fornecedor_id" data-min-chars="2" autocomplete="off"<?= field_aria('fornecedor_id') ?>>
        <input type="hidden" id="fornecedor_id" name="fornecedor_id" value="<?= e($val('fornecedor_id')) ?>">
        <?= error_for('fornecedor_id') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="data_aquisicao">Data de aquisição</label>
        <input type="date" class="<?= e(field_class('data_aquisicao')) ?>" id="data_aquisicao" name="data_aquisicao" value="<?= e($val('data_aquisicao')) ?>" max="<?= e(date('Y-m-d')) ?>"<?= $depreciado ? ' readonly' : '' ?><?= field_aria('data_aquisicao') ?>>
        <?= error_for('data_aquisicao') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="valor_aquisicao">Valor de aquisição</label>
        <div class="input-group"><span class="input-addon">R$</span>
          <input class="<?= e(field_class('valor_aquisicao')) ?> input-num" id="valor_aquisicao" name="valor_aquisicao" value="<?= e($val('valor_aquisicao', 'money')) ?>" data-mask="money" inputmode="decimal" autocomplete="off"<?= $depreciado ? ' readonly' : '' ?><?= field_aria('valor_aquisicao') ?>></div>
        <?= error_for('valor_aquisicao') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="valor_residual">Valor residual</label>
        <div class="input-group"><span class="input-addon">R$</span>
          <input class="<?= e(field_class('valor_residual')) ?> input-num" id="valor_residual" name="valor_residual" value="<?= e($val('valor_residual', 'money')) ?>" data-mask="money" inputmode="decimal" autocomplete="off"<?= field_aria('valor_residual') ?>></div>
        <p class="help">Quanto deve valer no fim da vida útil (revenda/sucata).</p>
        <?= error_for('valor_residual') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="vida_util_meses">Vida útil</label>
        <div class="input-group">
          <input class="<?= e(field_class('vida_util_meses')) ?> input-num" id="vida_util_meses" name="vida_util_meses" value="<?= e($val('vida_util_meses')) ?>" inputmode="numeric" maxlength="3" autocomplete="off"<?= field_aria('vida_util_meses') ?>>
          <span class="input-addon">meses</span>
        </div>
        <p class="help">Máquinas 120, instrumentos 60, informática 48. Zero = não deprecia.</p>
        <?= error_for('vida_util_meses') ?>
      </div>
      <div class="lg:col-span-6">
        <span class="label">Quota mensal estimada</span>
        <p class="rounded-lg border border-line bg-canvas px-3 py-2 text-sm tnum" data-quota-previa aria-live="polite">Informe valor, residual e vida útil.</p>
      </div>
      <div class="lg:col-span-12">
        <label class="label" for="observacoes">Observações</label>
        <textarea class="textarea" id="observacoes" name="observacoes" rows="3" maxlength="5000" placeholder="Acessórios, garantia, manual, cuidados de uso…"><?= e($val('observacoes')) ?></textarea>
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
<script src="<?= e(asset('js/patrimonio.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
