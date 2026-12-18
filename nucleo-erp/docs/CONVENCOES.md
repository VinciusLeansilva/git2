# Núcleo ERP — Guia de convenções (leia antes de escrever qualquer linha)

Este guia vale para pessoas e agentes. O módulo de **clientes/fornecedores** é a referência viva:
`app/routes/10-cadastros.php`, `app/src/Http/Cadastros/ParceirosController.php`,
`app/src/Domain/Parceiros.php` e `app/views/cadastros/parceiros/{index,form,show}.php`.
Copie a estrutura dele. As assinaturas de todas as classes estão em `docs/API.md`
(regenere com `php bin/api-doc.php > docs/API.md` depois de criar métodos públicos).

---

## 1. Arquitetura em uma tela

```
public/index.php → Kernel (sessão, CSRF, permissão da rota, CSP) → Router
   app/routes/NN-modulo.php           rotas do módulo (cada arquivo retorna fn(Router $r))
   app/src/Http/<Modulo>/XController  lê a requisição, chama o domínio, escolhe a view
   app/src/Domain/<Servico>.php       TODA regra de negócio (validação, cálculo, gravação, auditoria)
   app/views/<modulo>/*.php           HTML (Tailwind) — sem regra de negócio, sem SQL de escrita
   app/views/components/*.php         peças reutilizáveis
```

- PHP 8.3, `declare(strict_types=1)`, classes `final`, métodos estáticos nos serviços de domínio.
- Sem framework, sem ORM. SQL com `Erp\Core\DB` (prepared statements reais).
- Textos da interface em **português do Brasil**, claros e sem jargão técnico. Código e nomes de
  tabelas também em português (como já está).

## 2. Regras invioláveis

1. **Dinheiro nunca é float.** No domínio, valores são `int` em centavos; quantidades em
   milésimos (`int`, escala 3); custos unitários e percentuais em escala 4 (`int`; 100% = 1.000.000).
   Converta com `Erp\Support\Dec`: `Dec::parse('1.234,56', 2)` → 123456, `Dec::cents('12.50')`,
   `Dec::money(123456)` → `'1234.56'` (para gravar DECIMAL), `Dec::mulDiv`, `Dec::allocate`,
   `Dec::lineTotal`, `Dec::percentOf`. Colunas: DECIMAL(15,2) dinheiro, (15,3) quantidade,
   (15,4) custo, (9,4) percentual.
2. **Regra de negócio só no domínio.** Controller não calcula total, não decide status, não grava
   lançamento. Se o serviço não existe, crie-o em `app/src/Domain/` (com teste).
3. **Toda gravação é auditada.** Use `Repo::insert/update/inativar/reativar` (auditam sozinhos) ou,
   em serviços próprios, `Audit::record(tabela, id, acao, antes, depois, motivo)` dentro de `DB::tx`.
4. **Período fechado é imutável.** Antes de gravar qualquer data de competência/pagamento/movimento:
   `Periodo::assertAberto($data)`. Correção de período fechado = estorno em período aberto.
5. **Nada é apagado.** Exclusão é lógica (`Repo::inativar`) com justificativa ≥ 10 caracteres;
   cancelamento/estorno também pedem justificativa (`Repo::motivo()` valida).
6. **Multiempresa.** Tabelas com `empresa_id` sempre filtram por `Empresa::id()` (ou `Empresa::grupo()`
   em relatórios consolidados). `Repo::find/findOrFail(..., daEmpresa: true)` já confere.
7. **Permissão em duas camadas.** A rota declara `perm` (string ou lista = "qualquer uma"); ações
   finas são conferidas no controller/domínio com `Auth::can('x.y')` → `HttpException(403, '...')`.
   Gestor de Área só vê os centros de `Auth::centrosPermitidos()` (null = todos).
