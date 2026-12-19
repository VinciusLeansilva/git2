<?php
/**
 * Campos da emissão (natureza, frete, volumes, informações complementares). Usado na prévia e na reemissão.
 * @var array<string,mixed> $o opções calculadas pela prévia
 * @var array<int,string> $transportadoras
 */
use Erp\Domain\Fiscal\Tabelas;
use Erp\Support\Dec;

// Valor reenviado (formulário com erro) ou o padrão calculado; campo vazio volta ao padrão para não emitir sem natureza.
$val = static function (string $k, mixed $padrao): string {
    $v = (string) old($k, $padrao);
    return $v === '' && in_array($k, ['natureza_operacao', 'modalidade_frete'], true) ? (string) $padrao : $v;
};
?>
<div class="grid gap-4 sm:grid-cols-2">
  <div class="sm:col-span-2">
    <label class="label" for="natureza_operacao">Natureza da operação</label>
    <input class="<?= field_class('natureza_operacao') ?>" id="natureza_operacao" name="natureza_operacao" maxlength="60" required
           value="<?= e($val('natureza_operacao', $o['natureza_operacao'])) ?>" <?= field_aria('natureza_operacao') ?>>
    <?= error_for('natureza_operacao') ?>
    <p class="help">Ex.: Venda de produção do estabelecimento (molde, estampo) · Venda de mercadoria adquirida (componentes) · Industrialização por encomenda.</p>
  </div>
  <div>
    <label class="label" for="modalidade_frete">Frete</label>
    <select class="<?= field_class('modalidade_frete', 'select') ?>" id="modalidade_frete" name="modalidade_frete" <?= field_aria('modalidade_frete') ?>>
      <?= options(Tabelas::MODALIDADE_FRETE, (int) $val('modalidade_frete', $o['modalidade_frete'])) ?>
    </select>
    <?= error_for('modalidade_frete') ?>
  </div>
  <div>
    <label class="label" for="transportadora_id">Transportadora</label>
    <select class="select" id="transportadora_id" name="transportadora_id">
      <?= options($transportadoras, (int) $val('transportadora_id', $o['transportadora_id'] ?? 0), $transportadoras ? 'Sem transportadora (retira ou entrega própria)' : 'Nenhuma transportadora cadastrada') ?>
    </select>
  </div>
  <div class="grid grid-cols-2 gap-3 sm:col-span-2 lg:grid-cols-4">
    <div>
      <label class="label" for="volumes">Volumes</label>
      <input class="<?= field_class('volumes') ?> tnum" id="volumes" name="volumes" inputmode="numeric" value="<?= e($val('volumes', $o['volumes'])) ?>" <?= field_aria('volumes') ?>>
      <?= error_for('volumes') ?>
    </div>
    <div>
      <label class="label" for="especie">Espécie</label>
      <input class="input" id="especie" name="especie" maxlength="60" value="<?= e($val('especie', $o['especie'])) ?>" placeholder="CAIXA, PALETE, ENGRADADO">
    </div>
    <div>
      <label class="label" for="peso_bruto">Peso bruto (kg)</label>
      <input class="<?= field_class('peso_bruto') ?> tnum" id="peso_bruto" name="peso_bruto" inputmode="decimal" value="<?= e($val('peso_bruto', Dec::format((int) $o['peso_bruto'], 3, 0))) ?>" <?= field_aria('peso_bruto') ?>>
      <?= error_for('peso_bruto') ?>
    </div>
    <div>
      <label class="label" for="peso_liquido">Peso líquido (kg)</label>
      <input class="<?= field_class('peso_liquido') ?> tnum" id="peso_liquido" name="peso_liquido" inputmode="decimal" value="<?= e($val('peso_liquido', Dec::format((int) $o['peso_liquido'], 3, 0))) ?>" <?= field_aria('peso_liquido') ?>>
      <?= error_for('peso_liquido') ?>
    </div>
  </div>
  <label class="flex items-start gap-2 sm:col-span-2">
    <input type="checkbox" class="checkbox mt-0.5" name="consumidor_final" value="1" <?= (int) $o['consumidor_final'] ? 'checked' : '' ?>>
    <span class="text-sm">Consumidor final <span class="text-ink-muted">— marque quando o cliente usa a peça/molde e não revende nem industrializa (não contribuinte é sempre consumidor final).</span></span>
  </label>
  <div class="sm:col-span-2">
    <label class="label" for="informacoes_complementares">Informações complementares</label>
    <textarea class="<?= field_class('informacoes_complementares', 'textarea') ?>" id="informacoes_complementares" name="informacoes_complementares" rows="3" maxlength="4800" <?= field_aria('informacoes_complementares') ?>><?= e($val('informacoes_complementares', $o['informacoes_complementares'])) ?></textarea>
    <?= error_for('informacoes_complementares') ?>
    <p class="help">O texto obrigatório do Simples Nacional entra automaticamente. Inclua pedido de compra do cliente, nº do molde/OP, condições de entrega.</p>
  </div>
</div>
