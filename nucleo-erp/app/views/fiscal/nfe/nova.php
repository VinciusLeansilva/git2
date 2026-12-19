<?php
/**
 * Prévia da NF-e: tudo o que vai no XML, calculado a partir da venda faturada, antes de reservar o número.
 * @var \Erp\Core\View $this
 * @var array<string,mixed> $p
 * @var array<int,string> $transportadoras
 */
use Erp\Domain\Fiscal\Tabelas;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$v = $p['venda'];
$e = $p['emitente'];
$d = $p['dest'];
$homolog = (int) $p['ambiente'] === 2;
$bloqueada = (bool) $p['pendencias'];
?>
<?php $this->insert('components/page-header', [
    'title' => 'Emitir NF-e da venda #' . $v['numero'],
    'desc' => 'Confira os dados abaixo. Ao emitir, o sistema reserva o próximo número, gera o XML 4.00, valida no leiaute oficial e ' . ($p['certificado'] ? 'assina e transmite à SEFAZ.' : 'deixa a nota pronta para transmitir (sem certificado instalado).'),
    'crumbs' => [['Notas fiscais', '/fiscal/nfe'], ['Venda #' . $v['numero'], '/vendas/' . (int) $v['id']], ['Emitir NF-e']],
]) ?>

<div class="mb-4 flex flex-wrap items-center gap-2 text-sm">
  <span class="badge <?= $homolog ? 'badge-yellow' : 'badge-green' ?>"><?= $homolog ? 'Homologação — sem valor fiscal' : 'Produção' ?></span>
  <span class="badge badge-gray">Série <?= (int) $p['serie'] ?> · próximo nº <?= e(number_format((int) $p['proximo'], 0, ',', '.')) ?></span>
  <?php if ($p['certificado']): ?>
    <span class="badge <?= $p['certificado']['vencido'] ? 'badge-red' : 'badge-blue' ?>"><?= icon('shield', 'h-3 w-3') ?>Certificado A1 até <?= e(d($p['certificado']['valido_ate'])) ?></span>
  <?php else: ?>
    <span class="badge badge-orange"><?= icon('key', 'h-3 w-3') ?>Sem certificado: gera e valida o XML, sem assinar</span>
  <?php endif; ?>
  <?php if ($p['transporte'] === 'simulado'): ?><span class="badge badge-purple" title="Ambiente de testes: a SEFAZ é simulada localmente">SEFAZ simulada</span><?php endif; ?>
</div>

<?php $this->insert('fiscal/nfe/_pendencias', ['p' => $p]) ?>

