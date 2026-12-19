<?php
/**
 * Contas a receber / a pagar.
 * @var \Erp\Core\View $this
 * @var string $title @var string $tipo @var string $rota
 * @var array<string,mixed> $f @var array<string,mixed> $lista @var array<string,int> $contagens
 * @var array<string,int> $totais @var array<string,mixed> $resumo @var array<int,array<string,mixed>> $origens @var array<string,mixed> $opcoes
 */
use Erp\Http\Financeiro\Carteira;
use Erp\Http\Financeiro\Tela;
use Erp\Domain\Titulos;
use Erp\Support\Dec;
use Erp\Support\Status;

$this->layout('layouts/app', ['title' => $title]);
$receber = $tipo === 'RECEBER';
$base = '/financeiro/' . $rota;
$podeBaixar = can('financeiro.baixar');
$acoes = '<a class="btn-secondary" href="' . e(url($base . '/exportar.csv' . qs())) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
if (can('financeiro.lancar')) {
    $acoes .= '<a class="btn-primary" href="' . e(url($base . '/novo')) . '">' . icon('plus', 'h-4 w-4') . ($receber ? 'Nova conta a receber' : 'Nova conta a pagar') . '</a>';
}
$filtrosAtivos = $f['q'] !== '' || $f['parceiro_id'] || $f['de'] !== '' || $f['ate'] !== '' || $f['plano_conta_id'] || $f['centro_custo_id'] || $f['forma_pagamento_id'] || $f['origem'] !== '' || $f['financiamentos'];
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => $receber ? 'O que os clientes devem: parcelas por marco de pedido, notas emitidas e vendas de balcão.' : 'O que a empresa deve: notas de fornecedores, serviços de terceiros, financiamentos e despesas fixas.',
    'actions' => $acoes,
]) ?>

<?php $this->insert('financeiro/titulos/_resumo', ['resumo' => $resumo, 'receber' => $receber, 'base' => $base]) ?>

