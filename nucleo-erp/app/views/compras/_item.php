<?php
/**
 * Linha de item do pedido de compra.
 * @var int|string $i posição (ou "__i__" no modelo usado pelo JS)
 * @var array<string,mixed>|null $p produto (PedidoForm::produtos + custos) ou null no modelo
 * @var array<string,string> $v valores dos campos
 */
$k = (string) $i;
$err = static fn (string $campo): string => is_int($i) ? error_for("itens.$i.$campo") : '';
$cls = static fn (string $campo, string $base): string => is_int($i) ? field_class("itens.$i.$campo", $base) : $base;
$aria = static fn (string $campo): string => is_int($i) ? field_aria("itens.$i.$campo") : '';
$un = $p['unidade'] ?? '';
?>
<tr data-item<?= $p ? ' data-produto="' . json_attr($p) . '"' : '' ?>>
  <td class="pt-3 align-top text-xs text-ink-muted tnum" data-n><?= is_int($i) ? $i + 1 : '' ?></td>
  <td class="min-w-[230px] max-w-[320px] align-top">
    <input type="hidden" name="itens[<?= e($k) ?>][produto_id]" value="<?= e($v['produto_id'] ?? '') ?>" data-f="produto_id">
    <div class="font-medium text-ink" data-nome><?= e($p['nome'] ?? 'Produto não encontrado') ?></div>
    <div class="text-xs text-ink-muted" data-info>
      <?php if ($p): ?><span class="font-mono"><?= e($p['codigo']) ?></span> · <?= e($un) ?><?= $p['controla_estoque'] ? ' · estoque ' . e(qty($p['estoque'])) . ($p['minimo'] > 0 ? ' · mín. ' . e(qty($p['minimo'])) : '') : ($p['tipo'] === 'SERVICO' ? ' · serviço' : ' · sem controle de estoque') ?><?php endif; ?>
    </div>
    <div class="text-xs text-ink-muted" data-dicas></div>
    <?= $err('produto_id') ?>
  </td>
  <td class="min-w-[210px] align-top">
    <label class="sr-only" for="it-desc-<?= e($k) ?>">Descrição ou medidas</label>
    <input class="<?= e($cls('descricao', 'input input-sm')) ?>" id="it-desc-<?= e($k) ?>" name="itens[<?= e($k) ?>][descricao]" value="<?= e($v['descricao'] ?? '') ?>" maxlength="160" placeholder="Medidas/especificação (ex.: bloco 400×300×120)" data-f="descricao">
    <label class="sr-only" for="it-cf-<?= e($k) ?>">Código no fornecedor</label>
    <input class="input input-sm mt-1 font-mono text-xs" id="it-cf-<?= e($k) ?>" name="itens[<?= e($k) ?>][codigo_fornecedor]" value="<?= e($v['codigo_fornecedor'] ?? '') ?>" maxlength="60" placeholder="Código no fornecedor" data-f="codigo_fornecedor">
    <p class="help hidden" data-peso></p>
  </td>
  <td class="align-top">
    <label class="sr-only" for="it-qtd-<?= e($k) ?>">Quantidade</label>
    <div class="input-group w-36">
      <input class="<?= e($cls('quantidade', 'input input-sm input-num')) ?>" id="it-qtd-<?= e($k) ?>" name="itens[<?= e($k) ?>][quantidade]" value="<?= e($v['quantidade'] ?? '') ?>" data-mask="qty" inputmode="decimal" autocomplete="off" data-f="quantidade"<?= $aria('quantidade') ?>>
      <span class="input-addon px-2 text-xs" data-un><?= e($un ?: 'UN') ?></span>
    </div>
    <?= $err('quantidade') ?>
  </td>
  <td class="align-top">
    <label class="sr-only" for="it-custo-<?= e($k) ?>">Custo unitário</label>
    <input class="<?= e($cls('custo_unitario', 'input input-sm input-num w-32')) ?>" id="it-custo-<?= e($k) ?>" name="itens[<?= e($k) ?>][custo_unitario]" value="<?= e($v['custo_unitario'] ?? '') ?>" data-mask="cost" inputmode="decimal" autocomplete="off" data-f="custo_unitario"<?= $aria('custo_unitario') ?>>
    <?= $err('custo_unitario') ?>
  </td>
  <?php foreach (['desconto' => 'Desconto', 'ipi' => 'IPI', 'icms_st' => 'ICMS-ST'] as $campo => $rotulo): ?>
    <td class="align-top">
      <label class="sr-only" for="it-<?= e($campo) ?>-<?= e($k) ?>"><?= e($rotulo) ?></label>
      <input class="<?= e($cls($campo, 'input input-sm input-num w-24')) ?>" id="it-<?= e($campo) ?>-<?= e($k) ?>" name="itens[<?= e($k) ?>][<?= e($campo) ?>]" value="<?= e($v[$campo] ?? '') ?>" data-mask="money" inputmode="decimal" autocomplete="off" placeholder="0,00" data-f="<?= e($campo) ?>"<?= $aria($campo) ?>>
      <?= $err($campo) ?>
    </td>
  <?php endforeach; ?>
  <td class="whitespace-nowrap pt-3 text-right align-top tnum">
    <span class="font-medium text-ink" data-total>—</span>
    <div class="text-[11px] text-ink-muted" data-entrada></div>
  </td>
  <td class="pt-2 align-top">
    <button type="button" class="btn-icon btn-sm" data-remover aria-label="Remover item"><?= icon('trash', 'h-4 w-4') ?></button>
  </td>
</tr>
