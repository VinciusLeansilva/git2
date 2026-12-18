<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Fmt;
use Erp\Domain\Producao\Recursos;

$this->layout('layouts/app', ['title' => $title]);
$acoes = $podeEditar ? '<a class="btn-primary" href="' . e(url('/producao/recursos/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Novo recurso</a>' : '';
$filtrado = $f['q'] !== '' || $f['tipo'] !== '' || $f['centro'] !== '' || $f['situacao'] !== 'ativos';
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => 'Máquinas, postos de bancada e terceiros que recebem as etapas das ordens de produção.',
    'crumbs' => [['Produção', '/producao'], ['Recursos']],
    'actions' => $acoes,
]) ?>

<div class="card">
  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit>
    <div class="min-w-[200px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Código, nome ou plaqueta da máquina">
    </div>
    <div>
      <label class="label" for="tipo">Tipo</label>
      <select class="select" id="tipo" name="tipo"><?= options(Recursos::TIPOS, $f['tipo'], 'Todos') ?></select>
    </div>
    <div>
      <label class="label" for="centro">Centro de custo</label>
      <select class="select" id="centro" name="centro"><?= options($centros, $f['centro'], 'Todos') ?></select>
    </div>
    <div>
      <label class="label" for="situacao">Situação</label>
      <select class="select" id="situacao" name="situacao"><?= options(['ativos' => 'Ativos', 'inativos' => 'Inativos', 'todos' => 'Todos'], $f['situacao']) ?></select>
    </div>
    <button class="btn-secondary"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
    <?php if ($filtrado): ?><a class="btn-ghost" href="<?= e(url('/producao/recursos')) ?>">Limpar</a><?php endif; ?>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', [
        'icon' => 'cog',
        'title' => $filtrado ? 'Nenhum recurso com estes filtros' : 'Nenhuma máquina cadastrada',
        'text' => $filtrado ? 'Limpe os filtros para ver todos.' : 'Cadastre as máquinas e postos para poder programar as ordens e apontar horas.',
    ]) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead>
          <tr>
            <?= sort_th('Código', 'codigo', $lista['sort']) ?>
            <?= sort_th('Recurso', 'nome', $lista['sort']) ?>
            <?= sort_th('Centro de custo', 'centro', $lista['sort']) ?>
            <th>Situação</th>
            <th class="text-right">Ocupação da semana</th>
            <?php if ($verCustos): ?><?= sort_th('Custo-hora', 'custo', $lista['sort'], 'text-right') ?><?php endif; ?>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <tr class="row-link" data-href="<?= e(url('/producao/recursos/' . (int) $r['id'])) ?>">
            <td class="whitespace-nowrap font-mono text-xs"><?= e($r['codigo']) ?></td>
            <td class="max-w-[320px]">
              <a class="font-medium text-ink hover:underline" href="<?= e(url('/producao/recursos/' . (int) $r['id'])) ?>"><?= e($r['nome']) ?></a>
              <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                <span><?= e(Recursos::TIPOS[$r['tipo']] ?? $r['tipo']) ?></span>
                <?php if ($r['bem_codigo']): ?><span class="font-mono"><?= e($r['bem_codigo']) ?></span><?php endif; ?>
                <?= demo_badge($r) ?>
              </div>
            </td>
            <td class="whitespace-nowrap text-sm"><?= e(trim(($r['cc_codigo'] ?? '') . ' ' . ($r['cc_nome'] ?? ''))) ?></td>
            <td class="whitespace-nowrap">
              <?php if (!(int) $r['ativo']): ?><span class="badge badge-gray">Inativo</span>
              <?php elseif ($r['indisponivel']): ?><span class="badge badge-orange"><?= icon('wrench', 'h-3 w-3') ?> Indisponível: <?= e($r['indisponivel']) ?></span>
              <?php else: ?><span class="badge badge-green">Disponível</span><?php endif; ?>
            </td>
            <td class="whitespace-nowrap text-right tnum">
              <?php if ($r['carga'] && $r['tipo'] !== 'TERCEIRO'): ?>
                <span class="<?= $r['carga']['sobrecarga'] ? 'font-semibold text-bad' : '' ?>"><?= (int) $r['carga']['pct'] ?>%</span>
                <span class="text-xs text-ink-muted">(<?= e(Fmt::horas((int) $r['carga']['programado'])) ?> de <?= e(Fmt::horas((int) $r['carga']['capacidade'])) ?>)</span>
                <?php if ($r['carga']['sobrecarga']): ?><span class="badge badge-red">Sobrecarga</span><?php endif; ?>
              <?php else: ?><span class="text-ink-faint">—</span><?php endif; ?>
            </td>
            <?php if ($verCustos): ?>
              <td class="whitespace-nowrap text-right tnum">
                <?= e(money($r['custo_hora'])) ?>/h
                <div class="text-xs text-ink-muted"><?= $r['custo_hora_origem'] === 'CALCULADO' ? 'calculado' : 'manual' ?></div>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
