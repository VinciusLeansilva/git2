<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Numeracao;
use Erp\Support\Dec;

/**
 * Configuração inicial de uma ferramentaria (moldes, matrizes, dispositivos e usinagem sob
 * encomenda): plano de contas gerencial industrial, centros de custo por setor produtivo, contas,
 * formas de pagamento, grupos tributários e funil comercial. Opcionalmente, dados de
 * demonstração — sempre marcados como demonstração e removíveis em Administração › Configurações.
 */
final class Seeds
{
    /** Categorias de produto criadas pelos dados de demonstração (inclui as de versões anteriores). */
    private const CATEGORIAS_DEMO = [
        'Moldes e ferramentais', 'Componentes para moldes', 'Aços e matérias-primas', 'Ferramentas de corte', 'Serviços de ferramentaria',
        'Ferramentas elétricas', 'Ferramentas manuais', 'EPI — proteção individual', 'Fixação', 'Acessórios e consumíveis', 'Serviços',
    ];

    /** Distribuição da folha entre os centros de custo (escala 4: 100% = 1.000.000). */
    private const RATEIO_FOLHA = [
        ['1', 120_000], ['2.1', 80_000], ['2.2', 50_000], ['3.1', 90_000], ['3.2', 230_000],
        ['3.3', 130_000], ['3.4', 70_000], ['3.5', 160_000], ['3.6', 70_000],
    ];

    /** Estrutura mínima para operar. */
    public static function basico(int $empresaId): void
    {
        DB::tx(static function () use ($empresaId): void {
            self::unidades();
            self::gruposTributarios();
            $raiz = Empresa::raiz($empresaId);
            if (!DB::val('SELECT 1 FROM plano_contas WHERE empresa_id = ? LIMIT 1', [$raiz])) {
                self::planoContas($raiz);
            }
            if (!DB::val('SELECT 1 FROM centros_custo WHERE empresa_id = ? LIMIT 1', [$raiz])) {
                self::centrosCusto($raiz);
            }
            $inicio = date('Y-m-01', (int) strtotime('-6 months'));
            if (!DB::val('SELECT 1 FROM contas_financeiras WHERE empresa_id = ? LIMIT 1', [$empresaId])) {
                $caixa = DB::insert('contas_financeiras', ['empresa_id' => $empresaId, 'nome' => 'Caixa (dinheiro)', 'tipo' => 'CAIXA', 'saldo_inicial' => '0.00', 'data_saldo_inicial' => $inicio, 'cor' => '#16a34a', 'criado_por' => Auth::id()]);
                $banco = DB::insert('contas_financeiras', ['empresa_id' => $empresaId, 'nome' => 'Banco — conta movimento', 'tipo' => 'BANCO', 'saldo_inicial' => '0.00', 'data_saldo_inicial' => $inicio, 'cor' => '#2563eb', 'criado_por' => Auth::id()]);
                if (!DB::val('SELECT 1 FROM formas_pagamento LIMIT 1')) {
                    self::formasPagamento($caixa, $banco);
                }
            }
            if (!DB::val('SELECT 1 FROM depositos WHERE empresa_id = ? LIMIT 1', [$empresaId])) {
                DB::insert('depositos', ['empresa_id' => $empresaId, 'nome' => 'Almoxarifado central', 'padrao' => 1]);
            }
            if (!DB::val('SELECT 1 FROM crm_etapas LIMIT 1')) {
                foreach ([['Contato inicial', 10, '#64748b'], ['RFQ recebida (desenho/3D)', 25, '#0ea5e9'], ['Orçamento técnico enviado', 50, '#6366f1'], ['Negociação', 75, '#f59e0b']] as $i => [$nome, $prob, $cor]) {
                    DB::insert('crm_etapas', ['nome' => $nome, 'ordem' => $i + 1, 'probabilidade' => $prob, 'cor' => $cor]);
                }
            }
            if (Numeracao::espiar('VENDA', $empresaId) === 1) {
                Numeracao::definir('VENDA', 1001, $empresaId);
            }
            Audit::record('empresas_unidades', $empresaId, 'CONFIGURAR', null, ['configuracao_inicial' => true], 'Estrutura gerencial padrão criada', $empresaId);
        });
    }

    private static function unidades(): void
    {
        foreach ([['UN', 'Unidade', 0], ['PC', 'Peça', 0], ['CJ', 'Conjunto', 0], ['JG', 'Jogo', 0], ['CX', 'Caixa', 0], ['PAR', 'Par', 0], ['KIT', 'Kit', 0],
            ['KG', 'Quilograma', 1], ['M', 'Metro', 1], ['M2', 'Metro quadrado', 1], ['L', 'Litro', 1], ['H', 'Hora', 1]] as [$s, $d, $f]) {
            DB::exec('INSERT IGNORE INTO unidades_medida (sigla, descricao, fracionavel) VALUES (?, ?, ?)', [$s, $d, $f]);
        }
    }

    private static function gruposTributarios(): void
    {
        if (DB::val('SELECT 1 FROM grupos_tributarios LIMIT 1')) {
            return;
        }
        foreach ([
            ['Simples Nacional — venda de produção própria', '102', '5101', '6101', 'Moldes, matrizes, dispositivos e peças fabricados pela empresa.'],
            ['Simples Nacional — revenda de mercadorias', '102', '5102', '6102', 'Componentes e materiais comprados de terceiros e revendidos.'],
            ['Simples Nacional — industrialização por encomenda', '102', '5124', '6124', 'Industrialização sobre material do cliente (o retorno do material usa CFOP 5902/6902).'],
            ['Simples Nacional — com substituição tributária', '500', '5405', '6404', null],
        ] as [$nome, $cst, $interno, $inter, $info]) {
            DB::insert('grupos_tributarios', ['nome' => $nome, 'icms_cst' => $cst, 'pis_cst' => '49', 'cofins_cst' => '49', 'cfop_interno' => $interno, 'cfop_interestadual' => $inter, 'informacoes' => $info]);
        }
    }

