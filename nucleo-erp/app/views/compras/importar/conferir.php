<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\ImportadorNfe;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $imp['id'];
$cores = ['PENDENTE' => ['Aguardando conferência', 'yellow'], 'IMPORTADA' => ['Importada', 'green'], 'DESCARTADA' => ['Descartada', 'gray']];
$acoes = '<a class="btn-secondary" href="' . e(url('/compras/importar-xml/' . $id . '/xml')) . '">' . icon('download', 'h-4 w-4') . 'Baixar XML</a>';
if ($compra) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/compras/' . (int) $compra['id'])) . '">' . icon('arrow-right', 'h-4 w-4') . 'Ver compra #' . (int) $compra['numero'] . '</a>';
}
$q4 = static fn (int $e4): string => Dec::format($e4, 4, 0, 4);
$nota = $conf['nota'] ?? null;
$fornecedor = $conf['fornecedor'] ?? null;
$old = \Erp\Core\Session::hasOld() ? (array) old('itens', []) : null;
$rotulos = ['status' => 'Situação', 'chave' => 'Chave', 'numero' => 'Número', 'emitente' => 'Emitente', 'compra_id' => 'Compra'];
?>
<?php $this->insert('components/page-header', [
    'title' => 'NF-e ' . $imp['numero'] . ' série ' . $imp['serie'],
    'desc' => $imp['emitente_nome'] . ' · ' . doc_fmt($imp['emitente_documento']) . ' · emitida em ' . dt($imp['data_emissao'], 'd/m/Y'),
    'crumbs' => [['Compras', '/compras'], ['Importar XML', '/compras/importar-xml'], ['NF-e ' . $imp['numero']]],
    'actions' => $acoes,
]) ?>

<div class="mb-6 flex flex-wrap items-center gap-2">
  <?= badge((string) $imp['status'], $cores) ?>
  <span class="badge badge-gray font-mono" title="Chave de acesso"><?= e(trim(chunk_split((string) $imp['chave'], 4, ' '))) ?></span>
  <?php if ($nota && $nota['protocolo']): ?><span class="badge badge-green" title="Protocolo de autorização da SEFAZ"><?= icon('shield', 'h-3 w-3') ?>Autorizada · protocolo <?= e($nota['protocolo']) ?></span><?php endif; ?>
</div>

<?php if ($imp['status'] === 'DESCARTADA'): ?>
  <div class="alert alert-warning mb-6" role="status"><?= icon('ban', 'h-5 w-5 shrink-0') ?><p>Nota descartada. O motivo está no histórico abaixo; para importar, envie o XML de novo.</p></div>
<?php elseif ($imp['status'] === 'IMPORTADA'): ?>
  <div class="alert alert-success mb-6" role="status"><?= icon('check-circle', 'h-5 w-5 shrink-0') ?><p>Nota importada<?= $compra ? ' na <a class="link" href="' . e(url('/compras/' . (int) $compra['id'])) . '">compra #' . (int) $compra['numero'] . '</a>' : '' ?>: entrada no estoque e contas a pagar já lançadas.</p></div>
<?php endif; ?>

