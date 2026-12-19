<?php
/**
 * Diálogo "próxima atividade" pedido ao mover de etapa um negócio sem atividade pendente.
 * @var array<int,array{tipo:string,titulo:string,vencimento:string,etapa:string}> $sugestoes
 */
use Erp\Domain\Crm;

$tipos = Crm::TIPOS_ATIVIDADE;
unset($tipos['NOTA']);
?>
<dialog id="proxima-dialog" class="modal" aria-labelledby="proxima-title">
  <form method="dialog" data-proxima-form novalidate>
    <div class="modal-header">
      <div>
        <h2 class="modal-title" id="proxima-title">Próxima atividade</h2>
        <p class="mt-1 text-sm text-ink-muted" data-proxima-texto>Defina o próximo passo deste negócio antes de mudar de etapa.</p>
      </div>
      <button value="cancel" class="btn-icon btn-sm" aria-label="Fechar"><?= icon('x', 'h-4 w-4') ?></button>
    </div>
    <div class="modal-body form-grid">
      <div class="lg:col-span-4">
        <label class="label" for="px-tipo">Tipo</label>
        <select class="select" id="px-tipo" name="tipo"><?= options($tipos, 'LIGACAO') ?></select>
      </div>
      <div class="lg:col-span-8">
        <label class="label" for="px-venc">Quando <span class="text-bad">*</span></label>
        <input type="datetime-local" class="input" id="px-venc" name="vencimento" required>
        <p class="field-error hidden" data-erro="vencimento"></p>
      </div>
      <div class="lg:col-span-12">
        <label class="label" for="px-titulo">O que fazer <span class="text-bad">*</span></label>
        <input class="input" id="px-titulo" name="titulo" maxlength="160" required>
        <p class="field-error hidden" data-erro="titulo"></p>
        <p class="help">Sugestão da etapa — ajuste à vontade.</p>
      </div>
    </div>
    <div class="modal-footer">
      <button value="cancel" class="btn-secondary">Cancelar</button>
      <button value="ok" class="btn-primary" data-proxima-ok><?= icon('check', 'h-4 w-4') ?>Agendar e mover</button>
    </div>
  </form>
</dialog>
<script type="application/json" id="crm-sugestoes" nonce="<?= e(nonce()) ?>"><?= json_script($sugestoes) ?></script>
