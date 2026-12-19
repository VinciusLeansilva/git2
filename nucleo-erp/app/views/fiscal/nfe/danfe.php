<?php
/**
 * DANFE retrato (A4) gerado do XML da nota. Imprima ou salve em PDF pelo navegador.
 * @var \Erp\Core\View $this
 * @var array<string,mixed> $d dados (Erp\Domain\Fiscal\Danfe::dados)
 * @var array<string,mixed> $n linha de nfes
 */
use Erp\Domain\Fiscal\Chave;
use Erp\Domain\Fiscal\Code128;
use Erp\Domain\Fiscal\Tabelas;
use Erp\Support\Dec;

$this->layout($layout ?? 'layouts/app', ['title' => $title]);
$publico = ($layout ?? '') !== '';
$m = static fn (string $v): string => $v === '' ? '0,00' : money($v, false);
$box = static function (string $rotulo, string $valor, string $classe = '', bool $mono = false): string {
    return '<div class="min-w-0 border-b border-r border-black px-1 py-0.5 ' . $classe . '"><div class="text-[6.5px] font-semibold uppercase leading-tight">' . e($rotulo)
        . '</div><div class="truncate text-[9px] leading-tight' . ($mono ? ' font-mono' : '') . '">' . ($valor === '' ? '&nbsp;' : e($valor)) . '</div></div>';
};
$secao = static fn (string $t): string => '<div class="mt-1.5 text-[7px] font-bold uppercase">' . e($t) . '</div>';
$docFmt = static fn (string $doc): string => doc_fmt($doc) ?: $doc;
$dataHora = static fn (string $iso): string => $iso !== '' ? date('d/m/Y H:i:s', (int) strtotime($iso)) : '';
$data = static fn (string $iso): string => $iso !== '' ? date('d/m/Y', (int) strtotime($iso)) : '';
$e = $d['emit'];
$dst = $d['dest'];
$tr = $d['transp'];
$tt = $d['totais'];
?>
<div class="no-print mb-4 flex flex-wrap items-center justify-between gap-2">
  <?php if ($publico): ?>
  <a class="btn-ghost" href="<?= e($linkXml ?? '#') ?>"><?= icon('download', 'h-4 w-4') ?>Baixar o XML</a>
  <?php else: ?>
  <a class="btn-ghost" href="<?= e(url('/fiscal/nfe/' . (int) $n['id'])) ?>"><?= icon('arrow-left', 'h-4 w-4') ?>Voltar para a nota</a>
  <?php endif; ?>
  <div class="flex flex-wrap items-center gap-2">
    <?php if ($d['sem_valor']): ?><span class="badge badge-yellow"><?= e($d['motivo_sem_valor']) ?></span><?php endif; ?>
    <button type="button" class="btn-primary" data-print><?= icon('printer', 'h-4 w-4') ?>Imprimir ou salvar PDF</button>
  </div>
</div>

