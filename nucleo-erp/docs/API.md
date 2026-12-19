# API interna do Núcleo ERP

> Gerado por `php bin/api-doc.php > docs/API.md` em 19/12/2026 18:47. Não edite à mão.
> Convenções: dinheiro em **centavos (int)**, quantidades em **milésimos (int)**, custos e percentuais em **escala 4 (int; 100% = 1.000.000)**. Veja docs/CONVENCOES.md.

## Domínio (regras de negócio — use estes serviços, não reescreva a regra no controller)

### `Alertas` — Tarefas agendadas dos módulos: recorrências, depreciação e avisos proativos

- `static jobs(): array`
- `static vencimentos(): int` — Títulos que vencem hoje e vencidos: um aviso por empresa e dia.
- `static estoqueMinimo(): int`
- `static orcamentosVenda(): int` — Orçamentos que expiram amanhã: lembra o vendedor de fazer o follow-up.
- `static certificado(): int`

### `Caixa` — Frente de caixa (PDV): abertura, venda rápida, suprimento, sangria e fechamento com

- `static aberto(?int $operadorId = NULL, ?int $empresaId = NULL): ?array` — Caixa aberto do operador na empresa ativa. @return array<string,mixed>|null
- `static abrir(int $contaId, int $valorAbertura, ?string $observacao = NULL): int`
- `static vender(int $caixaId, array $d): array` — Venda de balcão: cria, fatura e recebe em uma única operação.
- `static suprimento(int $caixaId, int $valor, string $motivo, ?int $contaOrigemId = NULL): int` — Entrada de dinheiro na gaveta (vindo de outra conta, se informada).
- `static sangria(int $caixaId, int $valor, string $motivo, ?int $contaDestinoId = NULL): int` — Retirada de dinheiro da gaveta (para o cofre/banco, se informado).
- `static resumo(int $caixaId): array` — Resumo do caixa: vendas por forma de pagamento, movimentos e dinheiro esperado.
- `static fechar(int $caixaId, int $valorInformado, ?string $observacao = NULL): array` — Fecha o caixa com o valor contado; registra quebra ou sobra.

### `CentrosCusto` — Estrutura de centros de custo (da matriz), com hierarquia e gestor responsável.

- `static arvore(?int $empresaId = NULL, bool $incluirInativos = true): array`
- `static opcoes(?int $empresaId = NULL): array` — Centros analíticos e ativos que o usuário pode usar (gestor de área vê só os seus).
- `static descendentes(int $id): array`
- `static lancavel(int $id, int $empresaId, string $campo = 'centro_custo_id'): array`
- `static padrao(int $empresaId): ?int` — Centro padrão: o do usuário, senão o da empresa, senão o primeiro analítico.

### `Compras` — Compras: pedido → aprovação → recebimento.

- `const STATUS` = {"RASCUNHO":"Rascunho","AGUARDANDO_APROVACAO":"Aguardando aprovação","APROVADO":"Aprovado","RECEBIDO":"Recebido","CANCELADO":"Cancelado"}
- `const EDITAVEIS` = ["RASCUNHO","AGUARDANDO_APROVACAO"]
- `static calcular(array $d): array` — Calcula itens, rateios e totais (sem gravar). Valida todas as linhas de uma vez:
- `static salvar(?int $id, array $d, ?int $versao = NULL): int` — Cria ou altera uma compra (rascunho ou aguardando aprovação).
- `static enviarAprovacao(int $id): void`
- `static devolver(int $id, string $motivo): void` — O aprovador devolve o pedido ao comprador para ajuste (volta a rascunho), com a justificativa.
- `static aprovar(int $id): void`
- `static receber(int $id, ?string $data = NULL, ?array $nota = NULL): array` — Recebe a mercadoria: entrada no estoque (compras para estoque) e títulos a pagar.
- `static cancelar(int $id, string $motivo): void` — Cancela a compra; se recebida, estorna o estoque e os títulos (sem pagamentos).
- `static sugestao(?int $empresaId = NULL): array` — Sugestão de compra: produtos abaixo do mínimo, com consumo médio dos últimos 90 dias
- `static itensSugeridos(array $produtoIds, ?int $fornecedorId = NULL, ?int $empresaId = NULL): array` — Linhas iniciais de um pedido a partir de produtos escolhidos (ex.: /compras/nova?produtos=1,2,3):
- `static ultimosCustos(array $produtoIds, ?int $fornecedorId = NULL, ?int $empresaId = NULL): array` — Último custo unitário pago por produto (compras recebidas da empresa): geral e, se informado, deste fornecedor,
- `static chaveValida(string $chave): bool` — Chave de acesso da NF-e: 44 dígitos com dígito verificador (módulo 11) correto.
- `static travar(int $id): array`

### `Crm` — CRM da ferramentaria: oportunidades (com os dados da RFQ) em funil por etapa, atividades