8. **Segurança.** Saída sempre com `e()`. Nada de SQL montado com texto do usuário: parâmetros `?`,
   `DB::in()` para listas, `Lista::like()` para buscas, ordenação só por lista branca (`Lista::paginar`).
   POST exige CSRF (`csrf_field()` em formulário; `erp.api()` manda o cabeçalho). Upload: validar tipo
   real e tamanho, gravar fora de `public/` (`storage/private/`). XML de terceiros: `LIBXML_NONET`,
   nunca `LIBXML_NOENT`. Segredos só no `config/config.php` do servidor.
9. **Concorrência.** Edição usa trava otimista: o formulário manda `versao` (hidden) e
   `Repo::update(..., $versao)` devolve 409 se alguém salvou antes.
10. **Dados de demonstração** têm coluna `demo = 1` e aparecem com `demo_badge($row)`. Registros novos
    criados pelo usuário nunca são `demo`.

## 3. Erros e validação (o Kernel faz o trabalho chato)

- No domínio, junte **todos** os erros e lance `new ValidationException(['campo' => 'Mensagem.'], 'Verifique os campos destacados.')`.
  Regras de estado: `HttpException(409, 'Mensagem clara do porquê')`; sem permissão: 403; não achou: 404.
- Em **POST de formulário**, o Kernel captura essas exceções e **volta para a página anterior** com:
  mensagem de erro (toast), erros por campo (`error_for('campo')`, `field_class('campo')`,
  `field_aria('campo')`) e os valores digitados (`old('campo', $padrao)`, `old_checked('campo', $padrao)`).
  Por isso o controller só chama o domínio — sem try/catch.
- Em rotas `/api/...` ou com `Accept: application/json`: resposta `{"ok":false,"error":"...","errors":{...}}`
  com 422/403/404/409.
- `OrcamentoExcedido` (orçamento estourado com política BLOQUEIO) volta com `Session::flash('orcamento_excedido', ['alertas'=>…, 'payload'=>…])`
  para a tela oferecer "Solicitar aprovação".

## 4. Como fazer uma tela (passo a passo)

**Rotas** — `app/routes/NN-modulo.php` (numere: 20-vendas, 30-suprimentos, 40-financeiro, 50-controladoria,
60-fiscal, 70-crm-patrimonio, 80-admin, 15-produtos…):

```php
return static function (Router $r): void {
    $r->get('/vendas', [VendasController::class, 'index'], ['perm' => 'vendas.ver']);
    $r->post('/vendas/{id:\d+}/faturar', [VendasController::class, 'faturar'], ['perm' => 'vendas.faturar']);
    $r->get('/api/produtos', [ProdutosController::class, 'buscar'], ['perm' => ['cadastros.ver', 'vendas.criar']]);
    $r->get('/orcamento/{token:[a-f0-9]{32}}', [OrcamentoPublicoController::class, 'ver'], ['public' => true]);
};
```

**Controller** — `final class X extends Controller`; métodos recebem `Request $req` e devolvem `Response`:
`$this->view('modulo/tela', [...])`, `$this->json([...])`, `$this->redirect("/caminho")`, `$this->back($req)`,
`$this->flash('success'|'error'|'warning'|'info', 'Texto.')`, `$this->notFound()`.
Leitura: `$req->param('id')`, `$req->query('q')`, `$req->str('campo')`, `$req->int('campo')`, `$req->post` (array).

**Lista** — `Lista::paginar($req, 'FROM tabela t WHERE ...', $params, 't.*, ...', ['nome' => 't.nome', ...], 'nome')`
devolve `rows,total,page,pages,perPage,sort`. Cabeçalho ordenável: `sort_th('Nome', 'nome', $lista['sort'])`.
Paginação: `$this->insert('components/pagination', $lista)`. Filtros: `<form method="get" data-autosubmit>`.

