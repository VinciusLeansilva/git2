<?php
/**
 * Nova NF-e de remessa/retorno (sem valor comercial), vinculada à OP ou ao bem.
 * @var \Erp\Core\View $this
 */
use Erp\Domain\Fiscal\Remessa;
use Erp\Domain\Fiscal\Tabelas;

$this->layout('layouts/app', ['title' => $title]);
$tipoSel = (string) old('tipo', $tipo);
$itensOld = old('itens', null);
$linhas = is_array($itensOld) ? array_values($itensOld) : ($linhasRemessa ?: ($item ? [$item] : []));
$linhas = array_pad($linhas, 4, []);
?>
<?php $this->insert('components/page-header', [
    'title' => 'Nova remessa ou retorno',
    'desc' => 'NF-e sem valor comercial para o material que sai para tratamento térmico ou conserto (e volta), ou para devolver o molde/material do cliente.',
    'crumbs' => [['Notas fiscais', '/fiscal/nfe'], ['Remessas e retornos', '/fiscal/remessas'], ['Nova']],
]) ?>

<?php if ($remessa): ?>
  <div class="alert alert-info mb-6" role="status">Retorno do material da sua remessa nº <?= (int) $remessa['numero'] ?> (<?= e($remessa['destinatario_nome']) ?>): como o fornecedor não emitiu nota de volta,
    esta será uma <strong>NF-e de entrada</strong> que baixa o saldo a retornar quando for autorizada. As quantidades abaixo são o saldo atual; reduza se voltou só uma parte.</div>
