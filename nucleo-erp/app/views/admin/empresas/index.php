<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Empresas;

$this->layout('layouts/app', ['title' => $title]);
$matriz = null;
foreach ($rows as $r) {
    if ($r['tipo'] === 'EMPRESA') {
        $matriz = $r;
        break;
    }
}
$acoes = '';
if ($matriz) {
    $acoes = '<a class="btn-secondary" href="' . e(url('/admin/empresas/novo?tipo=UNIDADE_NEGOCIO&parent_id=' . (int) $matriz['id'])) . '">' . icon('layers', 'h-4 w-4') . 'Nova unidade de negócio</a>'
        . '<a class="btn-primary" href="' . e(url('/admin/empresas/novo?tipo=FILIAL&parent_id=' . (int) $matriz['id'])) . '">' . icon('plus', 'h-4 w-4') . 'Nova filial</a>';
}
?>
<?php $this->insert('components/page-header', [
    'title' => 'Empresas e filiais',
    'desc' => 'Dados cadastrais e do emitente da NF-e. Filiais têm CNPJ próprio; unidades de negócio servem só para o rateio gerencial.',
    'crumbs' => [['Administração'], ['Empresas']],
    'actions' => $acoes,
]) ?>

<div class="card">
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Nome</th><th>Tipo</th><th>CNPJ</th><th>Cidade</th><th class="text-right">Usuários</th><th>Emissão de NF-e</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr class="row-link" data-href="<?= e(url('/admin/empresas/' . (int) $r['id'])) ?>">
          <td class="max-w-[320px] <?= $r['tipo'] !== 'EMPRESA' ? 'pl-8' : '' ?>">
            <a class="font-medium text-ink hover:underline" href="<?= e(url('/admin/empresas/' . (int) $r['id'])) ?>"><?= e($r['nome']) ?></a>
            <?php if (!(int) $r['ativo']): ?><span class="badge badge-gray ml-1">Inativa</span><?php endif; ?>
            <?php if ($r['razao_social'] && $r['razao_social'] !== $r['nome']): ?><div class="truncate text-xs text-ink-muted"><?= e($r['razao_social']) ?></div><?php endif; ?>
          </td>
          <td class="whitespace-nowrap text-sm"><?= e(Empresas::TIPOS[$r['tipo']] ?? $r['tipo']) ?></td>
          <td class="whitespace-nowrap font-mono text-xs"><?= $r['cnpj'] ? e(doc_fmt($r['cnpj'])) : '<span class="text-ink-faint">—</span>' ?></td>
          <td class="whitespace-nowrap text-sm"><?= e(trim(($r['cidade'] ?? '') . ($r['uf'] ? '/' . $r['uf'] : ''), '/')) ?: '<span class="text-ink-faint">—</span>' ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= (int) $r['usuarios'] ?><?= $todasUsuarios ? '<span class="text-xs text-ink-faint"> +' . (int) $todasUsuarios . '</span>' : '' ?></td>
          <td class="whitespace-nowrap">
            <?php if ($r['tipo'] === 'UNIDADE_NEGOCIO'): ?><span class="text-xs text-ink-faint">Não emite</span>
            <?php elseif (!$r['pendencias']): ?><span class="badge badge-green"><?= icon('check', 'h-3 w-3') ?>Cadastro completo</span>
            <?php else: ?><span class="badge badge-orange" data-tip="<?= e('Falta: ' . implode(', ', array_column($r['pendencias'], 'texto'))) ?>"><?= icon('alert', 'h-3 w-3') ?>Falta<?= count($r['pendencias']) > 1 ? 'm ' . count($r['pendencias']) . ' dados' : ' 1 dado' ?></span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php if ($todasUsuarios): ?>
  <p class="mt-3 text-xs text-ink-muted">+<?= (int) $todasUsuarios ?> = usuários com acesso a todas as empresas (administradores e quem tem essa opção marcada).</p>
<?php endif; ?>
