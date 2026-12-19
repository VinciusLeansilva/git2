<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Crm;
use Erp\Support\Dec;
use Erp\Support\Status;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $o['id'];
$aberta = $o['status'] === 'ABERTA';
$valor = Dec::cents((string) $o['valor_estimado']);
$tel = $o['parceiro_id'] ? ($o['cliente_celular'] ?: ($o['contato_telefone'] ?: $o['cliente_telefone'])) : $o['contato_telefone'];
$email = $o['contato_email'] ?: ($o['cliente_email'] ?? null);
$nomeContato = $o['contato_nome'] ?: ($o['cliente'] ?? '');
$dias = $o['etapa_desde'] ? max(0, (int) floor((time() - strtotime((string) $o['etapa_desde'])) / 86400)) : null;
$agora = date('Y-m-d H:i:s');
$tipos = Crm::TIPOS_ATIVIDADE;
$tiposAgendar = $tipos;
unset($tiposAgendar['NOTA']);
$msgWhats = 'Olá' . ($nomeContato !== '' ? ' ' . explode(' ', $nomeContato)[0] : '') . ', aqui é ' . explode(' ', \Erp\Platform\Auth::nome())[0] . ' da ' . (empresa_atual()['nome'] ?? app_name()) . '. Sobre "' . $o['titulo'] . '": ';

$acoes = '';
if ($podeEditar && $aberta) {
    $acoes .= '<button type="button" class="btn-success" data-dialog-open="#ganhar-dialog">' . icon('check-circle', 'h-4 w-4') . 'Ganhar</button>';
    $acoes .= '<button type="button" class="btn-danger-soft" data-dialog-open="#perder-dialog">' . icon('x-circle', 'h-4 w-4') . 'Perder</button>';
}
if ($podeEditar) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/crm/oportunidades/' . $id . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
}
$rotulos = [
    'titulo' => 'Oportunidade', 'parceiro_id' => 'Cliente (código)', 'contato_nome' => 'Contato', 'contato_telefone' => 'Telefone', 'contato_email' => 'E-mail',
    'responsavel_id' => 'Responsável (código)', 'etapa_id' => 'Etapa (código)', 'etapa' => 'Etapa', 'valor_estimado' => 'Valor estimado',
    'previsao_fechamento' => 'Previsão de fechamento', 'origem' => 'Origem', 'status' => 'Situação', 'motivo_perda' => 'Motivo da perda',
    'motivo_perda_tipo' => 'Categoria da perda', 'venda_id' => 'Proposta (código)', 'ordem' => 'Posição na coluna', 'observacoes' => 'Observações',
    'fechada_em' => 'Fechada em', 'rfq_referencia' => 'Nº da RFQ', 'rfq_peca' => 'Peça', 'rfq_material' => 'Material', 'rfq_cavidades' => 'Cavidades',
    'rfq_volume_anual' => 'Volume anual', 'rfq_prazo_desejado' => 'Prazo desejado', 'etapa_desde' => 'Na etapa desde', 'empresa_id' => 'Empresa',
];
?>
<?php $this->insert('components/page-header', [
    'title' => $o['titulo'],
    'desc' => implode(' · ', array_filter([$o['cliente'] ?: ($o['contato_nome'] ? $o['contato_nome'] . ' (contato avulso)' : null), $o['rfq_referencia'] ? 'RFQ ' . $o['rfq_referencia'] : null, $o['origem']])),
    'crumbs' => [['CRM', '/crm'], ['Oportunidades', '/crm/oportunidades'], [$o['titulo']]],
    'actions' => $acoes,
]) ?>

<div class="mb-4 flex flex-wrap items-center gap-2">
  <?= badge($o['status'], Crm::STATUS) ?>
  <?= demo_badge($o) ?>
  <?php if ($o['responsavel']): ?><span class="badge badge-gray"><?= icon('user', 'h-3 w-3') ?><?= e($o['responsavel']) ?></span><?php endif; ?>
</div>

