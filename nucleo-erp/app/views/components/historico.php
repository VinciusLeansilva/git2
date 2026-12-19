<?php
/**
 * Linha do tempo da auditoria de um registro.
 * @var list<array{id:int,acao:string,quando:string,usuario:?string,ip:?string,motivo:?string,mudancas:list<array{campo:string,antes:mixed,depois:mixed}>}> $itens  (Erp\Platform\Historico::de)
 * @var array<string,string>|null $rotulos  nome do campo => rótulo legível
 */
$rotulos ??= [];
$acoes = [
    'CRIAR' => ['Cadastro criado', 'plus', 'bg-good-soft text-good'],
    'EDITAR' => ['Alteração', 'edit', 'bg-brand-50 text-brand-700'],
    'INATIVAR' => ['Inativado', 'ban', 'bg-bad-soft text-bad'],
    'REATIVAR' => ['Reativado', 'refresh', 'bg-good-soft text-good'],
    'ESTORNAR' => ['Estorno', 'reply', 'bg-warn-soft text-warn'],
    'ESTORNAR_BAIXA' => ['Baixa estornada', 'reply', 'bg-warn-soft text-warn'],
    'EDITAR_GRADE' => ['Orçamento alterado', 'edit', 'bg-brand-50 text-brand-700'],
    'SOLICITAR' => ['Solicitação', 'send', 'bg-warn-soft text-warn'],
    'REJEITAR' => ['Rejeição', 'x-circle', 'bg-bad-soft text-bad'],
    'REMOVER' => ['Remoção', 'trash', 'bg-bad-soft text-bad'],
    'DESBLOQUEAR' => ['Desbloqueado', 'unlock', 'bg-good-soft text-good'],
    'RESETAR_2FA' => ['Verificação em duas etapas redefinida', 'shield', 'bg-warn-soft text-warn'],
    'REDEFINIR_SENHA' => ['Senha redefinida', 'key', 'bg-warn-soft text-warn'],
    'EXCLUIR' => ['Exclusão', 'trash', 'bg-bad-soft text-bad'],
    'ANEXAR' => ['Anexo incluído', 'paperclip', 'bg-slate-100 text-slate-700'],
    'REMOVER_ANEXO' => ['Anexo removido', 'paperclip', 'bg-slate-100 text-slate-700'],
    'CANCELAR' => ['Cancelamento', 'x-circle', 'bg-bad-soft text-bad'],
    'APROVAR' => ['Aprovação', 'check-circle', 'bg-good-soft text-good'],
    'BAIXAR' => ['Baixa', 'check', 'bg-good-soft text-good'],
];
$fmt = static function (mixed $v): string {
    if ($v === null || $v === '') {
        return '—';
    }
    if (is_bool($v)) {
        return $v ? 'Sim' : 'Não';
    }
    if (is_array($v)) {
        $v = json_encode($v, JSON_UNESCAPED_UNICODE);
    }
    $s = (string) $v;
    return mb_strlen($s) > 120 ? mb_substr($s, 0, 117) . '…' : $s;
};
?>
<?php if (!$itens): ?>
  <p class="py-6 text-center text-sm text-ink-muted">Nenhum registro na trilha de auditoria.</p>
<?php else: ?>
  <ol class="relative space-y-5 border-l border-line pl-6">
    <?php foreach ($itens as $h): ?>
      <?php [$rot, $ic, $cor] = $acoes[$h['acao']] ?? [ucfirst(mb_strtolower(str_replace('_', ' ', $h['acao']))), 'info', 'bg-ink/5 text-ink-soft']; ?>
      <li class="relative">
        <span class="absolute -left-[35px] flex h-6 w-6 items-center justify-center rounded-full ring-4 ring-surface <?= e($cor) ?>"><?= icon($ic, 'h-3.5 w-3.5') ?></span>
        <div class="flex flex-wrap items-baseline gap-x-2 text-sm">
          <span class="font-medium text-ink"><?= e($rot) ?></span>
          <span class="text-ink-muted">por <?= e($h['usuario'] ?: 'Sistema') ?></span>
          <time class="text-xs text-ink-faint" datetime="<?= e($h['quando']) ?>"><?= e(dt($h['quando'], 'd/m/Y H:i')) ?></time>
          <?php if ($h['ip']): ?><span class="font-mono text-[11px] text-ink-faint" title="Endereço IP">IP <?= e($h['ip']) ?></span><?php endif; ?>
        </div>
        <?php if ($h['motivo']): ?>
          <p class="mt-1 rounded-md bg-canvas px-3 py-2 text-sm text-ink-soft"><span class="font-medium">Justificativa:</span> <?= e($h['motivo']) ?></p>
        <?php endif; ?>
        <?php if ($h['mudancas']): ?>
          <dl class="mt-2 grid gap-1 text-xs sm:grid-cols-[minmax(120px,auto)_1fr]">
            <?php foreach (array_slice($h['mudancas'], 0, 20) as $m): ?>
              <dt class="text-ink-muted"><?= e($rotulos[$m['campo']] ?? $m['campo']) ?></dt>
              <dd class="min-w-0 break-words"><span class="text-ink-faint line-through"><?= e($fmt($m['antes'])) ?></span> <span aria-hidden="true">→</span><span class="sr-only">passou a ser</span> <span class="text-ink"><?= e($fmt($m['depois'])) ?></span></dd>
            <?php endforeach; ?>
          </dl>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ol>
<?php endif; ?>
