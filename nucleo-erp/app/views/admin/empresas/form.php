<?php
/** @var \Erp\Core\View $this */
use Erp\Core\Validator;
use Erp\Domain\Empresas;
use Erp\Domain\Fiscal\Tabelas;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) ($emp['id'] ?? 0);
$novo = $id === 0;
$tipo = (string) $emp['tipo'];
$fiscal = $tipo !== 'UNIDADE_NEGOCIO';
$val = static fn (string $k, string $fmt = '') => (string) old($k, match ($fmt) {
    'doc' => doc_fmt($emp[$k] ?? null), 'phone' => phone_fmt($emp[$k] ?? null), 'cep' => cep_fmt($emp[$k] ?? null),
    default => (string) ($emp[$k] ?? ''),
});
$pendCampos = array_column($pendencias, 'campo');
$marca = static fn (string $c): string => in_array($c, $pendCampos, true) ? ' <span class="text-warn" data-tip="Obrigatório para emitir NF-e">●</span>' : '';
$rotulos = ['nome' => 'Nome', 'razao_social' => 'Razão social', 'cnpj' => 'CNPJ', 'ie' => 'IE', 'im' => 'IM', 'crt' => 'Regime (CRT)', 'cnae' => 'CNAE',
    'cep' => 'CEP', 'logradouro' => 'Logradouro', 'numero' => 'Número', 'complemento' => 'Complemento', 'bairro' => 'Bairro', 'cidade' => 'Cidade', 'uf' => 'UF',
    'codigo_municipio' => 'Código IBGE', 'telefone' => 'Telefone', 'email' => 'E-mail', 'ativo' => 'Ativa', 'motivo_inativacao' => 'Motivo da inativação'];
?>
<?php $this->insert('components/page-header', [
    'title' => $novo ? 'Nova ' . mb_strtolower(Empresas::TIPOS[$tipo]) : (string) $emp['nome'],
    'desc' => $novo ? ($fiscal ? 'Com o CNPJ, os dados da Receita Federal são preenchidos automaticamente.' : 'Unidade de negócio para separar resultados no rateio (ex.: Moldes, Manutenção).')
        : Empresas::TIPOS[$tipo] . ($emp['cnpj'] ? ' · CNPJ ' . doc_fmt($emp['cnpj']) : ''),
    'crumbs' => [['Empresas', '/admin/empresas'], [$novo ? 'Nova' : (string) $emp['nome']]],
]) ?>

<?php if (!$novo && !(int) $emp['ativo']): ?>
  <div class="alert alert-warning mb-6"><?= icon('ban', 'h-5 w-5 shrink-0') ?><p class="text-sm">Inativa desde <?= e(dt($emp['inativado_em'])) ?>. Motivo: <?= e((string) $emp['motivo_inativacao']) ?></p></div>
<?php elseif ($fiscal && !$novo && $pendencias): ?>
  <div class="alert alert-warning mb-6" role="status">
    <?= icon('alert', 'h-5 w-5 shrink-0') ?>
    <div><p class="font-medium">Para emitir NF-e por esta <?= e(mb_strtolower(Empresas::TIPOS[$tipo])) ?>, complete: <?= e(implode(', ', array_column($pendencias, 'texto'))) ?>.</p>
      <p class="text-sm">Os campos marcados com ● são exigidos pela SEFAZ. Certificado digital, série e ambiente ficam em <a class="link" href="<?= e(url('/fiscal/configuracoes')) ?>">Fiscal › Configurações</a>.</p></div>
  </div>
