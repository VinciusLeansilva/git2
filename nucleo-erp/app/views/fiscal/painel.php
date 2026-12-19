<?php
/**
 * Painel fiscal: faturamento por NF-e de venda, CFOPs, remessas com retorno vencido, prazos de cancelamento e pendências.
 * @var \Erp\Core\View $this
 * @var array<string,mixed> $resumo
 * @var array<string,array{venda:int,remessa:int,notas:int}> $meses
 */
use Erp\Domain\Fiscal\Eventos;

$this->layout('layouts/app', ['title' => $title]);
$nomeMes = ['01' => 'jan', '02' => 'fev', '03' => 'mar', '04' => 'abr', '05' => 'mai', '06' => 'jun', '07' => 'jul', '08' => 'ago', '09' => 'set', '10' => 'out', '11' => 'nov', '12' => 'dez'];
$serie = [];
foreach ($meses as $m => $v) {
    $serie[] = ['label' => $nomeMes[substr($m, 5, 2)] . '/' . substr($m, 2, 2), 'value' => $v['venda'],
        'tip' => $nomeMes[substr($m, 5, 2)] . '/' . substr($m, 0, 4) . ': ' . money($v['venda']) . ' em vendas' . ($v['remessa'] ? ' (+ ' . money($v['remessa']) . ' em remessas, fora do faturamento)' : '')];
}
$evento = ['CANCELAMENTO' => 'Cancelamento', 'CARTA_CORRECAO' => 'Carta de correção'];
?>
<?php $this->insert('components/page-header', [
    'title' => 'Painel fiscal',
    'desc' => 'Faturamento pelas NF-e de venda, prazos que vencem e o que está parado.' . ((int) $ambiente === 2 ? ' Ambiente de homologação: números de teste.' : ''),
    'crumbs' => [['Notas fiscais', '/fiscal/nfe'], ['Painel']],
    'actions' => '<a class="btn-secondary" href="' . e(url('/fiscal/nfe')) . '">' . icon('receipt', 'h-4 w-4') . 'Ver notas</a>',
]) ?>

<div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
  <div class="stat"><div class="stat-label">Faturado em NF-e no mês</div><div class="stat-value tnum"><?= e(money($resumo['valor_mes'])) ?></div><div class="stat-foot"><?= e(plural($resumo['autorizadas_mes'], 'nota de venda', 'notas de venda')) ?></div></div>
  <a class="stat hover:border-brand-500" href="<?= e(url('/fiscal/remessas')) ?>"><div class="stat-label">Remessas e retornos no mês</div><div class="stat-value tnum"><?= (int) $resumo['remessas_mes'] ?></div><div class="stat-foot tnum"><?= e(money($resumo['valor_remessas_mes'])) ?> em material · não é venda</div></a>
  <a class="stat hover:border-brand-500" href="<?= e(url('/fiscal/nfe?aba=notas&status=REJEITADA')) ?>"><div class="stat-label">Pedem atenção</div><div class="stat-value tnum <?= $resumo['pendentes'] ? 'text-warn' : '' ?>"><?= (int) $resumo['pendentes'] ?></div><div class="stat-foot">prontas, rejeitadas ou sem resposta</div></a>
  <div class="stat"><div class="stat-label">Ainda canceláveis</div><div class="stat-value tnum"><?= count($cancelaveis) ?></div><div class="stat-foot">autorizadas há menos de <?= Eventos::PRAZO_CANCELAMENTO_H ?> h</div></div>
</div>

