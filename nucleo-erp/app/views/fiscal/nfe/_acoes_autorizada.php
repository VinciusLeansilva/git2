<?php
/**
 * Cancelamento (24 h) e carta de correção de uma nota autorizada.
 * @var array<string,mixed> $n
 * @var ?int $horasCancelar
 */
$id = (int) $n['id'];
?>
<div class="mb-6 grid gap-4 lg:grid-cols-2">
  <?php if ($podeEmitir): ?>
    <form method="post" action="<?= e(url('/fiscal/nfe/' . $id . '/email')) ?>" class="card card-body flex flex-wrap items-end gap-3 lg:col-span-2" data-once>
      <?= csrf_field() ?>
      <div class="min-w-[16rem] flex-1">
        <label class="label" for="email-nfe">Enviar XML e DANFE ao cliente</label>
        <input class="<?= field_class('email') ?>" type="text" inputmode="email" id="email-nfe" name="email" maxlength="190"
               value="<?= e((string) old('email', $n['destinatario_email'] ?? '')) ?>" placeholder="compras@cliente.com.br, fiscal@cliente.com.br" <?= field_aria('email') ?>>
        <?= error_for('email') ?>
        <p class="mt-1 text-xs text-ink-soft">O e-mail leva links assinados (válidos por 60 dias) para baixar o XML e abrir o DANFE<?= $n['email_enviado_em'] ? ' · último envio em ' . e(dt($n['email_enviado_em'])) . ' para ' . e((string) $n['email_enviado_para']) : '' ?>.</p>
      </div>
      <button class="btn-secondary"><?= icon('mail', 'h-4 w-4') ?><?= $n['email_enviado_em'] ? 'Enviar de novo' : 'Enviar por e-mail' ?></button>
    </form>
    <details class="card group self-start" <?= has_error('correcao') || has_error('confirmar_vedacao') ? 'open' : '' ?>>
      <summary class="card-header cursor-pointer list-none">
        <span class="card-title flex items-center gap-2"><?= icon('edit', 'h-4 w-4') ?>Carta de correção</span>
        <span class="text-sm text-ink-muted">para erros que não mexem em valores</span>
      </summary>
      <form method="post" action="<?= e(url('/fiscal/nfe/' . $id . '/carta-correcao')) ?>" class="card-body space-y-3" data-once>
        <?= csrf_field() ?>
        <p class="text-xs text-ink-soft">Não pode corrigir: base de cálculo, alíquota, preço, quantidade ou valor; dados que mudem o remetente ou o destinatário; data de emissão ou de saída.
          Cada nova carta substitui a anterior — repita nela tudo o que continua valendo.</p>
        <div>
          <label class="label" for="correcao">Correção</label>
          <textarea class="<?= field_class('correcao', 'textarea') ?>" id="correcao" name="correcao" rows="3" minlength="15" maxlength="1000" required
                    placeholder="Ex.: Onde se lê espécie VOLUME, leia-se CAIXA DE MADEIRA; peso bruto 182,500 kg." <?= field_aria('correcao') ?>><?= e((string) old('correcao')) ?></textarea>
          <?= error_for('correcao') ?>
        </div>
        <?php if (has_error('confirmar_vedacao')): ?>
          <label class="flex items-start gap-2 rounded-md border border-warn/40 bg-warn/5 p-3 text-sm">
            <input type="checkbox" class="checkbox mt-0.5" name="confirmar_vedacao" value="1">
            <span>Confirmo que a carta <strong>não altera</strong> valor, quantidade, imposto, datas nem troca o emitente ou o destinatário — só cita esses dados.
              <span class="mt-1 block text-xs text-ink-soft"><?= e((string) (\Erp\Core\Session::errors()['confirmar_vedacao'] ?? '')) ?></span></span>
          </label>
        <?php endif; ?>
        <button class="btn-secondary"><?= icon('send', 'h-4 w-4') ?>Registrar carta de correção</button>
      </form>
    </details>
  <?php endif; ?>
  <?php if ($podeCancelar): ?>
    <details class="card self-start" <?= has_error('justificativa') ? 'open' : '' ?>>
      <summary class="card-header cursor-pointer list-none">
        <span class="card-title flex items-center gap-2 <?= $horasCancelar ? 'text-bad' : 'text-ink-muted' ?>"><?= icon('x-circle', 'h-4 w-4') ?>Cancelar a NF-e</span>
        <span class="text-sm <?= $horasCancelar && $horasCancelar <= 3 ? 'font-medium text-warn' : 'text-ink-muted' ?>"><?= $horasCancelar ? 'prazo: mais ' . e(plural($horasCancelar, 'hora', 'horas')) : 'prazo de 24 h encerrado' ?></span>
      </summary>
      <?php if ($horasCancelar): ?>
        <form method="post" action="<?= e(url('/fiscal/nfe/' . $id . '/cancelar')) ?>" class="card-body space-y-3" data-once data-confirm="Cancelar a NF-e nº <?= (int) $n['numero'] ?> na SEFAZ?" data-confirm-text="O cancelamento não pode ser desfeito." data-confirm-label="Cancelar NF-e">
          <?= csrf_field() ?>
          <p class="text-xs text-ink-soft">Cancelar a nota <strong>não</strong> cancela a venda nem devolve o estoque<?= $n['venda_id'] ? ' — se for o caso, <a class="link" href="' . e(url('/vendas/' . (int) $n['venda_id'])) . '">cancele a venda</a> depois' : '' ?>.</p>
          <div>
            <label class="label" for="justificativa">Justificativa (15 a 255 caracteres)</label>
            <textarea class="<?= field_class('justificativa', 'textarea') ?>" id="justificativa" name="justificativa" rows="2" minlength="15" maxlength="255" required
                      placeholder="Ex.: Pedido cancelado pelo cliente antes da saída do molde" <?= field_aria('justificativa') ?>><?= e((string) old('justificativa')) ?></textarea>
            <?= error_for('justificativa') ?>
          </div>
          <button class="btn-danger"><?= icon('x-circle', 'h-4 w-4') ?>Cancelar NF-e</button>
        </form>
      <?php else: ?>
        <p class="card-body text-sm text-ink-soft">Depois de 24 h da autorização a SEFAZ não aceita mais o cancelamento. Use uma nota de entrada (devolução) ou, se o erro não mexe em valores, a carta de correção. Na dúvida, fale com o contador.</p>
      <?php endif; ?>
    </details>
  <?php endif; ?>
</div>