<?php elseif ($fiscal && !$novo): ?>
  <div class="alert alert-success mb-6"><?= icon('check-circle', 'h-5 w-5 shrink-0') ?><p class="text-sm">Cadastro do emitente completo para a NF-e.</p></div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-3">
  <form method="post" action="<?= e(url($novo ? '/admin/empresas' : '/admin/empresas/' . $id)) ?>" class="min-w-0 space-y-6 xl:col-span-2" data-once data-dirty-warn novalidate>
    <?= csrf_field() ?>
    <?php if ($novo): ?>
      <input type="hidden" name="tipo" value="<?= e($tipo) ?>">
    <?php else: ?>
      <input type="hidden" name="versao" value="<?= (int) $emp['versao'] ?>">
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Identificação</h2></div>
      <div class="card-body form-grid">
        <?php if ($novo): ?>
          <div class="lg:col-span-6">
            <label class="label" for="parent_id">Matriz <span class="text-bad">*</span></label>
            <select class="<?= e(field_class('parent_id', 'select')) ?>" id="parent_id" name="parent_id"><?= options(array_column($matrizes, 'nome', 'id'), $val('parent_id')) ?></select>
            <?= error_for('parent_id') ?>
          </div>
        <?php endif; ?>
        <div class="lg:col-span-6">
          <label class="label" for="nome">Nome no sistema <span class="text-bad">*</span></label>
          <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e($val('nome')) ?>" maxlength="120" required<?= field_aria('nome') ?>>
          <p class="help">Aparece na troca de empresa do topo e nos relatórios.</p>
          <?= error_for('nome') ?>
        </div>
        <?php if ($fiscal): ?>
          <div class="lg:col-span-5">
            <label class="label" for="cnpj">CNPJ<?= $marca('cnpj') ?></label>
            <div class="flex gap-2">
              <input class="<?= e(field_class('cnpj')) ?> font-mono" id="cnpj" name="cnpj" value="<?= e($val('cnpj', 'doc')) ?>" data-mask="cnpj" inputmode="numeric" autocomplete="off"<?= field_aria('cnpj') ?>>
              <button type="button" class="btn-secondary whitespace-nowrap" data-cnpj-lookup="#cnpj" data-tip="Preenche razão social e endereço pela Receita Federal"><?= icon('search', 'h-4 w-4') ?>Consultar</button>
            </div>
            <?= error_for('cnpj') ?>
          </div>
          <div class="lg:col-span-7">
            <label class="label" for="razao_social">Razão social<?= $marca('razao_social') ?></label>
            <input class="<?= e(field_class('razao_social')) ?>" id="razao_social" name="razao_social" value="<?= e($val('razao_social')) ?>" maxlength="160"<?= field_aria('razao_social') ?>>
            <?= error_for('razao_social') ?>
          </div>
          <div class="lg:col-span-3">
            <label class="label" for="ie">Inscrição estadual<?= $marca('ie') ?></label>
            <input class="<?= e(field_class('ie')) ?> font-mono" id="ie" name="ie" value="<?= e($val('ie')) ?>" maxlength="20" autocomplete="off" placeholder="Números ou ISENTO"<?= field_aria('ie') ?>>
            <?= error_for('ie') ?>
          </div>
          <div class="lg:col-span-3">
            <label class="label" for="im">Inscrição municipal</label>
            <input class="input font-mono" id="im" name="im" value="<?= e($val('im')) ?>" maxlength="20" autocomplete="off">
          </div>
          <div class="lg:col-span-2">
            <label class="label" for="cnae">CNAE</label>
            <input class="<?= e(field_class('cnae')) ?> font-mono" id="cnae" name="cnae" value="<?= e($val('cnae')) ?>" maxlength="9" inputmode="numeric" placeholder="2543800"<?= field_aria('cnae') ?>>
            <?= error_for('cnae') ?>
          </div>
          <div class="lg:col-span-4">
            <label class="label" for="crt">Regime tributário<?= $marca('crt') ?></label>
            <select class="<?= e(field_class('crt', 'select')) ?>" id="crt" name="crt"><?= options(Tabelas::CRT, $val('crt'), 'Escolha') ?></select>
            <?= error_for('crt') ?>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($fiscal): ?>
      <div class="card">
        <div class="card-header"><h2 class="card-title">Endereço e contato</h2></div>
        <div class="card-body form-grid">
          <div class="lg:col-span-3">
            <label class="label" for="cep">CEP<?= $marca('cep') ?></label>
            <input class="<?= e(field_class('cep')) ?>" id="cep" name="cep" value="<?= e($val('cep', 'cep')) ?>" data-mask="cep" data-cep-lookup inputmode="numeric" autocomplete="off"<?= field_aria('cep') ?>>
            <?= error_for('cep') ?>
          </div>
          <div class="lg:col-span-7">
            <label class="label" for="logradouro">Logradouro<?= $marca('logradouro') ?></label>
            <input class="input" id="logradouro" name="logradouro" value="<?= e($val('logradouro')) ?>" maxlength="160">
          </div>
          <div class="lg:col-span-2">
            <label class="label" for="numero">Número<?= $marca('numero') ?></label>
            <input class="input" id="numero" name="numero" value="<?= e($val('numero')) ?>" maxlength="20">
          </div>
          <div class="lg:col-span-4">
            <label class="label" for="complemento">Complemento</label>
            <input class="input" id="complemento" name="complemento" value="<?= e($val('complemento')) ?>" maxlength="80">
          </div>
          <div class="lg:col-span-3">
            <label class="label" for="bairro">Bairro<?= $marca('bairro') ?></label>
            <input class="input" id="bairro" name="bairro" value="<?= e($val('bairro')) ?>" maxlength="80">
          </div>
          <div class="lg:col-span-3">
            <label class="label" for="cidade">Cidade<?= $marca('cidade') ?></label>
            <input class="<?= e(field_class('cidade')) ?>" id="cidade" name="cidade" value="<?= e($val('cidade')) ?>" maxlength="80"<?= field_aria('cidade') ?>>
            <input type="hidden" name="codigo_municipio" value="<?= e($val('codigo_municipio')) ?>">
            <?= error_for('cidade') ?>
          </div>
          <div class="lg:col-span-2">
            <label class="label" for="uf">UF<?= $marca('uf') ?></label>
            <select class="<?= e(field_class('uf', 'select')) ?>" id="uf" name="uf"<?= field_aria('uf') ?>><?= options(array_combine(Validator::UFS, Validator::UFS), $val('uf'), '—') ?></select>
            <?= error_for('uf') ?>
          </div>
          <div class="lg:col-span-4">
            <label class="label" for="telefone">Telefone</label>
            <input class="<?= e(field_class('telefone')) ?>" id="telefone" name="telefone" value="<?= e($val('telefone', 'phone')) ?>" data-mask="phone" inputmode="tel"<?= field_aria('telefone') ?>>
            <?= error_for('telefone') ?>
          </div>
          <div class="lg:col-span-8">
            <label class="label" for="email">E-mail</label>
            <input type="email" class="<?= e(field_class('email')) ?>" id="email" name="email" value="<?= e($val('email')) ?>" maxlength="190"<?= field_aria('email') ?>>
            <?= error_for('email') ?>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6">
      <a class="btn-ghost" href="<?= e(url('/admin/empresas')) ?>">Cancelar</a>
      <button type="submit" class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Salvar</button>
    </div>
  </form>

  <aside class="space-y-6">
    <?php if (!$novo): ?>
      <?php if ($tipo === 'EMPRESA'): ?>
        <div class="card">
          <div class="card-header"><h2 class="card-title">Filiais e unidades</h2>
            <a class="link text-sm" href="<?= e(url('/admin/empresas/novo?tipo=FILIAL&parent_id=' . $id)) ?>">Nova filial</a></div>
          <?php if (!$filhas): ?>
            <p class="card-body text-sm text-ink-muted">Nenhuma ainda. Crie uma <strong>unidade de negócio</strong> para separar resultados (ex.: Moldes novos × Manutenção) no rateio.</p>
          <?php else: ?>
            <ul class="divide-y divide-line text-sm">
              <?php foreach ($filhas as $f): ?>
                <li class="flex items-center justify-between gap-2 px-5 py-2"><a class="link truncate" href="<?= e(url('/admin/empresas/' . (int) $f['id'])) ?>"><?= e($f['nome']) ?></a>
                  <span class="text-xs text-ink-muted"><?= e(Empresas::TIPOS[$f['tipo']]) ?><?= (int) $f['ativo'] ? '' : ' · inativa' ?></span></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if ($fiscal): ?>
        <div class="card">
          <div class="card-header"><h2 class="card-title">Quem trabalha aqui</h2><a class="link text-sm" href="<?= e(url('/admin/usuarios/novo')) ?>">Novo usuário</a></div>
          <?php if (!$usuarios): ?>
            <p class="card-body text-sm text-ink-muted">Só quem tem acesso a todas as empresas.</p>
          <?php else: ?>
            <ul class="divide-y divide-line text-sm">
              <?php foreach ($usuarios as $u): ?>
                <li class="flex items-center justify-between gap-2 px-5 py-2"><a class="link truncate" href="<?= e(url('/admin/usuarios/' . (int) $u['id'])) ?>"><?= e($u['nome']) ?></a><span class="text-xs text-ink-muted"><?= e($u['perfil']) ?></span></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if ($tipo !== 'EMPRESA'): ?>
        <div class="card card-body">
          <?php if ((int) $emp['ativo']): ?>
            <form method="post" action="<?= e(url('/admin/empresas/' . $id . '/inativar')) ?>" data-motivo="Inativar <?= e((string) $emp['nome']) ?>" data-confirm-text="Ela sai da troca de empresa e das novas operações; documentos e histórico continuam. Informe o motivo." data-confirm-label="Inativar">
              <?= csrf_field() ?><button class="btn-danger-soft w-full"><?= icon('ban', 'h-4 w-4') ?>Inativar</button>
            </form>
          <?php else: ?>
            <form method="post" action="<?= e(url('/admin/empresas/' . $id . '/reativar')) ?>" data-motivo="Reativar <?= e((string) $emp['nome']) ?>" data-confirm-label="Reativar" data-confirm-tone="primary">
              <?= csrf_field() ?><button class="btn-secondary w-full"><?= icon('refresh', 'h-4 w-4') ?>Reativar</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <div class="card">
        <div class="card-header"><h2 class="card-title">Histórico</h2></div>
        <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?></div>
      </div>
    <?php endif; ?>
  </aside>
</div>