<?php if ($o['status'] === 'PERDIDA'): ?>
  <div class="alert alert-error mb-4" role="status">
    <?= icon('x-circle', 'h-5 w-5 shrink-0') ?>
    <div class="flex-1">
      <p class="font-medium">Perdida em <?= e(dt($o['fechada_em'])) ?><?= $o['motivo_perda_tipo'] ? ' — ' . e($o['motivo_perda_tipo']) : '' ?>.</p>
      <?php if ($o['motivo_perda']): ?><p class="text-sm"><?= e($o['motivo_perda']) ?></p><?php endif; ?>
    </div>
    <?php if ($podeEditar): ?>
      <form method="post" action="<?= e(url('/crm/oportunidades/' . $id . '/reabrir')) ?>" data-motivo="Reabrir a oportunidade" data-confirm-text="Ela volta ao funil na etapa em que estava. Informe o motivo (ex.: cliente pediu nova cotação)." data-confirm-label="Reabrir" data-confirm-tone="primary">
        <?= csrf_field() ?><button class="btn-secondary btn-sm"><?= icon('refresh', 'h-4 w-4') ?>Reabrir</button>
      </form>
    <?php endif; ?>
  </div>
<?php elseif ($o['status'] === 'GANHA'): ?>
  <div class="alert alert-success mb-4" role="status">
    <?= icon('check-circle', 'h-5 w-5 shrink-0') ?>
    <div class="flex-1">
      <p class="font-medium">Ganha em <?= e(dt($o['fechada_em'])) ?>.</p>
      <?php if ($o['venda_id']): ?><p class="text-sm">Proposta/pedido <a class="link font-medium" href="<?= e(url('/vendas/' . (int) $o['venda_id'])) ?>">nº <?= e((string) $o['venda_numero']) ?></a> — <?= e(Status::VENDA[$o['venda_status']][0] ?? (string) $o['venda_status']) ?>.</p><?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<?php if ($aberta): ?>
  <div class="card mb-4 p-4">
    <ol class="flex flex-wrap items-center gap-1.5 text-xs" aria-label="Etapas do funil">
      <?php $passou = true; foreach ($etapas as $i => $e): $atual = (int) $e['id'] === (int) $o['etapa_id']; ?>
        <li class="flex items-center gap-1.5">
          <?php if ($i > 0): ?><?= icon('chevron-right', 'h-3.5 w-3.5 text-ink-faint') ?><?php endif; ?>
          <span class="rounded-full px-2.5 py-1 font-medium <?= $atual ? 'bg-brand-600 text-white' : ($passou ? 'bg-brand-50 text-brand-700' : 'bg-canvas text-ink-muted') ?>"<?= $atual ? ' aria-current="step"' : '' ?>>
            <?= e($e['nome']) ?> · <?= (int) $e['probabilidade'] ?>%
          </span>
        </li>
      <?php if ($atual) { $passou = false; } endforeach; ?>
    </ol>
    <?php if ($podeEditar): ?>
      <form method="post" action="<?= e(url('/crm/oportunidades/' . $id . '/mover')) ?>" class="mt-3 flex flex-wrap items-end gap-3 border-t border-line pt-3" data-once novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="versao" value="<?= (int) $o['versao'] ?>">
        <div>
          <label class="label" for="mover-etapa">Mover para</label>
          <select class="<?= e(field_class('etapa_id', 'select')) ?>" id="mover-etapa" name="etapa_id">
            <?php foreach ($etapas as $e): ?><option value="<?= (int) $e['id'] ?>"<?= (int) $e['id'] === (int) $o['etapa_id'] ? ' selected' : '' ?>><?= e($e['nome']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <?php if (!$pendentes): ?>
          <div>
            <label class="label" for="mv-tipo">Próxima atividade</label>
            <select class="select" id="mv-tipo" name="proxima_tipo"><?= options($tiposAgendar, old('proxima_tipo', 'LIGACAO')) ?></select>
          </div>
          <div class="min-w-[220px] flex-1">
            <label class="label" for="mv-titulo">O que fazer</label>
            <input class="<?= e(field_class('proxima_titulo')) ?>" id="mv-titulo" name="proxima_titulo" value="<?= e(old('proxima_titulo')) ?>" maxlength="160" placeholder="Obrigatória ao mudar de etapa">
            <?= error_for('proxima_titulo') ?><?= error_for('proxima') ?>
          </div>
          <div>
            <label class="label" for="mv-venc">Quando</label>
            <input type="datetime-local" class="<?= e(field_class('proxima_vencimento')) ?>" id="mv-venc" name="proxima_vencimento" value="<?= e(old('proxima_vencimento')) ?>">
            <?= error_for('proxima_vencimento') ?>
          </div>
        <?php endif; ?>
        <button class="btn-secondary"><?= icon('arrow-right', 'h-4 w-4') ?>Mover</button>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="mb-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
  <div class="stat"><div class="stat-label">Valor estimado</div><div class="stat-value tnum"><?= e(money($valor)) ?></div><div class="stat-foot">ponderado <?= e(money(Crm::ponderado($valor, (int) $o['probabilidade']))) ?> (<?= (int) $o['probabilidade'] ?>%)</div></div>
  <div class="stat"><div class="stat-label">Previsão de fechamento</div>
    <div class="stat-value <?= $aberta && $o['previsao_fechamento'] && $o['previsao_fechamento'] < date('Y-m-d') ? 'text-bad' : '' ?>"><?= $o['previsao_fechamento'] ? e(d($o['previsao_fechamento'])) : '—' ?></div>
    <div class="stat-foot"><?= $aberta && $o['previsao_fechamento'] && $o['previsao_fechamento'] < date('Y-m-d') ? '<span class="text-bad">Vencida — atualize a previsão</span>' : 'Expectativa do responsável' ?></div></div>
  <div class="stat"><div class="stat-label">Etapa</div><div class="stat-value text-lg"><?= e($o['etapa'] ?? '—') ?></div><div class="stat-foot"><?= $aberta && $dias !== null ? ($dias === 0 ? 'Entrou hoje' : 'há ' . e(plural($dias, 'dia', 'dias'))) : 'Fora do funil' ?></div></div>
  <div class="stat"><div class="stat-label">Próxima atividade</div>
    <?php $px = $pendentes[0] ?? null; ?>
    <?php if ($px): $atr = $px['vencimento'] !== null && $px['vencimento'] < $agora; ?>
      <div class="stat-value text-lg <?= $atr ? 'text-bad' : '' ?>"><?= $px['vencimento'] ? e(dt($px['vencimento'])) : 'Sem data' ?></div>
      <div class="stat-foot truncate <?= $atr ? 'text-bad' : '' ?>"><?= $atr ? 'Atrasada · ' : '' ?><?= e($px['titulo']) ?></div>
    <?php else: ?>
      <div class="stat-value text-lg <?= $aberta ? 'text-warn' : '' ?>"><?= $aberta ? 'Nenhuma' : '—' ?></div>
      <div class="stat-foot"><?= $aberta ? 'Agende o próximo passo abaixo' : 'Negócio encerrado' ?></div>
    <?php endif; ?>
  </div>
</div>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="min-w-0 space-y-6 xl:col-span-2">
    <?php if ($podeEditar && $aberta): ?>
      <div class="card">
        <div class="card-header">
          <div><h2 class="card-title">Registrar contato</h2><p class="card-subtitle">Um clique registra o que foi feito; o formulário agenda o próximo passo.</p></div>
        </div>
        <div class="card-body space-y-4">
          <div class="flex flex-wrap gap-2">
            <form method="post" action="<?= e(url('/crm/oportunidades/' . $id . '/atividades')) ?>" data-once>
              <?= csrf_field() ?><input type="hidden" name="tipo" value="LIGACAO"><input type="hidden" name="concluida" value="1">
              <input type="hidden" name="titulo" value="Ligação para <?= e($nomeContato !== '' ? $nomeContato : 'o cliente') ?>">
              <button class="btn-secondary btn-sm"><?= icon('phone', 'h-4 w-4') ?>Liguei agora</button>
            </form>
            <form method="post" action="<?= e(url('/crm/oportunidades/' . $id . '/atividades')) ?>" data-once>
              <?= csrf_field() ?><input type="hidden" name="tipo" value="WHATSAPP"><input type="hidden" name="concluida" value="1">
              <input type="hidden" name="titulo" value="Mensagem de WhatsApp para <?= e($nomeContato !== '' ? $nomeContato : 'o cliente') ?>">
              <button class="btn-secondary btn-sm"><?= icon('whatsapp', 'h-4 w-4') ?>Mandei WhatsApp</button>
            </form>
            <?php if ($tel): ?>
              <a class="btn-ghost btn-sm" href="<?= e(whatsapp_link((string) $tel, $msgWhats)) ?>" target="_blank" rel="noopener"><?= icon('external', 'h-4 w-4') ?>Abrir conversa no WhatsApp</a>
              <a class="btn-ghost btn-sm" href="tel:<?= e(preg_replace('/\D/', '', (string) $tel)) ?>"><?= icon('phone', 'h-4 w-4') ?><?= e(phone_fmt((string) $tel)) ?></a>
            <?php endif; ?>
          </div>
          <form method="post" action="<?= e(url('/crm/oportunidades/' . $id . '/atividades')) ?>" class="form-grid border-t border-line pt-4" data-once novalidate>
            <?= csrf_field() ?>
            <div class="lg:col-span-3">
              <label class="label" for="at-tipo">Tipo</label>
              <select class="<?= e(field_class('tipo', 'select')) ?>" id="at-tipo" name="tipo"><?= options($tipos, old('tipo', 'TAREFA')) ?></select>
              <?= error_for('tipo') ?>
            </div>
            <div class="lg:col-span-6">
              <label class="label" for="at-titulo">Atividade</label>
              <input class="<?= e(field_class('titulo')) ?>" id="at-titulo" name="titulo" value="<?= e(old('titulo')) ?>" maxlength="160" placeholder="Ex.: Enviar proposta revisada com aço H13">
            </div>
            <div class="lg:col-span-3" data-show-if="tipo=LIGACAO|WHATSAPP|EMAIL|REUNIAO|VISITA|TAREFA">
              <label class="label" for="at-venc">Quando</label>
              <input type="datetime-local" class="<?= e(field_class('vencimento')) ?>" id="at-venc" name="vencimento" value="<?= e(old('vencimento')) ?>"<?= field_aria('vencimento') ?>>
              <?= error_for('vencimento') ?>
            </div>
            <div class="lg:col-span-12">
              <label class="label" for="at-desc">Detalhes</label>
              <textarea class="textarea" id="at-desc" name="descricao" rows="2" maxlength="5000" placeholder="O que foi combinado, dúvidas técnicas do cliente, próximos passos…"><?= e(old('descricao')) ?></textarea>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-3 lg:col-span-12">
              <label class="inline-flex items-center gap-2 text-sm" data-show-if="tipo=LIGACAO|WHATSAPP|EMAIL|REUNIAO|VISITA|TAREFA">
                <input type="checkbox" class="checkbox" name="concluida" value="1"<?= old_checked('concluida', false) ? ' checked' : '' ?>> Já foi feita (registrar como concluída)
              </label>
              <button class="btn-primary btn-sm"><?= icon('plus', 'h-4 w-4') ?>Registrar</button>
            </div>
          </form>
        </div>
      </div>
    <?php endif; ?>

    <div class="card">
      <div class="tabs px-4" role="tablist" data-tabs>
        <button type="button" class="tab" role="tab" data-tab="atividades">Atividades <span class="count"><?= count($pendentes) + count($feitas) ?></span></button>
        <button type="button" class="tab" role="tab" data-tab="propostas">Propostas <span class="count"><?= count($propostas) ?></span></button>
        <button type="button" class="tab" role="tab" data-tab="historico">Histórico</button>
      </div>
      <div data-tab-panel="atividades" role="tabpanel" class="card-body">
        <?php if (!$pendentes && !$feitas): ?>
          <?php $this->insert('components/empty', ['icon' => 'clock', 'title' => 'Nenhuma atividade ainda', 'text' => 'Registre a primeira ligação ou agende a análise do desenho.']) ?>
        <?php endif; ?>
        <?php if ($pendentes): ?>
          <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-faint">A fazer</h3>
          <ul class="mb-6 divide-y divide-line rounded-lg border border-line">
            <?php foreach ($pendentes as $a): $atr = $a['vencimento'] !== null && $a['vencimento'] < $agora; ?>
              <li class="flex flex-wrap items-start gap-3 p-3">
                <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full <?= $atr ? 'bg-bad-soft text-bad' : 'bg-brand-50 text-brand-700' ?>"><?= icon(Crm::ICONES_ATIVIDADE[$a['tipo']] ?? 'clock', 'h-4 w-4') ?></span>
                <div class="min-w-0 flex-1">
                  <p class="text-sm font-medium"><?= e($a['titulo']) ?></p>
                  <p class="text-xs <?= $atr ? 'font-semibold text-bad' : 'text-ink-muted' ?>"><?= e($tipos[$a['tipo']] ?? $a['tipo']) ?> · <?= $atr ? 'Atrasada desde ' : '' ?><?= $a['vencimento'] ? e(dt($a['vencimento'])) : 'sem data' ?><?= $a['responsavel'] ? ' · ' . e($a['responsavel']) : '' ?></p>
                  <?php if ($a['descricao']): ?><p class="mt-1 whitespace-pre-line text-sm text-ink-soft"><?= e($a['descricao']) ?></p><?php endif; ?>
                </div>
                <?php if ($podeEditar): ?>
                  <form method="post" action="<?= e(url('/crm/atividades/' . (int) $a['id'] . '/concluir')) ?>" data-once>
                    <?= csrf_field() ?><button class="btn-secondary btn-xs"><?= icon('check', 'h-3.5 w-3.5') ?>Concluir</button>
                  </form>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($feitas): ?>
          <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-faint">Linha do tempo</h3>
          <ol class="relative space-y-4 border-l border-line pl-5">
            <?php foreach ($feitas as $a): ?>
              <li class="relative">
                <span class="absolute -left-[31px] flex h-5 w-5 items-center justify-center rounded-full border border-line bg-surface text-ink-muted"><?= icon(Crm::ICONES_ATIVIDADE[$a['tipo']] ?? 'clock', 'h-3 w-3') ?></span>
                <p class="text-sm font-medium"><?= e($a['titulo']) ?></p>
                <p class="text-xs text-ink-muted"><?= e($tipos[$a['tipo']] ?? $a['tipo']) ?> · <?= e(dt($a['concluida_em'] ?? $a['criado_em'])) ?><?= $a['criado_por_nome'] ? ' · ' . e($a['criado_por_nome']) : '' ?></p>
                <?php if ($a['descricao']): ?><p class="mt-1 whitespace-pre-line text-sm text-ink-soft"><?= e($a['descricao']) ?></p><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
      </div>
      <div data-tab-panel="propostas" role="tabpanel" hidden>
        <?php if (!$propostas): ?>
          <?php $this->insert('components/empty', ['icon' => 'doc', 'title' => 'Nenhuma proposta técnica ainda', 'text' => 'Ao ganhar, a proposta é montada em Vendas já com o cliente e o vínculo com esta oportunidade.']) ?>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>Número</th><th>Emissão</th><th>Situação</th><th class="text-right">Total</th></tr></thead>
              <tbody>
              <?php foreach ($propostas as $v): ?>
                <tr class="row-link" data-href="<?= e(url('/vendas/' . (int) $v['id'])) ?>">
                  <td><a class="font-medium hover:underline" href="<?= e(url('/vendas/' . (int) $v['id'])) ?>">nº <?= e((string) $v['numero']) ?></a></td>
                  <td class="whitespace-nowrap"><?= e(d($v['data_emissao'])) ?></td>
                  <td><?= badge((string) $v['status'], Status::VENDA) ?></td>
                  <td class="whitespace-nowrap text-right tnum"><?= e(money($v['total'])) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
      <div data-tab-panel="historico" role="tabpanel" class="card-body" hidden>
        <?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?>
      </div>
    </div>
  </div>

  <aside class="space-y-6">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Cliente e contato</h2></div>
      <dl class="card-body space-y-3 text-sm">
        <div><dt class="text-ink-muted">Cliente</dt><dd>
          <?php if ($o['parceiro_id']): ?><a class="link font-medium" href="<?= e(url('/cadastros/parceiros/' . (int) $o['parceiro_id'])) ?>"><?= e($o['cliente']) ?></a>
          <?php else: ?>Contato avulso (sem cadastro)<?php endif; ?></dd></div>
        <?php if ($o['contato_nome']): ?><div><dt class="text-ink-muted">Contato</dt><dd><?= e($o['contato_nome']) ?></dd></div><?php endif; ?>
        <?php if ($tel): ?><div><dt class="text-ink-muted">Telefone</dt><dd class="flex flex-wrap items-center gap-2"><a class="link" href="tel:<?= e(preg_replace('/\D/', '', (string) $tel)) ?>"><?= e(phone_fmt((string) $tel)) ?></a>
          <a class="btn-ghost btn-xs" href="<?= e(whatsapp_link((string) $tel, $msgWhats)) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 'h-3.5 w-3.5') ?>WhatsApp</a></dd></div><?php endif; ?>
        <?php if ($email): ?><div><dt class="text-ink-muted">E-mail</dt><dd><a class="link break-all" href="mailto:<?= e($email) ?>"><?= e($email) ?></a></dd></div><?php endif; ?>
        <div><dt class="text-ink-muted">Responsável</dt><dd><?= e($o['responsavel'] ?? 'Ninguém') ?></dd></div>
        <div><dt class="text-ink-muted">Criada em</dt><dd><?= e(dt($o['criado_em'])) ?></dd></div>
      </dl>
    </div>
    <div class="card">
      <div class="card-header"><h2 class="card-title">Dados da RFQ</h2></div>
      <dl class="card-body grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
        <div><dt class="text-ink-muted">Nº da RFQ</dt><dd class="font-mono text-xs"><?= e($o['rfq_referencia'] ?: '—') ?></dd></div>
        <div><dt class="text-ink-muted">Cavidades</dt><dd class="tnum"><?= $o['rfq_cavidades'] ? (int) $o['rfq_cavidades'] : '—' ?></dd></div>
        <div class="col-span-2"><dt class="text-ink-muted">Peça</dt><dd><?= e($o['rfq_peca'] ?: '—') ?></dd></div>
        <div><dt class="text-ink-muted">Material</dt><dd><?= e($o['rfq_material'] ?: '—') ?></dd></div>
        <div><dt class="text-ink-muted">Volume anual</dt><dd class="tnum"><?= $o['rfq_volume_anual'] ? e(number_format((int) $o['rfq_volume_anual'], 0, ',', '.')) . ' peças' : '—' ?></dd></div>
        <div class="col-span-2"><dt class="text-ink-muted">Prazo desejado</dt><dd><?= $o['rfq_prazo_desejado'] ? e(d($o['rfq_prazo_desejado'])) : '—' ?></dd></div>
      </dl>
      <?php if ($o['observacoes']): ?>
        <div class="border-t border-line px-5 py-4 text-sm"><div class="mb-1 text-ink-muted">Observações</div><p class="whitespace-pre-line"><?= e($o['observacoes']) ?></p></div>
      <?php endif; ?>
    </div>
  </aside>
</div>

<?php if ($podeEditar && $aberta): ?>
  <dialog id="ganhar-dialog" class="modal" aria-labelledby="ganhar-title">
    <div class="modal-header">
      <div><h2 class="modal-title" id="ganhar-title">Ganhar oportunidade</h2>
        <p class="mt-1 text-sm text-ink-muted">O ganho abre a proposta técnica em Vendas, com o cliente e o vínculo com esta oportunidade.</p></div>
      <button type="button" class="btn-icon btn-sm" data-dialog-close aria-label="Fechar"><?= icon('x', 'h-4 w-4') ?></button>
    </div>
    <div class="modal-body space-y-4">
      <?php $vinculaveis = array_values(array_filter(array_merge($propostas, $propostasCliente), static fn (array $v): bool => in_array($v['status'], ['ORCAMENTO', 'APROVADO', 'FATURADO', 'ENTREGUE'], true))); ?>
      <?php if ($vinculaveis): ?>
        <form method="post" action="<?= e(url('/crm/oportunidades/' . $id . '/ganhar')) ?>" class="space-y-2" data-once>
          <?= csrf_field() ?>
          <p class="text-sm font-medium">Já existe proposta para este negócio?</p>
          <?php foreach ($vinculaveis as $i => $v): ?>
            <label class="flex items-center gap-3 rounded-lg border border-line p-2.5 text-sm hover:bg-canvas">
              <input type="radio" class="radio" name="venda_id" value="<?= (int) $v['id'] ?>"<?= $i === 0 ? ' checked' : '' ?>>
              <span class="flex-1">Proposta nº <?= e((string) $v['numero']) ?> de <?= e(d($v['data_emissao'])) ?></span>
              <?= badge((string) $v['status'], Status::VENDA) ?>
              <span class="tnum font-medium"><?= e(money($v['total'])) ?></span>
            </label>
          <?php endforeach; ?>
          <button class="btn-success w-full"><?= icon('check-circle', 'h-4 w-4') ?>Marcar como ganha com a proposta escolhida</button>
        </form>
        <div class="divider"></div>
      <?php endif; ?>
      <form method="post" action="<?= e(url('/crm/oportunidades/' . $id . '/ganhar')) ?>" data-once>
        <?= csrf_field() ?>
        <?php if ($podeVender): ?>
          <button class="btn-primary w-full"><?= icon('doc', 'h-4 w-4') ?>Montar a proposta técnica agora</button>
          <p class="help mt-2">A oportunidade fica aberta até o cliente aprovar a proposta; na aprovação ela é marcada como ganha automaticamente.</p>
        <?php else: ?>
          <p class="alert alert-info text-sm"><?= icon('info', 'h-4 w-4 shrink-0') ?>Seu perfil não cria propostas em Vendas. Peça a um vendedor para montar a proposta desta oportunidade.</p>
        <?php endif; ?>
      </form>
    </div>
  </dialog>

  <dialog id="perder-dialog" class="modal" aria-labelledby="perder-title">
    <form method="post" action="<?= e(url('/crm/oportunidades/' . $id . '/perder')) ?>" data-once novalidate>
      <?= csrf_field() ?>
      <div class="modal-header">
        <div><h2 class="modal-title" id="perder-title">Marcar como perdida</h2><p class="mt-1 text-sm text-ink-muted">O motivo alimenta o relatório de perdas — seja específico.</p></div>
        <button type="button" class="btn-icon btn-sm" data-dialog-close aria-label="Fechar"><?= icon('x', 'h-4 w-4') ?></button>
      </div>
      <div class="modal-body space-y-4">
        <div>
          <label class="label" for="motivo_tipo">Motivo <span class="text-bad">*</span></label>
          <select class="<?= e(field_class('motivo_tipo', 'select')) ?>" id="motivo_tipo" name="motivo_tipo" required<?= field_aria('motivo_tipo') ?>>
            <?= options(array_combine(Crm::MOTIVOS_PERDA, Crm::MOTIVOS_PERDA), old('motivo_tipo'), 'Escolha…') ?>
          </select>
          <?= error_for('motivo_tipo') ?>
        </div>
        <div>
          <label class="label" for="perder-motivo">O que aconteceu <span class="text-bad">*</span></label>
          <textarea class="<?= e(field_class('motivo', 'textarea')) ?>" id="perder-motivo" name="motivo" rows="3" maxlength="255" minlength="10" required placeholder="Ex.: concorrente fechou a R$ 112 mil com prazo de 8 semanas"<?= field_aria('motivo') ?>><?= e(old('motivo')) ?></textarea>
          <p class="help">Mínimo de 10 caracteres. Fica no histórico com seu usuário e horário.</p>
          <?= error_for('motivo') ?>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn-secondary" data-dialog-close>Voltar</button>
        <button class="btn-danger"><?= icon('x-circle', 'h-4 w-4') ?>Marcar como perdida</button>
      </div>
    </form>
  </dialog>
  <?php if (has_error('motivo_tipo') || has_error('motivo')): ?>
    <span hidden data-abrir-dialogo="#perder-dialog"></span>
  <?php endif; ?>
<?php endif; ?>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/crm.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
