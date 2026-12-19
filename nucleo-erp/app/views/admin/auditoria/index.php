<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Relatorios\Auditoria;

$this->layout('layouts/app', ['title' => $title]);
$filtrado = (bool) array_filter($f, static fn (string $v): bool => $v !== '');
$rotTabela = static fn (string $t): string => Auditoria::TABELAS[$t] ?? $t;
$botoes = '<a class="btn-secondary" href="' . e(url('/admin/auditoria/exportar.csv' . qs())) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
$corAcao = static fn (string $a): string => match (true) {
    in_array($a, ['CRIAR', 'LOGIN', 'APROVAR', 'REATIVAR', 'VERIFICAR_CADEIA'], true) => 'badge-green',
    in_array($a, ['INATIVAR', 'CANCELAR', 'EXCLUIR', 'BLOQUEIO_LOGIN', 'CADEIA_DIVERGENTE', 'RESETAR_2FA'], true) => 'badge-red',
    in_array($a, ['ESTORNAR', 'LOGIN_FALHOU', '2FA_FALHOU', 'DESATIVAR_2FA'], true) => 'badge-yellow',
    in_array($a, ['EDITAR', 'EDITAR_EMPRESAS'], true) => 'badge-blue',
    default => 'badge-gray',
};
$divergente = $ultima && $ultima['acao'] === 'CADEIA_DIVERGENTE';
?>
<?php $this->insert('components/page-header', [
    'title' => 'Auditoria',
    'desc' => 'Quem fez o quê, quando e de onde. Cada registro é selado e encadeado ao anterior: alteração ou exclusão direta no banco é detectada.',
    'crumbs' => [['Administração'], ['Auditoria']],
    'actions' => $botoes,
]) ?>

<div class="card mb-6" data-cadeia>
  <div class="card-body flex flex-wrap items-center gap-4">
    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl <?= $divergente ? 'bg-bad-soft text-bad' : ($ultima ? 'bg-good-soft text-good' : 'bg-canvas text-ink-muted') ?>" data-cadeia-icone><?= icon('shield') ?></div>
    <div class="min-w-0 flex-1" aria-live="polite">
      <p class="font-semibold <?= $divergente ? 'text-bad' : '' ?>" data-cadeia-titulo>
        <?php if (!$ultima): ?>Integridade da trilha ainda não verificada
        <?php elseif (!$divergente): ?>Cadeia íntegra na última verificação
        <?php else: ?>Cadeia divergente na última verificação — primeiro problema no registro nº <?= (int) ($ultima['dados']['primeiro_erro'] ?? 0) ?><?php endif; ?>
      </p>
      <p class="text-sm text-ink-muted" data-cadeia-texto>
        <?= number_format($total, 0, ',', '.') ?> registros na trilha.
        <?php if ($ultima): ?>Última verificação em <?= e(dt($ultima['criado_em'])) ?> por <?= e((string) $ultima['usuario_nome']) ?> (<?= number_format((int) ($ultima['dados']['verificados'] ?? 0), 0, ',', '.') ?> conferidos).<?php endif; ?>
      </p>
      <div class="mt-2 h-1.5 max-w-md overflow-hidden rounded-full bg-ink/10" data-cadeia-barra hidden role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="Progresso da verificação">
        <div class="h-full w-0 rounded-full bg-chart-1 transition-all" data-cadeia-progresso></div>
      </div>
    </div>
    <button type="button" class="btn-primary" data-cadeia-verificar data-url="<?= e(url('/admin/auditoria/verificar')) ?>" data-detalhe="<?= e(url('/admin/auditoria/')) ?>"><?= icon('shield', 'h-4 w-4') ?>Verificar integridade agora</button>
  </div>
</div>

<div class="card">
  <form method="get" class="grid gap-3 border-b border-line p-4 sm:grid-cols-2 lg:grid-cols-4" role="search" data-autosubmit>
    <div>
      <label class="label" for="tabela">Onde</label>
      <select class="select" id="tabela" name="tabela"><?= options(array_combine($tabelas, array_map($rotTabela, $tabelas)) ?: [], $f['tabela'], 'Todas') ?></select>
    </div>
    <div>
      <label class="label" for="registro">Registro nº</label>
      <input class="input" id="registro" name="registro" value="<?= e($f['registro']) ?>" autocomplete="off" placeholder="Código do registro">
    </div>
    <div>
      <label class="label" for="acao">Ação</label>
      <select class="select" id="acao" name="acao"><?= options(array_combine($acoes, $acoes) ?: [], $f['acao'], 'Todas') ?></select>
    </div>
    <div>
      <label class="label" for="usuario_id">Usuário</label>
      <select class="select" id="usuario_id" name="usuario_id"><?= options($usuarios, $f['usuario_id'], 'Todos') ?></select>
    </div>
    <div>
      <label class="label" for="de">De</label>
      <input type="date" class="input" id="de" name="de" value="<?= e($f['de']) ?>">
    </div>
    <div>
      <label class="label" for="ate">Até</label>
      <input type="date" class="input" id="ate" name="ate" value="<?= e($f['ate']) ?>">
    </div>
    <div>
      <label class="label" for="ip">IP</label>
      <input class="input font-mono" id="ip" name="ip" value="<?= e($f['ip']) ?>" autocomplete="off" placeholder="Ex.: 189.4.">
    </div>
    <div>
      <label class="label" for="q">Justificativa ou nome</label>
      <div class="flex gap-2">
        <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" autocomplete="off">
        <?php if ($filtrado): ?><a class="btn-ghost" href="<?= e(url('/admin/auditoria')) ?>">Limpar</a><?php endif; ?>
      </div>
    </div>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', ['icon' => 'eye', 'title' => 'Nada registrado com estes filtros', 'text' => 'Amplie o período ou limpe os filtros.']) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead>
          <tr>
            <?= sort_th('Nº', 'id', $lista['sort'], 'text-right') ?>
            <?= sort_th('Quando', 'quando', $lista['sort']) ?>
            <?= sort_th('Onde', 'tabela', $lista['sort']) ?>
            <th>Ação</th>
            <?= sort_th('Quem', 'usuario', $lista['sort']) ?>
            <th>IP</th>
            <th>Justificativa</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <tr class="row-link" data-href="<?= e(url('/admin/auditoria/' . (int) $r['id'])) ?>">
            <td class="text-right tnum"><a class="link" href="<?= e(url('/admin/auditoria/' . (int) $r['id'])) ?>"><?= (int) $r['id'] ?></a></td>
            <td class="whitespace-nowrap tnum"><?= e(dt($r['criado_em'], 'd/m/Y H:i:s')) ?></td>
            <td class="whitespace-nowrap text-sm"><?= e($rotTabela((string) $r['tabela'])) ?><?php if ($r['registro_id'] !== null): ?> <span class="font-mono text-xs text-ink-muted">#<?= e((string) $r['registro_id']) ?></span><?php endif; ?></td>
            <td class="whitespace-nowrap"><span class="badge <?= e($corAcao((string) $r['acao'])) ?>"><?= e((string) $r['acao']) ?></span></td>
            <td class="whitespace-nowrap text-sm"><?= e((string) ($r['usuario_nome'] ?? '—')) ?></td>
            <td class="whitespace-nowrap font-mono text-xs"><?= e((string) ($r['ip'] ?? '—')) ?></td>
            <td class="max-w-[280px] truncate text-sm text-ink-soft" title="<?= e((string) $r['motivo']) ?>"><?= e((string) ($r['motivo'] ?? '')) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/admin.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
