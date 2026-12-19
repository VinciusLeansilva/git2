<?php
/**
 * Novo título / edição. Título gerado por venda, compra ou produção só altera vencimento, forma, conta, documento e observações.
 * @var \Erp\Core\View $this
 * @var string $title @var string $tipo @var string $rota @var array<string,mixed> $v @var array<string,mixed>|null $t
 * @var bool $manual @var array<string,mixed> $opcoes @var array<string,mixed>|null $excedido @var array<string,string> $intervalos @var int $maxParcelas
 */
use Erp\Http\Financeiro\Tela;

$this->layout('layouts/app', ['title' => $title]);
$receber = $tipo === 'RECEBER';
$base = '/financeiro/' . $rota;
$val = static fn (string $k): string => (string) (old($k, $v[$k] ?? '') ?? '');
$bloq = $manual ? '' : ' disabled';
$acao = $t ? url($base . '/' . (int) $t['id']) : url($base);
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'crumbs' => [[Tela::titulo($tipo), $base], [$t ? '#' . (int) $t['id'] : 'Novo']],
    'desc' => $t && !$manual ? 'Título gerado automaticamente (' . \Erp\Domain\Titulos::origemRotulo((string) $t['origem']) . '): valor, conta e rateio vêm do documento de origem.' : null,
]) ?>

<?php if ($excedido): ?>
  <section class="alert-warning mb-4" role="alert" aria-labelledby="orc-titulo">
    <h2 id="orc-titulo" class="font-semibold">Esta despesa passa do orçamento e a política é de bloqueio</h2>
    <ul class="mt-2 list-disc pl-5 text-sm">
      <?php foreach ($excedido['alertas'] as $a): ?>
        <li><?= e($a['centro_custo_nome']) ?> — <?= sprintf('%02d/%d', (int) $a['mes'], (int) $a['ano']) ?>: previsto <?= e(money($a['previsto'])) ?>, já realizado <?= e(money($a['realizado'])) ?>, com este lançamento <strong><?= e(money($a['novo'])) ?></strong> (excede <?= e(money($a['excedente'])) ?>).</li>
      <?php endforeach; ?>
    </ul>
    <p class="mt-2 text-sm">O título <strong>não foi gravado</strong>. Ajuste o valor/rateio ou peça aprovação ao controller: o título nasce quando a despesa for aprovada.</p>
    <div class="mt-3">
      <label class="label" for="justificativa">Justificativa para o controller <span class="req">*</span></label>
      <textarea class="<?= field_class('justificativa', 'textarea') ?>" id="justificativa" name="justificativa" form="form-titulo" rows="2" minlength="10" maxlength="500" placeholder="Ex.: troca emergencial do fuso da CNC parada, sem previsão no orçamento"><?= e((string) old('justificativa')) ?></textarea>
      <?= error_for('justificativa') ?>
      <button class="btn-primary btn-sm mt-2" form="form-titulo" formaction="<?= e(url($base . '/solicitar-aprovacao')) ?>" formnovalidate><?= icon('send', 'h-4 w-4') ?>Solicitar aprovação</button>
    </div>
  </section>
<?php endif; ?>