- `const TIPOS_ATIVIDADE` = {"LIGACAO":"Ligação","WHATSAPP":"WhatsApp","EMAIL":"E-mail","REUNIAO":"Reunião","VISITA":"Visita técnica","TAREFA":"Tarefa","NOTA":"Anotação"}
- `const ICONES_ATIVIDADE` = {"LIGACAO":"phone","WHATSAPP":"whatsapp","EMAIL":"mail","REUNIAO":"users","VISITA":"map-pin","TAREFA":"check-circle","NOTA":"doc"}
- `const ORIGENS` = ["Cliente da carteira","Indicação","Prospecção ativa","Feira\/evento","Site","LinkedIn","Google","WhatsApp","E-mail","Visita do vendedor","Outro"]
- `const MOTIVOS_PERDA` = ["Preço acima do esperado","Prazo de entrega","Perdemos para concorrente","Especificação técnica não atendida","Projeto cancelado ou adiado pelo cliente…
- `const STATUS` = {"ABERTA":["Aberta","blue"],"GANHA":["Ganha","green"],"PERDIDA":["Perdida","red"]}
- `static etapas(): array`
- `static sugestao(array $etapa): array` — Próxima atividade sugerida para quem chega à etapa (o usuário pode trocar).
- `static normalizar(array $in): array` — Valida o formulário da oportunidade. Junta todos os erros.
- `static salvar(?int $id, array $in, ?int $versao = NULL): int` — Cria ou altera uma oportunidade. Na criação, a próxima atividade (proxima_tipo, proxima_titulo,
- `static mover(int $id, int $etapaId, int $posicao, ?int $versao = NULL, ?array $proxima = NULL): array` — Move a oportunidade no funil (arrastar e soltar, teclado ou menu "Mover para…").
- `static registrarAtividade(array $in): int` — Registra uma atividade. Com "concluida" = 1 (ex.: ligação feita agora), já nasce concluída.
- `static concluirAtividade(int $id, ?string $resultado = NULL): void` — Conclui uma atividade pendente (com o resultado opcional anexado à descrição).
- `static ganhar(int $id, int $vendaId): void` — Marca como ganha vinculando uma proposta/pedido já criado para a oportunidade.
- `static perder(int $id, string $tipo, string $detalhe): void` — Perde a oportunidade: categoria da lista + justificativa (mín. 10 caracteres).
- `static reabrir(int $id, string $motivo): void` — Reabre uma oportunidade perdida (ou ganha sem proposta vinculada), de volta ao funil.
- `static ponderado(int $valorCents, int $probabilidade): int` — Valor ponderado pela probabilidade da etapa (centavos).
- `static travar(int $id): array` — Oportunidade da empresa ativa, travada para gravação. @return array<string,mixed>

### `Dfc` — Demonstração dos fluxos de caixa pelo método direto: realizado (baixas) e projetado

- `const GRUPOS` = {"OPERACIONAL":"Atividades operacionais","INVESTIMENTO":"Atividades de investimento","FINANCIAMENTO":"Atividades de financiamento"}
- `const AGRUPAMENTOS` = {"dia":"Dia","semana":"Semana","mes":"Mês"}
- `static realizado(string $de, string $ate, ?array $empresas = NULL): array` — Fluxo realizado por mês.
- `static projetado(int $dias = 90, ?array $empresas = NULL, bool $incluirVencidos = true): array` — Projeção diária de caixa: saldo atual + títulos em aberto por vencimento + recorrências.
- `static meses(string $de, string $ate): array`
- `static periodo(string $data, string $agrupar): string` — Chave do período de agrupamento de uma data: dia (Y-m-d), semana (segunda-feira) ou mês (Y-m-01).
- `static periodos(string $de, string $ate, string $agrupar): array` — Períodos (início e fim, limitados ao intervalo) entre duas datas.
- `static realizadoPor(string $de, string $ate, string $agrupar = 'mes', ?array $empresas = NULL): array` — Fluxo realizado (baixas) por dia, semana ou mês, por grupo DFC e conta, com saldo inicial e final
- `static projecao(int $dias = 90, string $agrupar = 'semana', ?array $empresas = NULL, bool $incluirVencidos = true, ?string $hoje = NULL): array` — Fluxo projetado a partir de hoje: saldo atual das contas + títulos em aberto (pelo saldo e vencimento;

### `Dre` — DRE gerencial pelo regime de competência, com margem de contribuição, EBITDA e ponto de

- `const ESTRUTURA` = array(18 itens)
- `const PAPEIS_PRODUCAO` = ["materia_prima","servicos_terceiros_producao","insumos_producao"]
- `const PAPEIS_FORA_CONVERSAO` = ["materia_prima","insumos_producao","servicos_terceiros_producao","cmv","perdas_estoque","sobras_estoque","imobilizado"]
- `const REGIMES` = {"competencia":"Competência","caixa":"Caixa"}
- `const CAIXA_PATRIMONIAIS` = {"estoque_compras":["materia_prima","cmv"],"impostos_recolher":["impostos_vendas"],"comissoes_pagar":["comissoes"]}
- `static gerar(array $f, bool $comparar = false): array`
- `static mensal(int $ano, array $f = []): array` — DRE mês a mês do ano (colunas 1..12 e total).
- `static centros(?array $pedidos): ?array` — Centros filtrados pelo que o usuário pode ver (gestor de área). @return list<int>|null
- `static indicadores(array $t): array`
- `static periodoAnterior(string $de, string $ate): array` — Período imediatamente anterior com a mesma duração (meses cheios viram mês anterior). @return array{0:string,1:string}
- `static relatorio(array $f): array` — Relatório da DRE gerencial para a tela: colunas mensais lado a lado, total, análise vertical
- `static lancamentos(array $f, int $contaId): array` — Lançamentos que compõem o valor de uma conta na DRE (drill-down). A soma de "valor" das linhas
- `static realizadoPorCentro(int $centroId, string $de, string $ate, bool $somenteConversao = true): int` — Custo realizado de um centro de custo (e de seus descendentes) no intervalo, em centavos positivos,
- `static porCentro(string $de, string $ate, ?array $empresas = NULL): array` — Resultado por centro de custo analítico no intervalo (competência), respeitando os centros do usuário:
- `static anoAnterior(string $de, string $ate): array` — Mesmo intervalo um ano antes. @return array{0:string,1:string}
- `static periodoComparavel(string $de, string $ate): array` — Período anterior comparável: N meses cheios → os N meses anteriores; senão o mesmo número de dias. @return array{0:string,1:string}

### `Empresas` — Empresas, filiais e unidades de negócio. A matriz (EMPRESA) é criada na instalação com o plano de contas;

- `const TIPOS` = {"EMPRESA":"Matriz","FILIAL":"Filial","UNIDADE_NEGOCIO":"Unidade de negócio"}
- `const CONFIG` = {"gerais":{"app_nome":["texto","Nome do sistema"],"cor_primaria":["cor","Cor principal"],"empresa_email":["email","E-mail de contato da empresa"]},"vendas":{…
- `static salvar(?int $id, array $in, ?int $versao = NULL): int`
- `static inativar(int $id, string $motivo): void`
- `static reativar(int $id, string $motivo): void`
- `static find(int $id): array`
- `static pendenciasNfe(array $emp): array` — O que falta para a empresa/filial emitir NF-e (vazio = pronta).
- `static salvarConfiguracoes(string $secao, array $in): void` — Valida e grava uma seção de configurações; a mudança fica na auditoria (segredos mascarados).
- `static testarEmail(string $para): int` — E-mail de teste pela fila; grava a data do teste.
- `static removerDemonstracao(string $motivo, string $confirmacao): array` — Remove os dados de demonstração (Seeds::removerDemonstracao) com a confirmação digitada.
- `static contagemDemonstracao(): array`

### `Estoque` — Estoque por produto e depósito com custo médio ponderado móvel.

- `const TIPOS` = {"ENTRADA":"Entrada","SAIDA":"Saída","AJUSTE_ENTRADA":"Ajuste (entrada)","AJUSTE_SAIDA":"Ajuste (saída)","TRANSFERENCIA_ENTRADA":"Transferência recebida",…
- `const GIRO_DIAS` = 90
- `const ORIGENS` = {"COMPRA":"Compra","VENDA":"Venda","PRODUCAO":"Ordem de produção","CONSUMO":"Consumo na produção","AJUSTE":"Ajuste manual","TRANSFERENCIA":"Transferênci…
- `const ESTORNAVEIS` = ["AJUSTE","TRANSFERENCIA","MANUAL"]
- `static origemRotulo(string $origem): string`
- `static origemLink(string $origem, ?int $origemId): ?string` — Tela do documento que originou o movimento (null quando não há).
- `static sqlConsumo(array $depositos, ?string $desde = NULL): array` — Tabela derivada (produto_id, consumo) com o consumo líquido nos últimos GIRO_DIAS dias:
- `static movimentar(int $produtoId, int $depositoId, int $qtdMilli, string $tipo, ?int $custoE4 = NULL, string $origem = 'MANUAL', ?int $origemId = NULL, ?string $documento = NULL, ?string $observacao = NULL, ?string $data = NULL, ?int $estornoDeId = NULL, bool $permitirNegativo = false): ?array` — Registra um movimento. $qtdMilli > 0 = entrada (exige $custoE4); < 0 = saída (pelo custo médio).
- `static estornar(int $movimentoId, string $motivo, ?string $data = NULL): ?array` — Estorna um movimento: devolve a quantidade pelo mesmo custo do movimento original.
- `static ajustar(int $produtoId, int $depositoId, int $qtdMilli, string $motivo, ?int $custoE4 = NULL, string $origem = 'AJUSTE', ?int $origemId = NULL): ?array` — Ajuste manual (perda, quebra, sobra) com reflexo gerencial: perdas viram custo, sobras viram ganho.
- `static transferir(int $produtoId, int $origemId, int $destinoId, int $qtdMilli, ?string $observacao = NULL): void` — Transferência entre depósitos da mesma empresa, pelo custo médio da origem.
- `static reservar(int $produtoId, int $depositoId, int $qtdMilli): void`
- `static custoMedio(int $produtoId, int $depositoId): int`
- `static saldo(int $produtoId, int $depositoId): array`
- `static depositoPadrao(?int $empresaId = NULL): int` — Depósito padrão da empresa ativa (cria um se não houver).

### `Fechamento` — Fechamento mensal. Os meses são fechados em sequência; depois de fechado, nenhum lançamento,

- `static proximoMes(?int $raiz = NULL): ?array` — Próximo mês a fechar, ou null se não houver movimento. @return array{ano:int,mes:int}|null
- `static pendencias(int $ano, int $mes, ?int $raiz = NULL): array` — Verificações antes de fechar (avisos; não impedem o fechamento).
- `static fechar(int $ano, int $mes, ?string $observacao = NULL): int` — Fecha o mês (precisa ser o próximo da sequência e já ter terminado).
- `static verificar(int $id): bool` — Confere se o retrato do fechamento continua íntegro.
- `static lista(?int $raiz = NULL): array`
- `static valorEstoque(array $empresas, string $data): int` — Valor do estoque na data pelo kardex (último saldo × custo médio de cada produto/depósito).

### `ImportadorNfe` — Importação do XML da NF-e do fornecedor (nfeProc): leitura segura, validações fiscais, fila de conferência,

- `const LIMITE_BYTES` = 3145728
- `const NS` = 'http://www.portalfiscal.inf.br/nfe'
- `const STATUS` = {"PENDENTE":"Aguardando conferência","IMPORTADA":"Importada","DESCARTADA":"Descartada"}
- `const NCM_ACOS` = ["7224","7225","7226"]
- `const VINCULOS` = {"aprendido":"Vínculo aprendido com este fornecedor","ean":"Encontrado pelo código de barras (EAN)","codigo":"Mesmo código interno","ncm":"Sugerido pelo N…
- `static ler(string $xml): array` — Lê e valida o XML. Recusa DOCTYPE/entidades, XML sem assinatura válida ou sem protocolo de autorização.
- `static registrar(string $xml): array` — Recebe um arquivo: valida, recusa duplicidade, guarda o XML e põe na fila de conferência.
- `static conferencia(int $id): array` — Dados para a tela de conferência: a nota, o fornecedor (cadastrado ou a cadastrar) e a sugestão de vínculo de cada item.
- `static confirmar(int $id, array $in): int` — Confirma a importação: cadastra o fornecedor (se preciso) e os produtos novos, grava a compra e dá o recebimento,
- `static descartar(int $id, string $motivo): void`
- `static arquivo(array $imp): string`
- `static unidade(string $u): string`
- `static sugerir(array $it, ?int $fornecedorId): array` — Sugestão de vínculo: aprendido (código do fornecedor) → EAN → código interno → NCM + grau do aço na descrição.

### `Orcamento` — Orçamento empresarial mensal por conta gerencial e centro de custo.

- `const TIPOS_RECEITA` = ["RECEITA","RECEITA_FINANCEIRA","NAO_OPERACIONAL"]
- `const TIPOS_GRADE` = ["RECEITA","DEDUCAO","CUSTO_VARIAVEL","DESPESA_VARIAVEL","DESPESA_FIXA","DEPRECIACAO","RECEITA_FINANCEIRA","DESPESA_FINANCEIRA","IMPOSTO_LUCRO","INVESTIMENTO…
- `static versaoVigente(int $ano, ?int $empresaId = NULL): ?int`
- `static politica(int $raiz, int $planoId, int $ccId): array`
- `static realizadoMes(int $raiz, int $planoId, int $ccId, int $ano, int $mes, ?int $ignorarLancamentoId = NULL): int` — Realizado (débitos − créditos) da conta/centro no mês, no grupo da matriz.
- `static verificar(int $empresaId, int $planoId, array $rateio, string $competencia, ?int $ignorarLancamentoId = NULL): array` — Confronta um lançamento de despesa com o orçamento vigente do mês.
- `static bloqueia(array $alertas): bool`
- `static notificar(int $empresaId, int $planoId, array $alertas): void` — Avisa gestores dos centros que estouraram o orçamento (uma vez por centro/conta/mês).
- `static solicitar(array $payload, string $justificativa, array $alertas): int` — Pede aprovação de uma despesa bloqueada. O payload é o mesmo aceito por Titulos::criar
- `static aprovar(int $id, ?string $parecer = NULL): int` — Aprova a solicitação e cria o(s) título(s) sem nova checagem de orçamento.
- `static rejeitar(int $id, string $parecer): void`
- `static salvarValores(int $versaoId, array $valores): int` — Grava os valores previstos de uma versão (somente em rascunho).
- `static aprovarVersao(int $versaoId): void` — Aprova uma versão e a torna vigente (a anterior do mesmo ano deixa de ser vigente).
- `static copiarVersao(int $origemId, string $nome): int` — Nova versão (rascunho) copiando os valores de outra — revisão do orçamento.
- `static orcadoRealizado(int $ano, ?int $versaoId = NULL, ?array $ccIds = NULL, ?int $empresaId = NULL): array` — Orçado × realizado por conta (linhas) e mês (colunas).
- `static semaforo(int $previsto, int $realizado, bool $receita = false): array` — Semáforo do consumo do orçamento: até 90% verde, até 100% amarelo, acima de 100% vermelho.
- `static acompanhamento(int $ano, int $mes, ?int $versaoId = NULL, ?array $ccIds = NULL): array` — Orçado × realizado do mês e acumulado do ano até o mês, por conta, com semáforo.
- `static previstoPorConta(array $meses, ?array $ccIds = NULL): array` — Orçado da versão vigente por conta, somado nos meses informados ('Y-m'), com o sinal da DRE
- `static criarVersao(int $ano, string $nome, ?string $observacoes = NULL): int` — Nova versão em branco (rascunho) para o ano.
- `static grade(int $versaoId, int $ccId): array` — Grade da versão para um centro de custo: contas da DRE × 12 meses (centavos).
- `static salvarGrade(int $versaoId, int $ccId, array $entrada, ?int $versao = NULL): int` — Grava a grade de um centro (entrada do formulário em pt-BR: [plano_conta_id][mes] => "1.234,56").
- `static politicas(): array`
- `static salvarPolitica(array $in): int` — Cria ou altera uma política ALERTA/BLOQUEIO por conta e/ou centro (vazio = todas/todos).
- `static removerPolitica(int $id, string $motivo): void` — Remove uma política (volta a valer a regra mais geral), com justificativa auditada.

### `Painel` — Números do painel inicial da empresa ativa (cada bloco respeita a permissão do usuário).

- `static dados(): array`

### `Parceiros` — Clientes, fornecedores e transportadoras (cadastro único: o mesmo parceiro pode ter

- `const PAPEIS` = {"cliente":"Cliente","fornecedor":"Fornecedor","transportadora":"Transportadora"}
- `const TIPOS_PESSOA` = {"J":"Pessoa jurídica","F":"Pessoa física","E":"Estrangeiro"}
- `const IE_INDICADOR` = {"1":"Contribuinte do ICMS","2":"Contribuinte isento","9":"Não contribuinte"}
- `const ORIGENS` = ["Indicação","Cliente da carteira","Feira\/evento","Visita do vendedor","Prospecção ativa","LinkedIn","Google","Site","Instagram","WhatsApp","Passou na l…
- `const UF_IBGE` = array(27 itens)
- `static ibgeValido(string $codigo): bool` — Dígito verificador do código IBGE (pesos 1,2,1,2,1,2; produtos > 9 somam os algarismos).
- `static erroIbge(string $codigo, string $uf): ?string` — Mensagem de erro do código IBGE do município (null = válido).
- `static erroIe(string $ie, string $uf): ?string` — Mensagem de erro da IE informada (null = válida): só dígitos e tamanho da UF.
- `static normalizar(array $in, ?int $id = NULL): array` — Valida e normaliza o formulário. Lança ValidationException com todos os campos inválidos.
- `static salvar(?int $id, array $in, ?int $versao = NULL): int`
- `static resumo(int $id): array` — Situação financeira e comercial do parceiro.

### `Patrimonio` — Patrimônio: depreciação linear mensal dos bens (provisão na conta de depreciação, rateada

- `const CATEGORIAS` = {"EQUIPAMENTO":"Máquina \/ equipamento","FERRAMENTA":"Ferramenta \/ dispositivo","INSTRUMENTO":"Instrumento de medição","INFORMATICA":"Informática","MOVE…
- `const STATUS` = {"DISPONIVEL":["Disponível","green"],"EMPRESTADO":["Emprestado","blue"],"EM_MANUTENCAO":["Em manutenção","orange"],"BAIXADO":["Baixado","gray"]}
- `const CONDICOES` = {"NOVO":"Novo","BOM":"Bom","REGULAR":"Regular","RUIM":"Ruim"}
- `static normalizarBem(array $in, ?array $atual = NULL): array` — Valida o cadastro do bem (junta todos os erros). Depois da primeira depreciação, custo e data de aquisição
- `static salvarBem(?int $id, array $in, ?int $versao = NULL): int`
- `static baixar(int $id, string $motivo, ?string $data = NULL, ?int $versao = NULL): void` — Baixa do bem (venda, sucata, perda, furto) com justificativa; não vale para bem emprestado ou com manutenção aberta.
- `static cronograma(array $bem, int $maxProjecao = 600): array` — Depreciação mês a mês: meses lançados (tabela depreciacoes) e projeção dos seguintes pela mesma regra
- `static proximoCodigo(?int $empresaId = NULL): string` — Próximo código patrimonial livre da empresa (PAT-0001, PAT-0002...).
- `static travarBem(int $id): array` — Bem da empresa ativa, travado para gravação. @return array<string,mixed>
- `static quota(array $bem): int` — Quota mensal (centavos) que ainda cabe ao bem.
- `static depreciar(int $ano, int $mes, ?int $raiz = NULL): int` — Lança a depreciação do mês para os bens da matriz. @return int bens depreciados
- `static depreciarPendentes(): int` — Tarefa agendada: deprecia os meses já encerrados ainda pendentes (até 12 meses para trás).
- `static valorContabil(array $bem): int` — Valor contábil (aquisição − depreciação acumulada).

### `PlanoContas` — Plano de contas gerencial (da matriz). Contas com "papel" são usadas pelos lançamentos

- `const TIPOS` = {"RECEITA":"Receita","DEDUCAO":"Dedução da receita","CUSTO_VARIAVEL":"Custo variável","DESPESA_VARIAVEL":"Despesa variável","DESPESA_FIXA":"Despesa fixa"…
- `const TIPOS_DESPESA` = ["DEDUCAO","CUSTO_VARIAVEL","DESPESA_VARIAVEL","DESPESA_FIXA","DEPRECIACAO","DESPESA_FINANCEIRA","IMPOSTO_LUCRO","INVESTIMENTO"]
- `const PAPEIS` = array(25 itens)
- `static papel(string $papel, ?int $empresaId = NULL): int` — Id da conta com o papel informado na matriz da empresa. Lança erro explicativo se não existir.
- `static papelOuNull(string $papel, ?int $empresaId = NULL): ?int`
- `static limparCache(): void`
- `static lancavel(int $id, int $empresaId, string $campo = 'plano_conta_id'): array` — Valida que a conta aceita lançamentos da empresa: analítica, ativa e do plano da matriz.
- `static analiticas(?int $empresaId = NULL, ?array $tipos = NULL): array` — Contas analíticas para selects, agrupadas pelo nome da conta-pai.
- `static arvore(?int $empresaId = NULL, bool $incluirInativas = true): array` — Árvore completa ordenada por código, com nível de indentação.
- `static proximoCodigo(?int $parentId, ?int $empresaId = NULL): string` — Sugere o próximo código filho (ex.: 3.1 → 3.1.4).

### `Precos` — Formação do preço de venda: promoção vigente, tabela de preço (item ou ajuste %) e margem.

- `static preco(array|int $produto, ?int $tabelaId = NULL, ?string $data = NULL): int` — Preço unitário em centavos para o produto na tabela informada (null = preço de balcão).
- `static emPromocao(array $p, ?string $data = NULL): bool`
- `static margem(int $precoCents, int $custoE4): ?int` — Margem bruta (%) de um preço sobre um custo (e4). Retorna escala 4 ou null.
- `static sugerido(int $custoE4, int $margemE4, int $impostosE4 = 0): ?int` — Preço sugerido para atingir a margem-alvo (markup divisor) a partir do custo.

### `Produtos` — Catálogo de produtos e serviços: busca do autocompletar e do leitor de código de barras

- `const TIPOS` = {"PRODUTO":"Produto","SERVICO":"Serviço"}
- `const LIMITE_PADRAO` = 15
- `const LIMITE_MAXIMO` = 50
- `static buscar(string $q, array $opcoes = []): array` — Busca do autocompletar: várias palavras em qualquer ordem (descrição, código, EAN, marca ou
- `static porCodigo(string $codigo, array $opcoes = []): ?array` — Produto ativo pelo código interno ou pelo EAN exato (leitor de código de barras).
- `static gtinValido(string $gtin): bool` — EAN/GTIN com 8, 12, 13 ou 14 dígitos e dígito verificador correto (módulo 10, pesos 3 e 1).
- `static variantesGtin(string $codigo): array` — Mesmo GTIN com e sem zeros à esquerda (EAN-13 lido como GTIN-14 pelo leitor, por exemplo). @return list<string>

### `Rateio` — Rateio de um lançamento entre centros de custo e unidades, por percentual ou valor fixo.

- `static normalizar(array $linhas, int $totalCents, int $empresaId, bool $obrigatorio = true): array`
- `static proporcional(int $lancamentoId, int $valorCents): array` — Rateio de um novo valor na mesma proporção do rateio de um lançamento existente.
- `static gravar(int $lancamentoId, array $linhas): void` — Grava as linhas (já normalizadas) de um lançamento.
- `static doLancamento(int $lancamentoId): array` — Rateio para exibição/auditoria.
- `static paraAuditoria(array $linhas): array`

### `Recorrencias` — Despesas e receitas recorrentes (aluguel, assinaturas, mensalidades). Os títulos de cada

- `static ocorrencias(array $rec, string $ate): array` — Ocorrências futuras (competência e vencimento) a partir da próxima competência até a data.
- `static vencimento(string $competencia, int $dia): string`
- `static gerar(int $antecedencia = 30): int` — Gera os títulos com vencimento até daqui a $antecedencia dias. @return int títulos gerados

### `Seeds` — Configuração inicial de uma ferramentaria (moldes, matrizes, dispositivos e usinagem sob

- `static basico(int $empresaId): void` — Estrutura mínima para operar.
- `static demonstracao(int $empresaId): void` — Três meses de operação fictícia de uma ferramentaria de moldes e matrizes: projetos de moldes,
- `static removerDemonstracao(string $motivo): array` — Remove os dados de demonstração (antes de começar a usar de verdade). Só é permitido

### `Titulos` — Contas a receber, contas a pagar e provisões (lançamentos gerenciais sem caixa).

- `const TIPOS` = {"RECEBER":"A receber","PAGAR":"A pagar","PROVISAO":"Provisão"}
- `const STATUS` = {"ABERTO":"Em aberto","PARCIAL":"Parcial","LIQUIDADO":"Liquidado","CANCELADO":"Cancelado"}
- `const CONTAS_POR_TIPO` = {"RECEBER":["RECEITA","RECEITA_FINANCEIRA","NAO_OPERACIONAL","PATRIMONIAL"],"PAGAR":["DEDUCAO","CUSTO_VARIAVEL","DESPESA_VARIAVEL","DESPESA_FIXA","DESPESA_FI…
- `const ORIGENS` = {"MANUAL":"Lançamento manual","VENDA":"Pedidos de venda","COMPRA":"Compras","PRODUCAO":"Ordens de produção","RECORRENCIA":"Recorrências","CAIXA":"Caixa (…
- `const INTERVALOS` = {"mensal":"Mensal (mesmo dia)","30":"A cada 30 dias","28":"A cada 28 dias","quinzenal":"A cada 15 dias","semanal":"Semanal"}
- `const MAX_PARCELAS` = 120
- `const VALOR_MAXIMO` = 99999999999
- `const ANEXO_MAX_BYTES` = 10485760
- `const ANEXO_TIPOS` = {"application\/pdf":"pdf","image\/jpeg":"jpg","image\/png":"png","image\/webp":"webp"}
- `static criar(array $d, bool $verificarOrcamento = true): int` — Cria um título ou provisão.
- `static parcelar(array $d, array $parcelas, bool $verificarOrcamento = true): array` — Cria um título parcelado (mesma competência, vencimentos diferentes).
- `static editar(int $id, array $d, ?int $versao = NULL): void` — Edita um título aberto e sem baixas. Títulos gerados por vendas/compras só têm vencimento,
- `static cancelar(int $id, string $motivo, bool $interno = false): void` — Cancela um título lançado por engano (aberto, sem baixas, competência em período aberto).
- `static estornar(int $id, string $motivo, ?string $data = NULL, bool $interno = false): int` — Estorna um título sem baixas ou uma provisão: cria o espelho com sinal −1 em período aberto.
- `static baixar(int $id, array $d): int` — Baixa (total ou parcial) de um título a receber/a pagar.
- `static baixarLote(array $ids, array $d): array` — Baixa vários títulos pelo saldo, na mesma data e conta (baixa em lote).
- `static estornarBaixa(int $liqId, string $motivo, ?string $data = NULL): int` — Estorna uma baixa: devolve o saldo ao título e reverte juros/descontos/taxas lançados nela.
- `static transferir(array $d): int` — Transferência entre contas financeiras do mesmo grupo.
- `static estornarTransferencia(int $id, string $motivo, ?string $data = NULL): int`
- `static saldoConta(int $contaId, ?string $ate = NULL): int` — Saldo de uma conta financeira até a data (inclusive), em centavos.
- `static contasComSaldo(?array $empresaIds = NULL, bool $somenteAtivas = true): array` — Contas financeiras com saldo atual.
- `static extrato(int $contaId, string $de, string $ate): array` — Extrato da conta: movimentos no período com saldo corrente.
- `static taxaSugerida(?int $formaId, int $valor): int` — Valor sugerido de taxa para recebimento com a forma de pagamento (MDR + taxa fixa).
- `static travar(int $id): array`
- `static origemRotulo(string $origem): string`
- `static planoParcelas(int $total, int $n, string $primeiro, string $intervalo = 'mensal'): array` — Divide um valor em N parcelas (centavos exatos: a diferença vai para as primeiras) com vencimentos sucessivos.
- `static validarData(string $v, string $campo, string $rotulo): string` — Valida uma data (dd/mm/aaaa ou aaaa-mm-dd) e devolve aaaa-mm-dd; erro no campo indicado.
- `static validarConta(int $contaId, int $empresaId, string $campo = 'conta_financeira_id'): void` — Conta financeira existe, está ativa e pertence ao grupo da empresa; erro no campo indicado.
- `static visivel(array $t): bool` — O usuário pode ver o título? Precisa ser da empresa ativa e, para quem só acompanha alguns centros
- `static filtroCentros(string $alias = 'l'): array` — Restrição de centros de custo para listas (gestor de área vê só os títulos rateados nos seus centros).
- `static parcelasDoGrupo(array $t): array` — Parcelas irmãs (mesmo parcelamento manual ou mesmo documento de origem), na ordem.
- `static contasFinanciamento(?int $empresaId = NULL): array` — Contas de financiamentos e empréstimos: amortização (papel "emprestimos") e juros de contratos
- `static conferirAnexo(array $upload): array` — Confere o arquivo enviado (sem gravar nada): existe, cabe em 10 MB e é PDF/imagem pelo conteúdo real.
- `static anexar(int $lancamentoId, array $upload): int` — Anexa o documento (boleto, nota, contrato) ao título. Valida o tipo real e o tamanho; o arquivo fica
- `static anexosDe(array $ids): array` — Anexos ativos de um ou mais títulos (parcelas de um mesmo lançamento compartilham o documento).
- `static removerAnexo(int $anexoId, string $motivo): int` — Retira o anexo da ficha (o arquivo continua guardado e a retirada fica na trilha de auditoria).
- `static caminhoAnexo(array $anexo): ?string` — Caminho do arquivo do anexo no disco (somente dentro de storage/private/anexos).

### `Usuarios` — Usuários e perfis de acesso: criação com senha provisória, vínculo com empresas, bloqueios, 2FA

- `const PERFIL_ADMIN` = 'ADMINISTRADOR'
- `static criar(array $in): array` — Cria o usuário com senha provisória (troca obrigatória no primeiro acesso) e envia o acesso por e-mail.
- `static atualizar(int $id, array $in, ?int $versao = NULL): void`
- `static inativar(int $id, string $motivo): void`
- `static reativar(int $id, string $motivo): void`
- `static desbloquear(int $id): void`
- `static resetar2fa(int $id, string $motivo): void` — Remove a verificação em duas etapas (celular perdido). Exige justificativa, fica na auditoria e avisa o usuário.
- `static redefinirSenha(int $id, string $motivo): array` — Gera nova senha provisória (encerra as sessões abertas do usuário) e envia por e-mail.
- `static alvo(int $id): array` — Usuário para edição/ações, conferindo que quem age tem ao menos o mesmo acesso.
- `static empresasDe(int $id): array`
- `static senhaProvisoria(): string` — Senha provisória legível (sem caracteres ambíguos), aceita pela política de senha.
- `static salvarPerfil(?string $codigo, array $in, ?int $versao = NULL): string` — Cria (codigo null) ou altera um perfil. A matriz chega como lista de permissões marcadas.
- `static duplicarPerfil(string $codigo): string`
- `static excluirPerfil(string $codigo, string $motivo): void` — Remove um perfil personalizado que nenhum usuário (ativo ou inativo) usa.
- `static perfil(string $codigo): array`
- `static matriz(array $marcadas, array $anteriores = []): array` — Converte as caixas marcadas em lista de permissões. Mantém o curinga "modulo.*" que já existia
- `static expandir(array $perms): array`
- `static cobre(array $ator, array $pedidas): bool` — O conjunto $ator cobre todas as permissões pedidas? "*" exige "*"; "modulo.*" exige "*" ou o mesmo curinga.
- `static excedentes(array $pedidas, ?array $ator = NULL): array` — Permissões pedidas que quem age não pode conceder (descrições legíveis).
- `static permsAtor(): array`

### `Vendas` — Ciclo de vendas: orçamento → aprovado → faturado → entregue (ou cancelado/perdido).

- `const STATUS` = {"ORCAMENTO":"Orçamento","APROVADO":"Aprovado","FATURADO":"Faturado","ENTREGUE":"Entregue","CANCELADO":"Cancelado","PERDIDO":"Perdido"}
- `const EDITAVEIS` = ["ORCAMENTO","APROVADO"]
- `const GATILHOS` = {"PEDIDO":"Na aprovação do pedido","TRY_OUT":"No try-out","ENTREGA":"Na entrega","DATA":"Em data definida"}
- `static calcular(array $d): array` — Calcula itens e totais (sem gravar). Usado pela tela (prévia) e por salvar().
- `static previa(array $d, ?int $vendaId = NULL): array` — Prévia ao vivo da tela de proposta/pedido: totais, avisos (estoque, desconto acima do limite),
- `static buscar(int $id): array` — Venda para leitura (ficha, impressão) com a mesma regra de acesso de travar(), sem bloquear a linha.
- `static podeVer(array $v): bool` — O usuário pode ver esta venda? (empresa acessível e, sem "vendas.todas", só as próprias). @param array<string,mixed> $v
- `static sobEncomenda(array $produto): bool` — Item sob encomenda (molde, estampo, dispositivo, peça usinada, serviço): sem estoque, fabricado por ordem de produção. @param array<string,mixed> $produto
- `static resultado(array $v, array $itens): array` — Resultado (margem) da venda: CMV real quando faturada, custo médio atual quando ainda não.
- `static adicionarDiasUteis(string $data, int $dias): string` — Soma dias úteis (sem sábados, domingos e feriados nacionais) a uma data.
- `static feriados(int $ano): array` — Feriados nacionais (data => nome), incluindo Carnaval e Corpus Christi, em que a indústria costuma parar.
- `static planoPagamento(array $entrada, int $total, string $emissao, ?string $previsao, bool $tolerante = false): array` — Valida e completa o cronograma de pagamento: percentuais (soma 100%) viram valores exatos;
- `static salvar(?int $id, array $d, ?int $versao = NULL): int` — Cria ou altera um orçamento/pedido.
- `static aprovar(int $id): void`
- `static aprovarPublico(string $token, string $ip, string $nome): array` — Aprovação pelo cliente no link público do orçamento.
- `static faturar(int $id, array $pag = []): array` — Fatura a venda.
- `static entregar(int $id): void`
- `static perder(int $id, string $motivo): void` — Orçamento não convertido (registra o motivo para análise de perdas).
- `static cancelar(int $id, string $motivo): void` — Cancela a venda. Faturada: devolve o estoque, estorna receitas/CMV/impostos/comissões e
- `static duplicar(int $id): int` — Copia a venda como novo orçamento, com preços atuais.
- `static travar(int $id): array`
- `static ordensDosItens(array $itemIds): array` — Ordens de produção ligadas aos itens (item => número da OP). Vazio enquanto o módulo de produção não estiver instalado.

## Plataforma (autenticação, empresa, auditoria, repositório)

### `Audit` — Trilha de auditoria encadeada.

- `static record(string $tabela, string|int|null $registroId, string $acao, ?array $antes = NULL, ?array $depois = NULL, ?string $motivo = NULL, ?int $empresaId = NULL): void`
- `static hash(array $row): string`
- `static json(array $data): string`
- `static verify(int $desdeId = 0, int $limite = 0): array` — Verifica a cadeia inteira (ou a partir de um id), em blocos.
- `static diff(?string $antesJson, ?string $depoisJson): array` — Diferença campo a campo entre dois estados (para exibir na tela de auditoria).

### `Auth` — Autenticação e autorização: senha (Argon2id/Bcrypt), bloqueio após tentativas, 2FA (TOTP),

- `static check(): bool`
- `static user(): ?array`
- `static endedReason(): ?string`
- `static id(): ?int`
- `static nome(): string`
- `static isAdmin(): bool`
- `static can(string $perm): bool`
- `static canAny(array $perms): bool`
- `static require(string ...$perms): void`
- `static descontoMaximoE4(): ?int` — Limite de desconto do usuário em % (escala 4), ou null quando é livre.
- `static centrosPermitidos(): ?array` — Centros de custo que o usuário pode ver (null = todos). Gestor de Área vê os centros que
- `static attempt(string $email, string $password, string $ip): array`
- `static pendingTwoFactorUser(): ?array`
- `static verifyTwoFactor(string $code, string $ip): ?array`
- `static totpSecret(string $stored): string` — O segredo TOTP fica cifrado no banco (AES-GCM com a chave da aplicação).
- `static login(array $u, string $ip): void`
- `static logout(): void`
- `static comoSistema(callable $fn): mixed` — Executa como o próprio sistema (tarefas agendadas): sem usuário, sem restrição de centro de
- `static sistema(): bool`
- `static actingAs(?int $userId): void` — Define o usuário corrente sem sessão (linha de comando e testes).
- `static reset(): void`
- `static passwordProblem(string $password, string $email = '', string $nome = ''): ?string`

### `Busca` — Busca global (Ctrl+K): procura nas entidades que o usuário pode ver, na empresa ativa.

- `static buscar(string $q): array`

### `Empresa` — Empresa (ou filial) em que o usuário está operando. Todos os dados operacionais

- `static boot(): void`
- `static set(?int $id): void` — Define a empresa corrente sem sessão (linha de comando e testes).
- `static atual(): ?array`
- `static id(): int`
- `static idOrNull(): ?int`
- `static raiz(?int $id = NULL): int` — Matriz (EMPRESA) da empresa/filial informada. Fechamento de período e plano gerencial são da matriz.
- `static acessiveis(): array` — Empresas e filiais (operacionais) que o usuário pode acessar.
- `static trocar(int $id): bool`
- `static grupo(?int $raiz = NULL): array` — Ids da empresa e de suas filiais (para relatórios consolidados).
- `static unidadesRateio(?int $raiz = NULL): array` — Unidades de negócio e filiais disponíveis para rateio.
- `static reset(): void`

### `Historico` — Linha do tempo de um registro a partir da trilha de auditoria (quem, quando, de onde, o que mudou).

- `static de(string $tabela, string|int $registroId, int $limite = 50): array`

### `Instalacao` — Primeiro acesso: cria perfis, empresa principal, administrador e os cadastros básicos

- `static pendente(): bool`
- `static validar(array $in): array`
- `static executar(array $d): int`

### `Menu` — Navegação principal. Cada item declara a permissão necessária; grupos sem itens visíveis somem.

- `static definicao(): array`
- `static visivel(string $path): array`
- `static criarRapido(): array` — Atalhos de criação rápida (botão "+ Novo" do topo).

### `Notificacoes` — Notificações internas (sino do topo). A "chave" evita repetir o mesmo aviso.

- `static enviar(int $usuarioId, string $tipo, string $titulo, ?string $mensagem = NULL, ?string $link = NULL, ?string $chave = NULL, ?int $empresaId = NULL): void`
- `static paraPermissao(string $perm, string $tipo, string $titulo, ?string $mensagem = NULL, ?string $link = NULL, ?string $chave = NULL, ?int $empresaId = NULL): int` — Envia para todos os usuários ativos com a permissão (e acesso à empresa, se informada).
- `static usuariosCom(string $perm, ?int $empresaId = NULL): array`
- `static recentes(int $usuarioId, int $limit = 12): array`
- `static naoLidas(int $usuarioId): int`
- `static marcarLida(int $usuarioId, int $id): void`
- `static marcarTodas(int $usuarioId): int`
- `static limpar(): int`

### `Numeracao` — Numeração sequencial sem lacunas por empresa e tipo (pedido, orçamento, NF-e série 1...).

- `static proximo(string $tipo, ?int $empresaId = NULL): int`
- `static espiar(string $tipo, ?int $empresaId = NULL): int` — Consulta sem consumir.
- `static definir(string $tipo, int $proximo, ?int $empresaId = NULL): void` — Ajusta o próximo número (ex.: continuar a numeração de NF-e de outro sistema).

### `Perfis` — Perfis de acesso. Os perfis padrão (sistema = 1) são criados na instalação e podem ter suas

- `static sincronizar(): int` — Cria os perfis padrão que ainda não existem (não altera perfis já editados).
- `static todos(): array`
- `static opcoes(): array`

### `Periodo` — Períodos fechados são imutáveis: nenhuma data de competência, pagamento ou movimento pode

- `static fechadoAte(?int $empresaId = NULL): ?string`
- `static assertAberto(string $data, ?int $empresaId = NULL, string $campo = 'data', string $rotulo = 'Data'): void`
- `static aberto(string $data, ?int $empresaId = NULL): bool`
- `static dataEstorno(?int $empresaId = NULL): string` — Primeiro dia em aberto (ou hoje, o que for maior) — data padrão para estornos.

### `Perms` — Catálogo de permissões e perfis padrão.

- `const CATALOGO` = {"Painel e relatórios":{"painel.ver":"Ver o painel com indicadores do dia","relatorios.ver":"Ver relatórios gerenciais e exportações"},"Cadastros":{"cada…
- `const PERFIS_PADRAO` = {"ADMINISTRADOR":{"nome":"Administrador","descricao":"Acesso total, inclusive usuários, empresas e configurações.","permissoes":["*"]},"CONTROLLER":{"nome…
- `static todas(): array`
- `static descricao(string $perm): string`
- `static grants(array $granted, string $perm): bool`
- `static sanitize(array $input): array` — Normaliza uma lista vinda de formulário: só permissões conhecidas, curingas de módulo e "*".

### `Repo` — Gravação auditada: toda criação, edição, inativação e estorno passa por aqui (ou chama

- `static columns(string $tabela): array`
- `static insert(string $tabela, array $dados, string $acao = 'CRIAR', ?string $motivo = NULL): int`
- `static update(string $tabela, int $id, array $dados, ?int $versao = NULL, string $acao = 'EDITAR', ?string $motivo = NULL): array`
- `static inativar(string $tabela, int $id, string $motivo, ?int $versao = NULL): array` — Exclusão lógica com justificativa obrigatória (mín. 10 caracteres).
- `static reativar(string $tabela, int $id, string $motivo): array`
- `static motivo(?string $motivo, string $campo = 'motivo'): string` — Valida e normaliza justificativas (exclusão, estorno, cancelamento).
- `static find(string $tabela, int $id, bool $daEmpresa = true): ?array`
- `static findOrFail(string $tabela, int $id, bool $daEmpresa = true): array`

## Suporte (decimal exato, status)

### `Dec` — Aritmética decimal exata com inteiros escalados (sem ponto flutuante).

- `const MONEY` = 2
- `const QTY` = 3
- `const COST` = 4
- `const PCT` = 4
- `static toScaled(string|int|float|null $value, int $scale): int` — Texto decimal com ponto ("-1234.5", "1234.567") → inteiro escalado. Excesso de casas: arredonda meio para cima (longe do zero).
- `static fromScaled(int $n, int $scale): string`
- `static cents(string|int|float|null $v): int`
- `static money(int $cents): string`
- `static milli(string|int|float|null $v): int`
- `static qty(int $milli): string`
- `static e4(string|int|float|null $v): int`
- `static fromE4(int $v): string`
- `static mul(int $a, int $b): int` — Multiplicação com verificação de estouro.
- `static mulDiv(int $a, int $b, int $d): int` — round(a × b ÷ d), meio para longe do zero, sem ponto flutuante.
- `static lineTotal(int $milliQty, int $unitPrice, int $unitScale = 2): int` — Total de linha: quantidade (milésimos) × preço/custo na escala informada → centavos.
- `static percentOf(int $cents, int $pctE4): int` — Percentual (escala 4, ex.: 12,5% = 125000) aplicado a centavos.
- `static parse(string|int|float|null $input, int $scale): ?int` — Entrada do usuário (pt-BR ou com ponto) → inteiro escalado; null se vazio ou inválido.
- `static require(string|int|float|null $input, int $scale, string $field, string $label, bool $allowZero = false, bool $allowNegative = false): int` — Como parse(), mas lança erro de validação no campo informado.
- `static allocate(int $total, array $weights): array` — Divide um total em partes proporcionais aos pesos, com soma exata (método do maior resto).
- `static format(int $n, int $scale, int $minDecimals = 2, ?int $maxDecimals = NULL): string` — Formatação pt-BR de inteiro escalado, com casas mínimas/máximas.

### `Status` — Rótulos e cores dos status, para usar com badge($status, Status::X).

- `const VENDA` = {"ORCAMENTO":["Orçamento","gray"],"APROVADO":["Aprovado","blue"],"FATURADO":["Faturado","indigo"],"ENTREGUE":["Entregue","green"],"CANCELADO":["Cancelado","…
- `const VENDA_TIPO` = {"ORCAMENTO":["Orçamento","gray"],"PEDIDO":["Pedido","blue"],"PDV":["PDV","teal"]}
- `const COMPRA` = {"RASCUNHO":["Rascunho","gray"],"AGUARDANDO_APROVACAO":["Aguardando aprovação","yellow"],"APROVADO":["Aprovado","blue"],"RECEBIDO":["Recebido","green"],"CA…
- `const TITULO` = {"ABERTO":["Em aberto","blue"],"VENCIDO":["Vencido","red"],"PARCIAL":["Parcial","yellow"],"LIQUIDADO":["Liquidado","green"],"CANCELADO":["Cancelado","gray"],…
- `const NFE` = {"RASCUNHO":["Pronta para transmitir","blue"],"ASSINADA":["Assinada","blue"],"ENVIADA":["Enviada","indigo"],"AUTORIZADA":["Autorizada","green"],"REJEITADA":[…
- `const CAIXA` = {"ABERTO":["Aberto","green"],"FECHADO":["Fechado","gray"]}
- `static titulo(array $l): string` — Status de exibição de um título: "Vencido" quando em aberto e com vencimento passado.

## HTTP compartilhado

### `AuthController`

- `loginForm(Request $req): Response`
- `login(Request $req): Response`
- `twoFactorForm(Request $req): Response`
- `twoFactor(Request $req): Response`
- `logout(Request $req): Response`
- `installForm(Request $req): Response`
- `install(Request $req): Response`

### `ContaController`

- `show(Request $req): Response`
- `update(Request $req): Response`
- `passwordForm(Request $req): Response`
- `password(Request $req): Response`
- `security(Request $req): Response`
- `enable2fa(Request $req): Response`
- `disable2fa(Request $req): Response`
- `switchCompany(Request $req): Response`
- `openNotification(Request $req): Response`
- `readAll(Request $req): Response`

### `Lista` — Listagens paginadas com ordenação por lista branca de colunas (nunca SQL vindo da URL).

- `static paginar(Request $req, string $fromWhere, array $params, string $select, array $ordens, string $padrao, int $perPage = 25, string $desempate = 'id'): array`
- `static like(string $q): string` — Termo de busca "LIKE" seguro (escapa curingas).

### `PainelController`

- `index(Request $req): Response`
- `search(Request $req): Response`

## Núcleo

### `App` — Configuração global da aplicação: caminhos, config.php e tratamento de erros.

- `static boot(?array $config = NULL): void`
- `static config(string $key, mixed $default = NULL): mixed`
- `static debug(): bool`
- `static env(): string`
- `static isTesting(): bool`
- `static url(string $path = ''): string` — URL base absoluta, sem barra final (ex.: https://erp.exemplo.com.br).
- `static key(): string`
- `static rootPath(string $path = ''): string`
- `static appPath(string $path = ''): string`
- `static storagePath(string $path = ''): string`
- `static publicPath(string $path = ''): string`
- `static viewPath(string $path = ''): string`
- `static logException(Throwable $e, array $context = []): void`

### `Crypto`

- `static encrypt(string $plain): string`
- `static decrypt(string $value): ?string`
- `static sign(string $data, string $purpose = 'generic'): string`
- `static verify(string $data, string $signature, string $purpose = 'generic'): bool`
- `static hashPassword(string $password): string`

### `Csrf`

- `static token(): string`
- `static validate(Request $req): bool`

### `Csv` — CSV compatível com Excel em português (separador ";" e BOM UTF-8), com proteção

- `static cell(mixed $value): string`
- `static response(string $filename, array $header, iterable $rows): Response`
- `static toString(array $header, iterable $rows): string` — Gera o CSV em memória (usado em testes e no modelo de importação).
- `static read(string $path, int $maxRows = 5000): array` — Lê um CSV (";" ou ","), com cabeçalho na primeira linha. Chaves do cabeçalho

### `DB` — Acesso ao MySQL via PDO com prepared statements reais (sem emulação).

- `static pdo(): PDO`
- `static setPdo(?PDO $pdo): void`
- `static connect(array $cfg): PDO`
- `static run(string $sql, array $params = []): PDOStatement`
- `static all(string $sql, array $params = []): array`
- `static one(string $sql, array $params = []): ?array`
- `static val(string $sql, array $params = []): mixed`
- `static col(string $sql, array $params = []): array`
- `static exec(string $sql, array $params = []): int`
- `static insert(string $table, array $data): int`
- `static update(string $table, array $data, string $where, array $whereParams = []): int`
- `static tx(callable $fn): mixed` — Executa em transação. Transações aninhadas reutilizam a externa.
- `static beforeCommit(callable $fn): void` — Agenda uma ação para o fim da transação atual (antes do COMMIT). Fora de transação, executa já.
- `static txSerial(): int` — Identificador da transação externa corrente (muda a cada BEGIN).
- `static inTx(): bool`
- `static in(array $values): string` — Gera "?, ?, ?" para cláusulas IN.
- `static now(): string`

### `HtmlSanitizer` — Sanitiza HTML de descrições e páginas por lista de permissões (tags e atributos).

- `static clean(?string $html): string`

### `Http` — Cliente HTTP mínimo (cURL) com ponto de injeção para testes.

- `static fake(?callable $handler): void`
- `static request(string $method, string $url, array $headers = [], ?string $body = NULL, int $timeout = 20): array`

### `Image` — Processa imagens enviadas: valida, corrige orientação, redimensiona e

- `const SIZES` = [400,800,1600]
- `static storeUpload(array $upload, string $folder): array`
- `static storeFile(string $path, string $folder): array`
- `static saveVariants(GdImage $src, string $folder): array`
- `static delete(string $file): void`
- `static placeholder(string $title, string $hexFrom, string $hexTo, string $emojiLike = ''): array` — Gera uma ilustração simples (para produtos de demonstração), sem fotos de terceiros.

### `Kernel` — Ciclo de vida da requisição: sessão, CSRF, autenticação, permissão, empresa ativa e cabeçalhos de segurança.

- `static isHttps(): bool`
- `static router(): Router`
- `static handleWeb(): void`
- `static handle(Request $req): Response`

### `Logger`

- `static info(string $message, array $context = []): void`
- `static warning(string $message, array $context = []): void`
- `static error(string $message, array $context = []): void`

### `Mailer` — Fila de e-mails: grava na tabela email_queue e envia depois (fim da requisição ou cron).

- `static queue(string $to, ?string $toName, string $subject, string $html, string $kind = '', ?string $sendAfter = NULL): int`
- `static template(string $template, array $data, string $to, ?string $toName, string $subject, string $kind = '', ?string $sendAfter = NULL): int` — Renderiza um template de e-mail (views/emails) e coloca na fila.
- `static processQueue(int $limit = 40): int`

### `Migrator`

- `static migrate(?string $dir = NULL): array`
- `static split(string $sql): array`

### `Money` — Valores monetários sempre em centavos inteiros.

- `static format(int $cents, bool $symbol = true): string`
- `static parse(string|int|float|null $value): ?int` — Converte "1.234,56", "1234.56", "1234" ou "R$ 12,90" em centavos. Retorna null se inválido.
- `static decimal(int $cents): string` — Valor decimal com ponto, para APIs e feeds (ex.: "19.90").
- `static percentOf(int $cents, float $percent): int` — Percentual de um valor em centavos, arredondado para baixo.

### `RateLimiter`

- `static hit(string $bucket, int $max, int $windowSeconds): bool` — Registra uma tentativa; retorna false quando o limite da janela foi excedido.
- `static clear(string $bucket): void`
- `static cleanup(): int`

### `Request`

- `static fromGlobals(): self`
- `input(string $key, mixed $default = NULL): mixed`
- `str(string $key, string $default = ''): string`
- `int(string $key, int $default = 0): int`
- `bool(string $key): bool`
- `arr(string $key): array`
- `query(string $key, string $default = ''): string`
- `param(string $key): string`
- `isPost(): bool`
- `header(string $name): string`
- `wantsJson(): bool`
- `ip(): string`
- `userAgent(): string`
- `isSecure(): bool`
- `rawBody(): string`
- `json(): array`
- `fullUrl(): string`
- `referer(): string`

### `Response`

- `static html(string $html, int $status = 200): self`
- `static json(mixed $data, int $status = 200): self`
- `static text(string $text, int $status = 200, string $type = 'text/plain'): self`
- `static redirect(string $to, int $status = 302): self`
- `static redirectInternal(string $to, string $fallback = '/'): self` — Redireciona apenas para caminhos internos (evita open redirect).
- `static notFound(string $html = ''): self`
- `header(string $name, string $value): self`
- `cookie(string $name, string $value, array $options = []): self`
- `noCache(): self`
- `send(): void`

### `Router`

- `get(string $pattern, callable|array $handler, array $opts = []): void`
- `post(string $pattern, callable|array $handler, array $opts = []): void`
- `add(string $method, string $pattern, callable|array $handler, array $opts = []): void`
- `match(string $method, string $path): array`

### `Session` — Sessão PHP endurecida + mensagens flash e dados de formulário anteriores.

- `static start(bool $secure): void`
- `static get(string $key, mixed $default = NULL): mixed`
- `static set(string $key, mixed $value): void`
- `static forget(string $key): void`
- `static regenerate(): void`
- `static destroy(): void`
- `static id(): string`
- `static flash(string $key, mixed $value): void`
- `static getFlash(string $key, mixed $default = NULL): mixed`
- `static flashInput(array $input): void`
- `static hasOld(): bool` — Houve envio de formulário recusado (há valores antigos para repor)?
- `static old(string $key, mixed $default = ''): mixed`
- `static flashErrors(array $errors): void`
- `static errors(): array`
- `static close(): void`

### `Settings` — Configurações gerais editáveis no sistema (tabela configuracoes). Segredos ficam cifrados.

- `const ENCRYPTED` = ["smtp_pass","fiscal_certificado_senha"]
- `const DEFAULTS` = array(35 itens)
- `static all(): array`
- `static get(string $key, ?string $default = NULL): string`
- `static int(string $key, int $default = 0): int`
- `static bool(string $key): bool`
- `static set(string $key, string $value): void`
- `static setMany(array $values): void`
- `static flush(): void`
- `static appName(): string`
- `static rgb(string $hex, string $fallback): string` — "#4338ca" → "67 56 202" para variáveis CSS.
- `static rgbShade(string $hex, float $factor, string $fallback): string`

### `Str`

- `static slug(string $text, int $max = 120): string`
- `static token(int $bytes = 20): string`
- `static digits(string $value): string`
- `static limit(string $text, int $max, string $end = '…'): string`
- `static plain(?string $html, int $max = 0): string`
- `static ascii(string $text): string` — Remove acentos para comparações e nomes curtos (Pix exige ASCII).
- `static maskEmail(string $email): string`
- `static formatCpf(string $cpf): string`
- `static formatCep(string $cep): string`
- `static formatPhone(string $phone): string`

### `Totp` — TOTP (RFC 6238) para verificação em duas etapas no painel.

- `static generateSecret(int $bytes = 20): string`
- `static code(string $secret, ?int $time = NULL): string`
- `static verify(string $secret, string $code, int $window = 1, ?int $time = NULL): bool`
- `static uri(string $secret, string $account, string $issuer): string`
- `static base32Encode(string $data): string`
- `static base32Decode(string $b32): string`

### `ValidationException` — Erro de regra de negócio/entrada com mensagens por campo para o usuário.

- `static one(string $field, string $message): self`

### `Validator`

- `const UFS` = array(27 itens)
- `static email(string $email): bool`
- `static cpf(string $cpf): bool`
- `static cnpj(string $cnpj): bool`
- `static cep(string $cep): bool`
- `static phone(string $phone): bool`
- `static uf(string $uf): bool`
- `static ufFromCep(string $cep): ?string` — Estado (UF) a partir do CEP, pelas faixas oficiais dos Correios.

### `View` — Templates PHP simples com layout e seções. Todo dado deve sair com e().

- `static share(string $key, mixed $value): void`
- `static shared(string $key, mixed $default = NULL): mixed`
- `static nonce(): string`
- `static resetNonce(): void`
- `static render(string $template, array $data = []): string`
- `renderFile(string $template, array $data): string`
- `layout(string $layout, array $data = []): void`
- `start(string $name): void`
- `end(): void`
- `section(string $name, string $default = ''): string`
- `has(string $name): bool`
- `partial(string $template, array $data = []): string`
- `insert(string $template, array $data = []): void`

