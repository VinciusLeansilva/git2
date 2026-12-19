<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Crm;

$this->layout('layouts/app', ['title' => $title]);
$novo = empty($o['id']);
$id = (int) ($o['id'] ?? 0);
$action = $novo ? url('/crm/oportunidades') : url('/crm/oportunidades/' . $id);
$voltar = $novo ? url('/crm') : url('/crm/oportunidades/' . $id);
$val = static fn (string $k, string $fmt = '') => old($k, match ($fmt) {
    'money' => isset($o[$k]) && $o[$k] !== null ? money_input($o[$k]) : '',
    'phone' => phone_fmt($o[$k] ?? null),
    'int' => isset($o[$k]) && $o[$k] !== null ? number_format((int) $o[$k], 0, ',', '.') : '',
    default => (string) ($o[$k] ?? ''),
});
$fechada = !$novo && ($o['status'] ?? 'ABERTA') !== 'ABERTA';
$tipos = Crm::TIPOS_ATIVIDADE;
unset($tipos['NOTA']);
?>
<?php $this->insert('components/page-header', [
    'title' => $novo ? 'Nova oportunidade' : 'Editar oportunidade',
    'desc' => $novo ? 'Registre a RFQ do cliente: peça, material, cavidades e prazo desejado. A próxima atividade já fica agendada.' : $o['titulo'],
    'crumbs' => [['CRM', '/crm'], $novo ? ['Nova oportunidade'] : [$o['titulo'], '/crm/oportunidades/' . $id], ...($novo ? [] : [['Editar']])],
]) ?>

