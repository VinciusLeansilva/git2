<?php
/**
 * Fiscal › Configurações: emitente, numeração e transmissão, certificado A1.
 * @var \Erp\Core\View $this
 */
use Erp\Domain\Fiscal\Configuracao;
use Erp\Domain\Fiscal\Tabelas;

$this->layout('layouts/app', ['title' => $title]);
$ev = static fn (string $k): string => (string) old($k, $emit[$k] ?? '');
$cv = static fn (string $k): string => (string) old($k, (string) ($cfg[$k] ?? ''));
$homolog = (int) $cfg['ambiente'] === 2;
?>
<?php $this->insert('components/page-header', [
    'title' => 'Configurações fiscais',
    'desc' => 'Dados que vão em toda NF-e: quem emite, a numeração e o certificado digital que assina.',
    'crumbs' => [['Notas fiscais', '/fiscal/nfe'], ['Configurações']],
]) ?>

<nav class="mb-6 flex flex-wrap gap-2 text-sm" aria-label="Seções">
  <a class="btn-ghost btn-sm" href="#emitente"><?= icon('building', 'h-4 w-4') ?>Emitente<?= $pendencias ? ' <span class="badge badge-red">' . count($pendencias) . '</span>' : '' ?></a>
  <a class="btn-ghost btn-sm" href="#numeracao"><?= icon('list', 'h-4 w-4') ?>Numeração e emissão</a>
  <a class="btn-ghost btn-sm" href="#certificado"><?= icon('shield', 'h-4 w-4') ?>Certificado A1<?= !$certificado ? ' <span class="badge badge-orange">não instalado</span>' : '' ?></a>
</nav>

