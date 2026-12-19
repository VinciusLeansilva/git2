<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Relatorios\Auditoria;

$this->layout('layouts/app', ['title' => $title]);
$fmt = static function (mixed $v): string {
    if ($v === null || $v === '') {
        return '—';
    }
    if (is_bool($v)) {
        return $v ? 'Sim' : 'Não';
    }
    return is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $v;
};
$campos = array_values(array_unique(array_merge(array_keys($antes ?? []), array_keys($depois ?? []))));
$mudou = array_column($diff, 'campo');
$nav = '';
if ($anterior) {
    $nav .= '<a class="btn-secondary" href="' . e(url('/admin/auditoria/' . (int) $anterior)) . '">' . icon('chevron-left', 'h-4 w-4') . 'Anterior</a>';
}
if ($seguinte) {
    $nav .= '<a class="btn-secondary" href="' . e(url('/admin/auditoria/' . (int) $seguinte)) . '">Seguinte' . icon('chevron-right', 'h-4 w-4') . '</a>';
}
?>
<?php $this->insert('components/page-header', [
    'title' => 'Registro nº ' . (int) $a['id'] . ' — ' . $a['acao'],
    'desc' => (Auditoria::TABELAS[$a['tabela']] ?? $a['tabela']) . ($a['registro_id'] !== null ? ' #' . $a['registro_id'] : '') . ' · ' . dt($a['criado_em'], 'd/m/Y H:i:s'),
    'crumbs' => [['Auditoria', '/admin/auditoria'], ['Nº ' . (int) $a['id']]],
    'actions' => $nav,
]) ?>

<div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <div class="stat"><div class="stat-label">Quem</div><div class="stat-value text-lg"><?= e((string) ($a['usuario_nome'] ?? '—')) ?></div>
    <div class="stat-foot"><?= $a['usuario_id'] ? '<a class="link" href="' . e(url('/admin/usuarios/' . (int) $a['usuario_id'])) . '">Ver usuário</a>' : '&nbsp;' ?></div></div>
  <div class="stat"><div class="stat-label">De onde</div><div class="stat-value font-mono text-lg"><?= e((string) ($a['ip'] ?? '—')) ?></div>
    <div class="stat-foot truncate" title="<?= e((string) $a['user_agent']) ?>"><?= e(\Erp\Core\Str::limit((string) ($a['user_agent'] ?? ''), 60)) ?: '&nbsp;' ?></div></div>
  <div class="stat"><div class="stat-label">Empresa</div><div class="stat-value text-lg"><?= e((string) ($a['empresa_nome'] ?? '—')) ?></div>
    <div class="stat-foot"><?= $link ? '<a class="link" href="' . e(url($link)) . '">Abrir o registro</a>' : '&nbsp;' ?><?= $doRegistro > 1 ? ' · <a class="link" href="' . e(url('/admin/auditoria?tabela=' . rawurlencode((string) $a['tabela']) . '&registro=' . rawurlencode((string) $a['registro_id']))) . '">' . $doRegistro . ' eventos deste registro</a>' : '' ?></div></div>
  <div class="stat"><div class="stat-label">Selo criptográfico</div>
    <div class="stat-value text-lg <?= $selo && $elo ? 'text-good' : 'text-bad' ?>"><?= $selo && $elo ? 'Íntegro' : 'Divergente' ?></div>
    <div class="stat-foot"><?= !$selo ? 'O conteúdo foi alterado depois de gravado.' : (!$elo ? 'O elo com o registro anterior foi quebrado.' : 'Conteúdo e elo com o anterior conferem.') ?></div></div>
</div>

<?php if ($a['motivo']): ?>
  <div class="alert alert-info mb-6"><?= icon('info', 'h-5 w-5 shrink-0') ?><div><p class="text-sm font-medium">Justificativa</p><p class="text-sm"><?= e((string) $a['motivo']) ?></p></div></div>
<?php endif; ?>

<div class="card">
  <div class="card-header"><div><h2 class="card-title">Antes e depois</h2><p class="card-subtitle"><?= count($diff) ? e(plural(count($diff), 'campo alterado', 'campos alterados')) . ' em destaque.' : 'Sem mudança de dados (evento).' ?></p></div></div>
  <?php if (!$campos): ?>
    <p class="card-body text-sm text-ink-muted">Este evento não guarda dados (ex.: entrada no sistema).</p>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr><th class="w-1/4">Campo</th><th>Antes</th><th>Depois</th></tr></thead>
        <tbody>
        <?php foreach ($campos as $c): ?>
          <?php $m = in_array($c, $mudou, true); ?>
          <tr class="<?= $m ? 'bg-warn-soft/40' : '' ?>">
            <td class="align-top font-mono text-xs <?= $m ? 'font-semibold text-ink' : 'text-ink-muted' ?>"><?= e((string) $c) ?></td>
            <td class="max-w-[360px] break-words align-top text-sm <?= $m && $antes !== null ? 'text-bad line-through decoration-bad/40' : 'text-ink-soft' ?>"><?= e($fmt($antes[$c] ?? null)) ?></td>
            <td class="max-w-[360px] break-words align-top text-sm <?= $m ? 'font-medium text-good' : 'text-ink-soft' ?>"><?= e($fmt($depois[$c] ?? null)) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<details class="card mt-6">
  <summary class="card-body cursor-pointer text-sm font-medium">Dados técnicos do selo</summary>
  <dl class="grid gap-2 border-t border-line px-5 py-4 font-mono text-xs">
    <div><dt class="text-ink-muted">Hash deste registro</dt><dd class="break-all"><?= e((string) $a['hash']) ?></dd></div>
    <div><dt class="text-ink-muted">Hash do registro anterior</dt><dd class="break-all"><?= e((string) $a['hash_anterior']) ?></dd></div>
    <div><dt class="text-ink-muted">Gravado em</dt><dd><?= e((string) $a['criado_em']) ?></dd></div>
  </dl>
</details>
