<?php
/**
 * Requisição de material para a OP.
 * @var int $ordemId
 * @var list<array<string,mixed>> $etapas
 */
use Erp\Domain\Producao\Requisicoes;
?>
<form method="post" action="<?= e(url('/producao/ordens/' . $ordemId . '/requisicoes')) ?>" class="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-12" data-once novalidate>
  <?= csrf_field() ?>
  <div class="sm:col-span-2 lg:col-span-5">
    <label class="label" for="req_produto_nome">Material</label>
    <input type="hidden" name="produto_id" id="req_produto_id" value="<?= e((string) old('produto_id', '')) ?>">
    <input class="<?= e(field_class('produto_id')) ?>" id="req_produto_nome" data-autocomplete="/api/producao/materiais" data-target="#req_produto_id" placeholder="Código ou nome (aço, fresa, grafite…)" autocomplete="off"<?= field_aria('produto_id') ?>>
    <?= error_for('produto_id') ?>
  </div>
  <div class="lg:col-span-2">
    <label class="label" for="req_qtd">Quantidade</label>
    <input class="<?= e(field_class('quantidade')) ?> tnum text-right" id="req_qtd" name="quantidade" value="<?= e((string) old('quantidade', '')) ?>" inputmode="decimal" data-mask="qty" placeholder="12,5"<?= field_aria('quantidade') ?>>
    <?= error_for('quantidade') ?>
  </div>
  <div class="lg:col-span-3">
    <label class="label" for="req_etapa">Etapa (centro de custo)</label>
    <select class="select" id="req_etapa" name="etapa_id"><option value="">Etapa em curso</option>
      <?php foreach ($etapas as $e): ?><option value="<?= (int) $e['id'] ?>"><?= e($e['sequencia'] . '. ' . $e['operacao']) ?></option><?php endforeach; ?>
    </select>
  </div>
  <div class="lg:col-span-2">
    <label class="label" for="req_data">Data</label>
    <input type="date" class="<?= e(field_class('data')) ?>" id="req_data" name="data" value="<?= e((string) old('data', date('Y-m-d'))) ?>" max="<?= e(date('Y-m-d')) ?>"<?= field_aria('data') ?>>
    <?= error_for('data') ?>
  </div>
  <div class="lg:col-span-4">
    <label class="label" for="req_class">Classificação</label>
    <select class="select" id="req_class" name="classificacao"><?= options(Requisicoes::CLASSES, null, 'Sugerida pela categoria') ?></select>
  </div>
  <div class="lg:col-span-5">
    <label class="label" for="req_obs">Observação</label>
    <input class="input" id="req_obs" name="observacao" maxlength="255" placeholder="Opcional">
  </div>
  <div class="flex items-end lg:col-span-3">
    <button class="btn-primary w-full"><?= icon('box', 'h-4 w-4') ?>Requisitar material</button>
  </div>
</form>