<div class="card">
  <nav class="tabs px-4" aria-label="Situação">
    <?php foreach (Carteira::SITUACOES as $chave => $rotulo): ?>
      <a class="tab <?= $f['situacao'] === $chave ? 'tab-active' : '' ?>" href="<?= e(url($base . qs(['situacao' => $chave === 'abertos' ? null : $chave, 'page' => null, 'sort' => null]))) ?>" <?= $f['situacao'] === $chave ? 'aria-current="page"' : '' ?>>
        <?= e($rotulo) ?><span class="count"><?= (int) ($contagens[$chave] ?? 0) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <form method="get" class="border-b border-line p-4" role="search" data-autosubmit>
    <?php if ($f['situacao'] !== 'abertos'): ?><input type="hidden" name="situacao" value="<?= e($f['situacao']) ?>"><?php endif; ?>
    <div class="flex flex-wrap items-end gap-3">
      <div class="min-w-[200px] flex-1">
        <label class="label" for="q">Buscar</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Descrição, documento, nota, pedido ou <?= $receber ? 'cliente' : 'fornecedor' ?>">
      </div>
      <div class="w-56">
        <label class="label" for="parceiro_nome"><?= $receber ? 'Cliente' : 'Fornecedor' ?></label>
        <input class="input" id="parceiro_nome" value="<?= e($f['parceiro_nome']) ?>" placeholder="Digite para buscar" autocomplete="off"
               data-autocomplete="<?= e(url('/api/parceiros', ['papel' => $receber ? 'cliente' : 'fornecedor'])) ?>" data-target="#f_parceiro_id">
        <input type="hidden" id="f_parceiro_id" name="parceiro_id" value="<?= $f['parceiro_id'] ?: '' ?>" data-fin-limpa-parceiro>
      </div>
      <div>
        <label class="label" for="data">Período por</label>
        <select class="select" id="data" name="data"><?= options(Carteira::DATAS, $f['data']) ?></select>
      </div>
      <div>
        <label class="label" for="de">De</label>
        <input class="input w-40" type="date" id="de" name="de" value="<?= e($f['de']) ?>">
      </div>
      <div>
        <label class="label" for="ate">Até</label>
        <input class="input w-40" type="date" id="ate" name="ate" value="<?= e($f['ate']) ?>">
      </div>
    </div>
    <details class="mt-3" <?= ($f['plano_conta_id'] || $f['centro_custo_id'] || $f['forma_pagamento_id'] || $f['origem'] !== '') ? 'open' : '' ?>>
      <summary class="cursor-pointer text-sm font-medium text-ink-soft">Mais filtros</summary>
      <div class="mt-3 flex flex-wrap items-end gap-3">
        <div class="min-w-[240px]">
          <label class="label" for="plano_conta_id">Conta do plano</label>
          <select class="select" id="plano_conta_id" name="plano_conta_id">
            <option value="">Todas</option>
            <?php foreach ($opcoes['planos'] as $grupo => $contas): ?>
              <optgroup label="<?= e($grupo) ?>"><?= options($contas, $f['plano_conta_id'] ?: null) ?></optgroup>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="label" for="centro_custo_id">Centro de custo</label>
          <select class="select" id="centro_custo_id" name="centro_custo_id"><?= options($opcoes['centros'], $f['centro_custo_id'] ?: null, 'Todos') ?></select>
        </div>
        <div>
          <label class="label" for="forma_pagamento_id">Forma</label>
          <select class="select" id="forma_pagamento_id" name="forma_pagamento_id"><?= options(array_column($opcoes['formas'], 'nome', 'id'), $f['forma_pagamento_id'] ?: null, 'Todas') ?></select>
        </div>
        <div>
          <label class="label" for="origem">Origem</label>
          <select class="select" id="origem" name="origem"><?= options(Titulos::ORIGENS, $f['origem'] ?: null, 'Todas') ?></select>
        </div>
        <?php if (!$receber): ?>
          <label class="flex items-center gap-2 pb-2 text-sm"><input class="checkbox" type="checkbox" name="financiamentos" value="1" <?= $f['financiamentos'] ? 'checked' : '' ?>> Só financiamentos</label>
        <?php endif; ?>
      </div>
    </details>
    <div class="mt-3 flex gap-2">
      <button class="btn-secondary btn-sm"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
      <?php if ($filtrosAtivos): ?><a class="btn-ghost btn-sm" href="<?= e(url($base . ($f['situacao'] !== 'abertos' ? '?situacao=' . $f['situacao'] : ''))) ?>">Limpar filtros</a><?php endif; ?>
    </div>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', [
        'icon' => $receber ? 'inbox' : 'receipt',
        'title' => $filtrosAtivos ? 'Nenhum título com esses filtros' : match ($f['situacao']) {
            'vencidos' => $receber ? 'Nenhum cliente em atraso' : 'Nenhuma conta atrasada',
            'proximos' => 'Nada vence nos próximos 7 dias',
            'liquidados' => 'Nenhum título liquidado ainda',
            default => $receber ? 'Nada a receber por aqui' : 'Nada a pagar por aqui',
        },
        'text' => $filtrosAtivos ? 'Amplie o período ou limpe os filtros.' : ($receber ? 'Os títulos nascem do faturamento dos pedidos (por marco) ou de um lançamento manual.' : 'Os títulos nascem das notas de fornecedor importadas nas compras ou de um lançamento manual.'),
        'action' => can('financeiro.lancar') && !$filtrosAtivos ? '<a class="btn-primary" href="' . e(url($base . '/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Lançar título</a>' : null,
    ]) ?>
  <?php else: ?>
    <?php if ($podeBaixar): ?>
      <form id="form-lote" method="post" action="<?= e(url($base . '/baixar-lote')) ?>" hidden><?= csrf_field() ?></form>
    <?php endif; ?>
    <div class="table-wrap">
      <table class="table" data-fin-lista>
        <thead>
          <tr>
            <?php if ($podeBaixar): ?><th class="w-8"><input class="checkbox" type="checkbox" data-check-all="ids[]" aria-label="Selecionar todos em aberto desta página"></th><?php endif; ?>
            <?= sort_th('Vencimento', 'vencimento', $lista['sort']) ?>
            <?= sort_th($receber ? 'Cliente' : 'Fornecedor', 'parceiro', $lista['sort']) ?>
            <?= sort_th('Descrição e origem', 'descricao', $lista['sort']) ?>
            <th class="hidden 2xl:table-cell">Conta do plano</th>
            <?= sort_th('Valor', 'valor', $lista['sort'], 'text-right') ?>
            <?= sort_th('Saldo', 'saldo', $lista['sort'], 'text-right') ?>
            <th>Situação</th>
            <?php if ($podeBaixar): ?><th class="w-px"><span class="sr-only">Ações</span></th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r):
            $id = (int) $r['id'];
            $aberto = Tela::aberto($r);
            $saldo = $aberto ? Dec::cents((string) $r['saldo']) : 0;
            [$prazo, $prazoCor] = $aberto ? Tela::prazo($r['data_vencimento']) : ['', ''];
            $o = $origens[$id] ?? null;
            $link = url($base . '/' . $id);
            $financiamento = $r['pc_papel'] === 'emprestimos' || (!$receber && str_contains(mb_strtolower((string) $r['pc_nome']), 'financiamento'));
        ?>
          <tr class="row-link" data-href="<?= e($link) ?>">
            <?php if ($podeBaixar): ?>
              <td data-no-row-link><?php if ($aberto): ?><input class="checkbox" type="checkbox" name="ids[]" value="<?= $id ?>" form="form-lote" data-saldo="<?= $saldo ?>" <?= in_array((string) $id, array_map('strval', (array) old('ids', [])), true) ? 'checked' : '' ?> aria-label="Selecionar título <?= $id ?>"><?php endif; ?></td>
            <?php endif; ?>
            <td class="whitespace-nowrap">
              <div class="tnum"><?= e(d($r['data_vencimento'])) ?></div>
              <?php if ($prazo !== ''): ?><div class="text-xs <?= e($prazoCor) ?>"><?= e($prazo) ?></div><?php endif; ?>
              <?php if (!$aberto && $r['data_pagamento']): ?><div class="text-xs text-ink-muted"><?= $receber ? 'Recebido' : 'Pago' ?> <?= e(d($r['data_pagamento'])) ?></div><?php endif; ?>
            </td>
            <td class="max-w-[220px]">
              <div class="truncate font-medium text-ink"><?= e($r['parceiro'] ?? '—') ?></div>
              <?php if ($r['fantasia']): ?><div class="truncate text-xs text-ink-muted"><?= e($r['fantasia']) ?></div><?php endif; ?>
            </td>
            <td class="min-w-[240px] max-w-[380px]">
              <a class="font-medium text-ink hover:underline" href="<?= e($link) ?>"><?= e($r['descricao']) ?></a>
              <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                <?php if ((int) $r['parcelas'] > 1): ?><span class="badge badge-gray">Parcela <?= (int) $r['parcela'] ?>/<?= (int) $r['parcelas'] ?></span><?php endif; ?>
                <?php if ($r['documento']): ?><span class="font-mono">Doc. <?= e($r['documento']) ?></span><?php endif; ?>
                <?php if ($o): ?>
                  <?php if ($o['url']): ?><a class="link" href="<?= e(url($o['url'])) ?>"><?= e($o['rotulo']) ?></a><?php else: ?><span><?= e($o['rotulo']) ?></span><?php endif; ?>
                  <?php if ($o['nota']): ?>
                    <?php if ($o['nota_url']): ?><a class="badge badge-blue" href="<?= e(url($o['nota_url'])) ?>"><?= e($o['nota']) ?></a><?php else: ?><span class="badge badge-blue"><?= e($o['nota']) ?></span><?php endif; ?>
                  <?php endif; ?>
                <?php endif; ?>
                <?php if ($financiamento): ?><span class="badge badge-yellow">Financiamento</span><?php endif; ?>
                <?= demo_badge($r) ?>
              </div>
            </td>
            <td class="hidden max-w-[220px] truncate text-sm text-ink-soft 2xl:table-cell" title="<?= e($r['pc_codigo'] . ' ' . $r['pc_nome']) ?>"><span class="font-mono text-xs"><?= e($r['pc_codigo']) ?></span> <?= e($r['pc_nome']) ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= e(money($r['valor_total'])) ?></td>
            <td class="whitespace-nowrap text-right tnum font-medium"><?= $aberto ? e(money($saldo)) : '<span class="text-ink-faint">—</span>' ?></td>
            <td><?= badge(Status::titulo($r), Status::TITULO) ?></td>
            <?php if ($podeBaixar): ?>
              <td class="whitespace-nowrap text-right" data-no-row-link>
                <?php if ($aberto): ?>
                  <button type="button" class="btn-secondary btn-xs" data-fin-baixar="<?= json_attr(['id' => $id, 'url' => url($base . '/' . $id . '/baixar'), 'rotulo' => $r['descricao'], 'parceiro' => $r['parceiro'], 'saldo' => $saldo, 'forma' => $r['forma_pagamento_id'], 'conta' => $r['conta_financeira_id']]) ?>"><?= $receber ? 'Receber' : 'Pagar' ?></button>
                <?php endif; ?>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr class="bg-canvas font-medium">
            <td colspan="<?= $podeBaixar ? 4 : 3 ?>" class="text-sm text-ink-soft">
              Total do filtro: <?= e(plural($totais['qtd'], 'título', 'títulos')) ?> · liquidado <?= e(money($totais['liquidado'])) ?>
            </td>
            <td class="hidden 2xl:table-cell"></td>
            <td class="whitespace-nowrap text-right tnum"><?= e(money($totais['valor'])) ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= e(money($totais['saldo'])) ?></td>
            <td colspan="<?= $podeBaixar ? 2 : 1 ?>"></td>
          </tr>
        </tfoot>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>

<?php if ($podeBaixar): ?>
  <div class="fin-lote-bar fixed inset-x-0 bottom-4 z-30 mx-auto flex w-fit items-center gap-4 rounded-lg border border-line bg-ink px-4 py-3 text-sm text-white shadow-lg" data-fin-lote-bar hidden>
    <span><strong data-fin-lote-qtd>0</strong> selecionado(s) · saldo <strong class="tnum" data-fin-lote-total>R$ 0,00</strong></span>
    <button type="button" class="btn-primary btn-sm" data-dialog-open="#dlg-lote"><?= $receber ? 'Receber selecionados' : 'Pagar selecionados' ?></button>
  </div>
  <?php $this->insert('financeiro/titulos/_baixa', ['receber' => $receber, 'opcoes' => $opcoes]) ?>
  <?php $this->insert('financeiro/titulos/_lote', ['receber' => $receber, 'opcoes' => $opcoes]) ?>
<?php endif; ?>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/financeiro.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