<div class="space-y-6">
  <section class="card scroll-mt-4" id="emitente" aria-labelledby="t-emitente">
    <div class="card-header">
      <h2 id="t-emitente" class="card-title">Emitente</h2>
      <span class="text-sm text-ink-muted"><?= e($emit['nome'] ?? '') ?></span>
    </div>
    <form method="post" action="<?= e(url('/fiscal/configuracoes/emitente')) ?>" class="card-body" data-once>
      <?= csrf_field() ?>
      <input type="hidden" name="versao" value="<?= (int) ($emit['versao'] ?? 0) ?>">
      <?php if ($pendencias): ?>
        <div class="alert alert-warning mb-4" role="status"><?= icon('alert', 'h-5 w-5 shrink-0') ?>
          <p>Para emitir, falta: <?= e(implode(', ', array_column($pendencias, 'texto'))) ?>.</p>
        </div>
      <?php endif; ?>
      <div class="grid gap-4 sm:grid-cols-6">
        <div class="sm:col-span-4">
          <label class="label" for="razao_social">Razão social</label>
          <input class="<?= field_class('razao_social') ?>" id="razao_social" name="razao_social" maxlength="160" required value="<?= e($ev('razao_social')) ?>" <?= field_aria('razao_social') ?>>
          <?= error_for('razao_social') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="cnpj">CNPJ</label>
          <input class="<?= field_class('cnpj') ?> font-mono" id="cnpj" name="cnpj" data-mask="cnpj" inputmode="numeric" required value="<?= e(doc_fmt($ev('cnpj')) ?: $ev('cnpj')) ?>" <?= field_aria('cnpj') ?>>
          <?= error_for('cnpj') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="ie">Inscrição estadual</label>
          <input class="<?= field_class('ie') ?> font-mono" id="ie" name="ie" maxlength="14" value="<?= e($ev('ie')) ?>" <?= field_aria('ie') ?>>
          <?= error_for('ie') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="im">Inscrição municipal</label>
          <input class="<?= field_class('im') ?> font-mono" id="im" name="im" maxlength="15" value="<?= e($ev('im')) ?>" <?= field_aria('im') ?>>
          <?= error_for('im') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="cnae">CNAE principal</label>
          <input class="<?= field_class('cnae') ?> font-mono" id="cnae" name="cnae" maxlength="9" placeholder="2543-8/00" value="<?= e($ev('cnae')) ?>" <?= field_aria('cnae') ?>>
          <?= error_for('cnae') ?>
        </div>
        <div class="sm:col-span-6">
          <label class="label" for="crt">Regime tributário (CRT)</label>
          <select class="<?= field_class('crt', 'select') ?>" id="crt" name="crt" <?= field_aria('crt') ?>><?= options(Tabelas::CRT, (int) $ev('crt')) ?></select>
          <?= error_for('crt') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="cep">CEP</label>
          <input class="<?= field_class('cep') ?>" id="cep" name="cep" data-mask="cep" data-cep-lookup inputmode="numeric" value="<?= e(cep_fmt($ev('cep')) ?: $ev('cep')) ?>" <?= field_aria('cep') ?>>
          <?= error_for('cep') ?>
        </div>
        <div class="sm:col-span-4">
          <label class="label" for="logradouro">Logradouro</label>
          <input class="<?= field_class('logradouro') ?>" id="logradouro" name="logradouro" maxlength="60" value="<?= e($ev('logradouro')) ?>" <?= field_aria('logradouro') ?>>
          <?= error_for('logradouro') ?>
        </div>
        <div class="sm:col-span-1">
          <label class="label" for="numero">Número</label>
          <input class="<?= field_class('numero') ?>" id="numero" name="numero" maxlength="60" value="<?= e($ev('numero')) ?>" <?= field_aria('numero') ?>>
          <?= error_for('numero') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="complemento">Complemento</label>
          <input class="input" id="complemento" name="complemento" maxlength="60" value="<?= e($ev('complemento')) ?>">
        </div>
        <div class="sm:col-span-3">
          <label class="label" for="bairro">Bairro</label>
          <input class="<?= field_class('bairro') ?>" id="bairro" name="bairro" maxlength="60" value="<?= e($ev('bairro')) ?>" <?= field_aria('bairro') ?>>
          <?= error_for('bairro') ?>
        </div>
        <div class="sm:col-span-3">
          <label class="label" for="cidade">Cidade</label>
          <input class="<?= field_class('cidade') ?>" id="cidade" name="cidade" maxlength="60" value="<?= e($ev('cidade')) ?>" <?= field_aria('cidade') ?>>
          <?= error_for('cidade') ?>
        </div>
        <div class="sm:col-span-1">
          <label class="label" for="uf">UF</label>
          <select class="<?= field_class('uf', 'select') ?>" id="uf" name="uf" <?= field_aria('uf') ?>><?= options(array_combine(array_keys(Tabelas::UF_CODIGO), array_keys(Tabelas::UF_CODIGO)), $ev('uf'), '—') ?></select>
          <?= error_for('uf') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="codigo_municipio">Código IBGE</label>
          <input class="<?= field_class('codigo_municipio') ?> font-mono" id="codigo_municipio" name="codigo_municipio" maxlength="7" inputmode="numeric" value="<?= e($ev('codigo_municipio')) ?>" <?= field_aria('codigo_municipio') ?>>
          <?= error_for('codigo_municipio') ?>
          <p class="help">Preenchido pela tabela do IBGE a partir da cidade e UF.</p>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="telefone">Telefone</label>
          <input class="<?= field_class('telefone') ?>" id="telefone" name="telefone" data-mask="phone" value="<?= e($ev('telefone')) ?>" <?= field_aria('telefone') ?>>
          <?= error_for('telefone') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="email">E-mail</label>
          <input class="<?= field_class('email') ?>" id="email" name="email" type="email" maxlength="190" value="<?= e($ev('email')) ?>" <?= field_aria('email') ?>>
          <?= error_for('email') ?>
        </div>
      </div>
      <div class="mt-4"><button class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Salvar emitente</button></div>
    </form>
  </section>

  <section class="card scroll-mt-4" id="numeracao" aria-labelledby="t-numeracao">
    <div class="card-header">
      <h2 id="t-numeracao" class="card-title">Numeração e emissão</h2>
      <span class="badge <?= $homolog ? 'badge-yellow' : 'badge-green' ?>"><?= $homolog ? 'Homologação' : 'Produção' ?></span>
    </div>
    <form method="post" action="<?= e(url('/fiscal/configuracoes')) ?>" class="card-body" data-once>
      <?= csrf_field() ?>
      <div class="grid gap-4 sm:grid-cols-6">
        <fieldset class="sm:col-span-6">
          <legend class="label">Ambiente da SEFAZ</legend>
          <div class="segmented">
            <?php foreach (Tabelas::AMBIENTES as $k => $rot): ?>
              <label><input class="sr-only" type="radio" name="ambiente" value="<?= $k ?>" <?= (int) $cv('ambiente') === $k ? 'checked' : '' ?>><span><?= e($rot) ?></span></label>
            <?php endforeach; ?>
          </div>
          <?php if ($homolog): ?>
            <div class="mt-3 max-w-md" data-show-if="ambiente=1">
              <label class="label" for="confirmacao">Para ligar a produção, digite PRODUÇÃO</label>
              <input class="<?= field_class('confirmacao') ?>" id="confirmacao" name="confirmacao" autocomplete="off" <?= field_aria('confirmacao') ?>>
              <?= error_for('confirmacao') ?>
              <p class="help">Em produção as notas têm valor fiscal e usam a numeração de produção (separada da de testes). Exige emitente completo, certificado válido e transmissão real.</p>
            </div>
          <?php else: ?>
            <p class="help mt-2" data-show-if="ambiente=2">As notas de homologação são de teste e usam numeração separada.</p>
          <?php endif; ?>
        </fieldset>
        <div class="sm:col-span-1">
          <label class="label" for="serie">Série</label>
          <input class="<?= field_class('serie') ?> tnum" id="serie" name="serie" inputmode="numeric" value="<?= e($cv('serie')) ?>" <?= field_aria('serie') ?>>
          <?= error_for('serie') ?>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="proximo_numero">Próximo número</label>
          <input class="<?= field_class('proximo_numero') ?> tnum" id="proximo_numero" name="proximo_numero" inputmode="numeric" value="<?= e($cv('proximo_numero')) ?>" <?= field_aria('proximo_numero') ?>>
          <?= error_for('proximo_numero') ?>
          <p class="help"><?= (int) $cfg['ultimo_numero'] > 0 ? 'Última usada nesta série: ' . e(number_format((int) $cfg['ultimo_numero'], 0, ',', '.')) . '.' : 'Ao migrar de outro emissor, informe o número seguinte à última nota emitida lá.' ?></p>
        </div>
        <div class="sm:col-span-3">
          <label class="label" for="transporte">Transmissão</label>
          <select class="<?= field_class('transporte', 'select') ?>" id="transporte" name="transporte" <?= field_aria('transporte') ?>><?= options(Configuracao::TRANSPORTES, $cv('transporte')) ?></select>
          <?= error_for('transporte') ?>
        </div>
        <div class="sm:col-span-6">
          <label class="label" for="natureza_operacao">Natureza da operação padrão</label>
          <input class="<?= field_class('natureza_operacao') ?>" id="natureza_operacao" name="natureza_operacao" maxlength="60" value="<?= e($cv('natureza_operacao')) ?>" <?= field_aria('natureza_operacao') ?>>
          <?= error_for('natureza_operacao') ?>
          <p class="help">Usada quando a nota mistura CFOPs. Notas só de revenda saem como "Venda de mercadoria adquirida"; só de industrialização, "Industrialização efetuada para outra empresa".</p>
        </div>
        <div class="sm:col-span-6">
          <label class="label" for="info_complementar">Informações complementares padrão</label>
          <textarea class="<?= field_class('info_complementar', 'textarea') ?>" id="info_complementar" name="info_complementar" rows="2" maxlength="2000" <?= field_aria('info_complementar') ?>><?= e($cv('info_complementar')) ?></textarea>
          <?= error_for('info_complementar') ?>
        </div>
        <div class="sm:col-span-6">
          <label class="label" for="aut_xml">CNPJ/CPF autorizados a baixar o XML</label>
          <input class="<?= field_class('aut_xml') ?> font-mono" id="aut_xml" name="aut_xml" value="<?= e($cv('aut_xml')) ?>" placeholder="Contador: 12.345.678/0001-90" <?= field_aria('aut_xml') ?>>
          <?= error_for('aut_xml') ?>
          <p class="help">Separe por vírgula (até 10). Normalmente o escritório de contabilidade.</p>
        </div>
        <details class="sm:col-span-6">
          <summary class="cursor-pointer text-sm font-medium">Responsável técnico pelo sistema (exigido em algumas UFs)</summary>
          <div class="mt-3 grid gap-4 sm:grid-cols-4">
            <?php foreach (['resp_tec_cnpj' => 'CNPJ', 'resp_tec_contato' => 'Contato', 'resp_tec_email' => 'E-mail', 'resp_tec_fone' => 'Telefone'] as $k => $rot): ?>
              <div><label class="label" for="<?= $k ?>"><?= $rot ?></label><input class="<?= field_class($k) ?>" id="<?= $k ?>" name="<?= $k ?>" value="<?= e($cv($k)) ?>" <?= field_aria($k) ?>><?= error_for($k) ?></div>
            <?php endforeach; ?>
          </div>
        </details>
        <div class="sm:col-span-6 rounded-md border border-dashed border-line p-3" data-show-if="transporte=simulado">
          <label class="label" for="simulacao_rejeicao">Treino: forçar um retorno da SEFAZ simulada na próxima transmissão</label>
          <select class="<?= field_class('simulacao_rejeicao', 'select') ?>" id="simulacao_rejeicao" name="simulacao_rejeicao" <?= field_aria('simulacao_rejeicao') ?>><?= options($simulaveis, $cv('simulacao_rejeicao'), 'Não forçar (autoriza se estiver tudo certo)') ?></select>
          <?= error_for('simulacao_rejeicao') ?>
          <p class="help">Vale para uma tentativa. Serve para treinar a equipe a corrigir rejeições sem afetar a SEFAZ.</p>
        </div>
      </div>
      <input type="hidden" name="csc_id" value="<?= e($cv('csc_id')) ?>">
      <div class="mt-4"><button class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Salvar configurações</button></div>
    </form>
  </section>

  <section class="card scroll-mt-4" id="certificado" aria-labelledby="t-cert">
    <div class="card-header"><h2 id="t-cert" class="card-title">Certificado digital A1</h2></div>
    <div class="card-body grid gap-6 lg:grid-cols-2">
      <div>
        <?php if ($certificado): ?>
          <dl class="space-y-2 text-sm">
            <div><dt class="text-ink-muted">Titular</dt><dd class="font-medium"><?= e($certificado['titular']) ?></dd></div>
            <div><dt class="text-ink-muted">CNPJ</dt><dd class="font-mono"><?= e(doc_fmt($certificado['cnpj'])) ?></dd></div>
            <div><dt class="text-ink-muted">Validade</dt><dd class="<?= $certificado['vencido'] ? 'text-bad' : ($certificado['dias'] <= 30 ? 'text-warn' : '') ?>">
              <?= e(d($certificado['valido_de'])) ?> a <?= e(d($certificado['valido_ate'])) ?> ·
              <?= $certificado['vencido'] ? 'vencido' : 'vence em ' . e(plural((int) $certificado['dias'], 'dia', 'dias')) ?></dd></div>
            <div><dt class="text-ink-muted">Emissor</dt><dd><?= e($certificado['emissor']) ?></dd></div>
            <div><dt class="text-ink-muted">Instalado em</dt><dd><?= e(dt($certificado['instalado_em'])) ?></dd></div>
          </dl>
          <?php if (!$certificado['arquivo_ok']): ?><p class="mt-3 text-sm text-bad">O arquivo do certificado não está mais no servidor. Instale de novo.</p><?php endif; ?>
          <form method="post" action="<?= e(url('/fiscal/configuracoes/certificado/remover')) ?>" class="mt-4" data-motivo="Remover o certificado" data-confirm-text="Sem certificado, as notas ficam prontas para transmitir até instalar outro." data-confirm-label="Remover certificado">
            <?= csrf_field() ?>
            <button class="btn-danger-soft btn-sm"><?= icon('trash', 'h-4 w-4') ?>Remover certificado</button>
          </form>
        <?php else: ?>
          <?php $this->insert('components/empty', ['icon' => 'key', 'title' => 'Nenhum certificado instalado', 'text' => 'Sem o A1 o sistema gera e valida o XML, mas não assina nem transmite. Use o arquivo .pfx entregue pela certificadora.']) ?>
        <?php endif; ?>
      </div>
      <form method="post" action="<?= e(url('/fiscal/configuracoes/certificado')) ?>" enctype="multipart/form-data" class="space-y-4" data-once>
        <?= csrf_field() ?>
        <div>
          <label class="label" for="arquivo-certificado"><?= $certificado ? 'Trocar por outro certificado (.pfx)' : 'Arquivo do certificado (.pfx ou .p12)' ?></label>
          <input class="<?= field_class('certificado') ?>" type="file" id="arquivo-certificado" name="certificado" accept=".pfx,.p12,application/x-pkcs12" required <?= field_aria('certificado') ?>>
          <?= error_for('certificado') ?>
        </div>
        <div>
          <label class="label" for="senha-certificado">Senha do certificado</label>
          <input class="<?= field_class('senha') ?>" type="password" id="senha-certificado" name="senha" autocomplete="off" required <?= field_aria('senha') ?>>
          <?= error_for('senha') ?>
          <p class="help">Guardada cifrada. O arquivo fica fora da pasta pública, com acesso só do sistema.</p>
        </div>
        <button class="btn-primary"><?= icon('upload', 'h-4 w-4') ?>Instalar certificado</button>
      </form>
    </div>
  </section>
</div>