<form id="form-titulo" method="post" action="<?= e($acao) ?>" enctype="multipart/form-data" class="grid gap-4 lg:grid-cols-3" data-dirty-warn data-once data-fin-titulo>
  <?= csrf_field() ?>
  <?php if ($t): ?><input type="hidden" name="versao" value="<?= (int) $t['versao'] ?>"><?php endif; ?>
  <div class="space-y-4 lg:col-span-2">
    <section class="card">
      <div class="card-header"><h2 class="card-title">Dados do título</h2></div>
      <div class="card-body form-grid sm:grid-cols-2">
        <?= error_for('status') ?><?= error_for('orcamento') ?>
        <div class="sm:col-span-2">
          <label class="label" for="parceiro_nome"><?= $receber ? 'Cliente' : 'Fornecedor' ?></label>
          <input class="<?= field_class('parceiro_id') ?>" id="parceiro_nome" name="parceiro_nome" value="<?= e($val('parceiro_nome')) ?>" autocomplete="off" placeholder="Digite nome, fantasia ou CNPJ"
                 data-autocomplete="<?= e(url('/api/parceiros', ['papel' => $receber ? 'cliente' : 'fornecedor'])) ?>" data-target="#parceiro_id"<?= $bloq ?><?= field_aria('parceiro_id') ?>>
          <input type="hidden" id="parceiro_id" name="parceiro_id" value="<?= e($val('parceiro_id')) ?>">
          <?= error_for('parceiro_id') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="descricao">Descrição <span class="req">*</span></label>
          <input class="<?= field_class('descricao') ?>" id="descricao" name="descricao" maxlength="255" required value="<?= e($val('descricao')) ?>"
                 placeholder="<?= $receber ? 'Ex.: Molde de injeção 2 cavidades — pedido 1058' : 'Ex.: Tratamento térmico de postiços — NF 4521' ?>"<?= $bloq ?><?= field_aria('descricao') ?>>
          <?= error_for('descricao') ?>
        </div>
        <div>
          <label class="label" for="documento">Documento</label>
          <input class="input" id="documento" name="documento" maxlength="60" value="<?= e($val('documento')) ?>" placeholder="Nº da NF-e, boleto ou contrato">
          <p class="help">Aparece na lista e na busca: use o número da nota ou do pedido.</p>
        </div>
        <div>
          <label class="label" for="plano_conta_id">Conta do plano <span class="req">*</span></label>
          <select class="<?= field_class('plano_conta_id', 'select') ?>" id="plano_conta_id" name="plano_conta_id" required<?= $bloq ?><?= field_aria('plano_conta_id') ?>>
            <option value="">Escolha</option>
            <?php foreach ($opcoes['planos'] as $grupo => $contas): ?>
              <optgroup label="<?= e($grupo) ?>"><?= options($contas, $val('plano_conta_id')) ?></optgroup>
            <?php endforeach; ?>
          </select>
          <?= error_for('plano_conta_id') ?>
        </div>
        <div>
          <label class="label" for="valor_total">Valor total <span class="req">*</span></label>
          <div class="input-group"><span class="input-addon">R$</span>
            <input class="<?= field_class('valor_total') ?> input-num" id="valor_total" name="valor_total" inputmode="decimal" data-mask="money" required value="<?= e($val('valor_total')) ?>"<?= $bloq ?><?= field_aria('valor_total') ?>>
          </div>
          <?= error_for('valor_total') ?>
        </div>
        <div>
          <label class="label" for="data_competencia">Competência <span class="req">*</span></label>
          <input class="<?= field_class('data_competencia') ?>" type="date" id="data_competencia" name="data_competencia" required value="<?= e($val('data_competencia')) ?>"<?= $bloq ?><?= field_aria('data_competencia') ?>>
          <p class="help">Data do fato (entrega, serviço): define o mês na DRE.</p>
          <?= error_for('data_competencia') ?>
        </div>
        <div>
          <label class="label" for="data_emissao">Emissão</label>
          <input class="<?= field_class('data_emissao') ?>" type="date" id="data_emissao" name="data_emissao" value="<?= e($val('data_emissao')) ?>"<?= $bloq ?>>
          <?= error_for('data_emissao') ?>
        </div>
        <div>
          <label class="label" for="data_vencimento"><?= $t ? 'Vencimento' : 'Vencimento (1ª parcela)' ?> <span class="req">*</span></label>
          <input class="<?= field_class('data_vencimento') ?>" type="date" id="data_vencimento" name="data_vencimento" required value="<?= e($val('data_vencimento')) ?>"<?= field_aria('data_vencimento') ?>>
          <?= error_for('data_vencimento') ?>
        </div>
        <div>
          <label class="label" for="forma_pagamento_id">Forma prevista</label>
          <select class="<?= field_class('forma_pagamento_id', 'select') ?>" id="forma_pagamento_id" name="forma_pagamento_id"><?= options(array_column($opcoes['formas'], 'nome', 'id'), $val('forma_pagamento_id'), 'Não informada') ?></select>
          <?= error_for('forma_pagamento_id') ?>
        </div>
        <div>
          <label class="label" for="conta_financeira_id">Conta prevista</label>
          <select class="<?= field_class('conta_financeira_id', 'select') ?>" id="conta_financeira_id" name="conta_financeira_id"><?= options(array_column($opcoes['contas'], 'nome', 'id'), $val('conta_financeira_id'), 'Definir na baixa') ?></select>
          <?= error_for('conta_financeira_id') ?>
        </div>
      </div>
    </section>

    <?php if (!$t): ?>
      <?php $this->insert('financeiro/titulos/_parcelas', ['receber' => $receber, 'intervalos' => $intervalos, 'maxParcelas' => $maxParcelas]) ?>
    <?php endif; ?>
    <?php if ($manual): ?>
      <?php $this->insert('financeiro/titulos/_rateio', ['v' => $v, 'opcoes' => $opcoes]) ?>
    <?php endif; ?>
  </div>

  <aside class="space-y-4">
    <?php if (!$t): ?>
      <section class="card">
        <div class="card-header"><h2 class="card-title">Documento</h2></div>
        <div class="card-body">
          <label class="label" for="anexo">Nota, boleto ou contrato</label>
          <input class="<?= field_class('anexo') ?> file:mr-3 file:rounded file:border-0 file:bg-brand-50 file:px-3 file:py-1.5 file:text-brand-700" type="file" id="anexo" name="anexo" accept="application/pdf,image/jpeg,image/png,image/webp"<?= field_aria('anexo') ?>>
          <p class="help">PDF ou imagem até 10 MB. Fica guardado fora da área pública.</p>
          <?= error_for('anexo') ?>
        </div>
      </section>
    <?php endif; ?>
    <section class="card">
      <div class="card-header"><h2 class="card-title">Observações</h2></div>
      <div class="card-body">
        <label class="sr-only" for="observacoes">Observações</label>
        <textarea class="textarea" id="observacoes" name="observacoes" rows="4" maxlength="5000" placeholder="Condições combinadas, contato do financeiro do cliente…"><?= e($val('observacoes')) ?></textarea>
      </div>
    </section>
    <div class="card card-body sticky top-4 space-y-2">
      <button class="btn-primary w-full justify-center"><?= icon('check', 'h-4 w-4') ?><?= $t ? 'Salvar alterações' : 'Lançar título' ?></button>
      <a class="btn-ghost w-full justify-center" href="<?= e(url($t ? $base . '/' . (int) $t['id'] : $base)) ?>">Cancelar</a>
    </div>
  </aside>
</form>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/financeiro.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
