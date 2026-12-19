<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$novo = empty($u['id']);
$action = $novo ? url('/admin/usuarios') : url('/admin/usuarios/' . (int) $u['id']);
$voltar = $novo ? url('/admin/usuarios') : url('/admin/usuarios/' . (int) $u['id']);
$perfilSel = (string) old('perfil', (string) ($u['perfil'] ?? ''));
$empSel = array_map('intval', (array) (\Erp\Core\Session::hasOld() ? old('empresas', []) : ($u['empresas'] ?? [])));
$pctIn = static fn (mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float) $v, 4, ',', ''), '0'), ',');
?>
<?php $this->insert('components/page-header', [
    'title' => $novo ? 'Novo usuário' : 'Editar usuário',
    'desc' => $novo ? 'A pessoa recebe por e-mail uma senha provisória e troca no primeiro acesso.' : $u['nome'] . ' · ' . $u['email'],
    'crumbs' => [['Usuários', '/admin/usuarios'], [$novo ? 'Novo' : (string) $u['nome']]],
]) ?>

<form method="post" action="<?= e($action) ?>" class="space-y-6" data-once data-dirty-warn novalidate>
  <?= csrf_field() ?>
  <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $u['versao'] ?>"><?php endif; ?>

  <div class="card">
    <div class="card-header"><h2 class="card-title">Identificação</h2></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-5">
        <label class="label" for="nome">Nome completo <span class="text-bad">*</span></label>
        <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e(old('nome', (string) ($u['nome'] ?? ''))) ?>" maxlength="120" autocomplete="off" required<?= field_aria('nome') ?>>
        <?= error_for('nome') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="email">E-mail de acesso <span class="text-bad">*</span></label>
        <input type="email" class="<?= e(field_class('email')) ?>" id="email" name="email" value="<?= e(old('email', (string) ($u['email'] ?? ''))) ?>" maxlength="190" autocomplete="off" required<?= field_aria('email') ?>>
        <p class="help"><?= $novo ? 'A senha provisória vai para este e-mail.' : 'É o login. Avise a pessoa se mudar.' ?></p>
        <?= error_for('email') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="telefone">Celular</label>
        <input class="<?= e(field_class('telefone')) ?>" id="telefone" name="telefone" value="<?= e(old('telefone', phone_fmt($u['telefone'] ?? null))) ?>" data-mask="phone" inputmode="tel" autocomplete="off"<?= field_aria('telefone') ?>>
        <?= error_for('telefone') ?>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Perfil de acesso <span class="text-bad">*</span></h2>
        <p class="card-subtitle">Define as telas e ações liberadas. <a class="link" href="<?= e(url('/admin/perfis')) ?>" target="_blank" rel="noopener">Ver as permissões de cada perfil</a>.</p>
      </div>
    </div>
    <div class="card-body">
      <?php if ($proprio): ?>
        <div class="alert alert-info mb-4"><?= icon('info', 'h-5 w-5 shrink-0') ?><p class="text-sm">Você não pode trocar o próprio perfil. Outro administrador precisa fazer isso.</p></div>
      <?php endif; ?>
      <fieldset aria-describedby="perfil-error">
        <legend class="sr-only">Perfil</legend>
        <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
          <?php foreach ($perfis as $p): ?>
            <?php $dis = (!$p['permitido'] || ($proprio && $p['codigo'] !== ($u['perfil'] ?? ''))); ?>
            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-line p-3 transition hover:border-brand-300 has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50 <?= $dis ? 'cursor-not-allowed opacity-50' : '' ?>">
              <input type="radio" class="radio mt-0.5" name="perfil" value="<?= e($p['codigo']) ?>"<?= $perfilSel === $p['codigo'] ? ' checked' : '' ?><?= $dis ? ' disabled' : '' ?>>
              <span class="min-w-0">
                <span class="block text-sm font-medium text-ink"><?= e($p['nome']) ?><?php if (!(int) $p['sistema']): ?> <span class="badge badge-purple">Personalizado</span><?php endif; ?></span>
                <span class="block text-xs text-ink-muted"><?= e((string) ($p['descricao'] ?? '')) ?></span>
                <?php if (!$p['permitido']): ?><span class="mt-1 block text-xs text-warn"><?= icon('lock', 'h-3 w-3 inline') ?> Tem permissões que o seu perfil não tem</span><?php endif; ?>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <?php if ($proprio): ?><input type="hidden" name="perfil" value="<?= e((string) $u['perfil']) ?>"><?php endif; ?>
      <div id="perfil-error"><?= error_for('perfil') ?></div>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Empresas <span class="text-bad">*</span></h2>
        <p class="card-subtitle">Em quais empresas e filiais a pessoa pode trabalhar. Ela escolhe a empresa ativa no topo da tela.</p>
      </div>
    </div>
    <div class="card-body space-y-3">
      <?php if ($podeTodas): ?>
        <label class="inline-flex items-center gap-2 text-sm">
          <input type="checkbox" class="switch" name="todas_empresas" value="1"<?= old_checked('todas_empresas', (int) ($u['todas_empresas'] ?? 0) === 1) ? ' checked' : '' ?>>
          Todas as empresas e filiais, inclusive as que forem criadas depois
        </label>
      <?php elseif ((int) ($u['todas_empresas'] ?? 0) === 1): ?>
        <input type="hidden" name="todas_empresas" value="1"><p class="text-sm text-ink-soft">Acesso a todas as empresas (só quem tem esse acesso pode retirá-lo).</p>
      <?php endif; ?>
      <div data-show-if="todas_empresas=" class="grid gap-2 sm:grid-cols-2">
        <?php foreach ($empresas as $emp): ?>
          <label class="flex items-center gap-2 rounded-lg border border-line px-3 py-2 text-sm">
            <input type="checkbox" class="checkbox" name="empresas[]" value="<?= (int) $emp['id'] ?>"<?= in_array((int) $emp['id'], $empSel, true) ? ' checked' : '' ?>>
            <span><?= e($emp['nome']) ?></span>
            <span class="ml-auto text-xs text-ink-muted"><?= $emp['tipo'] === 'FILIAL' ? 'Filial de ' . e((string) $emp['matriz_nome']) : 'Matriz' ?></span>
          </label>
        <?php endforeach; ?>
      </div>
      <?= error_for('empresas') ?>
    </div>
  </div>

  <div class="card">
    <div class="card-header">
      <div>
        <h2 class="card-title">Regras comerciais e de área</h2>
        <p class="card-subtitle">Opcional. Valem para vendedores e gestores de área.</p>
      </div>
    </div>
    <div class="card-body form-grid">
      <div class="lg:col-span-5">
        <label class="label" for="centro_custo_id">Centro de custo</label>
        <select class="<?= e(field_class('centro_custo_id', 'select')) ?>" id="centro_custo_id" name="centro_custo_id">
          <?= options(array_combine(array_column($centros, 'id'), array_map(static fn (array $c): string => $c['codigo'] . ' — ' . $c['nome'], $centros)) ?: [], old('centro_custo_id', (string) ($u['centro_custo_id'] ?? '')), 'Nenhum') ?>
        </select>
        <p class="help">Gestor de Área vê na controladoria só este centro, os que gerencia e os subcentros.</p>
        <?= error_for('centro_custo_id') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="desconto_max_percentual">Desconto máximo</label>
        <div class="input-group">
          <input class="<?= e(field_class('desconto_max_percentual')) ?> input-num" id="desconto_max_percentual" name="desconto_max_percentual" value="<?= e(old('desconto_max_percentual', $pctIn($u['desconto_max_percentual'] ?? null))) ?>" data-mask="pct" inputmode="decimal" autocomplete="off" placeholder="<?= e(setting('vendas_desconto_max_percentual')) ?>"<?= field_aria('desconto_max_percentual') ?>>
          <span class="input-addon">%</span>
        </div>
        <p class="help">Vazio = padrão da empresa (<?= e(pct(setting('vendas_desconto_max_percentual'))) ?>).</p>
        <?= error_for('desconto_max_percentual') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="comissao_percentual">Comissão sobre vendas</label>
        <div class="input-group">
          <input class="<?= e(field_class('comissao_percentual')) ?> input-num" id="comissao_percentual" name="comissao_percentual" value="<?= e(old('comissao_percentual', $pctIn($u['comissao_percentual'] ?? null))) ?>" data-mask="pct" inputmode="decimal" autocomplete="off" placeholder="0"<?= field_aria('comissao_percentual') ?>>
          <span class="input-addon">%</span>
        </div>
        <?= error_for('comissao_percentual') ?>
      </div>
    </div>
  </div>

  <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6">
    <a class="btn-ghost" href="<?= e($voltar) ?>">Cancelar</a>
    <button type="submit" class="btn-primary"><?= icon($novo ? 'send' : 'check', 'h-4 w-4') ?><?= $novo ? 'Criar e enviar acesso' : 'Salvar' ?></button>
  </div>
</form>
