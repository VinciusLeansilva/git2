<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Ordens;

$this->layout('layouts/app', ['title' => $title]);
$action = $novo ? url('/producao/ordens') : url('/producao/ordens/' . (int) $o['id']);
$val = static fn (string $k, string $padrao = '') => old($k, (string) ($o[$k] ?? $padrao));
$linhas = old('etapas', $etapas);
$mats = old('materiais', $materiais);
$opcoesRecurso = static function (array $recursos, mixed $sel): string {
    $h = '<option value="">Sem recurso</option>';
    foreach ($recursos as $r) {
        $h .= '<option value="' . (int) $r['id'] . '" data-tipo="' . e($r['tipo']) . '"' . ((string) $sel === (string) $r['id'] ? ' selected' : '') . ($r['indisponivel'] ? ' class="text-ink-faint"' : '') . '>'
            . e($r['codigo'] . ' · ' . $r['nome'] . ($r['indisponivel'] ? ' (' . $r['indisponivel'] . ')' : '')) . '</option>';
    }
    return $h;
};
$linhaEtapa = static function (string $i, array $e) use ($opcoesRecurso, $recursos): string {
    $k = 'etapas[' . $i . ']';
    $erro = static fn (string $c): string => has_error($k . '[' . $c . ']') ? ' is-invalid' : '';
    ob_start(); ?>
    <tr data-etapa-row>
      <td class="w-16 whitespace-nowrap align-top">
        <input type="hidden" name="<?= e($k) ?>[id]" value="<?= e((string) ($e['id'] ?? '')) ?>">
        <div class="flex items-center gap-1">
          <button type="button" class="btn-ghost btn-icon btn-xs" data-etapa-up aria-label="Subir etapa"><?= icon('arrow-up', 'h-3.5 w-3.5') ?></button>
          <button type="button" class="btn-ghost btn-icon btn-xs" data-etapa-down aria-label="Descer etapa"><?= icon('arrow-down', 'h-3.5 w-3.5') ?></button>
        </div>
      </td>
      <td class="min-w-[170px] align-top"><input class="input input-sm<?= $erro('operacao') ?>" name="<?= e($k) ?>[operacao]" value="<?= e((string) ($e['operacao'] ?? '')) ?>" aria-label="Operação" placeholder="Operação"><?= error_for($k . '[operacao]') ?></td>
      <td class="min-w-[200px] align-top"><select class="select input-sm" name="<?= e($k) ?>[recurso_id]" aria-label="Recurso"><?= $opcoesRecurso($recursos, $e['recurso_id'] ?? '') ?></select><?= error_for($k . '[recurso_id]') ?></td>
      <td class="w-24 align-top"><input class="input input-sm tnum text-right<?= $erro('horas') ?>" name="<?= e($k) ?>[horas]" value="<?= e((string) ($e['horas'] ?? '')) ?>" inputmode="decimal" aria-label="Horas previstas" placeholder="0,00"><?= error_for($k . '[horas]') ?></td>
      <td class="w-28 align-top"><input class="input input-sm tnum text-right" name="<?= e($k) ?>[valor_terceiro]" value="<?= e((string) ($e['valor_terceiro'] ?? '')) ?>" inputmode="decimal" aria-label="Valor orçado do terceiro" placeholder="0,00" data-mask="money"></td>
      <td class="w-36 align-top"><input type="date" class="input input-sm<?= $erro('inicio_prog') ?>" name="<?= e($k) ?>[inicio_prog]" value="<?= e((string) ($e['inicio_prog'] ?? '')) ?>" aria-label="Início programado"></td>
      <td class="w-36 align-top"><input type="date" class="input input-sm<?= $erro('fim_prog') ?>" name="<?= e($k) ?>[fim_prog]" value="<?= e((string) ($e['fim_prog'] ?? '')) ?>" aria-label="Término programado"><?= error_for($k . '[fim_prog]') ?></td>
      <td class="w-10 align-top"><button type="button" class="btn-ghost btn-icon btn-xs text-bad" data-etapa-del aria-label="Remover etapa"><?= icon('x', 'h-3.5 w-3.5') ?></button></td>
    </tr>
    <?php return (string) ob_get_clean();
};
$linhaMat = static function (string $i, array $m): string {
    $k = 'materiais[' . $i . ']';
    ob_start(); ?>
    <tr data-mat-row>
      <td class="min-w-[260px]"><input type="hidden" name="<?= e($k) ?>[produto_id]" value="<?= e((string) ($m['produto_id'] ?? '')) ?>" data-mat-id>
        <input class="input input-sm<?= has_error($k . '[produto_id]') ? ' is-invalid' : '' ?>" value="<?= e((string) ($m['rotulo'] ?? '')) ?>" data-mat-busca placeholder="Código ou nome do material" aria-label="Material"><?= error_for($k . '[produto_id]') ?></td>
      <td class="w-32"><input class="input input-sm tnum text-right" name="<?= e($k) ?>[quantidade]" value="<?= e((string) ($m['quantidade'] ?? '')) ?>" inputmode="decimal" data-mask="qty" aria-label="Quantidade" placeholder="0"><?= error_for($k . '[quantidade]') ?></td>
      <td class="w-10"><button type="button" class="btn-ghost btn-icon btn-xs text-bad" data-mat-del aria-label="Remover material"><?= icon('x', 'h-3.5 w-3.5') ?></button></td>
    </tr>
    <?php return (string) ob_get_clean();
};
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => $novo ? 'Escolha o roteiro-modelo para gerar as etapas e ajuste horas, máquinas e materiais.' : 'Cliente e pedido de origem não mudam depois da abertura.',
    'crumbs' => [['Produção'], ['Ordens', '/producao'], [$novo ? 'Nova' : 'OP ' . $o['numero']]],
]) ?>