<?php endif; ?>
<form method="post" action="<?= e(url('/fiscal/remessas')) ?>" class="space-y-6" data-once>
  <?= csrf_field() ?>
  <section class="card card-body" aria-labelledby="t-tipo">
    <h2 id="t-tipo" class="card-subtitle mb-3">O que está saindo?</h2>
    <div class="grid gap-3 md:grid-cols-2">
      <?php foreach (Remessa::TIPOS as $k => $t): ?>
        <label class="flex cursor-pointer gap-3 rounded-lg border border-line p-3 hover:border-brand-500 has-[:checked]:border-brand-600 has-[:checked]:bg-brand-50">
          <input type="radio" class="radio mt-1" name="tipo" value="<?= e($k) ?>" <?= $tipoSel === $k ? 'checked' : '' ?>>
          <span>
            <span class="block font-medium"><?= e($t['rotulo']) ?> <span class="font-mono text-xs text-ink-muted"><?= e($t['cfop'][0]) ?>/<?= e($t['cfop'][1]) ?></span></span>
            <span class="block text-sm text-ink-muted">Ex.: <?= e($t['exemplo']) ?></span>
          </span>
        </label>
      <?php endforeach; ?>
    </div>
    <?= error_for('tipo') ?>
  </section>

  <section class="card card-body" aria-labelledby="t-quem">
    <h2 id="t-quem" class="card-subtitle mb-3">Para quem e por quê</h2>
    <div class="grid gap-4 md:grid-cols-2">
      <div class="md:col-span-2">
        <label class="label" for="destinatario-busca">Destinatário</label>
        <input class="<?= field_class('destinatario_id') ?>" id="destinatario-busca" name="destinatario_nome" placeholder="Fornecedor do tratamento térmico, oficina ou cliente — nome ou CNPJ"
               data-autocomplete="/api/parceiros" data-target="#destinatario_id" data-min-chars="2" autocomplete="off" value="<?= e((string) old('destinatario_nome', $remessa['destinatario_nome'] ?? ($ordem['cliente_nome'] ?? ''))) ?>" <?= field_aria('destinatario_id') ?>>
        <input type="hidden" id="destinatario_id" name="destinatario_id" value="<?= e((string) old('destinatario_id', $remessa['destinatario_id'] ?? '')) ?>">
        <?= error_for('destinatario_id') ?>
      </div>
      <div data-show-if="tipo=REMESSA_INDUSTRIALIZACAO|RETORNO_INDUSTRIALIZACAO|RETORNO_CONSERTO|REMESSA_CONSERTO">
        <label class="label" for="ordem_id">Ordem de produção</label>
        <select class="<?= field_class('ordem_id', 'select') ?>" id="ordem_id" name="ordem_id" <?= field_aria('ordem_id') ?>>
          <?= options(array_column(array_map(static fn ($o) => ['id' => $o['id'], 'r' => 'OP ' . $o['numero'] . ' — ' . $o['descricao']], $ordens), 'r', 'id'), (int) old('ordem_id', $ordem['id'] ?? 0), $ordens ? 'Sem OP' : 'Nenhuma OP aberta') ?>
        </select>
        <?= error_for('ordem_id') ?>
        <?php if (!$ordens): ?>
          <p class="help">Não há ordem de produção aberta (planejada, liberada, em produção, pausada ou em try-out) nesta empresa.
            <a class="link" href="<?= e(url('/producao/ordens')) ?>">Abra uma OP em Produção</a> e volte aqui, ou vincule a remessa a um bem do patrimônio.</p>
        <?php endif; ?>
      </div>
      <div data-show-if="tipo=REMESSA_CONSERTO">
        <label class="label" for="bem_id">Bem do patrimônio</label>
        <select class="<?= field_class('bem_id', 'select') ?>" id="bem_id" name="bem_id" <?= field_aria('bem_id') ?>>
          <?= options(array_column(array_map(static fn ($b) => ['id' => $b['id'], 'r' => $b['codigo'] . ' — ' . $b['nome']], $bens), 'r', 'id'), (int) old('bem_id', $bem['id'] ?? 0), 'Sem bem (peça de OP)') ?>
        </select>
        <?= error_for('bem_id') ?>
      </div>
      <div data-show-if="tipo=REMESSA_INDUSTRIALIZACAO|REMESSA_CONSERTO">
        <label class="label" for="retorno_previsto">Retorno previsto</label>
        <input class="<?= field_class('retorno_previsto') ?>" type="date" id="retorno_previsto" name="retorno_previsto" min="<?= date('Y-m-d') ?>"
               value="<?= e((string) old('retorno_previsto', date('Y-m-d', strtotime('+15 days')))) ?>" <?= field_aria('retorno_previsto') ?>>
        <?= error_for('retorno_previsto') ?>
        <p class="help">A suspensão do ICMS costuma valer 180 dias. O sistema avisa quando o prazo passar.</p>
      </div>
      <div class="md:col-span-2" data-show-if="tipo=RETORNO_INDUSTRIALIZACAO|RETORNO_CONSERTO">
        <label class="label" for="chave_referenciada">Chave da NF-e com que o material foi enviado</label>
        <input class="<?= field_class('chave_referenciada') ?> font-mono" id="chave_referenciada" name="chave_referenciada" inputmode="numeric" maxlength="54"
               value="<?= e((string) old('chave_referenciada', $remessa['chave'] ?? '')) ?>" placeholder="44 dígitos" <?= field_aria('chave_referenciada') ?>>
        <?= error_for('chave_referenciada') ?>
        <p class="help">Nota do cliente (molde ou material dele): saída <?= e('5902/5916') ?>. Chave de uma remessa <strong>sua</strong> que voltou sem nota do fornecedor: vira NF-e de
          entrada 1902/1916 (2902/2916 de outro estado), limitada ao saldo a retornar e com o valor unitário da remessa; deixe os itens em branco para devolver todo o saldo.</p>
      </div>
    </div>
  </section>

  <section class="card" aria-labelledby="t-itens">
    <div class="card-header"><h2 id="t-itens" class="card-title">Itens</h2><span class="text-sm text-ink-muted">sem valor comercial: informe o custo ou valor de mercado (base do seguro)</span></div>
    <?= error_for('itens') ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr><th>Descrição</th><th class="w-28">Código</th><th class="w-32">NCM</th><th class="w-20">Un.</th><th class="w-24">Qtd.</th><th class="w-32">Valor unit. (R$)</th></tr></thead>
        <tbody>
        <?php foreach ($linhas as $i => $l): ?>
          <?php $f = static fn (string $k): string => (string) ($l[$k] ?? ''); ?>
          <tr class="align-top">
            <td class="min-w-[240px]">
              <input type="hidden" name="itens[<?= $i ?>][produto_id]" value="<?= e($f('produto_id')) ?>">
              <input type="hidden" name="itens[<?= $i ?>][remessa_item_id]" value="<?= e($f('remessa_item_id')) ?>">
              <input class="<?= field_class("itens.$i.descricao", 'input input-sm') ?>" name="itens[<?= $i ?>][descricao]" maxlength="120" value="<?= e($f('descricao')) ?>" aria-label="Descrição do item <?= $i + 1 ?>" placeholder="<?= $i === 0 ? 'Placa porta-cavidade P20 para têmpera' : '' ?>">
              <?= error_for("itens.$i.descricao") ?>
            </td>
            <td><input class="input input-sm font-mono" name="itens[<?= $i ?>][codigo]" maxlength="60" value="<?= e($f('codigo')) ?>" aria-label="Código do item <?= $i + 1 ?>"></td>
            <td><input class="<?= field_class("itens.$i.ncm", 'input input-sm') ?> font-mono" name="itens[<?= $i ?>][ncm]" maxlength="10" inputmode="numeric" value="<?= e($f('ncm')) ?>" aria-label="NCM do item <?= $i + 1 ?>" placeholder="8480.71.00"><?= error_for("itens.$i.ncm") ?></td>
            <td><input class="input input-sm" name="itens[<?= $i ?>][unidade]" maxlength="6" value="<?= e($f('unidade') ?: 'PC') ?>" aria-label="Unidade do item <?= $i + 1 ?>"></td>
            <td><input class="<?= field_class("itens.$i.quantidade", 'input input-sm') ?> input-num" name="itens[<?= $i ?>][quantidade]" inputmode="decimal" value="<?= e($f('quantidade')) ?>" aria-label="Quantidade do item <?= $i + 1 ?>"><?= error_for("itens.$i.quantidade") ?></td>
            <td><input class="<?= field_class("itens.$i.valor_unitario", 'input input-sm') ?> input-num" name="itens[<?= $i ?>][valor_unitario]" data-mask="money" inputmode="decimal" value="<?= e($f('valor_unitario')) ?>" aria-label="Valor unitário do item <?= $i + 1 ?>"><?= error_for("itens.$i.valor_unitario") ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="px-4 pb-3 text-xs text-ink-muted">Linhas em branco são ignoradas. ICMS: CSOSN 400 no Simples (CST 50 suspensão no regime normal); sem cobrança (pagamento "90 - sem pagamento").</p>
  </section>

  <section class="card card-body" aria-labelledby="t-transp">
    <h2 id="t-transp" class="card-subtitle mb-3">Transporte</h2>
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
      <div><label class="label" for="modalidade_frete">Frete</label><select class="select" id="modalidade_frete" name="modalidade_frete"><?= options(Tabelas::MODALIDADE_FRETE, (int) old('modalidade_frete', 0)) ?></select></div>
      <div><label class="label" for="transportadora_id">Transportadora</label><select class="select" id="transportadora_id" name="transportadora_id"><?= options($transportadoras, (int) old('transportadora_id', 0), 'Própria / sem transportadora') ?></select></div>
      <div><label class="label" for="volumes">Volumes</label><input class="input tnum" id="volumes" name="volumes" inputmode="numeric" value="<?= e((string) old('volumes', '1')) ?>"></div>
      <div><label class="label" for="peso_bruto">Peso bruto (kg)</label><input class="input tnum" id="peso_bruto" name="peso_bruto" inputmode="decimal" value="<?= e((string) old('peso_bruto', '')) ?>"></div>
      <div class="sm:col-span-2 lg:col-span-4">
        <label class="label" for="informacoes_complementares">Informações complementares</label>
        <textarea class="textarea" id="informacoes_complementares" name="informacoes_complementares" rows="2" maxlength="2000" placeholder="Em branco: o sistema escreve o vínculo com a OP/bem, o retorno previsto e a referência da nota."><?= e((string) old('informacoes_complementares', '')) ?></textarea>
        <p class="help">Inclua o dispositivo legal da suspensão do ICMS da sua UF, se o contador pedir.</p>
      </div>
    </div>
  </section>

  <div class="flex flex-wrap items-center gap-3">
    <button class="btn-primary btn-lg"><?= icon('send', 'h-5 w-5') ?>Emitir nota de remessa/retorno</button>
    <a class="btn-ghost" href="<?= e(url('/fiscal/remessas')) ?>">Cancelar</a>
    <?php if ((int) $ambiente === 2): ?><span class="badge badge-yellow">Homologação — sem valor fiscal</span><?php endif; ?>
  </div>
</form>