<article class="print-sheet card relative overflow-hidden !p-5 leading-tight" aria-label="DANFE da NF-e <?= (int) $d['numero'] ?>">
  <?php if ($d['sem_valor']): ?>
    <div class="pointer-events-none absolute inset-x-0 bottom-0 top-[42%] z-10 flex items-center justify-center" aria-hidden="true">
      <div class="-rotate-[24deg] whitespace-nowrap text-[38px] font-black uppercase tracking-wider text-black/[0.07]"><?= e($d['motivo_sem_valor']) ?></div>
    </div>
  <?php endif; ?>

  <div class="grid grid-cols-12 border-l border-t border-black">
    <div class="col-span-10 grid grid-cols-10">
      <div class="col-span-10 border-b border-r border-black px-1 py-0.5 text-[7px]">RECEBEMOS DE <?= e(mb_strtoupper($e['nome'])) ?> OS PRODUTOS CONSTANTES DA NOTA FISCAL INDICADA AO LADO. EMISSÃO: <?= e($data($d['emissao'])) ?> · DESTINATÁRIO: <?= e(mb_strtoupper($dst['nome'])) ?> · VALOR TOTAL: R$ <?= e($m($tt['nota'])) ?></div>
      <?= $box('Data de recebimento', '', 'col-span-3 h-7') ?>
      <?= $box('Identificação e assinatura do recebedor', '', 'col-span-7 h-7') ?>
    </div>
    <div class="col-span-2 flex flex-col items-center justify-center border-b border-r border-black text-center">
      <div class="text-[11px] font-bold">NF-e</div>
      <div class="text-[9px]">Nº <?= e(number_format($d['numero'], 0, ',', '.')) ?></div>
      <div class="text-[9px]">Série <?= (int) $d['serie'] ?></div>
    </div>
  </div>
  <div class="my-1.5 border-t border-dashed border-black"></div>

  <div class="grid grid-cols-12 border-l border-t border-black">
    <div class="col-span-5 border-b border-r border-black p-1.5">
      <div class="text-[12px] font-bold leading-tight"><?= e($e['nome']) ?></div>
      <?php if ($e['fantasia']): ?><div class="text-[8px]"><?= e($e['fantasia']) ?></div><?php endif; ?>
      <div class="mt-1 text-[8px]"><?= e($e['logradouro']) ?></div>
      <div class="text-[8px]"><?= e($e['bairro']) ?> · <?= e($e['municipio']) ?>/<?= e($e['uf']) ?> · CEP <?= e(cep_fmt($e['cep'])) ?></div>
      <?php if ($e['fone']): ?><div class="text-[8px]">Fone <?= e(phone_fmt($e['fone'])) ?></div><?php endif; ?>
    </div>
    <div class="col-span-2 flex flex-col items-center justify-center border-b border-r border-black p-1 text-center">
      <div class="text-[13px] font-black tracking-wide">DANFE</div>
      <div class="text-[6.5px] leading-tight">Documento Auxiliar da Nota Fiscal Eletrônica</div>
      <div class="mt-1 flex items-center gap-1 text-left text-[7px] leading-tight"><span>0 - Entrada<br>1 - Saída</span><span class="border border-black px-1.5 text-[11px] font-bold"><?= (int) $d['tipo'] ?></span></div>
      <div class="mt-1 text-[9px] font-bold">Nº <?= e(number_format($d['numero'], 0, ',', '.')) ?></div>
      <div class="text-[9px]">Série <?= (int) $d['serie'] ?> · Folha 1/1</div>
    </div>
    <div class="relative z-20 col-span-5 border-b border-r border-black bg-white p-1">
      <div class="h-11 w-full [&>svg]:h-full [&>svg]:w-full"><?= Code128::svg($d['chave'], 50, 'Chave de acesso ' . $d['chave']) ?></div>
      <div class="mt-1 text-[6.5px] font-semibold uppercase">Chave de acesso</div>
      <div class="font-mono text-[9px] font-semibold tracking-tight"><?= e(Chave::formatar($d['chave'])) ?></div>
      <div class="mt-1 text-[7px] leading-tight">Consulta de autenticidade no portal nacional da NF-e (www.nfe.fazenda.gov.br/portal) ou no site da SEFAZ autorizadora.</div>
    </div>
    <?= $box('Natureza da operação', $d['natureza'], 'col-span-7') ?>
    <?= $box($d['protocolo'] ? 'Protocolo de autorização de uso' : 'Situação', $d['protocolo'] ? $d['protocolo'] . ' - ' . $dataHora($d['autorizacao']) : $d['motivo_sem_valor'], 'col-span-5', true) ?>
    <?= $box('Inscrição estadual', $e['ie'], 'col-span-4') ?>
    <?= $box('Inscr. estadual do subst. trib.', $e['iest'], 'col-span-4') ?>
    <?= $box('CNPJ', $docFmt($e['doc']), 'col-span-4', true) ?>
  </div>

  <?= $secao('Destinatário / remetente') ?>
  <div class="grid grid-cols-12 border-l border-t border-black">
    <?= $box('Nome / razão social', $dst['nome'], 'col-span-7') ?>
    <?= $box('CNPJ / CPF', $docFmt($dst['doc']), 'col-span-3', true) ?>
    <?= $box('Data da emissão', $data($d['emissao']), 'col-span-2') ?>
    <?= $box('Endereço', $dst['logradouro'], 'col-span-6') ?>
    <?= $box('Bairro / distrito', $dst['bairro'], 'col-span-3') ?>
    <?= $box('CEP', cep_fmt($dst['cep']), 'col-span-1') ?>
    <?= $box('Data da saída', $data($d['saida']), 'col-span-2') ?>
    <?= $box('Município', $dst['municipio'], 'col-span-4') ?>
    <?= $box('Fone / fax', $dst['fone'] ? phone_fmt($dst['fone']) : '', 'col-span-2') ?>
    <?= $box('UF', $dst['uf'], 'col-span-1') ?>
    <?= $box('Inscrição estadual', $dst['ie'], 'col-span-3') ?>
    <?= $box('Hora da saída', $d['saida'] !== '' ? date('H:i:s', (int) strtotime($d['saida'])) : '', 'col-span-2') ?>
  </div>

  <?php if ($d['duplicatas'] || $d['pagamentos']): ?>
    <?= $secao('Fatura / duplicatas') ?>
    <div class="flex flex-wrap border-l border-t border-black">
      <?php foreach ($d['duplicatas'] as $dp): ?>
        <div class="border-b border-r border-black px-1 py-0.5 text-[8px]">Dup. <span class="font-semibold"><?= e($dp['numero']) ?></span> · venc. <?= e(d($dp['vencimento'])) ?> · R$ <?= e($m($dp['valor'])) ?></div>
      <?php endforeach; ?>
      <?php foreach ($d['pagamentos'] as $pg): ?>
        <?php if (!$d['duplicatas'] || !$pg['a_prazo']): ?>
          <div class="border-b border-r border-black px-1 py-0.5 text-[8px]"><?= e($pg['meio']) ?> · <?= $pg['a_prazo'] ? 'a prazo' : 'à vista' ?> · R$ <?= e($m($pg['valor'])) ?></div>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?= $secao('Cálculo do imposto') ?>
  <div class="grid grid-cols-10 border-l border-t border-black">
    <?= $box('Base de cálc. do ICMS', $m($tt['bc_icms']), 'col-span-2 text-right') ?>
    <?= $box('Valor do ICMS', $m($tt['icms']), 'col-span-2 text-right') ?>
    <?= $box('Base de cálc. ICMS S.T.', $m($tt['bc_st']), 'col-span-2 text-right') ?>
    <?= $box('Valor do ICMS subst.', $m($tt['st']), 'col-span-2 text-right') ?>
    <?= $box('Valor total dos produtos', $m($tt['produtos']), 'col-span-2 text-right') ?>
    <?= $box('Valor do frete', $m($tt['frete']), 'col-span-2 text-right') ?>
    <?= $box('Valor do seguro', $m($tt['seguro']), 'col-span-1 text-right') ?>
    <?= $box('Desconto', $m($tt['desconto']), 'col-span-2 text-right') ?>
    <?= $box('Outras despesas', $m($tt['outros']), 'col-span-2 text-right') ?>
    <?= $box('Valor total do IPI', $m($tt['ipi']), 'col-span-1 text-right') ?>
    <div class="col-span-2 border-b border-r border-black bg-black/[0.04] px-1 py-0.5 text-right"><div class="text-[6.5px] font-semibold uppercase">Valor total da nota</div><div class="text-[11px] font-bold">R$ <?= e($m($tt['nota'])) ?></div></div>
  </div>

  <?= $secao('Transportador / volumes transportados') ?>
  <div class="grid grid-cols-12 border-l border-t border-black">
    <?= $box('Nome / razão social', $tr['nome'], 'col-span-4') ?>
    <?= $box('Frete por conta', $tr['modalidade'] . ' - ' . (Tabelas::MODALIDADE_FRETE[$tr['modalidade']] ?? ''), 'col-span-3') ?>
    <?= $box('CNPJ / CPF', $tr['doc'] !== '' ? $docFmt($tr['doc']) : '', 'col-span-3', true) ?>
    <?= $box('Inscrição estadual', $tr['ie'], 'col-span-2') ?>
    <?= $box('Endereço', $tr['endereco'], 'col-span-6') ?>
    <?= $box('Município', $tr['municipio'], 'col-span-4') ?>
    <?= $box('UF', $tr['uf'], 'col-span-2') ?>
    <?= $box('Quantidade', $tr['volumes'], 'col-span-2') ?>
    <?= $box('Espécie', $tr['especie'], 'col-span-3') ?>
    <?= $box('Marca', $tr['marca'], 'col-span-3') ?>
    <?= $box('Peso bruto (kg)', $tr['peso_bruto'] !== '' ? qty($tr['peso_bruto']) : '', 'col-span-2 text-right') ?>
    <?= $box('Peso líquido (kg)', $tr['peso_liquido'] !== '' ? qty($tr['peso_liquido']) : '', 'col-span-2 text-right') ?>
  </div>

  <?= $secao('Dados dos produtos / serviços') ?>
  <table class="w-full border-collapse text-[7.5px] leading-tight">
    <thead>
      <tr class="[&>th]:border [&>th]:border-black [&>th]:px-0.5 [&>th]:py-0.5 [&>th]:text-[6.5px] [&>th]:font-semibold [&>th]:uppercase">
        <th class="text-left">Código</th><th class="text-left">Descrição do produto</th><th>NCM/SH</th><th><?= in_array($e['crt'], [1, 4], true) ? 'CSOSN' : 'CST' ?></th><th>CFOP</th><th>Un.</th>
        <th class="text-right">Quant.</th><th class="text-right">Valor unit.</th><th class="text-right">Valor total</th><th class="text-right">BC ICMS</th><th class="text-right">V. ICMS</th>
        <th class="text-right">V. IPI</th><th class="text-right">Alíq. ICMS</th><th class="text-right">Alíq. IPI</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($d['itens'] as $it): ?>
      <tr class="align-top [&>td]:border-x [&>td]:border-black [&>td]:px-0.5 [&>td]:py-0.5">
        <td class="font-mono"><?= e($it['codigo']) ?></td>
        <td><?= e($it['descricao']) ?><?= $it['info'] ? '<div class="text-[6.5px] italic">' . e($it['info']) . '</div>' : '' ?></td>
        <td class="text-center font-mono"><?= e($it['ncm']) ?></td>
        <td class="text-center"><?= e($it['cst']) ?></td>
        <td class="text-center"><?= e($it['cfop']) ?></td>
        <td class="text-center"><?= e($it['unidade']) ?></td>
        <td class="text-right tnum"><?= e(qty($it['quantidade'], 4)) ?></td>
        <td class="text-right tnum"><?= e(Dec::format((int) Dec::toScaled($it['unitario'], 10), 10, 2, 4)) ?></td>
        <td class="text-right tnum"><?= e($m($it['total'])) ?></td>
        <td class="text-right tnum"><?= e($m($it['bc_icms'])) ?></td>
        <td class="text-right tnum"><?= e($m($it['v_icms'])) ?></td>
        <td class="text-right tnum"><?= e($m($it['v_ipi'])) ?></td>
        <td class="text-right tnum"><?= e($it['p_icms'] !== '' ? pct($it['p_icms']) : '0%') ?></td>
        <td class="text-right tnum"><?= e($it['p_ipi'] !== '' ? pct($it['p_ipi']) : '0%') ?></td>
      </tr>
    <?php endforeach; ?>
      <tr><td colspan="14" class="border-t border-black"></td></tr>
    </tbody>
  </table>

  <?= $secao('Dados adicionais') ?>
  <div class="grid grid-cols-12 border-l border-t border-black">
    <div class="col-span-8 min-h-[70px] border-b border-r border-black px-1 py-0.5">
      <div class="text-[6.5px] font-semibold uppercase">Informações complementares</div>
      <div class="whitespace-pre-line text-[8px]"><?= e(trim($d['inf_cpl'] . ($d['inf_fisco'] !== '' ? "\n" . $d['inf_fisco'] : ''))) ?></div>
    </div>
    <div class="col-span-4 border-b border-r border-black px-1 py-0.5">
      <div class="text-[6.5px] font-semibold uppercase">Reservado ao fisco</div>
    </div>
  </div>
  <p class="mt-1 text-right text-[6.5px]">Impresso em <?= e(date('d/m/Y H:i')) ?> · Núcleo ERP</p>
</article>