<?php if ($origem): ?>
  <div class="alert alert-info mb-4" role="status"><?= icon('info', 'h-4 w-4') ?>
    <div>Aberta a partir do <a class="link" href="<?= e(url('/vendas/' . (int) $origem['venda_id'])) ?>">pedido <?= (int) $origem['numero_venda'] ?></a> · <?= e($origem['cliente_nome']) ?> · prazo e valor vêm do pedido<?= can('producao.custos') ? ' (' . e(money($origem['valor'])) . ')' : '' ?>.</div>
  </div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" class="space-y-6" data-once data-dirty-warn novalidate data-ordem-form>
  <?= csrf_field() ?>
  <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $o['versao'] ?>"><?php endif; ?>
  <?php if ($origem): ?><input type="hidden" name="venda_id" value="<?= (int) $origem['venda_id'] ?>"><input type="hidden" name="item_id" value="<?= (int) $origem['item_id'] ?>"><?php endif; ?>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Ordem</h2></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-6">
        <label class="label" for="cliente_nome">Cliente</label>
        <?php if ($novo && !$origem): ?>
          <input type="hidden" name="cliente_id" id="cliente_id" value="<?= e((string) old('cliente_id', '')) ?>">
          <input class="<?= e(field_class('cliente_id')) ?>" id="cliente_nome" value="" data-autocomplete="/api/parceiros?papel=cliente" data-target="#cliente_id" placeholder="Opcional: cliente da encomenda (vazio = produção interna)" autocomplete="off">
          <?= error_for('cliente_id') ?>
        <?php else: ?>
          <input class="input" id="cliente_nome" value="<?= e((string) ($o['cliente_nome'] ?? $origem['cliente_nome'] ?? 'Produção interna')) ?>" readonly>
        <?php endif; ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="descricao">O que será produzido</label>
        <input class="<?= e(field_class('descricao')) ?>" id="descricao" name="descricao" value="<?= e($val('descricao')) ?>" maxlength="200" placeholder="Ex.: Molde de injeção 4 cavidades — tampa 28 mm"<?= field_aria('descricao') ?>>
        <?= error_for('descricao') ?>
      </div>
      <div class="lg:col-span-2">
        <label class="label" for="quantidade">Quantidade</label>
        <input class="<?= e(field_class('quantidade')) ?> tnum" id="quantidade" name="quantidade" value="<?= e(old('quantidade', qty($o['quantidade'] ?? '1'))) ?>" data-mask="qty" inputmode="decimal"<?= field_aria('quantidade') ?>>
        <?= error_for('quantidade') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="prazo_entrega">Prazo de entrega</label>
        <input type="date" class="<?= e(field_class('prazo_entrega')) ?>" id="prazo_entrega" name="prazo_entrega" value="<?= e($val('prazo_entrega')) ?>"<?= field_aria('prazo_entrega') ?>>
        <?= error_for('prazo_entrega') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="prioridade">Prioridade</label>
        <select class="select" id="prioridade" name="prioridade"><?= options(Ordens::PRIORIDADES, $val('prioridade', 'NORMAL')) ?></select>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="responsavel_id">Responsável</label>
        <select class="select" id="responsavel_id" name="responsavel_id"><?= options(array_column($usuarios, 'nome', 'id'), $val('responsavel_id'), 'Sem responsável') ?></select>
      </div>
      <?php if ($novo): ?>
        <div class="lg:col-span-6">
          <label class="label" for="roteiro_id">Roteiro-modelo</label>
          <select class="<?= e(field_class('roteiro_id', 'select')) ?>" id="roteiro_id" name="roteiro_id" data-roteiro><option value="">Montar as etapas manualmente</option>
            <?php foreach ($roteiros as $rt): ?><option value="<?= (int) $rt['id'] ?>"<?= (string) $val('roteiro_id') === (string) $rt['id'] ? ' selected' : '' ?>><?= e($rt['nome'] . ' (' . $rt['etapas'] . ' etapas)') ?></option><?php endforeach; ?>
          </select>
          <p class="help">Ao escolher, as etapas abaixo são preenchidas com máquina e horas sugeridas; você pode editar tudo.</p>
          <?= error_for('roteiro_id') ?>
        </div>
        <?php if (!$origem && can('producao.custos')): ?>
          <div class="lg:col-span-3">
            <label class="label" for="valor_venda">Valor de venda (R$)</label>
            <input class="input tnum" id="valor_venda" name="valor_venda" value="<?= e((string) old('valor_venda', '')) ?>" data-mask="money" inputmode="decimal" placeholder="Opcional">
          </div>
        <?php endif; ?>
      <?php endif; ?>
      <div class="lg:col-span-12">
        <label class="label" for="observacoes">Observações</label>
        <textarea class="textarea" id="observacoes" name="observacoes" rows="2"><?= e($val('observacoes')) ?></textarea>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <div><h2 class="card-title">Roteiro de etapas</h2><p class="card-subtitle">Horas previstas × custo-hora do recurso formam o orçado de horas.<?= $congelado ? ' O orçado já foi fixado na liberação.' : '' ?></p></div>
      <button type="button" class="btn-secondary btn-sm" data-etapa-add><?= icon('plus', 'h-4 w-4') ?>Incluir etapa</button>
    </div>
    <?= error_for('etapas') ?>
    <div class="table-wrap">
      <table class="table table-compact" data-etapas>
        <thead><tr><th><span class="sr-only">Ordem</span></th><th>Operação</th><th>Recurso</th><th class="text-right">Horas</th><th class="text-right">Terceiro (R$)</th><th>Início</th><th>Término</th><th><span class="sr-only">Remover</span></th></tr></thead>
        <tbody data-etapas-body>
          <?php foreach ($linhas as $i => $e): ?><?= $linhaEtapa((string) $i, (array) $e) ?><?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="p-4 text-sm text-ink-muted" data-etapas-vazio<?= $linhas ? ' hidden' : '' ?>>Nenhuma etapa ainda. Escolha um roteiro-modelo ou inclua as etapas manualmente.</p>
  </div>

  <div class="card">
    <div class="card-header">
      <div><h2 class="card-title">Materiais previstos</h2><p class="card-subtitle">Aços, cobre, grafite e ferramentas; o orçado de material usa o custo médio atual.</p></div>
      <button type="button" class="btn-secondary btn-sm" data-mat-add><?= icon('plus', 'h-4 w-4') ?>Incluir material</button>
    </div>
    <div class="table-wrap"><table class="table table-compact"><thead><tr><th>Material</th><th class="text-right">Quantidade</th><th><span class="sr-only">Remover</span></th></tr></thead>
      <tbody data-mat-body><?php foreach ($mats as $i => $m): ?><?= $linhaMat((string) $i, (array) $m) ?><?php endforeach; ?></tbody></table></div>
  </div>

  <div class="flex flex-wrap justify-end gap-2">
    <a class="btn-ghost" href="<?= e(url($novo ? '/producao' : '/producao/ordens/' . (int) $o['id'])) ?>">Cancelar</a>
    <button class="btn-primary"><?= icon('check', 'h-4 w-4') ?><?= $novo ? 'Abrir OP' : 'Salvar alterações' ?></button>
  </div>

  <template id="tpl-etapa"><?= $linhaEtapa('__i__', ['horas' => '']) ?></template>
  <template id="tpl-mat"><?= $linhaMat('__i__', []) ?></template>
</form>
<script type="application/json" id="producao-dados" nonce="<?= e(nonce()) ?>"><?= json_script(['roteiros' => $previa, 'recursos' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'tipo' => $r['tipo']], $recursos)]) ?></script>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/producao.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