    /** Plano de contas gerencial de uma indústria sob encomenda (DRE com margem de contribuição e EBITDA). */
    private static function planoContas(int $raiz): void
    {
        $contas = [
            ['1', 'Receitas operacionais', 'RECEITA', 0, null, 'OPERACIONAL'],
            ['1.1', 'Venda de produtos (moldes, matrizes, peças e componentes)', 'RECEITA', 1, 'receita_vendas', 'OPERACIONAL'],
            ['1.2', 'Prestação de serviços (usinagem, eletroerosão e manutenção de moldes)', 'RECEITA', 1, 'receita_servicos', 'OPERACIONAL'],
            ['1.3', 'Outras receitas operacionais', 'RECEITA', 1, null, 'OPERACIONAL'],
            ['2', 'Deduções da receita', 'DEDUCAO', 0, null, 'OPERACIONAL'],
            ['2.1', 'Impostos sobre vendas (Simples Nacional/DAS)', 'DEDUCAO', 1, 'impostos_vendas', 'OPERACIONAL'],
            ['2.2', 'Devoluções e abatimentos', 'DEDUCAO', 1, 'devolucoes', 'OPERACIONAL'],
            ['3', 'Custos variáveis de produção e vendas', 'CUSTO_VARIAVEL', 0, null, 'OPERACIONAL'],
            ['3.1', 'Custo dos produtos e mercadorias vendidos (CPV/CMV)', 'CUSTO_VARIAVEL', 1, 'cmv', 'OPERACIONAL'],
            ['3.2', 'Perdas e quebras de estoque', 'CUSTO_VARIAVEL', 1, 'perdas_estoque', 'OPERACIONAL'],
            ['3.3', 'Sobras de inventário', 'CUSTO_VARIAVEL', 1, 'sobras_estoque', 'OPERACIONAL'],
            ['3.4', 'Matéria-prima aplicada na produção (aços, cobre e grafite)', 'CUSTO_VARIAVEL', 1, 'materia_prima', 'OPERACIONAL'],
            ['3.5', 'Serviços de terceiros na produção (tratamento térmico, texturização)', 'CUSTO_VARIAVEL', 1, 'servicos_terceiros_producao', 'OPERACIONAL'],
            ['3.6', 'Ferramentas de corte e insumos de produção', 'CUSTO_VARIAVEL', 1, 'insumos_producao', 'OPERACIONAL'],
            ['4', 'Despesas variáveis', 'DESPESA_VARIAVEL', 0, null, 'OPERACIONAL'],
            ['4.1', 'Comissões sobre vendas', 'DESPESA_VARIAVEL', 1, 'comissoes', 'OPERACIONAL'],
            ['4.2', 'Taxas de cartão e meios de pagamento', 'DESPESA_VARIAVEL', 1, 'taxas_cartao', 'OPERACIONAL'],
            ['4.3', 'Fretes e entregas', 'DESPESA_VARIAVEL', 1, 'fretes_vendas', 'OPERACIONAL'],
            ['4.4', 'Embalagens e caixas para transporte de moldes', 'DESPESA_VARIAVEL', 1, null, 'OPERACIONAL'],
            ['4.5', 'Diferenças de caixa', 'DESPESA_VARIAVEL', 1, 'quebra_caixa', 'OPERACIONAL'],
            ['5', 'Despesas fixas', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.1', 'Pessoal', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.1.1', 'Salários', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.1.2', 'Encargos sociais (INSS, FGTS)', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.1.3', 'Pró-labore', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.1.4', 'Benefícios (VT, VR, plano de saúde)', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.1.5', 'Uniformes, EPIs e treinamentos', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.2', 'Ocupação e utilidades', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.2.1', 'Aluguel do galpão', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.2.2', 'Energia elétrica', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.2.3', 'Água e esgoto', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.2.4', 'Condomínio, IPTU e seguros', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3', 'Administrativas', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.3.1', 'Internet e telefonia', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.2', 'Sistemas e softwares (ERP, CAD/CAM)', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.3', 'Contabilidade e assessorias', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.4', 'Material de escritório e limpeza', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.5', 'Manutenção de máquinas e instalações', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.6', 'Calibração de instrumentos e certificações', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.4', 'Comerciais', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.4.1', 'Marketing, feiras e publicidade', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.4.2', 'Viagens e visitas técnicas', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['6', 'Depreciação e amortização', 'DEPRECIACAO', 0, null, 'OPERACIONAL'],
            ['6.1', 'Depreciação de máquinas, equipamentos e ferramentas', 'DEPRECIACAO', 1, 'depreciacao', 'OPERACIONAL'],
            ['7', 'Resultado financeiro', 'RECEITA_FINANCEIRA', 0, null, 'OPERACIONAL'],
            ['7.1', 'Receitas financeiras', 'RECEITA_FINANCEIRA', 0, null, 'OPERACIONAL'],
            ['7.1.1', 'Juros e multas recebidos', 'RECEITA_FINANCEIRA', 1, 'juros_recebidos', 'OPERACIONAL'],
            ['7.1.2', 'Descontos obtidos', 'RECEITA_FINANCEIRA', 1, 'descontos_obtidos', 'OPERACIONAL'],
            ['7.1.3', 'Rendimentos de aplicações', 'RECEITA_FINANCEIRA', 1, null, 'OPERACIONAL'],
            ['7.2', 'Despesas financeiras', 'DESPESA_FINANCEIRA', 0, null, 'OPERACIONAL'],
            ['7.2.1', 'Juros e multas pagos', 'DESPESA_FINANCEIRA', 1, 'juros_pagos', 'OPERACIONAL'],
            ['7.2.2', 'Descontos concedidos', 'DESPESA_FINANCEIRA', 1, 'descontos_concedidos', 'OPERACIONAL'],
            ['7.2.3', 'Tarifas bancárias', 'DESPESA_FINANCEIRA', 1, 'tarifas_bancarias', 'OPERACIONAL'],
            ['7.2.4', 'Juros de empréstimos e financiamentos', 'DESPESA_FINANCEIRA', 1, null, 'FINANCIAMENTO'],
            ['8', 'Impostos sobre o lucro', 'IMPOSTO_LUCRO', 0, null, 'OPERACIONAL'],
            ['8.1', 'IRPJ e CSLL', 'IMPOSTO_LUCRO', 1, null, 'OPERACIONAL'],
            ['9', 'Investimentos', 'INVESTIMENTO', 0, null, 'INVESTIMENTO'],
            ['9.1', 'Máquinas, equipamentos e ferramentas', 'INVESTIMENTO', 1, 'imobilizado', 'INVESTIMENTO'],
            ['9.2', 'Móveis e utensílios', 'INVESTIMENTO', 1, null, 'INVESTIMENTO'],
            ['9.3', 'Computadores e periféricos', 'INVESTIMENTO', 1, null, 'INVESTIMENTO'],
            ['9.4', 'Veículos', 'INVESTIMENTO', 1, null, 'INVESTIMENTO'],
            ['10', 'Resultado não operacional', 'NAO_OPERACIONAL', 0, null, 'INVESTIMENTO'],
            ['10.1', 'Venda de ativos imobilizados', 'NAO_OPERACIONAL', 1, null, 'INVESTIMENTO'],
            ['10.2', 'Outras receitas e despesas não operacionais', 'NAO_OPERACIONAL', 1, null, 'OPERACIONAL'],
            ['11', 'Movimentações patrimoniais (fora da DRE)', 'PATRIMONIAL', 0, null, 'OPERACIONAL'],
            ['11.1', 'Clientes — vendas a receber', 'PATRIMONIAL', 1, 'clientes', 'OPERACIONAL'],
            ['11.2', 'Fornecedores — compras para estoque', 'PATRIMONIAL', 1, 'estoque_compras', 'OPERACIONAL'],
            ['11.3', 'Impostos a recolher', 'PATRIMONIAL', 1, 'impostos_recolher', 'OPERACIONAL'],
            ['11.4', 'Comissões a pagar', 'PATRIMONIAL', 1, 'comissoes_pagar', 'OPERACIONAL'],
            ['11.5', 'Empréstimos e financiamentos', 'PATRIMONIAL', 1, 'emprestimos', 'FINANCIAMENTO'],
            ['11.6', 'Aportes de sócios', 'PATRIMONIAL', 1, 'aportes', 'FINANCIAMENTO'],
            ['11.7', 'Distribuição de lucros', 'PATRIMONIAL', 1, 'distribuicao_lucros', 'FINANCIAMENTO'],
            ['11.8', 'Adiantamentos de clientes e cauções', 'PATRIMONIAL', 1, null, 'OPERACIONAL'],
        ];
        $ids = [];
        foreach ($contas as [$codigo, $nome, $tipo, $analitica, $papel, $dfc]) {
            $pai = str_contains($codigo, '.') ? $ids[substr($codigo, 0, (int) strrpos($codigo, '.'))] : null;
            $ids[$codigo] = DB::insert('plano_contas', [
                'empresa_id' => $raiz, 'parent_id' => $pai, 'codigo' => $codigo, 'nome' => $nome, 'tipo' => $tipo,
                'analitica' => $analitica, 'papel' => $papel, 'dfc_grupo' => $dfc, 'criado_por' => Auth::id(),
            ]);
        }
        PlanoContas::limparCache();
    }

    /** Centros de custo por setor: comercial, cada etapa produtiva da ferramentaria e apoio. */
    private static function centrosCusto(int $raiz): void
    {
        $ccs = [
            ['1', 'Administrativo e financeiro', 1],
            ['2', 'Comercial', 0], ['2.1', 'Vendas e orçamentos técnicos', 1], ['2.2', 'Pós-venda e assistência técnica', 1],
            ['3', 'Produção', 0], ['3.1', 'Projeto e engenharia (CAD/CAM)', 1], ['3.2', 'Usinagem CNC', 1], ['3.3', 'Eletroerosão', 1],
            ['3.4', 'Retífica', 1], ['3.5', 'Bancada e montagem', 1], ['3.6', 'Try-out e qualidade', 1],
            ['4', 'Manutenção e utilidades', 1],
        ];
        $ids = [];
        foreach ($ccs as [$codigo, $nome, $analitico]) {
            $pai = str_contains($codigo, '.') ? $ids[substr($codigo, 0, (int) strrpos($codigo, '.'))] : null;
            $ids[$codigo] = DB::insert('centros_custo', ['empresa_id' => $raiz, 'parent_id' => $pai, 'codigo' => $codigo, 'nome' => $nome, 'analitico' => $analitico, 'criado_por' => Auth::id()]);
        }
        DB::exec('UPDATE empresas_unidades SET centro_custo_padrao_id = ? WHERE id = ?', [$ids['2.1'], $raiz]);
    }

    private static function formasPagamento(int $caixa, int $banco): void
    {
        $formas = [
            ['Boleto bancário', 'BOLETO', $banco, 6, 30, 30, '0', '2.90', 0, 0, '15', 1],
            ['PIX', 'PIX', $banco, 1, 30, 0, '0', '0', 1, 0, '17', 2],
            ['Transferência bancária', 'TRANSFERENCIA', $banco, 1, 30, 0, '0', '0', 1, 0, '18', 3],
            ['Cartão de crédito', 'CARTAO_CREDITO', $banco, 12, 30, 30, '3.19', '0', 0, 0, '03', 4],
            ['Cartão de débito', 'CARTAO_DEBITO', $banco, 1, 30, 1, '1.39', '0', 0, 0, '04', 5],
            ['Dinheiro', 'DINHEIRO', $caixa, 1, 30, 0, '0', '0', 1, 1, '01', 6],
            ['Carteira própria (crediário)', 'CREDIARIO', $banco, 10, 30, 30, '0', '0', 0, 0, '05', 7],
        ];
        foreach ($formas as [$nome, $tipo, $conta, $parc, $int, $prazo, $taxa, $fixa, $imediata, $troco, $meio, $ordem]) {
            DB::insert('formas_pagamento', [
                'nome' => $nome, 'tipo' => $tipo, 'conta_financeira_id' => $conta, 'parcelas_max' => $parc, 'intervalo_dias' => $int,
                'prazo_recebimento_dias' => $prazo, 'taxa_percentual' => $taxa, 'taxa_fixa' => $fixa, 'liquidacao_imediata' => $imediata,
                'permite_troco' => $troco, 'meio_nfe' => $meio, 'pdv' => $tipo === 'BOLETO' || $tipo === 'TRANSFERENCIA' ? 0 : 1, 'ordem' => $ordem,
            ]);
        }
    }

    // ================================================================== demonstração

    /**
     * Três meses de operação fictícia de uma ferramentaria de moldes e matrizes: projetos de moldes,
     * estampos e dispositivos, serviços de usinagem e manutenção de moldes, revenda de componentes,
     * consumo de aço e ferramentas de corte, máquinas e instrumentos, equipe de chão de fábrica e
     * empréstimos de instrumentos. Tudo marcado como demonstração.
     */
    public static function demonstracao(int $empresaId): void
    {
        DB::tx(static function () use ($empresaId): void {
            mt_srand(20261218);
            $raiz = Empresa::raiz($empresaId);
            $adminId = (int) Auth::id();
            $cc = static fn (string $codigo): int => (int) DB::val('SELECT id FROM centros_custo WHERE empresa_id = ? AND codigo = ?', [$raiz, $codigo]);
            $pc = static fn (string $codigo): int => (int) DB::val('SELECT id FROM plano_contas WHERE empresa_id = ? AND codigo = ?', [$raiz, $codigo]);
            $rateio = static fn (array $partes): array => array_map(static fn (array $r): array => ['centro_custo_id' => $cc($r[0]), 'percentual' => $r[1]], $partes);
            $caixa = (int) DB::val("SELECT id FROM contas_financeiras WHERE empresa_id = ? AND tipo = 'CAIXA' ORDER BY id LIMIT 1", [$empresaId]);
            $banco = (int) DB::val("SELECT id FROM contas_financeiras WHERE empresa_id = ? AND tipo = 'BANCO' ORDER BY id LIMIT 1", [$empresaId]);
            $forma = static fn (string $tipo): int => (int) DB::val('SELECT id FROM formas_pagamento WHERE tipo = ? ORDER BY id LIMIT 1', [$tipo]);
            $deposito = Estoque::depositoPadrao($empresaId);
            $hoje = date('Y-m-d');
            $dia = static fn (int $offset): string => date('Y-m-d', (int) strtotime("$hoje $offset days"));
            // A operação fictícia começa no 1º dia do mês retrasado: dois meses completos + o mês corrente.
            $inicioData = date('Y-m-01', (int) strtotime(date('Y-m-01') . ' -2 months'));
            $inicio = -(int) (new \DateTimeImmutable($inicioData))->diff(new \DateTimeImmutable($hoje))->days;

            // Equipe comercial de demonstração (inativos: não acessam o sistema).
            $vendedores = [$adminId];
            foreach ([['Ana Ribeiro (demonstração)', 'ana.demo@exemplo.invalid', '2.1', '2.0000'], ['Bruno Teixeira (demonstração)', 'bruno.demo@exemplo.invalid', '2.2', '3.0000']] as [$nome, $email, $ccod, $comissao]) {
                $uid = DB::val('SELECT id FROM usuarios WHERE email = ?', [$email]);
                if (!$uid) {
                    $uid = DB::insert('usuarios', [
                        'nome' => $nome, 'email' => $email, 'senha_hash' => Crypto::hashPassword(bin2hex(random_bytes(24))), 'perfil' => 'VENDEDOR',
                        'centro_custo_id' => $cc($ccod), 'comissao_percentual' => $comissao, 'ativo' => 0,
                        'motivo_inativacao' => 'Usuário fictício dos dados de demonstração (não acessa o sistema).', 'inativado_em' => DB::now(),
                    ]);
                }
                $vendedores[] = (int) $uid;
            }

            // Equipe do chão de fábrica (fictícia)
            $colaboradores = [];
            foreach ([
                ['Carlos Menezes (exemplo)', 'Ferramenteiro líder', 'Bancada e montagem', '3.5'],
                ['Sérgio Batista (exemplo)', 'Ferramenteiro', 'Bancada e montagem', '3.5'],
                ['Diego Fontana (exemplo)', 'Operador de CNC', 'Usinagem CNC', '3.2'],
                ['Thiago Rocha (exemplo)', 'Operador de CNC — 2º turno', 'Usinagem CNC', '3.2'],
                ['Rafael Nunes (exemplo)', 'Operador de eletroerosão', 'Eletroerosão', '3.3'],
                ['Marcos Tavares (exemplo)', 'Retificador', 'Retífica', '3.4'],
                ['Juliana Prado (exemplo)', 'Projetista CAD/CAM', 'Projeto e engenharia', '3.1'],
                ['Paulo Henrique Lima (exemplo)', 'Inspetor de qualidade', 'Try-out e qualidade', '3.6'],
            ] as [$nome, $cargo, $setor, $ccod]) {
                $colaboradores[] = DB::insert('colaboradores', ['empresa_id' => $empresaId, 'nome' => $nome, 'cargo' => $cargo, 'setor' => $setor, 'centro_custo_id' => $cc($ccod), 'demo' => 1, 'criado_por' => $adminId]);
            }

            // Catálogo
            $cats = [];
            foreach (array_slice(self::CATEGORIAS_DEMO, 0, 5) as $c) {
                $cats[$c] = (int) (DB::val('SELECT id FROM categorias_produto WHERE nome = ? LIMIT 1', [$c]) ?: DB::insert('categorias_produto', ['nome' => $c]));
            }
            $grupo = static function (string $nome): ?int {
                $id = DB::val('SELECT id FROM grupos_tributarios WHERE nome = ? LIMIT 1', [$nome]) ?: DB::val('SELECT id FROM grupos_tributarios ORDER BY id LIMIT 1');
                return $id ? (int) $id : null;
            };
            $gProducao = $grupo('Simples Nacional — venda de produção própria');
            $gRevenda = $grupo('Simples Nacional — revenda de mercadorias');
            // [código, nome, unidade, custo, preço, categoria, NCM, fornecedor, ponto de pedido, repor até, peso nas vendas, consumo semanal mín–máx]
            $estocaveis = [
                ['CMP-001', 'Pino extrator nitretado Ø4 × 160 mm', 'UN', '12.80', '26.90', 'Componentes para moldes', '73182400', 1, 60, 200, 9, [0, 0]],
                ['CMP-002', 'Pino extrator nitretado Ø6 × 200 mm', 'UN', '16.90', '34.90', 'Componentes para moldes', '73182400', 1, 50, 160, 8, [0, 0]],
                ['CMP-003', 'Bucha-guia temperada Ø20 mm', 'UN', '38.00', '79.90', 'Componentes para moldes', '73269090', 1, 16, 48, 4, [0, 0]],
                ['CMP-004', 'Coluna-guia temperada Ø20 × 120 mm', 'UN', '46.00', '96.90', 'Componentes para moldes', '73269090', 1, 16, 48, 4, [0, 0]],
                ['CMP-005', 'Mola para molde Ø25 × 64 mm (carga média)', 'UN', '21.00', '44.90', 'Componentes para moldes', '73202090', 1, 24, 72, 5, [0, 0]],
                ['CMP-006', 'Anel de centragem Ø100 mm', 'UN', '64.00', '129.90', 'Componentes para moldes', '73269090', 1, 6, 18, 2, [0, 0]],
                ['CMP-007', 'Bucha de injeção SR 15,5 × 60 mm', 'UN', '92.00', '189.90', 'Componentes para moldes', '73269090', 1, 6, 16, 2, [0, 0]],
                ['CMP-008', 'Engate rápido para refrigeração 1/4"', 'UN', '14.50', '32.90', 'Componentes para moldes', '84818099', 1, 30, 90, 4, [0, 0]],
                ['CMP-009', 'Cilindro hidráulico para gaveta (curso 50 mm)', 'UN', '420.00', '789.00', 'Componentes para moldes', '84122110', 1, 2, 6, 1, [0, 0]],
                ['MAT-001', 'Aço P20 beneficiado — bloco (kg)', 'KG', '27.50', '44.00', 'Aços e matérias-primas', '72249000', 0, 200, 600, 0, [60, 180]],
                ['MAT-002', 'Aço H13 recozido — bloco (kg)', 'KG', '45.00', '72.00', 'Aços e matérias-primas', '72249000', 0, 80, 240, 0, [15, 60]],
                ['MAT-003', 'Aço SAE 1045 — barras e chapas (kg)', 'KG', '9.60', '16.00', 'Aços e matérias-primas', '72149910', 0, 120, 400, 0, [30, 100]],
                ['MAT-004', 'Cobre eletrolítico para eletrodos (kg)', 'KG', '76.00', '120.00', 'Aços e matérias-primas', '74071010', 3, 15, 50, 0, [2, 6]],
                ['MAT-005', 'Grafite para eletroerosão — bloco (kg)', 'KG', '205.00', '320.00', 'Aços e matérias-primas', '38011000', 3, 5, 15, 0, [0, 2]],
                ['FER-001', 'Fresa de topo metal duro Ø10 mm — 4 cortes', 'UN', '162.00', '259.00', 'Ferramentas de corte', '82077010', 2, 6, 18, 0, [0, 3]],
                ['FER-002', 'Fresa toroidal metal duro Ø16 R1 mm', 'UN', '245.00', '389.00', 'Ferramentas de corte', '82077010', 2, 3, 9, 0, [0, 1]],
                ['FER-003', 'Inserto de metal duro APMT 1135', 'UN', '24.50', '39.00', 'Ferramentas de corte', '82090011', 2, 30, 100, 0, [6, 20]],
                ['FER-004', 'Broca de metal duro Ø8,5 mm', 'UN', '136.00', '219.00', 'Ferramentas de corte', '82075011', 2, 3, 9, 0, [0, 1]],
                ['FER-005', 'Macho máquina M8 × 1,25', 'UN', '41.00', '69.00', 'Ferramentas de corte', '82074010', 2, 6, 18, 0, [0, 2]],
            ];
            $produtos = [];
            foreach ($estocaveis as [$codigo, $nome, $un, $custo, $preco, $cat, $ncm, $forn, $ponto, $repor, $peso, $consumo]) {
                $id = DB::insert('produtos', [
                    'tipo' => 'PRODUTO', 'codigo' => $codigo, 'nome' => $nome, 'categoria_id' => $cats[$cat], 'unidade' => $un, 'ncm' => $ncm,
                    'grupo_tributario_id' => $gRevenda, 'preco_venda' => $preco, 'custo_referencia' => $custo, 'margem_alvo_percentual' => '45.0000',
                    'controla_estoque' => 1, 'estoque_minimo' => Dec::qty($ponto * 1000), 'demo' => 1, 'criado_por' => $adminId,
                ]);
                $produtos[] = [
                    'id' => $id, 'codigo' => $codigo, 'custo' => Dec::e4($custo), 'kg' => $un === 'KG', 'forn' => $forn, 'ponto' => $ponto * 1000,
                    'repor' => $repor * 1000, 'peso' => $peso, 'consumo' => $consumo, 'conta' => str_starts_with($codigo, 'FER') ? '3.6' : '3.4',
                ];
            }
            // Promoção vigente para girar o estoque de molas
            DB::exec("UPDATE produtos SET preco_promocional = '39.90', promocao_inicio = ?, promocao_fim = ? WHERE codigo = 'CMP-005' AND demo = 1", [$dia(-5), $dia(10)]);
            $encomenda = [];
            foreach ([
                ['MLD-001', 'Molde de injeção plástica (sob encomenda)', '48000.00', '84807100'],
                ['MLD-002', 'Estampo progressivo (sob encomenda)', '36000.00', '82073000'],
                ['MLD-003', 'Dispositivo de controle dimensional (sob encomenda)', '9800.00', '90318099'],
                ['PEC-001', 'Peça usinada conforme desenho do cliente', '380.00', '84879000'],
            ] as [$codigo, $nome, $preco, $ncm]) {
                $encomenda[$codigo] = DB::insert('produtos', [
                    'tipo' => 'PRODUTO', 'codigo' => $codigo, 'nome' => $nome, 'categoria_id' => $cats['Moldes e ferramentais'], 'unidade' => 'UN', 'ncm' => $ncm,
                    'grupo_tributario_id' => $gProducao, 'preco_venda' => $preco, 'margem_alvo_percentual' => '30.0000', 'controla_estoque' => 0, 'demo' => 1, 'criado_por' => $adminId,
                ]);
            }
            $servicos = [];
            foreach ([
                ['SRV-001', 'Manutenção corretiva de molde', 'UN', '1850.00'],
                ['SRV-002', 'Manutenção preventiva de molde', 'UN', '980.00'],
                ['SRV-003', 'Usinagem CNC (hora-máquina)', 'H', '185.00'],
                ['SRV-004', 'Eletroerosão por penetração (hora)', 'H', '165.00'],
                ['SRV-005', 'Eletroerosão a fio (hora)', 'H', '145.00'],
                ['SRV-006', 'Projeto 3D de molde — CAD (hora)', 'H', '150.00'],
                ['SRV-007', 'Try-out de molde (hora de injetora)', 'H', '240.00'],
            ] as [$codigo, $nome, $un, $preco]) {
                $servicos[$codigo] = DB::insert('produtos', [
                    'tipo' => 'SERVICO', 'codigo' => $codigo, 'nome' => $nome, 'categoria_id' => $cats['Serviços de ferramentaria'], 'unidade' => $un,
                    'preco_venda' => $preco, 'controla_estoque' => 0, 'demo' => 1, 'criado_por' => $adminId,
                ]);
            }

            // Parceiros (sem documentos reais)
            $fornecedores = [];
            foreach ([
                ['Aços Especiais Tupã (exemplo)', 'Diadema', 'SP'], ['Normaflex Componentes para Moldes (exemplo)', 'Joinville', 'SC'],
                ['Corte Preciso Ferramentas (exemplo)', 'Caxias do Sul', 'RS'], ['Eletrocobre Eletrodos e Grafite (exemplo)', 'Guarulhos', 'SP'],
                ['Termotec Tratamento Térmico (exemplo)', 'São Bernardo do Campo', 'SP'], ['Máquinas Ferramenteiras Sul (exemplo)', 'Joinville', 'SC'],
                ['Metrolab Calibração e Ensaios (exemplo)', 'Campinas', 'SP'],
            ] as [$nome, $cid, $uf]) {
                $fornecedores[] = DB::insert('parceiros', ['tipo_pessoa' => 'J', 'nome' => $nome, 'fornecedor' => 1, 'cidade' => $cid, 'uf' => $uf, 'demo' => 1, 'criado_por' => $adminId]);
            }
            $clientes = [];
            foreach ([
                // Endereços e inscrições fictícios (demonstração), no formato que a NF-e exige para o destinatário.
                ['Plastiforma Injetados (exemplo)', 'Joinville', 'SC', '250000.00', 'Indicação', '89219500', 'Rua das Indústrias', '1200', 'Distrito Industrial', '4209102', '254000001'],
                ['Autopeças Vale Norte (exemplo)', 'São Bernardo do Campo', 'SP', '300000.00', 'Feira/evento', '09810000', 'Avenida dos Metalúrgicos', '845', 'Demarchi', '3548708', '635000000001'],
                ['Injeplast Utilidades Domésticas (exemplo)', 'Diadema', 'SP', '150000.00', 'Visita do vendedor', '09950000', 'Rua dos Transformadores', '310', 'Eldorado', '3513801', '286000000002'],
                ['Eletrobrisa Eletrodomésticos (exemplo)', 'Curitiba', 'PR', '300000.00', 'Google', '81460000', 'Rua da Cidade Industrial', '2050', 'Cidade Industrial', '4106902', '9010000003'],
                ['Polimax Embalagens (exemplo)', 'Guarulhos', 'SP', '200000.00', 'Indicação', '07220000', 'Estrada das Embalagens', '77', 'Cumbica', '3518800', '336000000004'],
                ['Estampa Forte Metalúrgica (exemplo)', 'Caxias do Sul', 'RS', '150000.00', 'Feira/evento', '95112000', 'Rua dos Estampadores', '505', 'Distrito Industrial', '4305108', '0290000005'],
                ['Brinquedos Arco-Íris Industrial (exemplo)', 'Americana', 'SP', '80000.00', 'LinkedIn', '13474000', 'Rua dos Brinquedos', '90', 'Jardim Industrial', '3501608', '165000000006'],
                ['Tampas & Fechos Indústria (exemplo)', 'Itu', 'SP', '200000.00', 'Prospecção ativa', '13309000', 'Avenida das Tampas', '1500', 'Distrito Industrial', '3523909', '387000000007'],
            ] as [$nome, $cid, $uf, $limite, $origem, $cep, $logradouro, $numero, $bairro, $ibge, $ie]) {
                $clientes[] = DB::insert('parceiros', [
                    'tipo_pessoa' => 'J', 'nome' => $nome, 'cliente' => 1, 'cidade' => $cid, 'uf' => $uf, 'limite_credito' => $limite,
                    'cep' => $cep, 'logradouro' => $logradouro, 'numero' => $numero, 'bairro' => $bairro, 'codigo_municipio' => $ibge,
                    'ie' => $ie, 'ie_indicador' => 1,
                    'vendedor_id' => $vendedores[1], 'origem' => $origem, 'demo' => 1, 'criado_por' => $adminId,
                ]);
            }

            // Capital de giro dos sócios na implantação
            Titulos::criar([
                'empresa_id' => $empresaId, 'tipo' => 'RECEBER', 'descricao' => 'Aporte de capital dos sócios (saldo de implantação)', 'plano_conta_id' => $pc('11.6'),
                'valor_total' => 35_000_000, 'data_competencia' => $dia($inicio - 3), 'data_vencimento' => $dia($inicio - 3), 'demo' => 1,
                'liquidar' => ['data_pagamento' => $dia($inicio - 3), 'conta_financeira_id' => $banco],
            ], false);

            // Parque de máquinas e instrumentos já existentes na implantação (sem desembolso no período)
            $bens = [];
            foreach ([
                ['DEMO-PAT-001', 'Centro de usinagem CNC vertical — curso 1.020 × 520 mm', 'EQUIPAMENTO', '3.2', 42_000_000, 6_000_000, 120, 12_600_000, 'Usinagem — célula 1'],
                ['DEMO-PAT-002', 'Eletroerosão por penetração CNC — 50 A', 'EQUIPAMENTO', '3.3', 28_000_000, 4_000_000, 120, 8_400_000, 'Eletroerosão'],
                ['DEMO-PAT-003', 'Eletroerosão a fio CNC', 'EQUIPAMENTO', '3.3', 36_000_000, 5_000_000, 120, 6_200_000, 'Eletroerosão'],
                ['DEMO-PAT-004', 'Retífica plana tangencial 600 × 300 mm', 'EQUIPAMENTO', '3.4', 9_500_000, 1_000_000, 120, 3_800_000, 'Retífica'],
                ['DEMO-PAT-005', 'Fresadora ferramenteira com leitor digital', 'EQUIPAMENTO', '3.5', 6_800_000, 800_000, 120, 3_000_000, 'Ferramentaria — bancada'],
                ['DEMO-PAT-006', 'Torno mecânico universal 1.500 mm', 'EQUIPAMENTO', '3.5', 5_400_000, 600_000, 120, 2_400_000, 'Ferramentaria — bancada'],
                ['DEMO-PAT-007', 'Ponte rolante 5 t', 'EQUIPAMENTO', '4', 8_500_000, 1_000_000, 180, 2_000_000, 'Galpão'],
                ['DEMO-PAT-008', 'Estação de trabalho CAD/CAM', 'INFORMATICA', '3.1', 2_200_000, 200_000, 48, 900_000, 'Engenharia'],
                ['DEMO-PAT-009', 'Compressor de ar parafuso 20 HP', 'EQUIPAMENTO', '4', 3_800_000, 400_000, 120, 1_100_000, 'Casa de máquinas'],
                ['DEMO-PAT-010', 'Paquímetro digital 0–150 mm', 'FERRAMENTA', '3.6', 89_000, 0, 60, 30_000, 'Sala de metrologia'],
                ['DEMO-PAT-011', 'Micrômetro externo 0–25 mm', 'FERRAMENTA', '3.6', 125_000, 0, 60, 40_000, 'Sala de metrologia'],
                ['DEMO-PAT-012', 'Relógio comparador 0–10 mm com base magnética', 'FERRAMENTA', '3.6', 98_000, 0, 60, 32_000, 'Sala de metrologia'],
                ['DEMO-PAT-013', 'Jogo de blocos-padrão (47 peças)', 'FERRAMENTA', '3.6', 680_000, 0, 120, 120_000, 'Sala de metrologia'],
                ['DEMO-PAT-014', 'Torquímetro de estalo 40–200 N·m', 'FERRAMENTA', '3.5', 165_000, 0, 60, 50_000, 'Ferramentaria — armário de ferramentas'],
                ['DEMO-PAT-015', 'Kit de polimento pneumático', 'FERRAMENTA', '3.5', 230_000, 0, 36, 90_000, 'Ferramentaria — armário de ferramentas'],
            ] as [$codigo, $nome, $cat, $ccod, $valor, $residual, $vida, $acumulada, $local]) {
                $bens[$codigo] = DB::insert('bens', [
                    'empresa_id' => $empresaId, 'codigo' => $codigo, 'nome' => $nome, 'categoria' => $cat, 'localizacao' => $local, 'centro_custo_id' => $cc($ccod),
                    'data_aquisicao' => $inicioData, 'valor_aquisicao' => Dec::money($valor), 'valor_residual' => Dec::money($residual), 'vida_util_meses' => $vida,
                    'depreciacao_acumulada' => Dec::money($acumulada), 'condicao' => 'BOM', 'demo' => 1, 'criado_por' => $adminId,
                    'observacoes' => 'Bem de demonstração — saldo de implantação: adquirido antes do início do uso do sistema, com a depreciação acumulada informada na implantação.',
                ]);
            }
            // Bens comprados no período (pagos no ato)
            $bem = static function (string $codigo, string $nome, string $cat, string $ccod, int $valor, int $residual, int $vida, int $off, string $conta, int $forn, string $local)
                use ($empresaId, $dia, $cc, $pc, $banco, $adminId): int {
                $data = $dia($off);
                $tid = Titulos::criar([
                    'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => $nome . ' (imobilizado)', 'plano_conta_id' => $pc($conta),
                    'valor_total' => $valor, 'data_competencia' => $data, 'data_vencimento' => $data, 'parceiro_id' => $forn,
                    'rateio' => [['centro_custo_id' => $cc($ccod), 'percentual' => 1_000_000]], 'demo' => 1,
                    'liquidar' => ['data_pagamento' => $data, 'conta_financeira_id' => $banco],
                ], false);
                return DB::insert('bens', [
                    'empresa_id' => $empresaId, 'codigo' => $codigo, 'nome' => $nome, 'categoria' => $cat, 'localizacao' => $local, 'centro_custo_id' => $cc($ccod),
                    'fornecedor_id' => $forn, 'data_aquisicao' => $data, 'valor_aquisicao' => Dec::money($valor), 'valor_residual' => Dec::money($residual),
                    'vida_util_meses' => $vida, 'condicao' => 'NOVO', 'demo' => 1, 'criado_por' => $adminId,
                    'observacoes' => 'Bem de demonstração (pagamento no título #' . $tid . ').',
                ]);
            };

            $comprar = static function (int $forn, string $data, int $off, array $itens, bool $receber = true) use ($fornecedores, $deposito, $dia, $forma, $banco, $hoje): int {
                $compra = ['fornecedor_id' => $fornecedores[$forn], 'deposito_id' => $deposito, 'data_emissao' => $data, 'itens' => $itens, 'demo' => 1,
                    'frete' => mt_rand(0, 2) > 0 ? mt_rand(9000, 38000) : 0, 'observacoes' => 'Compra de demonstração.'];
                $total = Compras::calcular($compra)['total'];
                $n = $total > 1_500_000 ? 3 : ($total > 400_000 ? 2 : 1);
                $compra['condicao_pagamento'] = implode('/', array_map(static fn (int $k): string => (string) (28 * $k), range(1, $n))) . ' dias';
                $compra['parcelas'] = [];
                foreach (Dec::allocate($total, array_fill(0, $n, 1)) as $k => $valor) {
                    $compra['parcelas'][] = ['vencimento' => $dia($off + 28 * ($k + 1)), 'valor' => $valor, 'forma_pagamento_id' => $forma('BOLETO')];
                }
                $cid = Compras::salvar(null, $compra);
                if (!$receber) {
                    return $cid;
                }
                Compras::aprovar($cid);
                Compras::receber($cid, $data);
                foreach (DB::all("SELECT id, data_vencimento FROM lancamentos WHERE origem = 'COMPRA' AND origem_id = ? AND data_vencimento < ?", [$cid, $hoje]) as $t) {
                    Titulos::baixar((int) $t['id'], ['data_pagamento' => (string) $t['data_vencimento'], 'conta_financeira_id' => $banco]);
                }
                return $cid;
            };

            $faturar = static function (int $vid, string $data, int $off, int $parcelas, string $tipoForma) use ($forma): void {
                $total = Dec::cents((string) DB::val('SELECT total FROM vendas WHERE id = ?', [$vid]));
                Vendas::faturar($vid, ['data' => $data, 'parcelas' => [['forma_pagamento_id' => $forma($tipoForma), 'valor' => $total, 'parcelas' => $parcelas]]]);
                if ($off < -2 && mt_rand(1, 100) <= 85) {
                    Vendas::entregar($vid);
                }
            };

            // Reposição de componentes para moldes dos clientes (venda de balcão B2B).
            $vendiveis = array_values(array_filter($produtos, static fn (array $p): bool => $p['peso'] > 0));
            $somaPeso = array_sum(array_column($vendiveis, 'peso'));
            $vendaComponentes = static function (string $data, int $off) use ($vendiveis, $somaPeso, $deposito, $clientes, $vendedores, $faturar): void {
                $itens = [];
                $usados = [];
                $n = mt_rand(1, 4);
                for ($k = 0; $k < $n; $k++) {
                    $alvo = mt_rand(1, $somaPeso);
                    $escolhido = 0;
                    foreach ($vendiveis as $i => $p) {
                        $alvo -= $p['peso'];
                        if ($alvo <= 0) {
                            $escolhido = $i;
                            break;
                        }
                    }
                    if (isset($usados[$escolhido])) {
                        continue;
                    }
                    $usados[$escolhido] = true;
                    $p = $vendiveis[$escolhido];
                    $qtd = (in_array($p['codigo'], ['CMP-001', 'CMP-002', 'CMP-008'], true) ? mt_rand(6, 30) : mt_rand(1, 6)) * 1000;
                    if (Estoque::saldo($p['id'], $deposito)['disponivel'] < $qtd) {
                        continue;
                    }
                    $itens[] = ['produto_id' => $p['id'], 'quantidade' => $qtd];
                }
                if (!$itens) {
                    return;
                }
                $vid = Vendas::salvar(null, ['tipo' => 'PEDIDO', 'cliente_id' => $clientes[mt_rand(0, count($clientes) - 1)], 'vendedor_id' => $vendedores[mt_rand(0, 1)],
                    'deposito_id' => $deposito, 'data_emissao' => $data, 'itens' => $itens, 'demo' => 1]);
                $faturar($vid, $data, $off, 1, mt_rand(1, 100) <= 25 ? 'PIX' : 'BOLETO');
            };

            // Serviços: manutenção de moldes dos clientes e horas de usinagem/eletroerosão/projeto/try-out.
            $refMolde = static fn (): string => 'molde ref. ' . ['TP', 'CX', 'PT', 'GB', 'AL', 'EN'][mt_rand(0, 5)] . '-' . mt_rand(100, 999);
            $vendaServico = static function (string $data, int $off) use ($servicos, $vendiveis, $deposito, $clientes, $vendedores, $faturar, $refMolde): void {
                $itens = [];
                if (mt_rand(1, 100) <= 45) {
                    $corretiva = mt_rand(1, 100) <= 65;
                    $itens[] = ['produto_id' => $servicos[$corretiva ? 'SRV-001' : 'SRV-002'], 'quantidade' => 1000,
                        'preco_unitario' => $corretiva ? mt_rand(12, 68) * 10_000 : mt_rand(8, 22) * 10_000,
                        'descricao' => ($corretiva ? 'Manutenção corretiva — ' : 'Manutenção preventiva — ') . $refMolde()];
                    if (mt_rand(1, 100) <= 60) {
                        $p = $vendiveis[mt_rand(0, 4)];
                        $qtd = mt_rand(2, 10) * 1000;
                        if (Estoque::saldo($p['id'], $deposito)['disponivel'] >= $qtd) {
                            $itens[] = ['produto_id' => $p['id'], 'quantidade' => $qtd];
                        }
                    }
                } else {
                    $codigo = ['SRV-003', 'SRV-003', 'SRV-004', 'SRV-005', 'SRV-006', 'SRV-007'][mt_rand(0, 5)];
                    $itens[] = ['produto_id' => $servicos[$codigo], 'quantidade' => mt_rand(4, 36) * 1000 + (mt_rand(0, 1) ? 500 : 0)];
                }
                $vid = Vendas::salvar(null, ['tipo' => 'PEDIDO', 'cliente_id' => $clientes[mt_rand(0, count($clientes) - 1)], 'vendedor_id' => $vendedores[2],
                    'deposito_id' => $deposito, 'data_emissao' => $data, 'itens' => $itens, 'condicao_pagamento' => 'Boleto 30 dias', 'demo' => 1]);
                $faturar($vid, $data, $off, 1, 'BOLETO');
            };

            // Projetos sob encomenda faturados semana a semana: [produto, cliente, descrição, quantidade, preço unitário, parcelas, tratamento térmico].
            $projetos = [
                ['MLD-001', 4, 'Molde de injeção 2 cavidades — tampa de pote 250 ml', 1000, 5_800_000, 3, 420_000],
                ['PEC-001', 0, 'Lote de peças usinadas — postiços de molde', 32_000, 42_000, 1, 0],
                ['MLD-002', 5, 'Estampo progressivo — terminal elétrico', 1000, 4_400_000, 3, 310_000],
                ['MLD-001', 7, 'Molde de injeção 4 cavidades — tampa flip-top 28 mm', 1000, 6_200_000, 3, 470_000],
                ['MLD-003', 1, 'Dispositivo de controle dimensional — suporte de farol', 1000, 1_280_000, 2, 0],
                ['MLD-001', 0, 'Molde de injeção 4 cavidades — engrenagem técnica em POM', 1000, 6_400_000, 3, 440_000],
                ['PEC-001', 2, 'Lote de peças usinadas — eletrodos de cobre', 40_000, 29_000, 1, 0],
                ['MLD-002', 1, 'Estampo progressivo — abraçadeira de 2 furos', 1000, 3_900_000, 3, 280_000],
                ['MLD-001', 2, 'Molde de injeção 2 cavidades — puxador de gaveta', 1000, 4_900_000, 3, 350_000],
                ['MLD-001', 1, 'Molde de injeção 8 cavidades — conector automotivo 12 vias', 1000, 7_800_000, 3, 590_000],
                ['MLD-001', 3, 'Molde de injeção 1 cavidade — tampa traseira de liquidificador', 1000, 7_200_000, 3, 480_000],
                ['MLD-003', 5, 'Dispositivo de controle dimensional — grade frontal', 1000, 1_650_000, 2, 0],
                ['PEC-001', 3, 'Lote de peças usinadas — placas extratoras', 24_000, 61_000, 1, 0],
                ['MLD-001', 4, 'Molde de injeção 1 cavidade — caixa organizadora 20 L', 1000, 6_800_000, 3, 520_000],
            ];
            $novoProjeto = static function (int $k) use ($projetos, $clientes): array {
                $p = $projetos[$k % count($projetos)];
                $p[1] = $clientes[$p[1]];
                return $p;
            };

            // Consumo semanal de aço, eletrodos e ferramentas de corte na produção (custo pelo custo médio).
            $consumir = static function (string $data) use ($produtos, $deposito, $empresaId, $pc, $rateio): void {
                $porConta = ['3.4' => 0, '3.6' => 0];
                foreach ($produtos as $p) {
                    [$min, $max] = $p['consumo'];
                    if ($max <= 0) {
                        continue;
                    }
                    $qtd = mt_rand($min, $max) * 1000 + ($p['kg'] ? mt_rand(0, 999) : 0);
                    $qtd = min($qtd, Estoque::saldo($p['id'], $deposito)['quantidade']);
                    if (!$p['kg']) {
                        $qtd = intdiv($qtd, 1000) * 1000;
                    }
                    if ($qtd <= 0) {
                        continue;
                    }
                    $mov = Estoque::movimentar($p['id'], $deposito, -$qtd, 'SAIDA', null, 'CONSUMO', null, 'Requisição semanal', 'Consumo na produção (demonstração)', $data . ' 17:30:00');
                    if ($mov) {
                        $porConta[$p['conta']] += $mov['custo_total'];
                    }
                }
                foreach ($porConta as $conta => $valor) {
                    if ($valor <= 0) {
                        continue;
                    }
                    Titulos::criar([
                        'empresa_id' => $empresaId, 'tipo' => 'PROVISAO', 'natureza' => 'D', 'plano_conta_id' => $pc($conta), 'valor_total' => $valor,
                        'descricao' => ($conta === '3.4' ? 'Matéria-prima aplicada na produção' : 'Ferramentas de corte consumidas') . ' — semana de ' . date('d/m', (int) strtotime($data)),
                        'data_competencia' => $data, 'origem' => 'ESTOQUE', 'demo' => 1,
                        'rateio' => $rateio($conta === '3.4' ? [['3.2', 550_000], ['3.3', 250_000], ['3.5', 200_000]] : [['3.2', 800_000], ['3.5', 200_000]]),
                    ], false);
                }
            };

            // Linha do tempo em ordem cronológica.
            $eventos = [[$inicio, 0, 'reposicao', []]];
            $proximoProjeto = $inicio + 4;
            $k = 0;
            for ($o = $inicio; $o <= 0; $o++) {
                $dow = (int) date('N', (int) strtotime($dia($o)));
                if ($dow >= 6) {
                    continue;
                }
                if ($dow === 1 && $o > $inicio) {
                    $eventos[] = [$o, 0, 'reposicao', []];
                }
                if (mt_rand(1, 100) <= 70) {
                    $eventos[] = [$o, 2, 'componentes', []];
                }
                if (mt_rand(1, 100) <= 45) {
                    $eventos[] = [$o, 2, 'servico', []];
                }
                if ($o >= $proximoProjeto) {
                    $projeto = $novoProjeto($k++);
                    if ($projeto[6] > 0 && $o - 3 >= $inicio) {
                        $eventos[] = [$o - 3, 1, 'terceiro', [$projeto[2], $projeto[6]]];
                    }
                    $eventos[] = [$o, 2, 'projeto', $projeto];
                    $proximoProjeto = $o + 7;
                }
                if ($dow === 5) {
                    $eventos[] = [$o, 3, 'consumo', []];
                    $eventos[] = [$o, 4, 'deposito', []];
                }
            }
            $eventos[] = [$inicio + 18, 1, 'bem', ['DEMO-PAT-016', 'Centro de usinagem CNC vertical compacto com 4º eixo', 'EQUIPAMENTO', '3.2', 31_000_000, 4_000_000, 120, '9.1', 5, 'Usinagem — célula 2']];
            $eventos[] = [$inicio + 18, 1, 'financiamento', [24_800_000, 48]];
            $eventos[] = [$inicio + 45, 1, 'bem', ['DEMO-PAT-017', 'Rugosímetro portátil', 'FERRAMENTA', '3.6', 840_000, 0, 60, '9.1', 6, 'Sala de metrologia']];
            usort($eventos, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            foreach ($eventos as [$off, , $tipo, $x]) {
                $data = $dia($off);
                if ($tipo === 'reposicao') {
                    // Ponto de pedido: o que caiu abaixo do ponto é reposto até o nível alvo.
                    foreach ([0, 1, 2, 3] as $forn) {
                        if ($forn === 2 && $off > -18) {
                            continue; // a última compra de ferramentas de corte está aprovada e aguardando entrega
                        }
                        $itens = [];
                        foreach ($produtos as $p) {
                            if ($p['forn'] !== $forn) {
                                continue;
                            }
                            $saldo = Estoque::saldo($p['id'], $deposito)['quantidade'];
                            if ($saldo > $p['ponto']) {
                                continue;
                            }
                            $qtd = $p['repor'] - $saldo;
                            $qtd = $p['kg'] ? $qtd : intdiv($qtd + 999, 1000) * 1000;
                            $itens[] = ['produto_id' => $p['id'], 'quantidade' => $qtd, 'custo_unitario' => $p['custo'] + Dec::percentOf($p['custo'], mt_rand(-40000, 60000))];
                        }
                        if ($itens) {
                            $comprar($forn, $data, $off, $itens);
                        }
                    }
                } elseif ($tipo === 'componentes') {
                    $vendaComponentes($data, $off);
                } elseif ($tipo === 'servico') {
                    $vendaServico($data, $off);
                } elseif ($tipo === 'projeto') {
                    [$codigo, $cliente, $descricao, $qtd, $preco, $parcelas] = $x;
                    $vid = Vendas::salvar(null, [
                        'tipo' => 'PEDIDO', 'cliente_id' => $cliente, 'vendedor_id' => $vendedores[mt_rand(1, 100) <= 80 ? 1 : 0], 'deposito_id' => $deposito,
                        'data_emissao' => $data, 'condicao_pagamento' => $parcelas > 1 ? sprintf('%dx boleto (30 em 30 dias)', $parcelas) : 'Boleto 30 dias',
                        'itens' => [['produto_id' => $encomenda[$codigo], 'quantidade' => $qtd, 'preco_unitario' => $preco, 'descricao' => $descricao]],
                        'observacoes' => 'Projeto de demonstração.', 'demo' => 1,
                    ]);
                    $faturar($vid, $data, $off, $parcelas, 'BOLETO');
                } elseif ($tipo === 'terceiro') {
                    [$descricao, $valor] = $x;
                    $venc = $dia($off + 28);
                    $tid = Titulos::criar([
                        'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => 'Tratamento térmico (têmpera, revenimento e nitretação) — ' . $descricao,
                        'plano_conta_id' => $pc('3.5'), 'valor_total' => $valor, 'data_competencia' => $data, 'data_vencimento' => $venc, 'parceiro_id' => $fornecedores[4],
                        'rateio' => $rateio([['3.2', 1_000_000]]), 'demo' => 1,
                    ], false);
                    if ($venc <= $hoje) {
                        Titulos::baixar($tid, ['data_pagamento' => $venc, 'conta_financeira_id' => $banco]);
                    }
                } elseif ($tipo === 'consumo') {
                    $consumir($data);
                } elseif ($tipo === 'deposito') {
                    $saldo = Titulos::saldoConta($caixa, $data);
                    if ($saldo > 50_000) {
                        Titulos::transferir(['conta_origem_id' => $caixa, 'conta_destino_id' => $banco, 'valor' => $saldo - 20_000, 'data' => $data,
                            'descricao' => 'Depósito do dinheiro do caixa no banco', 'demo' => 1]);
                    }
                } elseif ($tipo === 'bem') {
                    [$codigo, $nome, $cat, $ccod, $valor, $residual, $vida, $conta, $forn, $local] = $x;
                    $bens[$codigo] = $bem($codigo, $nome, $cat, $ccod, $valor, $residual, $vida, $off, $conta, $fornecedores[$forn], $local);
                } elseif ($tipo === 'financiamento') {
                    // 80% do centro de usinagem financiados: liberação no ato, amortização + juros (0,95% a.m.) todo dia 15.
                    [$valor, $parcelas] = $x;
                    Titulos::criar([
                        'empresa_id' => $empresaId, 'tipo' => 'RECEBER', 'descricao' => 'Financiamento do centro de usinagem — liberação do banco (80%)',
                        'plano_conta_id' => $pc('11.5'), 'valor_total' => $valor, 'data_competencia' => $data, 'data_vencimento' => $data, 'demo' => 1,
                        'liquidar' => ['data_pagamento' => $data, 'conta_financeira_id' => $banco],
                    ], false);
                    $saldoDevedor = $valor;
                    $amortizacao = intdiv($valor, $parcelas);
                    $mesBase = date('Y-m-01', (int) strtotime($data));
                    for ($m = 1; $m <= $parcelas; $m++) {
                        $venc = Recorrencias::vencimento(date('Y-m-01', (int) strtotime("$mesBase +$m months")), 15);
                        if ($venc > $dia(62)) {
                            break;
                        }
                        $juros = Dec::percentOf($saldoDevedor, 9_500);
                        foreach ([['11.5', $amortizacao, 'amortização', []], ['7.2.4', $juros, 'juros', $rateio([['1', 1_000_000]])]] as [$conta, $v, $rotulo, $rat]) {
                            $tid = Titulos::criar([
                                'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => sprintf('Financiamento do centro de usinagem — parcela %d/%d (%s)', $m, $parcelas, $rotulo),
                                'plano_conta_id' => $pc($conta), 'valor_total' => $v, 'data_competencia' => $venc, 'data_vencimento' => $venc, 'rateio' => $rat, 'demo' => 1,
                            ], false);
                            if ($venc <= $hoje) {
                                Titulos::baixar($tid, ['data_pagamento' => $venc, 'conta_financeira_id' => $banco]);
                            }
                        }
                        $saldoDevedor -= $amortizacao;
                    }
                }
            }

            // Compras em andamento: aço para um projeto novo aguardando aprovação e ferramentas de corte aprovadas aguardando entrega.
            $porCodigo = array_column($produtos, null, 'codigo');
            $cid = $comprar(0, $dia(-1), -1, [
                ['produto_id' => $porCodigo['MAT-001']['id'], 'quantidade' => 480_000, 'custo_unitario' => $porCodigo['MAT-001']['custo']],
                ['produto_id' => $porCodigo['MAT-002']['id'], 'quantidade' => 160_000, 'custo_unitario' => $porCodigo['MAT-002']['custo']],
            ], false);
            Compras::enviarAprovacao($cid);
            $corte = array_values(array_filter($produtos, static fn (array $p): bool => $p['forn'] === 2));
            $cid = $comprar(2, $dia(-3), -3, array_map(static fn (array $p): array => ['produto_id' => $p['id'], 'quantidade' => $p['repor'], 'custo_unitario' => $p['custo']], $corte), false);
            Compras::aprovar($cid);

            // Uma venda cancelada: pedido de componentes em duplicidade, estoque, receita e recebimento estornados.
            $cancelar = DB::val("SELECT v.id FROM vendas v WHERE v.demo = 1 AND v.status IN ('FATURADO','ENTREGUE') AND v.cliente_id IS NOT NULL AND v.data_emissao <= ?
                                 AND NOT EXISTS (SELECT 1 FROM vendas_parcelas vp JOIN formas_pagamento f ON f.id = vp.forma_pagamento_id WHERE vp.venda_id = v.id AND f.tipo NOT IN ('PIX','DINHEIRO'))
                                 ORDER BY v.data_emissao DESC, v.id DESC LIMIT 1", [$dia(-6)]);
            if ($cancelar) {
                Vendas::cancelar((int) $cancelar, 'Pedido de componentes lançado em duplicidade; o valor foi devolvido ao cliente (demonstração).');
            }

            // Despesas fixas dos últimos meses (pagas no vencimento) e do mês corrente/seguinte (em aberto).
            $folha = self::RATEIO_FOLHA;
            $fixas = [
                ['5.2.1', 'Aluguel do galpão', 1_200_000, 5, [['1', 300_000], ['3.2', 400_000], ['3.5', 300_000]]],
                ['5.2.2', 'Energia elétrica', 1_150_000, 12, [['3.2', 450_000], ['3.3', 350_000], ['4', 200_000]]],
                ['5.2.3', 'Água e esgoto', 90_000, 12, [['1', 1_000_000]]],
                ['5.3.1', 'Internet e telefonia', 48_000, 15, [['1', 1_000_000]]],
                ['5.3.2', 'Licenças de software (ERP e CAD/CAM)', 390_000, 10, [['3.1', 750_000], ['1', 250_000]]],
                ['5.3.3', 'Honorários contábeis', 220_000, 10, [['1', 1_000_000]]],
                ['5.1.1', 'Folha de pagamento', 5_200_000, 5, $folha],
                ['5.1.2', 'Encargos sociais (INSS/FGTS)', 1_400_000, 20, $folha],
                ['5.1.4', 'Vale-transporte, vale-refeição e plano de saúde', 800_000, 5, $folha],
                ['5.1.3', 'Pró-labore dos sócios', 1_200_000, 5, [['1', 1_000_000]]],
                ['5.4.1', 'Marketing e presença digital', 250_000, 25, [['2.1', 1_000_000]]],
            ];
            for ($m = -2; $m <= 0; $m++) {
                $comp = date('Y-m-01', (int) strtotime(date('Y-m-01') . " $m months"));
                foreach ($fixas as [$conta, $desc, $valor, $diaVenc, $partes]) {
                    $v = $valor;
                    if ($conta === '5.2.2') {
                        $v = $valor + Dec::percentOf($valor, mt_rand(-80000, 120000));
                    }
                    if ($conta === '5.4.1' && $m === -1) {
                        $v = 680_000; // estande em feira do setor: estoura o orçamento de marketing
                        $desc = 'Estande em feira do setor e marketing';
                    }
                    $pagaNoMesSeguinte = in_array($conta, ['5.1.1', '5.1.2', '5.1.3'], true);
                    $venc = $pagaNoMesSeguinte ? Recorrencias::vencimento(date('Y-m-01', (int) strtotime($comp . ' +1 month')), $diaVenc) : Recorrencias::vencimento($comp, $diaVenc);
                    $tid = Titulos::criar([
                        'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => $desc . ' — ' . date('m/Y', (int) strtotime($comp)),
                        'plano_conta_id' => $pc($conta), 'valor_total' => $v, 'data_competencia' => $comp, 'data_vencimento' => $venc,
                        'rateio' => $rateio($partes), 'demo' => 1,
                    ], false);
                    if ($venc <= $hoje && !($conta === '5.3.1' && $m === 0)) {
                        $atraso = ($conta === '5.2.2' && $m === -1) ? 3 : 0;
                        Titulos::baixar($tid, [
                            'data_pagamento' => date('Y-m-d', min(strtotime($hoje), (int) strtotime("$venc +$atraso days"))), 'conta_financeira_id' => $banco,
                            'juros' => $atraso ? 1_150 : 0, 'multa' => $atraso ? Dec::percentOf($v, 20000) : 0,
                        ]);
                    }
                }
                // DAS (impostos provisionados nas vendas) e comissões do mês anterior.
                $ant = date('Y-m-01', (int) strtotime($comp . ' -1 month'));
                $fimAnt = date('Y-m-t', (int) strtotime($ant));
                foreach ([['impostos_vendas', 'impostos_recolher', 'DAS — Simples Nacional', 20], ['comissoes', 'comissoes_pagar', 'Comissões de vendas', 10]] as [$papel, $passivo, $desc, $diaVenc]) {
                    $valor = Dec::cents((string) DB::val(
                        "SELECT COALESCE(SUM(CASE WHEN natureza = 'D' THEN 1 ELSE -1 END * sinal * valor_total), 0) FROM lancamentos
                         WHERE empresa_id = ? AND plano_conta_id = ? AND status <> 'CANCELADO' AND data_competencia BETWEEN ? AND ?",
                        [$empresaId, PlanoContas::papel($papel, $empresaId), $ant, $fimAnt]
                    ));
                    if ($valor <= 0) {
                        continue;
                    }
                    $venc = Recorrencias::vencimento($comp, $diaVenc);
                    $tid = Titulos::criar([
                        'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => $desc . ' — competência ' . date('m/Y', (int) strtotime($ant)),
                        'plano_conta_id' => PlanoContas::papel($passivo, $empresaId), 'valor_total' => $valor, 'data_competencia' => min($venc, $hoje),
                        'data_vencimento' => $venc, 'demo' => 1,
                    ], false);
                    if ($venc <= $hoje) {
                        Titulos::baixar($tid, ['data_pagamento' => $venc, 'conta_financeira_id' => $banco]);
                    }
                }
            }
            // Calibração anual dos instrumentos de medição (laboratório acreditado).
            $calib = $dia($inicio + 33);
            $tid = Titulos::criar([
                'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => 'Calibração anual de instrumentos de medição (paquímetros, micrômetros, relógios e blocos-padrão)',
                'plano_conta_id' => $pc('5.3.6'), 'valor_total' => 185_000, 'data_competencia' => $calib, 'data_vencimento' => $dia($inicio + 47),
                'parceiro_id' => $fornecedores[6], 'rateio' => $rateio([['3.6', 1_000_000]]), 'demo' => 1,
            ], false);
            Titulos::baixar($tid, ['data_pagamento' => $dia($inicio + 47), 'conta_financeira_id' => $banco]);

            // Recebimentos: cartão em D+30 com taxa; boletos vencidos, a maioria paga e alguns em atraso.
            foreach (DB::all(
                "SELECT l.id, l.data_vencimento, l.valor_total, l.forma_pagamento_id, f.tipo AS forma_tipo FROM lancamentos l JOIN formas_pagamento f ON f.id = l.forma_pagamento_id
                 WHERE l.empresa_id = ? AND l.tipo = 'RECEBER' AND l.origem = 'VENDA' AND l.status = 'ABERTO' AND l.data_vencimento <= ? ORDER BY l.data_vencimento, l.id",
                [$empresaId, $hoje]
            ) as $i => $t) {
                $valor = Dec::cents((string) $t['valor_total']);
                if (in_array($t['forma_tipo'], ['CARTAO_CREDITO', 'CARTAO_DEBITO'], true)) {
                    Titulos::baixar((int) $t['id'], ['data_pagamento' => (string) $t['data_vencimento'], 'conta_financeira_id' => $banco, 'taxa' => Titulos::taxaSugerida((int) $t['forma_pagamento_id'], $valor)]);
                } elseif ($i % 7 !== 0) {
                    $atraso = $i % 4 === 0 ? 4 : 0;
                    $data = date('Y-m-d', min(strtotime($hoje), (int) strtotime($t['data_vencimento'] . " +$atraso days")));
                    Titulos::baixar((int) $t['id'], [
                        'data_pagamento' => $data, 'conta_financeira_id' => $banco, 'taxa' => Titulos::taxaSugerida((int) $t['forma_pagamento_id'], $valor),
                        'juros' => $atraso ? Dec::percentOf($valor, 1300) : 0, 'multa' => $atraso ? Dec::percentOf($valor, 20000) : 0,
                    ]);
                }
            }

            // Propostas técnicas: em aberto, aprovadas (aguardando produção) e perdidas.
            foreach ([
                [7, 'MLD-001', 'Molde de injeção 4 cavidades — tampa flip-top 28 mm', 12_800_000, null],
                [4, 'MLD-001', 'Molde de injeção 8 cavidades — pote 250 ml', 14_200_000, null],
                [3, 'MLD-001', 'Molde família 2+2 cavidades — gabinete de liquidificador', 18_500_000, null],
                [1, 'MLD-003', 'Dispositivo de controle dimensional — painel de porta', 1_850_000, null],
                [6, 'SRV-001', 'Alteração de engenharia — molde de boneco articulado', 1_480_000, null],
                [5, 'MLD-002', 'Estampo progressivo — terminal elétrico', 6_400_000, 'aprovar'],
                [0, 'MLD-001', 'Molde de injeção 2 cavidades — carcaça de filtro', 9_600_000, 'aprovar'],
                [2, 'MLD-001', 'Molde de injeção 1 cavidade — balde 12 L', 11_200_000, 'Prazo de entrega maior que o do concorrente'],
                [1, 'MLD-002', 'Estampo progressivo — reforço de longarina', 8_900_000, 'Cliente adiou o projeto para o próximo ano'],
            ] as [$cli, $codigo, $descricao, $valor, $desfecho]) {
                $emissao = $dia(-mt_rand(0, 20));
                $vid = Vendas::salvar(null, [
                    'tipo' => 'ORCAMENTO', 'cliente_id' => $clientes[$cli], 'vendedor_id' => $vendedores[$codigo === 'SRV-001' ? 2 : 1], 'data_emissao' => $emissao,
                    'validade' => date('Y-m-d', (int) strtotime("$emissao +30 days")), 'previsao_entrega' => $dia(mt_rand(45, 90)),
                    'condicao_pagamento' => '40% no pedido, 30% no try-out e 30% na entrega',
                    'itens' => [['produto_id' => $encomenda[$codigo] ?? $servicos[$codigo], 'quantidade' => 1000, 'preco_unitario' => $valor, 'descricao' => $descricao]],
                    'observacoes' => 'Inclui projeto 3D, try-out com 50 peças e relatório dimensional. Proposta de demonstração.', 'demo' => 1,
                ]);
                if ($desfecho === 'aprovar') {
                    Vendas::aprovar($vid);
                } elseif ($desfecho !== null) {
                    Vendas::perder($vid, $desfecho);
                }
            }

            // Orçamento empresarial do ano (vigente) e metas de vendas.
            $ano = (int) date('Y');
            $versao = DB::insert('orcamentos_versoes', ['empresa_id' => $raiz, 'ano' => $ano, 'nome' => 'Orçamento ' . $ano . ' (demonstração)', 'status' => 'RASCUNHO', 'criado_por' => $adminId]);
            $orc = [
                ['1.1', '2.1', 15_500_000], ['1.2', '2.2', 3_200_000],
                ['3.4', '3.2', 1_650_000], ['3.4', '3.3', 750_000], ['3.4', '3.5', 600_000],
                ['3.5', '3.2', 1_200_000], ['3.6', '3.2', 480_000], ['3.6', '3.5', 120_000],
                ['4.1', '2.1', 310_000], ['4.1', '2.2', 96_000],
                ['5.2.1', '1', 360_000], ['5.2.1', '3.2', 480_000], ['5.2.1', '3.5', 360_000],
                ['5.2.2', '3.2', 520_000], ['5.2.2', '3.3', 400_000], ['5.2.2', '4', 230_000],
                ['5.2.3', '1', 100_000], ['5.3.1', '1', 50_000], ['5.3.2', '3.1', 292_500], ['5.3.2', '1', 97_500], ['5.3.3', '1', 220_000],
                ['5.1.3', '1', 1_200_000], ['5.4.1', '2.1', 250_000], ['5.3.5', '4', 150_000],
            ];
            foreach ([['5.1.1', 5_200_000], ['5.1.2', 1_400_000], ['5.1.4', 800_000]] as [$conta, $total]) {
                foreach (Dec::allocate($total, array_column($folha, 1)) as $i => $parte) {
                    $orc[] = [$conta, $folha[$i][0], $parte];
                }
            }
            $valores = [];
            $mesInicial = (int) date('Y', (int) strtotime($inicioData)) === $ano ? (int) date('n', (int) strtotime($inicioData)) : 1;
            foreach ($orc as [$conta, $ccod, $valor]) {
                for ($m = $mesInicial; $m <= 12; $m++) {
                    $valores[$pc($conta)][$cc($ccod)][$m] = $valor;
                }
            }
            Orcamento::salvarValores($versao, $valores);
            Orcamento::aprovarVersao($versao);
            for ($m = -2; $m <= 1; $m++) {
                $t = (int) strtotime(date('Y-m-01') . " $m months");
                DB::exec('INSERT IGNORE INTO metas_vendas (empresa_id, vendedor_id, ano, mes, valor_meta, demo) VALUES (?, NULL, ?, ?, ?, 1)', [$empresaId, (int) date('Y', $t), (int) date('n', $t), '200000.00']);
                foreach ([[1, '150000.00'], [2, '40000.00']] as [$vi, $meta]) {
                    DB::exec('INSERT IGNORE INTO metas_vendas (empresa_id, vendedor_id, ano, mes, valor_meta, demo) VALUES (?, ?, ?, ?, ?, 1)', [$empresaId, $vendedores[$vi], (int) date('Y', $t), (int) date('n', $t), $meta]);
                }
            }

            // Funil do CRM (pedidos de cotação de moldes e serviços)
            $etapas = array_map('intval', DB::col('SELECT id FROM crm_etapas ORDER BY ordem'));
            $oportunidades = [];
            foreach ([
                ['Molde 4 cavidades — tampa flip-top 28 mm', 7, 2, 12_800_000, 'Prospecção ativa'],
                ['Estampo progressivo — suporte de para-choque', 1, 3, 9_600_000, 'Cliente da carteira'],
                ['Molde família — gabinete de liquidificador', 3, 1, 18_500_000, 'Indicação'],
                ['Contrato anual de manutenção preventiva de moldes', 0, 3, 7_200_000, 'Cliente da carteira'],
                ['Dispositivo de controle — painel de porta', 1, 0, 1_850_000, 'Feira/evento'],
                ['Molde 8 cavidades — pote 250 ml', 4, 2, 14_200_000, 'Indicação'],
                ['Alteração de engenharia — molde de brinquedo', 6, 1, 1_480_000, 'LinkedIn'],
            ] as $i => [$titulo, $cli, $etapa, $valor, $origem]) {
                $oportunidades[] = DB::insert('oportunidades', [
                    'empresa_id' => $empresaId, 'titulo' => $titulo, 'parceiro_id' => $clientes[$cli], 'responsavel_id' => $vendedores[$i === 3 ? 2 : 1],
                    'etapa_id' => $etapas[min($etapa, count($etapas) - 1)], 'valor_estimado' => Dec::money($valor),
                    'previsao_fechamento' => $dia(mt_rand(7, 60)), 'origem' => $origem, 'ordem' => $i, 'demo' => 1, 'criado_por' => $adminId,
                ]);
            }
            foreach ([
                [2, 'VISITA', 'Visita técnica: conhecer a injetora e o produto final', 2, false],
                [0, 'EMAIL', 'Enviar proposta revisada com aço H13 nas cavidades', 1, false],
                [1, 'REUNIAO', 'Reunião de negociação com compras e engenharia', 3, false],
                [5, 'LIGACAO', 'Confirmar volume anual e material (PP) para dimensionar o molde', -2, true],
                [3, 'TAREFA', 'Levantar histórico de manutenções dos moldes do cliente', -1, true],
            ] as [$oi, $tipo, $titulo, $off, $feita]) {
                DB::insert('atividades', [
                    'empresa_id' => $empresaId, 'oportunidade_id' => $oportunidades[$oi], 'parceiro_id' => DB::val('SELECT parceiro_id FROM oportunidades WHERE id = ?', [$oportunidades[$oi]]),
                    'tipo' => $tipo, 'titulo' => $titulo, 'vencimento' => $dia($off) . ' 10:00:00', 'concluida_em' => $feita ? $dia($off) . ' 16:00:00' : null,
                    'responsavel_id' => $vendedores[1], 'criado_por' => $adminId,
                ]);
            }

            // Controle de ferramentas: instrumentos emprestados à equipe e manutenção das máquinas.
            foreach ([
                ['DEMO-PAT-010', 0, -2, 5, null, 'Ajuste do molde ref. TP-412 na bancada'],
                ['DEMO-PAT-012', 2, -6, -1, null, 'Centragem de postiços na usinagem'],
                ['DEMO-PAT-015', 1, -4, 3, null, 'Polimento das cavidades do molde ref. PT-208'],
                ['DEMO-PAT-011', 7, -12, -9, -9, 'Inspeção dimensional do try-out'],
                ['DEMO-PAT-014', 1, -20, -18, -17, 'Montagem do molde ref. CX-155'],
            ] as [$codigo, $ci, $retirada, $previsao, $devolucao, $obs]) {
                DB::insert('emprestimos', [
                    'bem_id' => $bens[$codigo], 'colaborador_id' => $colaboradores[$ci], 'retirada_em' => $dia($retirada) . ' 07:40:00',
                    'previsao_devolucao' => $dia($previsao) . ' 17:00:00', 'devolvido_em' => $devolucao !== null ? $dia($devolucao) . ' 16:30:00' : null,
                    'condicao_retirada' => 'BOM', 'condicao_devolucao' => $devolucao !== null ? 'BOM' : null, 'observacao' => $obs,
                    'criado_por' => $adminId, 'recebido_por' => $devolucao !== null ? $adminId : null,
                ]);
                if ($devolucao === null) {
                    DB::exec("UPDATE bens SET status = 'EMPRESTADO' WHERE id = ?", [$bens[$codigo]]);
                }
            }
            $manutencao = static function (string $codigo, string $tipo, string $descricao, int $inicioOff, ?int $fimOff, int $custo, ?int $proxima, int $forn)
                use ($bens, $empresaId, $dia, $pc, $cc, $banco, $hoje, $adminId): void {
                $lanc = null;
                if ($fimOff !== null && $custo > 0) {
                    $ccBem = (int) DB::val('SELECT centro_custo_id FROM bens WHERE id = ?', [$bens[$codigo]]);
                    $venc = $dia($fimOff + 14);
                    $lanc = Titulos::criar([
                        'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => 'Manutenção ' . mb_strtolower($tipo) . ' — ' . $descricao, 'plano_conta_id' => $pc('5.3.5'),
                        'valor_total' => $custo, 'data_competencia' => $dia($fimOff), 'data_vencimento' => $venc, 'parceiro_id' => $forn,
                        'rateio' => [['centro_custo_id' => $ccBem ?: $cc('4'), 'percentual' => 1_000_000]], 'demo' => 1,
                    ], false);
                    if ($venc <= $hoje) {
                        Titulos::baixar($lanc, ['data_pagamento' => $venc, 'conta_financeira_id' => $banco]);
                    }
                }
                DB::insert('manutencoes', [
                    'bem_id' => $bens[$codigo], 'tipo' => $tipo, 'descricao' => $descricao, 'fornecedor_id' => $forn, 'data_inicio' => $dia($inicioOff),
                    'data_fim' => $fimOff !== null ? $dia($fimOff) : null, 'custo' => Dec::money($custo), 'lancamento_id' => $lanc,
                    'proxima_preventiva' => $proxima !== null ? $dia($proxima) : null, 'status' => $fimOff !== null ? 'CONCLUIDA' : 'ABERTA', 'criado_por' => $adminId,
                ]);
                if ($fimOff === null) {
                    DB::exec("UPDATE bens SET status = 'EM_MANUTENCAO' WHERE id = ?", [$bens[$codigo]]);
                }
            };
            $manutencao('DEMO-PAT-001', 'PREVENTIVA', 'Troca de óleo do cabeçote, lubrificação dos fusos e verificação de folgas', -42, -41, 185_000, 48, $fornecedores[5]);
            $manutencao('DEMO-PAT-009', 'PREVENTIVA', 'Troca de filtros e separador ar/óleo do compressor', -75, -75, 98_000, -5, $fornecedores[5]);
            $manutencao('DEMO-PAT-002', 'CORRETIVA', 'Substituição da bomba do dielétrico', -30, -28, 264_000, null, $fornecedores[5]);
            $manutencao('DEMO-PAT-003', 'CORRETIVA', 'Troca do conjunto de guias diamantadas e ajuste de tensão do fio', -1, null, 0, null, $fornecedores[5]);

            // Depreciação dos meses já encerrados
            Patrimonio::depreciarPendentes();
            // Ordens de produção, recursos, apontamentos e requisições coerentes com os pedidos acima
            \Erp\Domain\Producao\Demonstracao::gerar();
            Audit::record('empresas_unidades', $empresaId, 'DADOS_DEMONSTRACAO', null, ['carregados' => true, 'segmento' => 'ferramentaria'], 'Dados fictícios de demonstração (ferramentaria) carregados na instalação', $empresaId);
        });
    }

    /**
     * Remove os dados de demonstração (antes de começar a usar de verdade). Só é permitido
     * enquanto nenhum período foi fechado e quando nenhum registro real depende deles.
     * @return array<string,int> quantidades removidas
     */
    public static function removerDemonstracao(string $motivo): array
    {
        if (!Auth::isAdmin()) {
            throw new HttpException(403, 'Somente administradores podem remover os dados de demonstração.');
        }
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10) {
            throw ValidationException::one('motivo', 'Informe a justificativa (mínimo de 10 caracteres).');
        }
        return DB::tx(static function () use ($motivo): array {
            if (DB::val('SELECT 1 FROM empresas_unidades WHERE fechado_ate IS NOT NULL LIMIT 1')) {
                throw ValidationException::one('demo', 'Já existe período fechado; os dados de demonstração não podem mais ser removidos.');
            }
            // A produção devolve o estoque consumido e solta os vínculos antes de apagar pedidos e títulos.
            $producao = \Erp\Domain\Producao\Demonstracao::remover();
            $sel = static function (string $sql, array $ids = [null]): array {
                $out = [];
                foreach (array_chunk($ids, 800) as $chunk) {
                    $out = array_merge($out, DB::col(str_contains($sql, '%s') ? sprintf($sql, DB::in($chunk)) : $sql, str_contains($sql, '%s') ? $chunk : []));
                }
                return array_values(array_unique(array_map('intval', $out)));
            };
            $run = static function (string $sql, array $ids): void {
                foreach (array_chunk($ids, 800) as $chunk) {
                    DB::exec(sprintf($sql, DB::in($chunk)), $chunk);
                }
            };
            $conta = static fn (string $sql, array $ids): int => $ids ? array_sum(array_map(
                static fn (array $c): int => (int) DB::val(sprintf($sql, DB::in($c)), $c), array_chunk($ids, 800)
            )) : 0;

            $vendas = $sel('SELECT id FROM vendas WHERE demo = 1');
            $compras = $sel('SELECT id FROM compras WHERE demo = 1');
            $produtos = $sel('SELECT id FROM produtos WHERE demo = 1');
            $parceiros = $sel('SELECT id FROM parceiros WHERE demo = 1');
            $bens = $sel('SELECT id FROM bens WHERE demo = 1');
            $colaboradores = $sel('SELECT id FROM colaboradores WHERE demo = 1');
            $oport = $sel('SELECT id FROM oportunidades WHERE demo = 1');
            $transf = $sel('SELECT id FROM transferencias WHERE demo = 1');
            if ($transf) {
                $transf = array_values(array_unique(array_merge($transf, $sel('SELECT id FROM transferencias WHERE estorno_de_id IN (%s)', $transf))));
            }

            // Registros reais que dependem dos dados de demonstração impedem a remoção.
            $bloqueios = [];
            $checar = static function (string $rotulo, int $n) use (&$bloqueios): void {
                if ($n > 0) {
                    $bloqueios[] = sprintf('%d %s', $n, $rotulo);
                }
            };
            $checar('venda(s) reais usam clientes de demonstração', $conta('SELECT COUNT(*) FROM vendas WHERE demo = 0 AND cliente_id IN (%s)', $parceiros));
            $checar('venda(s) reais usam produtos de demonstração', $conta('SELECT COUNT(DISTINCT v.id) FROM vendas v JOIN vendas_itens i ON i.venda_id = v.id WHERE v.demo = 0 AND i.produto_id IN (%s)', $produtos));
            $checar('compra(s) reais usam fornecedores de demonstração', $conta('SELECT COUNT(*) FROM compras WHERE demo = 0 AND fornecedor_id IN (%s)', $parceiros));
            $checar('compra(s) reais usam produtos de demonstração', $conta('SELECT COUNT(DISTINCT c.id) FROM compras c JOIN compras_itens i ON i.compra_id = c.id WHERE c.demo = 0 AND i.produto_id IN (%s)', $produtos));
            $checar('recorrência(s) usam parceiros de demonstração', $conta('SELECT COUNT(*) FROM recorrencias WHERE parceiro_id IN (%s)', $parceiros));
            $checar('NF-e de produção usam dados de demonstração', $conta("SELECT COUNT(*) FROM nfes WHERE ambiente = 1 AND status IN ('AUTORIZADA','CANCELADA','DENEGADA') AND destinatario_id IN (%s)", $parceiros)
                + $conta("SELECT COUNT(*) FROM nfes WHERE ambiente = 1 AND status IN ('AUTORIZADA','CANCELADA','DENEGADA') AND venda_id IN (%s)", $vendas));

            // Lançamentos: os de demonstração, os gerados por vendas/compras/bens de demonstração, seus estornos e ajustes de baixa.
            $lanc = $sel('SELECT id FROM lancamentos WHERE demo = 1');
            $lanc = array_merge($lanc, $sel("SELECT id FROM lancamentos WHERE origem = 'VENDA' AND origem_id IN (%s)", $vendas));
            $lanc = array_merge($lanc, $sel("SELECT id FROM lancamentos WHERE origem = 'COMPRA' AND origem_id IN (%s)", $compras));
            $lanc = array_merge($lanc, $sel("SELECT id FROM lancamentos WHERE origem = 'DEPRECIACAO' AND origem_id IN (%s)", $bens));
            $lanc = array_values(array_unique($lanc));
            $liqs = [];
            for ($i = 0; $i < 4; $i++) {
                $liqs = $sel('SELECT id FROM lancamentos_liquidacoes WHERE lancamento_id IN (%s)', $lanc ?: [0]);
                $mais = array_merge(
                    $sel('SELECT id FROM lancamentos WHERE estorno_de_id IN (%s)', $lanc ?: [0]),
                    $sel("SELECT id FROM lancamentos WHERE origem = 'BAIXA' AND origem_id IN (%s)", $liqs ?: [0])
                );
                $novo = array_values(array_unique(array_merge($lanc, $mais)));
                if (count($novo) === count($lanc)) {
                    break;
                }
                $lanc = $novo;
            }
            $checar('lançamento(s) reais usam parceiros de demonstração', $lanc
                ? $conta('SELECT COUNT(*) FROM lancamentos WHERE parceiro_id IN (%s) AND id NOT IN (' . implode(',', $lanc) . ')', $parceiros)
                : $conta('SELECT COUNT(*) FROM lancamentos WHERE parceiro_id IN (%s)', $parceiros));
            if ($bloqueios) {
                throw ValidationException::one('demo', 'Não é possível remover os dados de demonstração: ' . implode('; ', $bloqueios) . '. Ajuste esses registros e tente novamente.');
            }

            $n = ['vendas' => count($vendas), 'compras' => count($compras), 'lancamentos' => count($lanc), 'produtos' => count($produtos),
                'parceiros' => count($parceiros), 'bens' => count($bens), 'colaboradores' => count($colaboradores), 'oportunidades' => count($oport), 'transferencias' => count($transf), 'ordens_producao' => (int) ($producao['ordens'] ?? 0)];

            // NF-e de homologação (sem validade fiscal) emitidas com dados de demonstração
            $nfes = array_merge($sel('SELECT id FROM nfes WHERE venda_id IN (%s)', $vendas ?: [0]), $sel('SELECT id FROM nfes WHERE destinatario_id IN (%s)', $parceiros ?: [0]));
            if ($nfes) {
                $run('DELETE FROM nfes_eventos WHERE nfe_id IN (%s)', $nfes);
                $run('DELETE FROM nfes WHERE id IN (%s)', $nfes);
            }
            // CRM
            if ($oport || $parceiros) {
                $run('DELETE FROM atividades WHERE oportunidade_id IN (%s)', $oport ?: [0]);
                $run('DELETE FROM atividades WHERE parceiro_id IN (%s)', $parceiros ?: [0]);
                $run('UPDATE vendas SET oportunidade_id = NULL WHERE oportunidade_id IN (%s)', $oport ?: [0]);
            }
            if ($vendas) {
                $run('UPDATE oportunidades SET venda_id = NULL WHERE venda_id IN (%s)', $vendas);
                $run('DELETE FROM vendas WHERE id IN (%s)', $vendas); // itens e parcelas em cascata
            }
            if ($oport) {
                $run('DELETE FROM oportunidades WHERE id IN (%s)', $oport);
            }
            if ($compras) {
                $run("UPDATE nfe_importacoes SET compra_id = NULL, status = 'PENDENTE' WHERE compra_id IN (%s)", $compras);
                $run('DELETE FROM compras WHERE id IN (%s)', $compras); // itens e parcelas em cascata
            }
            // Financeiro
            $desconciliar = static function (array $concIds) use ($run): void {
                if (!$concIds) {
                    return;
                }
                $run("UPDATE extratos_transacoes SET status = 'PENDENTE' WHERE id IN (SELECT transacao_id FROM conciliacoes WHERE id IN (%s))", $concIds);
                $run('DELETE FROM conciliacoes WHERE id IN (%s)', $concIds);
            };
            if ($lanc) {
                if ($liqs) {
                    $desconciliar($sel('SELECT id FROM conciliacoes WHERE liquidacao_id IN (%s)', $liqs));
                    $run('DELETE FROM lancamentos_liquidacoes WHERE id IN (%s) AND estorno_de_id IS NOT NULL', $liqs);
                    $run('DELETE FROM lancamentos_liquidacoes WHERE id IN (%s)', $liqs);
                }
                $run('UPDATE vendas_parcelas SET lancamento_id = NULL WHERE lancamento_id IN (%s)', $lanc);
                $run('UPDATE compras_parcelas SET lancamento_id = NULL WHERE lancamento_id IN (%s)', $lanc);
                $run('UPDATE solicitacoes_despesa SET lancamento_id = NULL WHERE lancamento_id IN (%s)', $lanc);
                $run('UPDATE manutencoes SET lancamento_id = NULL WHERE lancamento_id IN (%s)', $lanc);
                $run('DELETE FROM depreciacoes WHERE lancamento_id IN (%s)', $lanc);
                $run('DELETE FROM lancamentos_rateio WHERE lancamento_id IN (%s)', $lanc);
                $run('DELETE FROM lancamentos WHERE id IN (%s) AND estorno_de_id IS NOT NULL', $lanc);
                $run('DELETE FROM lancamentos WHERE id IN (%s)', $lanc);
            }
            if ($transf) {
                $desconciliar($sel('SELECT id FROM conciliacoes WHERE transferencia_id IN (%s)', $transf));
                $run('UPDATE caixas_movimentos SET transferencia_id = NULL WHERE transferencia_id IN (%s)', $transf);
                $run('DELETE FROM transferencias WHERE id IN (%s) AND estorno_de_id IS NOT NULL', $transf);
                $run('DELETE FROM transferencias WHERE id IN (%s)', $transf);
            }
            // Estoque e catálogo
            if ($produtos) {
                $run('DELETE FROM estoque_movimentos WHERE produto_id IN (%s) AND estorno_de_id IS NOT NULL', $produtos);
                $run('DELETE FROM estoque_movimentos WHERE produto_id IN (%s)', $produtos);
                $run('DELETE FROM estoque_saldos WHERE produto_id IN (%s)', $produtos);
                $run('DELETE FROM inventarios_itens WHERE produto_id IN (%s)', $produtos);
                $run('DELETE FROM produtos WHERE id IN (%s)', $produtos); // preços e fornecedores em cascata
                DB::exec('DELETE c FROM categorias_produto c LEFT JOIN produtos p ON p.categoria_id = c.id LEFT JOIN categorias_produto f ON f.parent_id = c.id
                          WHERE p.id IS NULL AND f.id IS NULL AND c.nome IN (' . DB::in(self::CATEGORIAS_DEMO) . ')', self::CATEGORIAS_DEMO);
            }
            // Patrimônio
            if ($bens) {
                $run('DELETE FROM emprestimos WHERE bem_id IN (%s)', $bens);
                $run('DELETE FROM manutencoes WHERE bem_id IN (%s)', $bens);
                $run('DELETE FROM depreciacoes WHERE bem_id IN (%s)', $bens);
                $run('DELETE FROM bens WHERE id IN (%s)', $bens);
            }
            if ($colaboradores) {
                $run('DELETE FROM emprestimos WHERE colaborador_id IN (%s)', $colaboradores);
                $run('DELETE FROM colaboradores WHERE id IN (%s)', $colaboradores);
            }
            if ($parceiros) {
                $run('UPDATE bens SET fornecedor_id = NULL WHERE fornecedor_id IN (%s)', $parceiros);
                $run('UPDATE manutencoes SET fornecedor_id = NULL WHERE fornecedor_id IN (%s)', $parceiros);
                $run('DELETE FROM parceiros WHERE id IN (%s)', $parceiros); // contatos e vínculos de fornecimento em cascata
            }
            // Controladoria e metas
            $n['orcamentos'] = DB::exec("DELETE FROM orcamentos_versoes WHERE nome LIKE '%(demonstração)'");
            DB::exec('DELETE FROM metas_vendas WHERE demo = 1');
            // Numeração recomeça se não restou nenhum documento.
            foreach (array_map('intval', DB::col('SELECT id FROM empresas_unidades')) as $emp) {
                if (!DB::val('SELECT 1 FROM vendas WHERE empresa_id = ? LIMIT 1', [$emp])) {
                    Numeracao::definir('VENDA', 1001, $emp);
                }
                if (!DB::val('SELECT 1 FROM compras WHERE empresa_id = ? LIMIT 1', [$emp])) {
                    Numeracao::definir('COMPRA', 1, $emp);
                }
            }
            Audit::record('configuracoes', 0, 'REMOVER_DEMONSTRACAO', null, $n, $motivo);
            return $n;
        });
    }
}
