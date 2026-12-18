<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Calendario;
use Erp\Domain\Producao\Recursos;

$this->layout('layouts/app', ['title' => $title]);
$action = $novo ? url('/producao/recursos') : url('/producao/recursos/' . (int) $r['id']);
$val = static fn (string $k, string $padrao = '') => old($k, (string) ($r[$k] ?? $padrao));
$diasSel = (string) old('dias_trabalho_txt', (string) ($r['dias_trabalho'] ?? '12345'));
if (is_array(old('dias_trabalho', null))) {
    $diasSel = implode('', old('dias_trabalho'));
}
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => 'Ligue a máquina ao patrimônio e a um centro de custo produtivo: o custo-hora e a disponibilidade vêm daí.',
    'crumbs' => [['Produção', '/producao'], ['Recursos', '/producao/recursos'], [$novo ? 'Novo' : $r['nome']]],
]) ?>

<form method="post" action="<?= e($action) ?>" class="space-y-6" data-once data-dirty-warn novalidate>
  <?= csrf_field() ?>
  <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $r['versao'] ?>"><?php endif; ?>
  <div class="card">
    <div class="card-header"><h2 class="card-title">Identificação</h2></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-3">
        <label class="label" for="codigo">Código</label>
        <input class="<?= e(field_class('codigo')) ?> font-mono uppercase" id="codigo" name="codigo" value="<?= e($val('codigo')) ?>" maxlength="30" autocomplete="off"<?= field_aria('codigo') ?>>
        <?= error_for('codigo') ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="nome">Nome</label>
        <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e($val('nome')) ?>" maxlength="120" autocomplete="off"<?= field_aria('nome') ?>>
        <?= error_for('nome') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="tipo">Tipo</label>
        <select class="<?= e(field_class('tipo', 'select')) ?>" id="tipo" name="tipo"><?= options(Recursos::TIPOS, $val('tipo', 'MAQUINA')) ?></select>
        <?= error_for('tipo') ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="centro_custo_id">Centro de custo produtivo</label>
        <select class="<?= e(field_class('centro_custo_id', 'select')) ?>" id="centro_custo_id" name="centro_custo_id"<?= field_aria('centro_custo_id') ?>>
          <option value="">Escolha…</option>
          <?php foreach ($centros as $c): ?>
            <option value="<?= (int) $c['id'] ?>"<?= (string) $val('centro_custo_id') === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['codigo'] . ' · ' . $c['nome']) ?></option>
          <?php endforeach; ?>
        </select>
        <?= error_for('centro_custo_id') ?>
      </div>
      <div class="lg:col-span-6" data-show-if="tipo=MAQUINA|POSTO">
        <label class="label" for="bem_id">Máquina no patrimônio <span class="font-normal text-ink-muted">(opcional)</span></label>
        <select class="<?= e(field_class('bem_id', 'select')) ?>" id="bem_id" name="bem_id">
          <option value="">Sem vínculo</option>
          <?php foreach ($bens as $b): ?>
            <option value="<?= (int) $b['id'] ?>"<?= (string) $val('bem_id') === (string) $b['id'] ? ' selected' : '' ?>><?= e($b['codigo'] . ' · ' . $b['nome'] . ($b['status'] === 'EM_MANUTENCAO' ? ' (em manutenção)' : '')) ?></option>
          <?php endforeach; ?>
        </select>
        <p class="help">Se a máquina for para manutenção no patrimônio, o recurso fica indisponível.</p>
        <?= error_for('bem_id') ?>
      </div>
      <div class="lg:col-span-6" data-show-if="tipo=TERCEIRO">
        <label class="label" for="fornecedor_id">Fornecedor habitual</label>
        <select class="<?= e(field_class('fornecedor_id', 'select')) ?>" id="fornecedor_id" name="fornecedor_id">
          <option value="">Escolher na hora de lançar</option>
          <?php foreach ($fornecedores as $fo): ?>
            <option value="<?= (int) $fo['id'] ?>"<?= (string) $val('fornecedor_id') === (string) $fo['id'] ? ' selected' : '' ?>><?= e($fo['nome']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Capacidade e custo</h2></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-3">
        <label class="label" for="capacidade_min_dia">Capacidade por dia (minutos)</label>
        <input class="<?= e(field_class('capacidade_min_dia')) ?> tnum" id="capacidade_min_dia" name="capacidade_min_dia" value="<?= e($val('capacidade_min_dia', '480')) ?>" inputmode="numeric" autocomplete="off"<?= field_aria('capacidade_min_dia') ?>>
        <p class="help">480 = um turno de 8 h.</p>
        <?= error_for('capacidade_min_dia') ?>
      </div>
      <fieldset class="lg:col-span-5">
        <legend class="label">Dias de trabalho</legend>
        <div class="flex flex-wrap gap-x-4 gap-y-2 pt-1.5">
          <?php foreach (Calendario::DIAS as $n => $rot): ?>
            <label class="inline-flex items-center gap-1.5 text-sm"><input type="checkbox" class="checkbox" name="dias_trabalho[]" value="<?= $n ?>"<?= str_contains($diasSel, (string) $n) ? ' checked' : '' ?>><?= e($rot) ?></label>
          <?php endforeach; ?>
        </div>
        <?= error_for('dias_trabalho') ?>
      </fieldset>
      <?php if ($verCustos): ?>
        <div class="lg:col-span-4">
          <label class="label" for="custo_hora">Custo-hora (R$)</label>
          <input class="<?= e(field_class('custo_hora')) ?> tnum" id="custo_hora" name="custo_hora" value="<?= e(old('custo_hora', money_input((string) ($r['custo_hora'] ?? '0')))) ?>" data-mask="money" inputmode="decimal" autocomplete="off"<?= field_aria('custo_hora') ?>>
          <p class="help">Depois de salvar, a ficha mostra a sugestão calculada pelos custos do centro.</p>
          <?= error_for('custo_hora') ?>
        </div>
      <?php endif; ?>
      <div class="lg:col-span-12">
        <label class="label" for="observacoes">Observações</label>
        <textarea class="textarea" id="observacoes" name="observacoes" rows="2"><?= e($val('observacoes')) ?></textarea>
      </div>
    </div>
    <div class="card-footer flex flex-wrap justify-end gap-2">
      <a class="btn-ghost" href="<?= e(url($novo ? '/producao/recursos' : '/producao/recursos/' . (int) $r['id'])) ?>">Cancelar</a>
      <button class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Salvar</button>
    </div>
  </div>
</form>