<div class="mb-6 grid gap-4 lg:grid-cols-[1.4fr_1fr]">
  <section class="card" aria-labelledby="t-fat">
    <div class="card-header"><h2 id="t-fat" class="card-title">Faturamento por NF-e de venda</h2><span class="text-sm text-ink-muted">últimos 6 meses</span></div>
    <div class="card-body">
      <?php $this->insert('components/bar-chart', ['data' => $serie, 'caption' => 'Valor das NF-e de venda autorizadas por mês', 'format' => 'money', 'height' => 200]) ?>
    </div>
  </section>
  <section class="card" aria-labelledby="t-cfop">
    <div class="card-header"><h2 id="t-cfop" class="card-title">CFOPs do mês</h2><span class="text-sm text-ink-muted">notas autorizadas</span></div>
    <?php if (!$cfops): ?>
      <p class="card-body text-sm text-ink-muted">Nenhuma nota autorizada neste mês ainda.</p>
    <?php else: ?>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>CFOP</th><th class="text-right">Notas</th><th class="text-right">Valor dos itens</th></tr></thead>
        <tbody>
        <?php foreach ($cfops as $c): ?>
          <?php $semValor = in_array(substr((string) $c['cfop'], 1), ['901', '902', '915', '916'], true); ?>
          <tr>
            <td><span class="font-mono font-medium"><?= e($c['cfop']) ?></span><?= $semValor ? ' <span class="text-xs text-ink-muted">sem valor comercial</span>' : '' ?></td>
            <td class="text-right tnum"><?= (int) $c['notas'] ?></td>
            <td class="text-right tnum <?= $semValor ? 'text-ink-muted' : '' ?>"><?= e(money($c['valor'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
</div>

<div class="grid gap-4 lg:grid-cols-3">
  <section class="card" aria-labelledby="t-venc">
    <div class="card-header"><h2 id="t-venc" class="card-title flex items-center gap-2"><?= icon('clock', 'h-4 w-4') ?>Retorno atrasado</h2></div>
    <?php if (!$remessas_vencidas): ?>
      <p class="card-body text-sm text-ink-muted">Nenhum material fora de casa além do prazo previsto.</p>
    <?php else: ?>
      <ul class="divide-y divide-line text-sm">
        <?php foreach ($remessas_vencidas as $r): ?>
          <li class="px-4 py-2"><a class="link font-medium" href="<?= e(url('/fiscal/nfe/' . (int) $r['id'] . '#retornos')) ?>">Remessa nº <?= (int) $r['numero'] ?></a>
            <span class="text-ink-muted">· <?= e($r['destinatario'] ?? '') ?></span>
            <div class="text-xs text-bad">previsto para <?= e(d($r['retorno_previsto'])) ?> — cobre o fornecedor; a suspensão do ICMS tem prazo</div></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <section class="card" aria-labelledby="t-canc">
    <div class="card-header"><h2 id="t-canc" class="card-title flex items-center gap-2"><?= icon('x-circle', 'h-4 w-4') ?>Prazo de cancelamento</h2></div>
    <?php if (!$cancelaveis): ?>
      <p class="card-body text-sm text-ink-muted">Nenhuma nota dentro das <?= Eventos::PRAZO_CANCELAMENTO_H ?> h de cancelamento.</p>
    <?php else: ?>
      <ul class="divide-y divide-line text-sm">
        <?php foreach ($cancelaveis as $c): ?>
          <?php $h = Eventos::horasParaCancelar($c + ['status' => 'AUTORIZADA']); ?>
          <li class="flex justify-between gap-2 px-4 py-2"><a class="link" href="<?= e(url('/fiscal/nfe/' . (int) $c['id'])) ?>">NF-e nº <?= (int) $c['numero'] ?> <span class="text-ink-muted"><?= e($c['destinatario'] ?? '') ?></span></a>
            <span class="whitespace-nowrap text-xs <?= $h !== null && $h <= 3 ? 'font-medium text-warn' : 'text-ink-muted' ?>"><?= $h ? 'mais ' . e(plural($h, 'hora', 'horas')) : 'encerrando' ?></span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <section class="card" aria-labelledby="t-par">
    <div class="card-header"><h2 id="t-par" class="card-title flex items-center gap-2"><?= icon('ban', 'h-4 w-4') ?>Números parados</h2></div>
    <?php if (!$paradas): ?>
      <p class="card-body text-sm text-ink-muted">Nenhuma nota pronta ou rejeitada há mais de um dia. A numeração está em dia.</p>
    <?php else: ?>
      <ul class="divide-y divide-line text-sm">
        <?php foreach ($paradas as $p): ?>
          <li class="flex justify-between gap-2 px-4 py-2"><a class="link" href="<?= e(url('/fiscal/nfe/' . (int) $p['id'])) ?>">NF-e nº <?= (int) $p['numero'] ?></a>
            <span class="text-xs text-ink-muted"><?= $p['status'] === 'REJEITADA' ? 'rejeitada' : 'pronta' ?> desde <?= e(d($p['data_emissao'])) ?></span></li>
        <?php endforeach; ?>
      </ul>
      <p class="border-t border-line px-4 py-2 text-xs text-ink-soft">Transmita, corrija ou <a class="link" href="<?= e(url('/fiscal/inutilizacoes')) ?>">inutilize o número</a> para não deixar buraco na sequência.</p>
    <?php endif; ?>
  </section>
</div>

<?php if ($eventos): ?>
  <section class="card mt-6" aria-labelledby="t-ev">
    <div class="card-header"><h2 id="t-ev" class="card-title">Eventos recentes</h2></div>
    <ul class="divide-y divide-line text-sm">
      <?php foreach ($eventos as $ev): ?>
        <li class="flex flex-wrap justify-between gap-2 px-4 py-2">
          <span><?= e($evento[$ev['tipo']] ?? (string) $ev['tipo']) ?><?= $ev['tipo'] === 'CARTA_CORRECAO' ? ' nº ' . (int) $ev['sequencia'] : '' ?> ·
            <a class="link" href="<?= e(url('/fiscal/nfe/' . (int) $ev['nfe_id'] . '#eventos')) ?>">NF-e nº <?= (int) $ev['numero'] ?></a></span>
          <span class="text-xs <?= in_array((int) $ev['cstat'], [135, 136], true) ? 'text-good' : 'text-bad' ?>"><?= in_array((int) $ev['cstat'], [135, 136], true) ? 'registrado' : 'recusado (' . (int) $ev['cstat'] . ')' ?> · <?= e(dt($ev['criado_em'])) ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
