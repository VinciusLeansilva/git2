<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$v = static fn (string $k) => (string) old($k, (string) ($s[$k] ?? ''));
$chk = static fn (string $k): string => old_checked($k, ($s[$k] ?? '0') === '1') ? ' checked' : '';
$num = static fn (string $k): string => str_replace('.', ',', $v($k));
$secoes = ['empresa' => ['Dados da empresa', 'building'], 'gerais' => ['Gerais', 'cog'], 'vendas' => ['Vendas e estoque', 'cart'],
    'orcamento' => ['Política de orçamento', 'target'], 'seguranca' => ['Segurança', 'shield'], 'email' => ['E-mail', 'mail']];
if ($ehAdmin) {
    $secoes['perigo'] = ['Área de perigo', 'alert'];
}
$salvar = static fn (string $txt = 'Salvar'): string => '<div class="card-footer justify-end"><button class="btn-primary">' . icon('check', 'h-4 w-4') . e($txt) . '</button></div>';
?>
<?php $this->insert('components/page-header', [
    'title' => 'Configurações',
    'desc' => 'Regras que valem para todo o sistema. Cada alteração fica registrada na auditoria.',
    'crumbs' => [['Administração'], ['Configurações']],
]) ?>

<div class="grid gap-6 lg:grid-cols-[200px_1fr]">
  <nav class="min-w-0 lg:sticky lg:top-20 lg:self-start" aria-label="Seções">
    <ul class="flex gap-1 overflow-x-auto pb-1 text-sm lg:flex-col lg:overflow-visible scrollbar-thin">
      <?php foreach ($secoes as $id => [$rot, $ic]): ?>
        <li><a class="flex items-center gap-2 whitespace-nowrap rounded-md px-3 py-2 text-ink-soft hover:bg-surface hover:text-ink <?= $id === 'perigo' ? 'text-bad' : '' ?>" href="#<?= e($id) ?>"><?= icon($ic, 'h-4 w-4') ?><?= e($rot) ?></a></li>
      <?php endforeach; ?>
    </ul>
  </nav>

  <div class="min-w-0 space-y-6">
    <section id="empresa" class="card scroll-mt-20">
      <div class="card-header"><div><h2 class="card-title">Dados da empresa (emitente da NF-e)</h2><p class="card-subtitle">Razão social, CNPJ, IE, regime tributário e endereço saem na nota fiscal e nos documentos.</p></div></div>
      <div class="card-body flex flex-wrap items-center justify-between gap-4">
        <?php if ($matriz): ?>
          <dl class="grid flex-1 grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
            <div><dt class="text-ink-muted">Razão social</dt><dd><?= e((string) ($matriz['razao_social'] ?: $matriz['nome'])) ?></dd></div>
            <div><dt class="text-ink-muted">CNPJ</dt><dd class="whitespace-nowrap font-mono text-xs"><?= $matriz['cnpj'] ? e(doc_fmt($matriz['cnpj'])) : '<span class="text-warn">Não informado</span>' ?></dd></div>
            <div><dt class="text-ink-muted">IE</dt><dd class="font-mono text-xs"><?= $matriz['ie'] ? e((string) $matriz['ie']) : '<span class="text-warn">Não informada</span>' ?></dd></div>
            <div><dt class="text-ink-muted">Regime</dt><dd><?= e(\Erp\Domain\Fiscal\Tabelas::CRT[(int) $matriz['crt']] ?? '—') ?></dd></div>
          </dl>
          <a class="btn-<?= $pendencias ? 'primary' : 'secondary' ?>" href="<?= e(url('/admin/empresas/' . (int) $matriz['id'])) ?>"><?= icon('edit', 'h-4 w-4') ?><?= $pendencias ? 'Completar dados (' . count($pendencias) . ' pendentes)' : 'Editar dados da empresa' ?></a>
        <?php endif; ?>
      </div>
    </section>

    <form id="gerais" method="post" action="<?= e(url('/admin/configuracoes/gerais')) ?>" class="card scroll-mt-20" data-once novalidate>
      <?= csrf_field() ?>
      <div class="card-header"><h2 class="card-title">Gerais</h2></div>
      <div class="card-body form-grid">
        <div class="lg:col-span-5">
          <label class="label" for="app_nome">Nome do sistema</label>
          <input class="<?= e(field_class('app_nome')) ?>" id="app_nome" name="app_nome" value="<?= e($v('app_nome')) ?>" maxlength="120"<?= field_aria('app_nome') ?>>
          <p class="help">Aparece no topo, na aba do navegador e nos e-mails.</p><?= error_for('app_nome') ?>
        </div>
        <div class="lg:col-span-3">
          <label class="label" for="cor_primaria">Cor principal</label>
          <div class="flex gap-2"><input type="color" class="h-10 w-12 shrink-0 cursor-pointer rounded-md border border-line bg-surface" value="<?= e($v('cor_primaria')) ?>" aria-label="Escolher cor" data-cor-para="#cor_primaria">
            <input class="<?= e(field_class('cor_primaria')) ?> font-mono" id="cor_primaria" name="cor_primaria" value="<?= e($v('cor_primaria')) ?>" maxlength="7"<?= field_aria('cor_primaria') ?>></div>
          <?= error_for('cor_primaria') ?>
        </div>
        <div class="lg:col-span-4">
          <label class="label" for="empresa_email">E-mail de contato</label>
          <input type="email" class="<?= e(field_class('empresa_email')) ?>" id="empresa_email" name="empresa_email" value="<?= e($v('empresa_email')) ?>" maxlength="190"<?= field_aria('empresa_email') ?>>
          <?= error_for('empresa_email') ?>
        </div>
        <p class="text-xs text-ink-muted lg:col-span-12">Fuso horário: Brasília (America/Sao_Paulo) · Moeda: Real (R$). Valores sempre em centavos exatos.</p>
      </div>
      <?= $salvar() ?>
    </form>

    <form id="vendas" method="post" action="<?= e(url('/admin/configuracoes/vendas')) ?>" class="card scroll-mt-20" data-once novalidate>
      <?= csrf_field() ?>
      <div class="card-header"><h2 class="card-title">Vendas e estoque</h2></div>
      <div class="card-body form-grid">
        <div class="lg:col-span-4">
          <label class="label" for="vendas_validade_orcamento_dias">Validade padrão da proposta</label>
          <div class="input-group"><input class="<?= e(field_class('vendas_validade_orcamento_dias')) ?> input-num" id="vendas_validade_orcamento_dias" name="vendas_validade_orcamento_dias" value="<?= e($v('vendas_validade_orcamento_dias')) ?>" inputmode="numeric" maxlength="3"<?= field_aria('vendas_validade_orcamento_dias') ?>><span class="input-addon">dias</span></div>
          <?= error_for('vendas_validade_orcamento_dias') ?>
        </div>
        <div class="lg:col-span-4">
          <label class="label" for="vendas_desconto_max_percentual">Desconto máximo padrão</label>
          <div class="input-group"><input class="<?= e(field_class('vendas_desconto_max_percentual')) ?> input-num" id="vendas_desconto_max_percentual" name="vendas_desconto_max_percentual" value="<?= e($num('vendas_desconto_max_percentual')) ?>" data-mask="pct" inputmode="decimal"<?= field_aria('vendas_desconto_max_percentual') ?>><span class="input-addon">%</span></div>
          <p class="help">Quem tem limite próprio no cadastro de usuário usa o dele.</p><?= error_for('vendas_desconto_max_percentual') ?>
        </div>
        <div class="lg:col-span-4">
          <label class="label" for="vendas_aliquota_impostos">Impostos sobre a venda</label>
          <div class="input-group"><input class="<?= e(field_class('vendas_aliquota_impostos')) ?> input-num" id="vendas_aliquota_impostos" name="vendas_aliquota_impostos" value="<?= e($num('vendas_aliquota_impostos')) ?>" data-mask="pct" inputmode="decimal"<?= field_aria('vendas_aliquota_impostos') ?>><span class="input-addon">%</span></div>
          <p class="help">Estimativa gerencial (DAS do Simples) para a margem e a DRE.</p><?= error_for('vendas_aliquota_impostos') ?>
        </div>
        <div class="space-y-2 lg:col-span-12">
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="switch" name="vendas_reserva_estoque" value="1"<?= $chk('vendas_reserva_estoque') ?>>Reservar o estoque dos componentes quando o pedido é aprovado</label>
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="switch" name="estoque_permite_negativo" value="1"<?= $chk('estoque_permite_negativo') ?>>Permitir estoque negativo (não recomendado: distorce o custo médio)</label>
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="switch" name="lembrete_vencimentos" value="1"<?= $chk('lembrete_vencimentos') ?>>Avisar no sino os títulos que vencem hoje e os vencidos</label>
        </div>
      </div>
      <?= $salvar() ?>
    </form>

    <form id="orcamento" method="post" action="<?= e(url('/admin/configuracoes/orcamento')) ?>" class="card scroll-mt-20" data-once novalidate>
      <?= csrf_field() ?>
      <div class="card-header"><div><h2 class="card-title">Política de orçamento</h2><p class="card-subtitle">O que acontece quando uma despesa passa do orçado para a conta e o centro de custo no mês.</p></div></div>
      <div class="card-body form-grid">
        <fieldset class="lg:col-span-8">
          <legend class="label">Quando a despesa passa do orçamento</legend>
          <div class="grid gap-2 sm:grid-cols-2">
            <?php foreach (['ALERTA' => ['Alertar', 'Lança a despesa e avisa o gestor do centro de custo.'], 'BLOQUEIO' => ['Bloquear', 'Não lança: pede aprovação da controladoria antes.']] as $k => [$rot, $txt]): ?>
              <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-line p-3 has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50">
                <input type="radio" class="radio mt-0.5" name="orcamento_politica" value="<?= e($k) ?>"<?= $v('orcamento_politica') === $k ? ' checked' : '' ?>>
                <span><span class="block text-sm font-medium"><?= e($rot) ?></span><span class="block text-xs text-ink-muted"><?= e($txt) ?></span></span>
              </label>
            <?php endforeach; ?>
          </div>
          <?= error_for('orcamento_politica') ?>
        </fieldset>
        <div class="lg:col-span-4">
          <label class="label" for="orcamento_tolerancia_percentual">Tolerância</label>
          <div class="input-group"><input class="<?= e(field_class('orcamento_tolerancia_percentual')) ?> input-num" id="orcamento_tolerancia_percentual" name="orcamento_tolerancia_percentual" value="<?= e($num('orcamento_tolerancia_percentual')) ?>" data-mask="pct" inputmode="decimal"<?= field_aria('orcamento_tolerancia_percentual') ?>><span class="input-addon">%</span></div>
          <p class="help">Quanto pode passar do orçado antes de alertar ou bloquear.</p><?= error_for('orcamento_tolerancia_percentual') ?>
        </div>
      </div>
      <?= $salvar() ?>
    </form>

    <form id="seguranca" method="post" action="<?= e(url('/admin/configuracoes/seguranca')) ?>" class="card scroll-mt-20" data-once novalidate>
      <?= csrf_field() ?>
      <div class="card-header"><h2 class="card-title">Segurança</h2></div>
      <div class="card-body form-grid">
        <div class="lg:col-span-12">
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="switch" name="seg_2fa_obrigatorio_admin" value="1"<?= $chk('seg_2fa_obrigatorio_admin') ?>>Verificação em duas etapas obrigatória para administradores (não podem desativá-la)</label>
        </div>
        <div class="lg:col-span-4">
          <label class="label" for="seg_inatividade_minutos">Encerrar a sessão após inatividade de</label>
          <div class="input-group"><input class="<?= e(field_class('seg_inatividade_minutos')) ?> input-num" id="seg_inatividade_minutos" name="seg_inatividade_minutos" value="<?= e($v('seg_inatividade_minutos')) ?>" inputmode="numeric" maxlength="4"<?= field_aria('seg_inatividade_minutos') ?>><span class="input-addon">min</span></div>
          <?= error_for('seg_inatividade_minutos') ?>
        </div>
        <div class="lg:col-span-4">
          <label class="label" for="seg_sessao_max_horas">Duração máxima da sessão</label>
          <div class="input-group"><input class="<?= e(field_class('seg_sessao_max_horas')) ?> input-num" id="seg_sessao_max_horas" name="seg_sessao_max_horas" value="<?= e($v('seg_sessao_max_horas')) ?>" inputmode="numeric" maxlength="2"<?= field_aria('seg_sessao_max_horas') ?>><span class="input-addon">horas</span></div>
          <?= error_for('seg_sessao_max_horas') ?>
        </div>
        <p class="text-xs text-ink-muted lg:col-span-12">Política de senha: mínimo de 10 caracteres com letras e números, sem conter nome ou e-mail; 5 tentativas erradas bloqueiam por 15 minutos. Usuários novos recebem senha provisória e trocam no primeiro acesso.</p>
      </div>
      <?= $salvar() ?>
    </form>

    <div id="email" class="card scroll-mt-20">
      <form method="post" action="<?= e(url('/admin/configuracoes/email')) ?>" data-once novalidate>
        <?= csrf_field() ?>
        <div class="card-header"><div><h2 class="card-title">E-mail</h2>
          <p class="card-subtitle">Usado para acesso de usuários, propostas, NF-e e avisos.<?= (int) ($emailFila['fila'] ?? 0) > 0 ? ' ' . e(plural((int) $emailFila['fila'], 'mensagem aguardando', 'mensagens aguardando')) . ' na fila' . ((int) $emailFila['falhas'] > 0 ? ', ' . (int) $emailFila['falhas'] . ' com falha' : '') . '.' : '' ?></p></div></div>
        <div class="card-body form-grid">
          <div class="lg:col-span-4">
            <label class="label" for="mail_transport">Forma de envio</label>
            <select class="<?= e(field_class('mail_transport', 'select')) ?>" id="mail_transport" name="mail_transport"><?= options(['mail' => 'Servidor da hospedagem (mail)', 'smtp' => 'SMTP (Gmail, Outlook, provedor)', 'log' => 'Não enviar (só registrar)'], $v('mail_transport')) ?></select>
            <?= error_for('mail_transport') ?>
          </div>
          <div class="lg:col-span-4">
            <label class="label" for="mail_from">E-mail do remetente</label>
            <input type="email" class="<?= e(field_class('mail_from')) ?>" id="mail_from" name="mail_from" value="<?= e($v('mail_from')) ?>" maxlength="190"<?= field_aria('mail_from') ?>><?= error_for('mail_from') ?>
          </div>
          <div class="lg:col-span-4">
            <label class="label" for="mail_from_name">Nome do remetente</label>
            <input class="input" id="mail_from_name" name="mail_from_name" value="<?= e($v('mail_from_name')) ?>" maxlength="120" placeholder="TechMold's">
          </div>
          <div class="form-grid lg:col-span-12" data-show-if="mail_transport=smtp">
            <div class="lg:col-span-5"><label class="label" for="smtp_host">Servidor SMTP</label><input class="<?= e(field_class('smtp_host')) ?>" id="smtp_host" name="smtp_host" value="<?= e($v('smtp_host')) ?>" placeholder="smtp.hostinger.com"<?= field_aria('smtp_host') ?>><?= error_for('smtp_host') ?></div>
            <div class="lg:col-span-2"><label class="label" for="smtp_port">Porta</label><input class="<?= e(field_class('smtp_port')) ?> input-num" id="smtp_port" name="smtp_port" value="<?= e($v('smtp_port')) ?>" inputmode="numeric"<?= field_aria('smtp_port') ?>><?= error_for('smtp_port') ?></div>
            <div class="lg:col-span-2"><label class="label" for="smtp_encryption">Criptografia</label><select class="select" id="smtp_encryption" name="smtp_encryption"><?= options(['ssl' => 'SSL', 'tls' => 'TLS', '' => 'Nenhuma'], $v('smtp_encryption')) ?></select></div>
            <div class="lg:col-span-6"><label class="label" for="smtp_user">Usuário</label><input class="input" id="smtp_user" name="smtp_user" value="<?= e($v('smtp_user')) ?>" autocomplete="off"></div>
            <div class="lg:col-span-6"><label class="label" for="smtp_pass">Senha</label><input type="password" class="input" id="smtp_pass" name="smtp_pass" value="" autocomplete="new-password" placeholder="<?= $smtpSenhaDefinida ? 'Gravada — deixe em branco para manter' : '' ?>"><p class="help">Fica cifrada no banco.</p></div>
          </div>
        </div>
        <?= $salvar('Salvar e-mail') ?>
      </form>
      <form method="post" action="<?= e(url('/admin/configuracoes/email/testar')) ?>" class="flex flex-wrap items-end gap-2 border-t border-line px-5 py-4" data-once novalidate>
        <?= csrf_field() ?>
        <div class="min-w-[240px] flex-1">
          <label class="label" for="email_teste">Enviar um e-mail de teste para</label>
          <input type="email" class="<?= e(field_class('email_teste')) ?>" id="email_teste" name="email_teste" value="<?= e((string) old('email_teste', (string) (\Erp\Platform\Auth::user()['email'] ?? ''))) ?>"<?= field_aria('email_teste') ?>><?= error_for('email_teste') ?>
        </div>
        <button class="btn-secondary"><?= icon('send', 'h-4 w-4') ?>Enviar teste</button>
        <?php if (($s['mail_tested_at'] ?? '') !== ''): ?><p class="w-full text-xs text-ink-muted">Último teste: <?= e(dt($s['mail_tested_at'])) ?>.</p><?php endif; ?>
      </form>
    </div>

    <?php if ($ehAdmin): ?>
      <section id="perigo" class="card scroll-mt-20 border-bad/40">
        <div class="card-header"><div><h2 class="card-title text-bad">Área de perigo — remover dados de demonstração</h2>
          <p class="card-subtitle">Apaga as vendas, compras, produtos, clientes, títulos, máquinas e ordens de produção marcados como demonstração. O plano de contas, os centros de custo, as formas de pagamento, os usuários e as configurações ficam.</p></div></div>
        <div class="card-body space-y-4">
          <?php if ($removidos): ?>
            <div class="alert alert-success"><?= icon('check-circle', 'h-5 w-5 shrink-0') ?><div><p class="font-medium">Removido:</p>
              <ul class="mt-1 grid gap-x-6 text-sm sm:grid-cols-2"><?php foreach ($removidos as $k => $n): ?><?php if ((int) $n > 0): ?><li class="flex justify-between gap-3"><span><?= e(str_replace('_', ' ', ucfirst((string) $k))) ?></span><span class="tnum"><?= number_format((int) $n, 0, ',', '.') ?></span></li><?php endif; ?><?php endforeach; ?></ul></div></div>
          <?php endif; ?>
          <?php if (!$demo): ?>
            <p class="text-sm text-ink-muted">Não há dados de demonstração no sistema.</p>
          <?php elseif ($periodoFechado): ?>
            <div class="alert alert-warning"><?= icon('lock', 'h-5 w-5 shrink-0') ?><p class="text-sm">Já existe período fechado; os dados de demonstração não podem mais ser removidos (ficaram dentro da contabilidade fechada).</p></div>
          <?php else: ?>
            <div class="table-wrap"><table class="table table-compact max-w-md"><thead><tr><th>Sai</th><th class="text-right">Registros</th></tr></thead><tbody>
              <?php foreach ($demo as $rot => $n): ?><tr><td><?= e($rot) ?></td><td class="text-right tnum"><?= number_format($n, 0, ',', '.') ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
            <form method="post" action="<?= e(url('/admin/configuracoes/remover-demonstracao')) ?>" class="form-grid" data-once novalidate>
              <?= csrf_field() ?>
              <div class="lg:col-span-8">
                <label class="label" for="motivo">Justificativa <span class="text-bad">*</span></label>
                <input class="<?= e(field_class('motivo')) ?>" id="motivo" name="motivo" value="<?= e((string) old('motivo')) ?>" maxlength="500" placeholder="Ex.: Início da operação real da TechMold's"<?= field_aria('motivo') ?>><?= error_for('motivo') ?>
              </div>
              <div class="lg:col-span-4">
                <label class="label" for="confirmacao">Digite REMOVER para confirmar</label>
                <input class="<?= e(field_class('confirmacao')) ?> font-mono" id="confirmacao" name="confirmacao" value="" autocomplete="off"<?= field_aria('confirmacao') ?>><?= error_for('confirmacao') ?><?= error_for('demo') ?>
              </div>
              <div class="lg:col-span-12 flex justify-end"><button class="btn-danger"><?= icon('trash', 'h-4 w-4') ?>Remover dados de demonstração</button></div>
            </form>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>
  </div>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/admin.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
