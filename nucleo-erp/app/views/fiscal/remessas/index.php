<?php
/**
 * Remessas e retornos: material fora de casa (tratamento térmico, conserto) com saldo e prazo de retorno.
 * @var \Erp\Core\View $this
 */
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\Remessa;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$acoes = $podeEmitir ? '<a class="btn-primary" href="' . e(url('/fiscal/remessas/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Nova remessa ou retorno</a>' : '';
$hoje = date('Y-m-d');
?>
<?php $this->insert('components/page-header', [
    'title' => 'Remessas e retornos',
    'desc' => 'Peças e moldes que saíram para tratamento térmico ou conserto, quanto ainda falta voltar e até quando — e as notas de retorno de material de clientes.',
    'crumbs' => [['Notas fiscais', '/fiscal/nfe'], ['Remessas e retornos']],
    'actions' => $acoes,
]) ?>
<div class="card">
  <div class="tabs px-4" role="tablist">
    <a class="tab <?= $f === 'abertas' ? 'tab-active' : '' ?>" role="tab" href="<?= e(url('/fiscal/remessas')) ?>">Aguardando retorno</a>
    <a class="tab <?= $f !== 'abertas' ? 'tab-active' : '' ?>" role="tab" href="<?= e(url('/fiscal/remessas', ['f' => 'todas'])) ?>">Todas</a>
  </div>
  <?php if (!$rows): ?>
    <?php $this->insert('components/empty', $f === 'abertas'
        ? ['icon' => 'check-circle', 'title' => 'Nada fora de casa', 'text' => 'Quando um molde ou peça sair para têmpera, nitretação ou conserto, ele aparece aqui até voltar.']
        : ['icon' => 'truck', 'title' => 'Nenhuma remessa emitida', 'text' => 'Emita a NF-e de remessa a partir de uma OP ou de um bem do patrimônio.']) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>NF-e</th><th>Tipo</th><th>Destinatário</th><th>Vínculo</th><th>Retorno previsto</th><th class="text-right">Saldo a retornar</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <?php
            $remessa = str_starts_with((string) $r['operacao'], 'REMESSA');
            $saldo = Dec::milli((string) $r['enviado']) - Dec::milli((string) $r['retornado']);
            $atrasada = $remessa && $saldo > 0 && $r['retorno_previsto'] && $r['retorno_previsto'] < $hoje;
          ?>
          <tr class="row-link" data-href="<?= e(url('/fiscal/nfe/' . (int) $r['id'])) ?>">
            <td class="whitespace-nowrap"><a class="font-medium hover:underline" href="<?= e(url('/fiscal/nfe/' . (int) $r['id'])) ?>">nº <?= (int) $r['numero'] ?></a>
              <div class="text-xs text-ink-muted"><?= e(Emissor::rotulo((string) $r['status'])) ?> · <?= e(d($r['data_emissao'])) ?></div></td>
            <td class="text-sm"><?= e(Remessa::TIPOS[$r['operacao']]['rotulo'] ?? $r['operacao']) ?></td>
            <td class="text-sm"><?= e($r['destinatario'] ?? '—') ?></td>
            <td class="text-sm"><?= $r['ordem_numero'] ? 'OP ' . (int) $r['ordem_numero'] : ($r['bem_codigo'] ? e($r['bem_codigo'] . ' — ' . $r['bem_nome']) : '—') ?></td>
            <td class="whitespace-nowrap text-sm <?= $atrasada ? 'font-medium text-bad' : '' ?>"><?= $r['retorno_previsto'] ? e(d($r['retorno_previsto'])) . ($atrasada ? ' · atrasado' : '') : '—' ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= $remessa ? ($saldo > 0 ? e(qty($saldo)) : '<span class="text-good">Tudo voltou</span>') : '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