<form method="post" action="<?= e($action) ?>" class="space-y-6" data-once data-dirty-warn novalidate>
  <?= csrf_field() ?>
  <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $o['versao'] ?>"><?php endif; ?>

  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Negócio</h2><p class="card-subtitle">Quem é o cliente, quanto vale e quando deve fechar.</p></div></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-12">
        <label class="label" for="titulo">Oportunidade <span class="text-bad">*</span></label>
        <input class="<?= e(field_class('titulo')) ?>" id="titulo" name="titulo" value="<?= e($val('titulo')) ?>" maxlength="160" placeholder="Ex.: Molde 4 cavidades — tampa flip-top 28 mm"<?= $novo ? ' autofocus' : '' ?><?= field_aria('titulo') ?>>
        <?= error_for('titulo') ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="cliente-busca">Cliente</label>
        <input class="<?= e(field_class('parceiro_id')) ?>" id="cliente-busca" name="cliente_busca" value="<?= e(old('cliente_busca', (string) ($o['cliente'] ?? ''))) ?>" placeholder="Nome, fantasia ou CNPJ do cliente cadastrado"
          data-autocomplete="/api/parceiros?papel=cliente" data-target="#parceiro_id" data-min-chars="2" autocomplete="off"<?= field_aria('parceiro_id') ?>>
        <input type="hidden" id="parceiro_id" name="parceiro_id" value="<?= e($val('parceiro_id')) ?>">
        <p class="help">Ainda não é cliente? Preencha o contato avulso ao lado.</p>
        <?= error_for('parceiro_id') ?>
      </div>
      <div class="lg:col-span-6">
        <label class="label" for="contato_nome">Contato (comprador / engenharia)</label>
        <input class="<?= e(field_class('contato_nome')) ?>" id="contato_nome" name="contato_nome" value="<?= e($val('contato_nome')) ?>" maxlength="120" placeholder="Nome de quem enviou a RFQ">
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="contato_telefone">Telefone / WhatsApp</label>
        <input class="<?= e(field_class('contato_telefone')) ?>" id="contato_telefone" name="contato_telefone" value="<?= e($val('contato_telefone', 'phone')) ?>" data-mask="phone" inputmode="tel" autocomplete="off"<?= field_aria('contato_telefone') ?>>
        <?= error_for('contato_telefone') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="contato_email">E-mail do contato</label>
        <input type="email" class="<?= e(field_class('contato_email')) ?>" id="contato_email" name="contato_email" value="<?= e($val('contato_email')) ?>" maxlength="190" autocomplete="off"<?= field_aria('contato_email') ?>>
        <?= error_for('contato_email') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="valor_estimado">Valor estimado</label>
        <div class="input-group">
          <span class="input-addon">R$</span>
          <input class="<?= e(field_class('valor_estimado')) ?> input-num" id="valor_estimado" name="valor_estimado" value="<?= e($val('valor_estimado', 'money')) ?>" data-mask="money" inputmode="decimal" autocomplete="off"<?= field_aria('valor_estimado') ?><?= $fechada ? ' readonly' : '' ?>>
        </div>
        <?= error_for('valor_estimado') ?>
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="previsao_fechamento">Previsão de fechamento</label>
        <input type="date" class="<?= e(field_class('previsao_fechamento')) ?>" id="previsao_fechamento" name="previsao_fechamento" value="<?= e($val('previsao_fechamento')) ?>"<?= field_aria('previsao_fechamento') ?>>
        <?= error_for('previsao_fechamento') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="etapa_id">Etapa do funil</label>
        <select class="<?= e(field_class('etapa_id', 'select')) ?>" id="etapa_id" name="etapa_id"<?= field_aria('etapa_id') ?><?= $fechada ? ' disabled' : '' ?>>
          <?php foreach ($etapas as $e): ?>
            <option value="<?= (int) $e['id'] ?>"<?= (string) $val('etapa_id') === (string) $e['id'] ? ' selected' : '' ?>><?= e($e['nome']) ?> (<?= (int) $e['probabilidade'] ?>%)</option>
          <?php endforeach; ?>
        </select>
        <?php if ($fechada): ?><input type="hidden" name="etapa_id" value="<?= (int) $o['etapa_id'] ?>"><?php endif; ?>
        <?= error_for('etapa_id') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="responsavel_id">Responsável</label>
        <select class="<?= e(field_class('responsavel_id', 'select')) ?>" id="responsavel_id" name="responsavel_id"<?= field_aria('responsavel_id') ?>>
          <?= options($responsaveis, $val('responsavel_id'), 'Ninguém') ?>
        </select>
        <?= error_for('responsavel_id') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="origem">Origem</label>
        <select class="select" id="origem" name="origem"><?= options($origens, $val('origem'), '—') ?></select>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Dados da RFQ</h2><p class="card-subtitle">O que o cliente pediu na cotação — vai junto para a proposta técnica.</p></div></div>
    <div class="card-body form-grid">
      <div class="lg:col-span-3">
        <label class="label" for="rfq_referencia">Nº da RFQ do cliente</label>
        <input class="input font-mono" id="rfq_referencia" name="rfq_referencia" value="<?= e($val('rfq_referencia')) ?>" maxlength="60" autocomplete="off">
      </div>
      <div class="lg:col-span-5">
        <label class="label" for="rfq_peca">Peça / produto</label>
        <input class="input" id="rfq_peca" name="rfq_peca" value="<?= e($val('rfq_peca')) ?>" maxlength="160" placeholder="Ex.: tampa flip-top 28 mm">
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="rfq_material">Material da peça</label>
        <input class="input" id="rfq_material" name="rfq_material" value="<?= e($val('rfq_material')) ?>" maxlength="80" placeholder="Ex.: PP, ABS, aço SAE 1020 # 2 mm">
      </div>
      <div class="lg:col-span-3">
        <label class="label" for="rfq_cavidades">Nº de cavidades</label>
        <input class="<?= e(field_class('rfq_cavidades')) ?> input-num" id="rfq_cavidades" name="rfq_cavidades" value="<?= e($val('rfq_cavidades')) ?>" inputmode="numeric" maxlength="3" autocomplete="off"<?= field_aria('rfq_cavidades') ?>>
        <?= error_for('rfq_cavidades') ?>
      </div>
      <div class="lg:col-span-4">
        <label class="label" for="rfq_volume_anual">Volume anual</label>
        <div class="input-group">
          <input class="<?= e(field_class('rfq_volume_anual')) ?> input-num" id="rfq_volume_anual" name="rfq_volume_anual" value="<?= e($val('rfq_volume_anual', 'int')) ?>" inputmode="numeric" maxlength="13" autocomplete="off"<?= field_aria('rfq_volume_anual') ?>>
          <span class="input-addon">peças/ano</span>
        </div>
        <?= error_for('rfq_volume_anual') ?>
      </div>
      <div class="lg:col-span-5">
        <label class="label" for="rfq_prazo_desejado">Prazo desejado pelo cliente</label>
        <input type="date" class="<?= e(field_class('rfq_prazo_desejado')) ?>" id="rfq_prazo_desejado" name="rfq_prazo_desejado" value="<?= e($val('rfq_prazo_desejado')) ?>"<?= field_aria('rfq_prazo_desejado') ?>>
        <?= error_for('rfq_prazo_desejado') ?>
      </div>
      <div class="lg:col-span-12">
        <label class="label" for="observacoes">Observações</label>
        <textarea class="textarea" id="observacoes" name="observacoes" rows="3" maxlength="5000" placeholder="Tolerâncias críticas, acabamento (polimento, textura), canal quente, aço exigido, try-out…"><?= e($val('observacoes')) ?></textarea>
      </div>
    </div>
  </div>

  <?php if ($novo): ?>
    <div class="card">
      <div class="card-header"><div><h2 class="card-title">Próxima atividade</h2><p class="card-subtitle">Nenhum negócio sem próximo passo. Sugerimos o mais comum para a etapa.</p></div></div>
      <div class="card-body form-grid">
        <div class="lg:col-span-3">
          <label class="label" for="proxima_tipo">Tipo</label>
          <select class="<?= e(field_class('proxima_tipo', 'select')) ?>" id="proxima_tipo" name="proxima_tipo"><?= options($tipos, old('proxima_tipo', $sugestao['tipo'] ?? 'LIGACAO')) ?></select>
          <?= error_for('proxima_tipo') ?>
        </div>
        <div class="lg:col-span-6">
          <label class="label" for="proxima_titulo">O que fazer <span class="text-bad">*</span></label>
          <input class="<?= e(field_class('proxima_titulo')) ?>" id="proxima_titulo" name="proxima_titulo" value="<?= e(old('proxima_titulo', $sugestao['titulo'] ?? '')) ?>" maxlength="160"<?= field_aria('proxima_titulo') ?>>
          <?= error_for('proxima_titulo') ?>
        </div>
        <div class="lg:col-span-3">
          <label class="label" for="proxima_vencimento">Quando <span class="text-bad">*</span></label>
          <input type="datetime-local" class="<?= e(field_class('proxima_vencimento')) ?>" id="proxima_vencimento" name="proxima_vencimento" value="<?= e(old('proxima_vencimento', str_replace(' ', 'T', $sugestao['vencimento'] ?? ''))) ?>"<?= field_aria('proxima_vencimento') ?>>
          <?= error_for('proxima_vencimento') ?>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6">
    <a class="btn-ghost" href="<?= e($voltar) ?>">Cancelar</a>
    <?php if ($novo): ?><button type="submit" class="btn-secondary" name="_depois" value="novo">Salvar e cadastrar outra</button><?php endif; ?>
    <button type="submit" class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Salvar</button>
  </div>
</form>