**Views** — primeira linha: `$this->layout('layouts/app', ['title' => $title]);`. Cabeçalho:
`$this->insert('components/page-header', ['title'=>…, 'desc'=>…, 'crumbs'=>[['Rótulo','/caminho'], ['Atual']], 'actions'=>$htmlEscapado])`.
Vazio: `components/empty` (`icon,title,text,action`). Histórico: `Historico::de('tabela', $id)` no controller e
`components/historico` (`itens`, `rotulos`) na view. Gráfico de barras: `components/bar-chart`.
JS da página: `public/assets/js/<modulo>.js` incluído assim (CSP exige nonce; nada de `onclick=` nem script de CDN):

```php
<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/vendas.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
```

**Formulários** — `method="post"`, `csrf_field()`, `data-once` (evita duplo envio), `data-dirty-warn` em
cadastros longos, `novalidate` (o servidor valida e devolve os erros), hidden `versao` na edição.
Campos numéricos/monetários são `<input>` de texto com `data-mask` e `inputmode` — **nunca** `type=number`.
Botão "Salvar e cadastrar outro": `name="_depois" value="novo"`.

**Ações destrutivas** — formulário POST com `data-motivo="Título da ação"` (abre diálogo pedindo
justificativa ≥ 10 caracteres e envia `motivo`), ou `data-confirm="Pergunta?"` (só confirmação;
`data-confirm-text`, `data-confirm-label`, `data-confirm-tone="primary"` para ação não destrutiva).

## 5. Interface

**Classes prontas** (`resources/css/app.css`): `card card-header card-title card-subtitle card-body card-footer`,
`btn btn-primary btn-secondary btn-ghost btn-danger btn-danger-soft btn-success btn-icon btn-sm btn-xs btn-lg btn-group`,
`input select textarea checkbox radio switch input-group input-addon input-num input-sm is-invalid label help field-error`,
`form-grid` (12 colunas no desktop: use `lg:col-span-N`), `fieldset-title fieldset-desc`,
`table table-compact table-wrap row-link sort-link`, `badge badge-{gray,blue,indigo,green,yellow,orange,red,purple,teal}`,
`stat stat-label stat-value stat-foot`, `tabs tab tab-active` (+ `.count`), `segmented` (links, botões ou `label>input[type=radio]`),
`alert alert-{info,success,warning,error}`, `modal modal-header modal-title modal-body modal-footer modal-lg`, `menu menu-item menu-label menu-sep`,
`kanban kanban-col kanban-card`, `empty empty-icon empty-title empty-text`, `page-header page-title page-desc breadcrumbs`,
`delta-up delta-down delta-flat`, `money-neg money-pos tnum`, `kbd`, `avatar`, `skeleton`, `panel-muted`, `divider`, `dot`,
`print-sheet no-print`, `link muted`, `scrollbar-thin`.
Cores do tema: `brand-*`, `ink`, `ink-soft`, `ink-muted`, `ink-faint`, `canvas`, `surface`, `line`, `good`, `warn`, `bad` (+ `-soft`), `chart-1`.
Depois de criar views com classes novas do Tailwind: `npm run build:css`.

**Status** — `badge($status, Erp\Support\Status::VENDA|COMPRA|TITULO|NFE|CAIXA)`; `Status::titulo($linha)` já
transforma em VENCIDO quando passou do vencimento.

**Helpers de view** (`app/src/helpers.php`): `e url abs_url asset money money_input money_signed qty pct d dt date_br mes_nome
competencia plural doc_fmt phone_fmt cep_fmt whatsapp_link badge icon options old old_checked error_for has_error field_class
field_aria csrf_field nonce can setting app_name empresa_atual json_attr json_script delta_pct delta_badge qs sort_th demo_badge`.

**Ícones** (`icon('nome', 'h-4 w-4')`): adjustments alert archive arrow-down arrow-left arrow-right arrow-up arrows ban bank
barcode bell box building calculator calendar card cart cash chart check check-circle chevron-down chevron-left chevron-right
chevron-up chevrons-left clipboard clock code cog command copy doc dots download edit external eye filter flag grid help home
image inbox info kanban key layers link list lock logout mail map-pin menu minus moon paperclip phone pie pix plus presentation
printer qrcode receipt refresh reply scale search selector send shield sort sparkles sun tag target trash trending-down
trending-up truck unlock upload user users whatsapp wrench x x-circle zap. (Não invente nomes: ícone inexistente sai vazio.)