<form method="post" action="<?= e(url('/fiscal/nfe')) ?>" class="grid gap-6 xl:grid-cols-3" data-once>
  <?= csrf_field() ?>
  <input type="hidden" name="venda_id" value="<?= (int) $v['id'] ?>">
  <div class="min-w-0 space-y-6 xl:col-span-2">
    <div class="grid gap-4 md:grid-cols-2">
      <section class="card card-body" aria-labelledby="t-emit">
        <h2 id="t-emit" class="card-subtitle mb-2">Emitente</h2>
        <p class="font-medium"><?= e($e['razao_social'] ?: $e['nome']) ?></p>
        <p class="font-mono text-xs text-ink-soft">CNPJ <?= e(doc_fmt($e['cnpj']) ?: '—') ?> · IE <?= e($e['ie'] ?: '—') ?></p>
        <p class="mt-1 text-sm text-ink-soft"><?= e(trim(($e['cidade'] ?? '') . '/' . ($e['uf'] ?? ''), '/')) ?> · <?= e(Tabelas::CRT[(int) $p['crt']] ?? 'Regime não informado') ?></p>
      </section>
      <section class="card card-body" aria-labelledby="t-dest">
        <h2 id="t-dest" class="card-subtitle mb-2">Destinatário</h2>
        <?php if ($d): ?>
          <p class="font-medium"><?= e($d['xNome']) ?></p>
          <p class="font-mono text-xs text-ink-soft"><?= e(doc_fmt($d['doc']) ?: 'sem CNPJ/CPF') ?> · <?= e(Tabelas::INDICADOR_IE[$d['indIEDest']] ?? '') ?><?= $d['IE'] ? ' · IE ' . e($d['IE']) : '' ?></p>
          <p class="mt-1 text-sm text-ink-soft"><?= e(trim($d['ender']['xMun'] . '/' . $d['uf'], '/')) ?> · <?= (int) $p['id_dest'] === 2 ? 'operação interestadual' : 'operação interna' ?></p>
          <?php if ($homolog): ?><p class="mt-2 text-xs text-warn">Em homologação o nome sai como “<?= e(Tabelas::DEST_HOMOLOGACAO) ?>”, como exige a SEFAZ.</p><?php endif; ?>
        <?php else: ?>
          <p class="text-sm text-bad">Venda sem cliente.</p>
        <?php endif; ?>
      </section>
    </div>

    <section class="card" aria-labelledby="t-itens">
      <div class="card-header"><h2 id="t-itens" class="card-title">Mercadorias</h2><span class="text-sm text-ink-muted"><?= e(plural(count($p['itens']), 'item', 'itens')) ?></span></div>
      <?php if ($p['itens']): ?>
        <?php $this->insert('fiscal/nfe/_itens', ['itens' => $p['itens'], 'totais' => $p['totais']]) ?>
      <?php else: ?>
        <?php $this->insert('components/empty', ['icon' => 'wrench', 'title' => 'Nenhuma mercadoria nesta venda', 'text' => 'Serviços de usinagem, eletroerosão e manutenção de moldes saem na NFS-e da prefeitura.']) ?>
      <?php endif; ?>
      <?php if ($p['servicos']): ?>
        <div class="border-t border-line bg-ink/[0.02] px-4 py-3 text-sm text-ink-soft">
          Fora desta nota (serviços, NFS-e): <?= e(implode(', ', array_map(static fn ($s) => $s['descricao'] ?? $s['nome'] ?? '', $p['servicos']))) ?> — <?= e(money(Dec::money((int) $p['valor_servicos']))) ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="card" aria-labelledby="t-op">
      <div class="card-header"><h2 id="t-op" class="card-title">Dados da emissão</h2></div>
      <div class="card-body">
        <?php $this->insert('fiscal/nfe/_opcoes', ['o' => $p['opcoes'], 'transportadoras' => $transportadoras]) ?>
      </div>
    </section>
  </div>

  <aside class="space-y-6">
    <section class="card" aria-labelledby="t-pag">
      <div class="card-header"><h2 id="t-pag" class="card-title">Pagamento na nota</h2></div>
      <ul class="divide-y divide-line">
        <?php foreach ($p['pagamentos']['pag'] as $pg): ?>
          <li class="flex items-center justify-between gap-3 px-4 py-2 text-sm">
            <span><?= e($pg['rotulo'] ?? (Tabelas::MEIO_PAGAMENTO[$pg['tPag']] ?? $pg['tPag'])) ?> <span class="text-xs text-ink-muted"><?= (int) $pg['indPag'] === 1 ? 'a prazo' : 'à vista' ?></span></span>
            <span class="tnum font-medium"><?= e(money(Dec::money((int) $pg['vPag']))) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($p['pagamentos']['cobr']): ?>
        <div class="border-t border-line px-4 py-3">
          <p class="mb-1 text-xs font-medium uppercase tracking-wide text-ink-muted">Duplicatas</p>
          <ul class="space-y-0.5 text-sm">
            <?php foreach ($p['pagamentos']['cobr']['dup'] as $dp): ?>
              <li class="flex justify-between tnum"><span><?= e($dp['nDup']) ?> · <?= e(d($dp['dVenc'])) ?></span><span><?= e(money(Dec::money((int) $dp['vDup']))) ?></span></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
    </section>

    <div class="card card-body sticky top-4">
      <p class="text-sm text-ink-muted">Total da nota</p>
      <p class="tnum text-3xl font-semibold tracking-tight"><?= e(money(Dec::money((int) $p['totais']['vNF']))) ?></p>
      <p class="mt-1 text-xs text-ink-muted">NF-e nº <?= e(number_format((int) $p['proximo'], 0, ',', '.')) ?> · série <?= (int) $p['serie'] ?> (número reservado só ao emitir)</p>
      <?php if (can('fiscal.emitir')): ?>
        <button class="btn-primary btn-lg mt-4 w-full justify-center" <?= $bloqueada ? 'disabled aria-describedby="pendencias"' : '' ?>>
          <?= icon($p['certificado'] ? 'send' : 'receipt', 'h-5 w-5') ?><?= $p['certificado'] ? 'Emitir e transmitir' : 'Gerar XML da NF-e' ?>
        </button>
        <?php if ($bloqueada): ?><p class="mt-2 text-xs text-bad">Resolva as pendências acima para liberar a emissão.</p><?php endif; ?>
      <?php endif; ?>
      <a class="btn-ghost mt-2 w-full justify-center" href="<?= e(url('/vendas/' . (int) $v['id'])) ?>">Voltar para a venda</a>
    </div>
  </aside>
</form>