<?php if ($podeConfirmar): ?>
<form method="post" action="<?= e(url('/compras/importar-xml/' . $id . '/confirmar')) ?>" data-once novalidate data-conferencia-nfe data-ver-custos="<?= $verCustos ? '1' : '0' ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="destino" value="estoque" data-destino>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_320px]">
    <div class="space-y-6">
      <div class="card">
        <div class="card-header flex flex-wrap items-baseline justify-between gap-2">
          <h2 class="card-title">Itens da nota <span class="text-sm font-normal text-ink-muted">(<?= count($nota['itens']) ?>)</span></h2>
          <p class="text-sm text-ink-muted">Vincule cada item a um produto. O vínculo fica guardado para as próximas notas deste fornecedor.</p>
        </div>
        <?= error_for('itens') ?>
        <ol class="divide-y divide-line">
        <?php foreach ($nota['itens'] as $k => $it):
            $s = $it['sugestao'];
            $o = $old[$k] ?? null;
            $p = $s['produto'];
            if ($o !== null && (int) ($o['produto_id'] ?? 0) !== (int) ($p['id'] ?? 0)) {
                $p = $oldProdutos[(int) ($o['produto_id'] ?? 0)] ?? null;
            }
            $base = (string) ($o['base'] ?? $s['base']);
            $fator = (string) ($o['fator'] ?? $s['fator']);
            $novo = $o !== null ? !empty($o['novo']) : false;
            $temErro = has_error("itens.$k.produto_id") || has_error("itens.$k.fator") || has_error("itens.$k.novo_codigo") || has_error("itens.$k.novo_nome");
        ?>
          <li class="p-4 <?= $temErro ? 'bg-red-50/60' : '' ?>" data-item-nfe
              data-qcom="<?= (int) $it['qcom'] ?>" data-qtrib="<?= (int) $it['qtrib'] ?>" data-ucom="<?= e(ImportadorNfe::unidade($it['ucom'])) ?>" data-utrib="<?= e(ImportadorNfe::unidade($it['utrib'])) ?>"
              data-vprod="<?= (int) $it['vprod'] ?>" data-produto="<?= json_attr($p ? ['id' => (int) $p['id'], 'unidade' => $p['unidade'], 'tipo' => $p['tipo'], 'controla_estoque' => (int) $p['controla_estoque']] : null) ?>">
            <div class="grid gap-4 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
              <div>
                <p class="text-xs font-medium uppercase tracking-wide text-ink-muted">Item <?= (int) $it['n'] ?> · cód. <?= e($it['codigo']) ?> · NCM <?= e(trim(chunk_split($it['ncm'], 4, '.'), '.')) ?> · CFOP <?= e($it['cfop']) ?></p>
                <p class="mt-1 font-medium text-ink"><?= e($it['descricao']) ?></p>
                <p class="mt-1 text-sm tnum">
                  <?= e($q4((int) $it['qcom'])) ?> <?= e($it['ucom']) ?>
                  <?php if ($it['utrib'] !== $it['ucom'] || $it['qtrib'] !== $it['qcom']): ?><span class="text-ink-muted">· tributável <?= e($q4((int) $it['qtrib'])) ?> <?= e($it['utrib']) ?></span><?php endif; ?>
                  <?php if ($verCustos): ?><span class="text-ink-muted">· <?= e(money((int) $it['vprod'])) ?></span><?php endif; ?>
                </p>
                <?php if ($verCustos && ($it['frete'] || $it['ipi'] || $it['icms_st'] || $it['desconto'])): ?>
                  <p class="text-xs text-ink-muted">
                    <?= $it['frete'] ? 'frete ' . e(money((int) $it['frete'])) . ' ' : '' ?><?= $it['ipi'] ? '· IPI ' . e(money((int) $it['ipi'])) . ' ' : '' ?><?= $it['icms_st'] ? '· ST ' . e(money((int) $it['icms_st'])) . ' ' : '' ?><?= $it['desconto'] ? '· desconto ' . e(money((int) $it['desconto'])) : '' ?>
                  </p>
                <?php endif; ?>
              </div>

              <div class="space-y-3">
                <div data-show-if="itens[<?= $k ?>][novo]=">
                  <label class="label" for="it-busca-<?= $k ?>">Produto no ERP <span class="req">*</span></label>
                  <input id="it-busca-<?= $k ?>" class="<?= e(field_class("itens.$k.produto_id")) ?>" value="<?= e($p ? $p['codigo'] . ' — ' . $p['nome'] : '') ?>"
                         placeholder="Busque por código, nome ou EAN" data-autocomplete="/api/produtos?limit=10" data-target="#it-prod-<?= $k ?>" data-busca-item<?= field_aria("itens.$k.produto_id") ?>>
                  <input type="hidden" name="itens[<?= $k ?>][produto_id]" id="it-prod-<?= $k ?>" value="<?= e((string) ($p['id'] ?? '')) ?>">
                  <?= error_for("itens.$k.produto_id") ?>
                  <?php if ($s['como'] && $p && (int) $p['id'] === (int) ($s['produto']['id'] ?? 0)): ?>
                    <p class="help <?= $s['como'] === 'ncm' ? 'text-amber-700' : 'text-emerald-700' ?>" data-como><?= icon($s['como'] === 'ncm' ? 'alert' : 'check', 'h-3.5 w-3.5 inline') ?> <?= e(ImportadorNfe::VINCULOS[$s['como']]) ?></p>
                  <?php elseif (!$p): ?>
                    <p class="help" data-como>Sem vínculo automático: escolha o produto ou cadastre um novo.</p>
                  <?php endif; ?>
                  <?php if (count($s['candidatos']) > 1): ?>
                    <div class="mt-2 flex flex-wrap gap-1" aria-label="Produtos com o mesmo NCM">
                      <span class="text-xs text-ink-muted">Mesmo NCM:</span>
                      <?php foreach ($s['candidatos'] as $cand): ?>
                        <button type="button" class="badge badge-gray hover:bg-brand-50" data-candidato="<?= json_attr(['id' => (int) $cand['id'], 'label' => $cand['codigo'] . ' — ' . $cand['nome'], 'unidade' => $cand['unidade'], 'tipo' => $cand['tipo'], 'controla_estoque' => (int) $cand['controla_estoque']]) ?>"><?= e($cand['codigo']) ?></button>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>

                <label class="flex items-center gap-2 text-sm">
                  <input type="checkbox" name="itens[<?= $k ?>][novo]" value="1" <?= $novo ? 'checked' : '' ?> data-novo>
                  Cadastrar como produto novo
                </label>
                <div class="grid gap-3 rounded-lg border border-line bg-canvas p-3 sm:grid-cols-2" data-show-if="itens[<?= $k ?>][novo]=1">
                  <div>
                    <label class="label" for="it-ncod-<?= $k ?>">Código <span class="req">*</span></label>
                    <input id="it-ncod-<?= $k ?>" name="itens[<?= $k ?>][novo_codigo]" class="<?= e(field_class("itens.$k.novo_codigo")) ?> uppercase" maxlength="40"
                           value="<?= e((string) ($o['novo_codigo'] ?? (str_starts_with($it['ncm'], '72') || str_starts_with($it['ncm'], '74') ? 'MAT-' : ''))) ?>" placeholder="Ex.: MAT-010"<?= field_aria("itens.$k.novo_codigo") ?>>
                    <?= error_for("itens.$k.novo_codigo") ?>
                  </div>
                  <div>
                    <label class="label" for="it-ntipo-<?= $k ?>">Tipo</label>
                    <select id="it-ntipo-<?= $k ?>" name="itens[<?= $k ?>][novo_tipo]" class="select" data-novo-tipo>
                      <?= options(['PRODUTO' => 'Produto (entra no estoque)', 'SERVICO' => 'Serviço (não entra no estoque)'], (string) ($o['novo_tipo'] ?? 'PRODUTO')) ?>
                    </select>
                  </div>
                  <div class="sm:col-span-2">
                    <label class="label" for="it-nnome-<?= $k ?>">Descrição <span class="req">*</span></label>
                    <input id="it-nnome-<?= $k ?>" name="itens[<?= $k ?>][novo_nome]" class="<?= e(field_class("itens.$k.novo_nome")) ?>" maxlength="160" value="<?= e((string) ($o['novo_nome'] ?? $it['descricao'])) ?>"<?= field_aria("itens.$k.novo_nome") ?>>
                    <?= error_for("itens.$k.novo_nome") ?>
                  </div>
                  <div>
                    <label class="label" for="it-nun-<?= $k ?>">Unidade de estoque</label>
                    <select id="it-nun-<?= $k ?>" name="itens[<?= $k ?>][novo_unidade]" class="select" data-novo-unidade>
                      <?= options($unidades, (string) ($o['novo_unidade'] ?? (ImportadorNfe::unidade($it['utrib']) === 'KG' ? 'KG' : ImportadorNfe::unidade($it['ucom'])))) ?>
                    </select>
                  </div>
                  <p class="help sm:col-span-2">NCM <?= e($it['ncm']) ?><?= $it['ean'] ? ' e EAN ' . e($it['ean']) : '' ?> vêm da nota; o grupo tributário segue produtos do mesmo NCM. Complete o cadastro depois em Produtos.</p>
                </div>

                <div class="flex flex-wrap items-end gap-3">
                  <div>
                    <label class="label" for="it-base-<?= $k ?>">Quantidade da nota</label>
                    <select id="it-base-<?= $k ?>" name="itens[<?= $k ?>][base]" class="select w-auto" data-base>
                      <?= options(['com' => $q4((int) $it['qcom']) . ' ' . $it['ucom'] . ' (comercial)', 'trib' => $q4((int) $it['qtrib']) . ' ' . $it['utrib'] . ' (tributável)'], $base) ?>
                    </select>
                  </div>
                  <div>
                    <label class="label" for="it-fator-<?= $k ?>">× fator</label>
                    <input id="it-fator-<?= $k ?>" name="itens[<?= $k ?>][fator]" class="<?= e(field_class("itens.$k.fator")) ?> input-num w-24" inputmode="decimal" value="<?= e($fator) ?>" data-fator<?= field_aria("itens.$k.fator") ?>>
                  </div>
                  <p class="pb-2 text-sm" data-conversao aria-live="polite"></p>
                </div>
                <?= error_for("itens.$k.fator") ?>
                <p class="help text-amber-700" data-aviso-unidade <?= $s['conferir_unidade'] ? '' : 'hidden' ?>><?= icon('alert', 'h-3.5 w-3.5 inline') ?> Unidade da nota diferente da unidade do produto: informe quantas unidades de estoque há em 1 unidade da nota.</p>
              </div>
            </div>
          </li>
        <?php endforeach; ?>
        </ol>
      </div>

      <div class="card">
        <div class="card-header"><h2 class="card-title">Entrada e pagamento</h2></div>
        <div class="card-body grid gap-4 lg:grid-cols-2">
          <div>
            <label class="label" for="data">Data do recebimento <span class="req">*</span></label>
            <input id="data" type="date" name="data" class="<?= e(field_class('data')) ?>" value="<?= e((string) old('data', date('Y-m-d'))) ?>" min="<?= e(min($nota['emissao'], date('Y-m-d'))) ?>" max="<?= e(date('Y-m-d')) ?>"<?= field_aria('data') ?>>
            <?= error_for('data') ?>
          </div>
          <div data-show-if="destino=estoque">
            <label class="label" for="deposito_id">Depósito de entrada</label>
            <select id="deposito_id" name="deposito_id" class="select"><?= options($depositos, (string) old('deposito_id', (string) $depositoPadrao)) ?></select>
          </div>
          <div data-show-if="destino=consumo">
            <label class="label" for="plano_conta_id">Conta da despesa <span class="req">*</span></label>
            <select id="plano_conta_id" name="plano_conta_id" class="<?= e(field_class('plano_conta_id', 'select')) ?>"<?= field_aria('plano_conta_id') ?>>
              <option value="">Escolha a conta…</option>
              <?php foreach ($contas as $grupo => $ops): ?>
                <optgroup label="<?= e($grupo) ?>"><?= options($ops, (string) old('plano_conta_id', (string) ($conf['conta_sugerida'] ?? ''))) ?></optgroup>
              <?php endforeach; ?>
            </select>
            <?= error_for('plano_conta_id') ?>
            <p class="help">Nota de serviço (tratamento térmico, calibração): não entra no estoque, vira despesa nesta conta.</p>
          </div>
          <div data-show-if="destino=consumo">
            <label class="label" for="centro_custo_id">Centro de custo</label>
            <select id="centro_custo_id" name="centro_custo_id" class="select">
              <?= options(array_column(array_map(static fn (array $cc): array => ['id' => $cc['id'], 'n' => $cc['codigo'] . ' — ' . $cc['nome']], $centros), 'n', 'id'), (string) old('centro_custo_id', ''), 'Centro padrão do usuário') ?>
            </select>
          </div>
          <div>
            <label class="label" for="forma_pagamento_id">Forma de pagamento das duplicatas</label>
            <select id="forma_pagamento_id" name="forma_pagamento_id" class="select"><?= options($formas, (string) old('forma_pagamento_id', (string) ($conf['forma_sugerida'] ?? ''))) ?></select>
          </div>
          <div class="lg:col-span-2">
            <?php if ($nota['duplicatas']): ?>
              <p class="label">Duplicatas (viram contas a pagar)</p>
              <ul class="flex flex-wrap gap-2 text-sm">
                <?php foreach ($nota['duplicatas'] as $d): ?>
                  <li class="rounded-md border border-line px-3 py-1.5 tnum"><span class="text-ink-muted"><?= e($d['numero']) ?></span> · <?= e(d($d['vencimento'])) ?><?php if ($verCustos): ?> · <strong><?= e(money((int) $d['valor'])) ?></strong><?php endif; ?></li>
                <?php endforeach; ?>
              </ul>
            <?php else: ?>
              <p class="text-sm text-ink-muted">A nota não tem duplicatas: o valor vira uma conta a pagar com vencimento na emissão (<?= e(d($nota['emissao'])) ?>). Ajuste o vencimento em Contas a pagar se precisar.</p>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <aside class="space-y-4 xl:sticky xl:top-20 xl:self-start">
      <div class="card card-body">
        <h2 class="text-sm font-semibold text-ink-muted">Fornecedor</h2>
        <?php if ($fornecedor): ?>
          <p class="mt-1 font-medium"><a class="link" href="<?= e(url('/cadastros/parceiros/' . (int) $fornecedor['id'])) ?>" target="_blank" rel="noopener"><?= e($fornecedor['nome']) ?></a></p>
          <p class="text-sm text-ink-muted"><?= e(doc_fmt($nota['emitente']['documento'])) ?> · já cadastrado</p>
        <?php else: ?>
          <p class="mt-1 font-medium"><?= e($nota['emitente']['nome']) ?></p>
          <p class="text-sm text-ink-muted"><?= e(doc_fmt($nota['emitente']['documento'])) ?> · <?= e($nota['emitente']['cidade']) ?>/<?= e($nota['emitente']['uf']) ?></p>
          <p class="mt-2 text-sm"><span class="badge badge-blue">Novo</span> Será cadastrado como fornecedor com os dados da nota.</p>
        <?php endif; ?>
      </div>
      <?php if ($verCustos): ?>
        <div class="card card-body">
          <h2 class="text-sm font-semibold text-ink-muted">Totais da nota</h2>
          <dl class="mt-2 grid grid-cols-[1fr_auto] gap-y-1 text-sm tnum">
            <dt>Produtos</dt><dd class="text-right"><?= e(money($nota['totais']['produtos'])) ?></dd>
            <?php foreach (['frete' => 'Frete', 'seguro' => 'Seguro', 'outras' => 'Outras despesas', 'ipi' => 'IPI', 'icms_st' => 'ICMS ST'] as $kk => $rot): ?>
              <?php if ($nota['totais'][$kk]): ?><dt class="text-ink-muted"><?= e($rot) ?></dt><dd class="text-right"><?= e(money($nota['totais'][$kk])) ?></dd><?php endif; ?>
            <?php endforeach; ?>
            <?php if ($nota['totais']['desconto']): ?><dt class="text-ink-muted">Desconto</dt><dd class="text-right">−<?= e(money($nota['totais']['desconto'])) ?></dd><?php endif; ?>
            <dt class="border-t border-line pt-1 font-semibold">Total da NF-e</dt><dd class="border-t border-line pt-1 text-right font-semibold"><?= e(money($nota['totais']['nota'])) ?></dd>
          </dl>
          <p class="help mt-2">Frete, IPI e ST entram no custo de cada item (rateio pelo valor).</p>
        </div>
      <?php endif; ?>
      <div class="card card-body space-y-2">
        <p class="text-sm text-ink-muted" data-resumo-destino aria-live="polite"></p>
        <button class="btn-primary w-full" data-confirmar-nfe><?= icon('check', 'h-4 w-4') ?>Confirmar entrada da nota</button>
      </div>
      <?php if ($nota['info']): ?>
        <div class="card card-body">
          <h2 class="text-sm font-semibold text-ink-muted">Informações complementares</h2>
          <p class="mt-1 whitespace-pre-line text-sm"><?= e($nota['info']) ?></p>
        </div>
      <?php endif; ?>
    </aside>
  </div>
</form>

<form method="post" action="<?= e(url('/compras/importar-xml/' . $id . '/descartar')) ?>" class="mt-4 flex justify-end" data-motivo="Descartar a NF-e <?= (int) $imp['numero'] ?>" data-confirm-text="A nota sai da fila sem gerar compra, estoque nem contas a pagar. Informe o motivo (ex.: nota cancelada pelo fornecedor)." data-confirm-label="Descartar">
  <?= csrf_field() ?>
  <button class="btn-danger-soft"><?= icon('trash', 'h-4 w-4') ?>Descartar esta nota</button>
</form>
<?php endif; ?>

<div class="card mt-6">
  <div class="card-header"><h2 class="card-title">Histórico</h2></div>
  <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?></div>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/compras.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