**Ganchos de JS** (`public/assets/js/app.js`, sem dependências):
`data-mask="cpf|cnpj|doc|cep|phone|money|qty|pct|cost"`, `data-cep-lookup` (preenche logradouro/bairro/cidade/uf/codigo_municipio),
`data-cnpj-lookup="#campo"` (BrasilAPI), `data-autocomplete="/api/x?papel=…"` + `data-target="#hidden"` (espera `{items:[{id,label,sub,right}]}`;
opções `data-min-chars`, `data-open-on-focus`), `data-autosubmit` (no `<form>`), `data-tabs`/`data-tab`/`data-tab-panel`,
`data-dialog-open="#dlg"`/`data-dialog-close`, `data-dirty-warn`, `data-copy="texto"`, `data-tip="dica"`, `data-check-all="nome[]"`,
`data-back`, `data-toggle-password`, `data-strength`, `data-motivo`, `data-confirm`, `data-once`,
`data-show-if="campo=valor1|valor2"` (mostra o bloco conforme outro campo; campos escondidos não vão no POST),
`<tr data-href="/x">` (linha clicável; Ctrl/botão do meio abre em nova aba).
API global `window.erp`: `erp.api(url, {method, body})` (JSON + CSRF; lança erro com `.data.errors`), `erp.toast(tipo, texto)`,
`erp.num(texto)` (pt-BR → número só para exibição), `erp.init(elemento)` (liga máscaras em HTML novo), `erp.askMotivo({...})`,
`erp.esc(texto)`, `erp.debounce(fn, ms)`.

**Gráficos** (regras da skill dataviz): barras `#257de0` (`bg-chart-1`) com no máximo 24px, cantos de 4px,
rótulo só na maior barra, dica ao passar o mouse (`data-tip`), tabela equivalente em `<details>`, um único eixo,
cores de status (good/warn/bad) só para estado e sempre com texto. Indicador único = `stat`, não gráfico.

**Qualidade visual** — densidade de ERP (tabelas compactas, números alinhados à direita com `tnum`),
estados vazio/erro/carregando sempre tratados, responsivo até 390px, foco visível, rótulos em todos os campos,
nada de gradiente genérico, emoji ou texto de enchimento.

## 6. Testes

- **PHPUnit** (`app/vendor/bin/phpunit`): testes de integração estendem `Erp\Tests\Integration\ErpTestCase`
  (instala o banco de testes uma vez, autentica como admin; helpers `produto() parceiro() banco() caixa() forma()
  pc() cc() deposito() dre() delta() setting() lancamento()`). Toda regra nova no domínio ganha teste.
- **Navegador**: scripts Playwright (`require('playwright')`, Chromium já instalado) para os fluxos da tela.
- Banco próprio por agente: `ERP_CONFIG=/caminho/config.php` aponta servidor e testes para outro banco
  (ver `gan-harness/README.md`).

## 7. Trabalho em paralelo (agentes)

- Cada frente tem **posse exclusiva** dos seus arquivos (lista na spec da frente). Arquivos compartilhados
  (`app/src/Core/*`, `app/src/Platform/*`, `app/src/Support/*`, `app/src/helpers.php`, `public/assets/js/app.js`,
  `resources/css/app.css`, `app/views/layouts/*`, `app/views/components/*`, migrations existentes, `Menu.php`, `Perms.php`)
  são **somente leitura**: peça mudanças em `gan-harness/<frente>/pedidos.md` (o orquestrador aplica).
- Migração nova: `app/migrations/1NN_<frente>_<descricao>.sql` na faixa da frente (idempotente, `utf8mb4_unicode_ci`).
- Agentes não fazem commit, push, `git checkout`, `git stash` nem formatam arquivos de outros.
