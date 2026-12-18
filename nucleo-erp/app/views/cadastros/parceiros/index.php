<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$ehFornecedor = $v['papel'] !== 'cliente';
$acoes = '<a class="btn-secondary" href="' . e(url('/cadastros/' . $visao . '/exportar.csv' . qs())) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
if ($podeEditar) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/cadastros/' . $visao . '/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Novo ' . e($v['um']) . '</a>';
}
$filtros = $ehFornecedor
    ? ['' => 'Todos', 'vencidos' => 'Com títulos vencidos', 'demo' => 'Demonstração']
    : ['' => 'Todos', 'vencidos' => 'Com títulos vencidos', 'sem_compra_90' => 'Sem comprar há 90 dias', 'demo' => 'Demonstração'];
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => sprintf('%s ativos de %s cadastrados.', number_format((int) ($totais['ativos'] ?? 0), 0, ',', '.'), number_format((int) ($totais['total'] ?? 0), 0, ',', '.')),
    'actions' => $acoes,
]) ?>

<div class="card">
  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit>
    <div class="min-w-[220px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Nome, fantasia, CPF/CNPJ, telefone, e-mail ou cidade" autofocus>
    </div>
    <div>
      <label class="label" for="situacao">Situação</label>
      <select class="select" id="situacao" name="situacao" >
        <?= options(['ativos' => 'Ativos', 'inativos' => 'Inativos', 'todos' => 'Todos'], $f['situacao']) ?>
      </select>
    </div>
    <?php if ($ufs): ?>
      <div>
        <label class="label" for="uf">UF</label>
        <select class="select" id="uf" name="uf">
          <?= options(array_combine($ufs, $ufs), $f['uf'], 'Todas') ?>
        </select>
      </div>
    <?php endif; ?>
    <div>
      <label class="label" for="filtro">Filtro</label>
      <select class="select" id="filtro" name="filtro"><?= options($filtros, $f['filtro']) ?></select>
    </div>
    <button class="btn-secondary"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
    <?php if ($f['q'] !== '' || $f['uf'] !== '' || $f['filtro'] !== '' || $f['situacao'] !== 'ativos'): ?>
      <a class="btn-ghost" href="<?= e(url('/cadastros/' . $visao)) ?>">Limpar</a>
    <?php endif; ?>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', [
        'icon' => $v['icone'],
        'title' => $f['q'] !== '' ? 'Nada encontrado para "' . $f['q'] . '"' : 'Nenhum ' . $v['um'] . ' por aqui',
        'text' => $f['q'] !== '' ? 'Confira a grafia ou busque pelo CPF/CNPJ ou telefone.' : 'Cadastre o primeiro ' . $v['um'] . ' para começar.',
    ]) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <?= sort_th('Nome', 'nome', $lista['sort']) ?>
            <th>CPF/CNPJ</th>
            <?= sort_th('Cidade', 'cidade', $lista['sort']) ?>
            <th>Contato</th>
            <?php if (!$ehFornecedor): ?><?= sort_th('A receber', 'aberto', $lista['sort'], 'text-right') ?><?php endif; ?>
            <?= sort_th($ehFornecedor ? 'Última compra' : 'Última venda', 'ultima', $lista['sort']) ?>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <tr class="row-link" data-href="<?= e(url('/cadastros/parceiros/' . (int) $r['id'])) ?>">
            <td class="max-w-[340px]">
              <a class="font-medium text-ink hover:underline" href="<?= e(url('/cadastros/parceiros/' . (int) $r['id'])) ?>"><?= e($r['nome']) ?></a>
              <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                <?php if ($r['fantasia']): ?><span class="truncate"><?= e($r['fantasia']) ?></span><?php endif; ?>
                <?= demo_badge($r) ?>
                <?php if (!(int) $r['ativo']): ?><span class="badge badge-gray">Inativo</span><?php endif; ?>
              </div>
            </td>
            <td class="whitespace-nowrap font-mono text-xs"><?= e(doc_fmt($r['documento'])) ?: '<span class="text-ink-faint">—</span>' ?></td>
            <td class="whitespace-nowrap"><?= e(trim(($r['cidade'] ?? '') . ($r['uf'] ? '/' . $r['uf'] : ''), '/')) ?: '<span class="text-ink-faint">—</span>' ?></td>
            <td class="whitespace-nowrap text-sm">
              <?php $tel = $r['celular'] ?: $r['telefone']; ?>
              <?php if ($tel): ?>
                <a class="link" href="<?= e(whatsapp_link((string) $tel)) ?>" target="_blank" rel="noopener" title="Abrir conversa no WhatsApp"><?= e(phone_fmt($tel)) ?></a>
              <?php elseif ($r['email']): ?>
                <a class="link" href="mailto:<?= e($r['email']) ?>"><?= e($r['email']) ?></a>
              <?php else: ?><span class="text-ink-faint">—</span><?php endif; ?>
            </td>
            <?php if (!$ehFornecedor): ?>
              <td class="whitespace-nowrap text-right tnum">
                <?php if ((float) $r['em_aberto'] > 0): ?>
                  <?= e(money($r['em_aberto'])) ?>
                  <?php if ((float) $r['vencido'] > 0): ?><div class="text-xs text-bad"><?= e(money($r['vencido'])) ?> vencido</div><?php endif; ?>
                <?php else: ?><span class="text-ink-faint">—</span><?php endif; ?>
              </td>
            <?php endif; ?>
            <td class="whitespace-nowrap text-sm text-ink-soft"><?= e(d($ehFornecedor ? $r['ultima_compra'] : $r['ultima_venda'])) ?: '<span class="text-ink-faint">—</span>' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
