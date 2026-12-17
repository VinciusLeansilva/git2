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
 * Configuração inicial (plano de contas gerencial, centros de custo, contas, formas de
 * pagamento) e, opcionalmente, dados de demonstração — sempre marcados como demonstração e
 * removíveis em Administração › Configurações.
 */
final class Seeds
{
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
                $caixa = DB::insert('contas_financeiras', ['empresa_id' => $empresaId, 'nome' => 'Caixa da loja', 'tipo' => 'CAIXA', 'saldo_inicial' => '0.00', 'data_saldo_inicial' => $inicio, 'cor' => '#16a34a', 'criado_por' => Auth::id()]);
                $banco = DB::insert('contas_financeiras', ['empresa_id' => $empresaId, 'nome' => 'Banco — conta movimento', 'tipo' => 'BANCO', 'saldo_inicial' => '0.00', 'data_saldo_inicial' => $inicio, 'cor' => '#2563eb', 'criado_por' => Auth::id()]);
                if (!DB::val('SELECT 1 FROM formas_pagamento LIMIT 1')) {
                    self::formasPagamento($caixa, $banco);
                }
            }
            if (!DB::val('SELECT 1 FROM depositos WHERE empresa_id = ? LIMIT 1', [$empresaId])) {
                DB::insert('depositos', ['empresa_id' => $empresaId, 'nome' => 'Depósito principal', 'padrao' => 1]);
            }
            if (!DB::val('SELECT 1 FROM crm_etapas LIMIT 1')) {
                foreach ([['Novo contato', 10, '#64748b'], ['Qualificação', 25, '#0ea5e9'], ['Proposta enviada', 50, '#6366f1'], ['Negociação', 75, '#f59e0b']] as $i => [$nome, $prob, $cor]) {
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
        foreach ([['UN', 'Unidade', 0], ['PC', 'Peça', 0], ['CX', 'Caixa', 0], ['PAR', 'Par', 0], ['KIT', 'Kit', 0], ['KG', 'Quilograma', 1], ['M', 'Metro', 1], ['M2', 'Metro quadrado', 1], ['L', 'Litro', 1], ['H', 'Hora', 1]] as [$s, $d, $f]) {
            DB::exec('INSERT IGNORE INTO unidades_medida (sigla, descricao, fracionavel) VALUES (?, ?, ?)', [$s, $d, $f]);
        }
    }

    private static function gruposTributarios(): void
    {
        if (DB::val('SELECT 1 FROM grupos_tributarios LIMIT 1')) {
            return;
        }
        DB::insert('grupos_tributarios', ['nome' => 'Simples Nacional — revenda tributada', 'icms_cst' => '102', 'pis_cst' => '49', 'cofins_cst' => '49', 'cfop_interno' => '5102', 'cfop_interestadual' => '6102']);
        DB::insert('grupos_tributarios', ['nome' => 'Simples Nacional — com substituição tributária', 'icms_cst' => '500', 'pis_cst' => '49', 'cofins_cst' => '49', 'cfop_interno' => '5405', 'cfop_interestadual' => '6404']);
    }

    /** Plano de contas gerencial padrão (DRE com margem de contribuição e EBITDA). */
    private static function planoContas(int $raiz): void
    {
        $contas = [
            ['1', 'Receitas operacionais', 'RECEITA', 0, null, 'OPERACIONAL'],
            ['1.1', 'Venda de mercadorias', 'RECEITA', 1, 'receita_vendas', 'OPERACIONAL'],
            ['1.2', 'Prestação de serviços', 'RECEITA', 1, 'receita_servicos', 'OPERACIONAL'],
            ['1.3', 'Outras receitas operacionais', 'RECEITA', 1, null, 'OPERACIONAL'],
            ['2', 'Deduções da receita', 'DEDUCAO', 0, null, 'OPERACIONAL'],
            ['2.1', 'Impostos sobre vendas (Simples Nacional/DAS)', 'DEDUCAO', 1, 'impostos_vendas', 'OPERACIONAL'],
            ['2.2', 'Devoluções e abatimentos', 'DEDUCAO', 1, 'devolucoes', 'OPERACIONAL'],
            ['3', 'Custos variáveis', 'CUSTO_VARIAVEL', 0, null, 'OPERACIONAL'],
            ['3.1', 'Custo das mercadorias vendidas (CMV)', 'CUSTO_VARIAVEL', 1, 'cmv', 'OPERACIONAL'],
            ['3.2', 'Perdas e quebras de estoque', 'CUSTO_VARIAVEL', 1, 'perdas_estoque', 'OPERACIONAL'],
            ['3.3', 'Sobras de inventário', 'CUSTO_VARIAVEL', 1, 'sobras_estoque', 'OPERACIONAL'],
            ['4', 'Despesas variáveis', 'DESPESA_VARIAVEL', 0, null, 'OPERACIONAL'],
            ['4.1', 'Comissões sobre vendas', 'DESPESA_VARIAVEL', 1, 'comissoes', 'OPERACIONAL'],
            ['4.2', 'Taxas de cartão e meios de pagamento', 'DESPESA_VARIAVEL', 1, 'taxas_cartao', 'OPERACIONAL'],
            ['4.3', 'Fretes e entregas', 'DESPESA_VARIAVEL', 1, 'fretes_vendas', 'OPERACIONAL'],
            ['4.4', 'Embalagens', 'DESPESA_VARIAVEL', 1, null, 'OPERACIONAL'],
            ['4.5', 'Diferenças de caixa', 'DESPESA_VARIAVEL', 1, 'quebra_caixa', 'OPERACIONAL'],
            ['5', 'Despesas fixas', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.1', 'Pessoal', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.1.1', 'Salários', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.1.2', 'Encargos sociais (INSS, FGTS)', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.1.3', 'Pró-labore', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.1.4', 'Benefícios (VT, VR, plano de saúde)', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.2', 'Ocupação', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.2.1', 'Aluguel', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.2.2', 'Energia elétrica', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.2.3', 'Água e esgoto', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.2.4', 'Condomínio, IPTU e seguros', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3', 'Administrativas', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.3.1', 'Internet e telefonia', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.2', 'Sistemas e softwares', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.3', 'Contabilidade e assessorias', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.4', 'Material de escritório e limpeza', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.3.5', 'Manutenção e reparos', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.4', 'Comerciais', 'DESPESA_FIXA', 0, null, 'OPERACIONAL'],
            ['5.4.1', 'Marketing e publicidade', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
            ['5.4.2', 'Viagens e deslocamentos', 'DESPESA_FIXA', 1, null, 'OPERACIONAL'],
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
            ['7.2.4', 'Juros de empréstimos', 'DESPESA_FINANCEIRA', 1, null, 'FINANCIAMENTO'],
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
            ['11.8', 'Adiantamentos e cauções', 'PATRIMONIAL', 1, null, 'OPERACIONAL'],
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

    private static function centrosCusto(int $raiz): void
    {
        $ccs = [
            ['1', 'Administrativo', 1], ['2', 'Comercial', 0], ['2.1', 'Loja e balcão', 1], ['2.2', 'Vendas externas', 1],
            ['3', 'Operações', 0], ['3.1', 'Estoque e logística', 1], ['3.2', 'Assistência técnica', 1], ['4', 'Financeiro', 1],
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
            ['Dinheiro', 'DINHEIRO', $caixa, 1, 30, 0, '0', '0', 1, 1, '01', 1],
            ['PIX', 'PIX', $banco, 1, 30, 0, '0', '0', 1, 0, '17', 2],
            ['Cartão de débito', 'CARTAO_DEBITO', $banco, 1, 30, 1, '1.39', '0', 0, 0, '04', 3],
            ['Cartão de crédito', 'CARTAO_CREDITO', $banco, 12, 30, 30, '3.19', '0', 0, 0, '03', 4],
            ['Boleto bancário', 'BOLETO', $banco, 6, 30, 30, '0', '2.90', 0, 0, '15', 5],
            ['Crediário da loja', 'CREDIARIO', $banco, 10, 30, 30, '0', '0', 0, 0, '05', 6],
            ['Transferência bancária', 'TRANSFERENCIA', $banco, 1, 30, 0, '0', '0', 1, 0, '18', 7],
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

    /** Três meses de operação fictícia de uma loja de ferramentas (tudo marcado como demonstração). */
    public static function demonstracao(int $empresaId): void
    {
        DB::tx(static function () use ($empresaId): void {
            mt_srand(20261217);
            $raiz = Empresa::raiz($empresaId);
            $adminId = (int) Auth::id();
            $cc = static fn (string $codigo): int => (int) DB::val('SELECT id FROM centros_custo WHERE empresa_id = ? AND codigo = ?', [$raiz, $codigo]);
            $pc = static fn (string $codigo): int => (int) DB::val('SELECT id FROM plano_contas WHERE empresa_id = ? AND codigo = ?', [$raiz, $codigo]);
            $caixa = (int) DB::val("SELECT id FROM contas_financeiras WHERE empresa_id = ? AND tipo = 'CAIXA' ORDER BY id LIMIT 1", [$empresaId]);
            $banco = (int) DB::val("SELECT id FROM contas_financeiras WHERE empresa_id = ? AND tipo = 'BANCO' ORDER BY id LIMIT 1", [$empresaId]);
            $forma = static fn (string $tipo): int => (int) DB::val('SELECT id FROM formas_pagamento WHERE tipo = ? ORDER BY id LIMIT 1', [$tipo]);
            $deposito = Estoque::depositoPadrao($empresaId);
            $hoje = date('Y-m-d');
            $dia = static fn (int $offset): string => date('Y-m-d', (int) strtotime("$hoje $offset days"));
            $inicio = -84;

            // Vendedores de demonstração (inativos: não acessam o sistema).
            $vendedores = [$adminId];
            foreach ([['Ana Ribeiro (demonstração)', 'ana.demo@exemplo.invalid', '2.1'], ['Bruno Teixeira (demonstração)', 'bruno.demo@exemplo.invalid', '2.2']] as [$nome, $email, $ccod]) {
                $uid = DB::val('SELECT id FROM usuarios WHERE email = ?', [$email]);
                if (!$uid) {
                    $uid = DB::insert('usuarios', [
                        'nome' => $nome, 'email' => $email, 'senha_hash' => Crypto::hashPassword(bin2hex(random_bytes(24))), 'perfil' => 'VENDEDOR',
                        'centro_custo_id' => $cc($ccod), 'comissao_percentual' => '3.0000', 'ativo' => 0,
                        'motivo_inativacao' => 'Usuário fictício dos dados de demonstração (não acessa o sistema).', 'inativado_em' => DB::now(),
                    ]);
                }
                $vendedores[] = (int) $uid;
            }

            // Catálogo
            $cats = [];
            foreach (['Ferramentas elétricas', 'Ferramentas manuais', 'EPI — proteção individual', 'Fixação', 'Acessórios e consumíveis', 'Serviços'] as $c) {
                $cats[$c] = DB::insert('categorias_produto', ['nome' => $c]);
            }
            $grupo = (int) DB::val('SELECT id FROM grupos_tributarios ORDER BY id LIMIT 1');
            $catalogo = [
                ['FER-001', 'Furadeira de impacto 650 W', 'UN', '189.90', '329.90', 'Ferramentas elétricas', 4, '84672100', 4],
                ['FER-002', 'Parafusadeira 12 V com 2 baterias', 'UN', '239.00', '429.90', 'Ferramentas elétricas', 3, '84672100', 4],
                ['FER-003', 'Esmerilhadeira angular 4.1/2" 850 W', 'UN', '159.00', '279.90', 'Ferramentas elétricas', 3, '84672910', 5],
                ['FER-004', 'Serra circular 7.1/4" 1400 W', 'UN', '289.00', '499.90', 'Ferramentas elétricas', 2, '84672200', 2],
                ['FER-005', 'Lixadeira orbital 240 W', 'UN', '139.00', '249.90', 'Ferramentas elétricas', 2, '84672910', 2],
                ['FER-006', 'Soprador térmico 2000 W', 'UN', '99.00', '179.90', 'Ferramentas elétricas', 2, '84672990', 2],
                ['MAN-001', 'Jogo de chaves combinadas 6–22 mm (12 peças)', 'UN', '79.90', '149.90', 'Ferramentas manuais', 4, '82041100', 6],
                ['MAN-002', 'Martelo unha 27 mm cabo de fibra', 'UN', '24.90', '49.90', 'Ferramentas manuais', 8, '82052000', 10],
                ['MAN-003', 'Trena emborrachada 5 m', 'UN', '12.50', '29.90', 'Ferramentas manuais', 15, '90173010', 16],
                ['MAN-004', 'Alicate universal 8"', 'UN', '18.90', '39.90', 'Ferramentas manuais', 10, '82032090', 12],
                ['MAN-005', 'Jogo de chaves de fenda e Phillips (6 peças)', 'UN', '22.00', '44.90', 'Ferramentas manuais', 10, '82054000', 10],
                ['MAN-006', 'Nível de alumínio 60 cm', 'UN', '21.00', '42.90', 'Ferramentas manuais', 6, '90158090', 6],
                ['MAN-007', 'Chave inglesa 10"', 'UN', '27.50', '54.90', 'Ferramentas manuais', 6, '82041200', 6],
                ['EPI-001', 'Luva de vaqueta (par)', 'PAR', '9.80', '22.90', 'EPI — proteção individual', 30, '42032900', 22],
                ['EPI-002', 'Óculos de proteção incolor', 'UN', '4.90', '14.90', 'EPI — proteção individual', 40, '90049010', 25],
                ['EPI-003', 'Capacete de segurança com jugular', 'UN', '16.00', '34.90', 'EPI — proteção individual', 15, '65061000', 10],
                ['EPI-004', 'Protetor auricular tipo plug (par)', 'PAR', '1.20', '4.90', 'EPI — proteção individual', 100, '39269090', 20],
                ['FIX-001', 'Parafuso sextavado 1/4" x 2" (caixa com 100)', 'CX', '18.00', '39.90', 'Fixação', 10, '73181500', 12],
                ['FIX-002', 'Bucha de nylon 8 mm (caixa com 100)', 'CX', '6.50', '16.90', 'Fixação', 20, '39269090', 16],
                ['FIX-003', 'Prego 17x27 (kg)', 'KG', '14.00', '27.90', 'Fixação', 25, '73171090', 14],
                ['FIX-004', 'Abraçadeira de nylon 200 mm (pacote com 100)', 'PC', '7.90', '19.90', 'Fixação', 15, '39269090', 12],
                ['ACE-001', 'Disco de corte inox 4.1/2"', 'UN', '2.10', '6.90', 'Acessórios e consumíveis', 100, '68042211', 30],
                ['ACE-002', 'Broca aço rápido 8 mm', 'UN', '4.30', '11.90', 'Acessórios e consumíveis', 40, '82075011', 18],
                ['ACE-003', 'Jogo de brocas para concreto (5 peças)', 'UN', '19.00', '42.90', 'Acessórios e consumíveis', 12, '82075011', 10],
                ['ACE-004', 'Fita isolante 20 m', 'UN', '3.20', '8.90', 'Acessórios e consumíveis', 50, '39191010', 20],
                ['ACE-005', 'Extensão elétrica 10 m com 3 tomadas', 'UN', '32.00', '69.90', 'Acessórios e consumíveis', 8, '85444200', 8],
            ];
            $produtos = [];
            foreach ($catalogo as [$codigo, $nome, $un, $custo, $preco, $cat, $min, $ncm, $peso]) {
                $id = DB::insert('produtos', [
                    'tipo' => 'PRODUTO', 'codigo' => $codigo, 'nome' => $nome, 'categoria_id' => $cats[$cat], 'unidade' => $un, 'ncm' => $ncm,
                    'grupo_tributario_id' => $grupo, 'preco_venda' => $preco, 'custo_referencia' => $custo, 'margem_alvo_percentual' => '45.0000',
                    'controla_estoque' => 1, 'estoque_minimo' => Dec::qty($min * 1000), 'demo' => 1, 'criado_por' => $adminId,
                ]);
                $produtos[] = ['id' => $id, 'custo' => Dec::e4($custo), 'preco' => Dec::cents($preco), 'min' => $min, 'peso' => $peso, 'kg' => $un === 'KG'];
            }
            // Promoção vigente para movimentar o giro
            DB::exec("UPDATE produtos SET preco_promocional = '24.90', promocao_inicio = ?, promocao_fim = ? WHERE codigo = 'MAN-003' AND demo = 1", [$dia(-5), $dia(10)]);
            $servicos = [];
            foreach ([['SRV-001', 'Manutenção de ferramenta elétrica', '120.00'], ['SRV-002', 'Afiação de discos e serras', '35.00']] as [$codigo, $nome, $preco]) {
                $servicos[] = DB::insert('produtos', [
                    'tipo' => 'SERVICO', 'codigo' => $codigo, 'nome' => $nome, 'categoria_id' => $cats['Serviços'], 'unidade' => 'UN',
                    'preco_venda' => $preco, 'controla_estoque' => 0, 'demo' => 1, 'criado_por' => $adminId,
                ]);
            }

            // Parceiros (sem documentos reais)
            $fornecedores = [];
            foreach ([['Distribuidora Ferramax (exemplo)', 'Campinas', 'SP'], ['Atacado Parafusos Sul (exemplo)', 'Joinville', 'SC'], ['EPI Seguro Distribuidora (exemplo)', 'São Paulo', 'SP'], ['Volt Materiais Elétricos (exemplo)', 'Belo Horizonte', 'MG']] as [$nome, $cid, $uf]) {
                $fornecedores[] = DB::insert('parceiros', ['tipo_pessoa' => 'J', 'nome' => $nome, 'fornecedor' => 1, 'cidade' => $cid, 'uf' => $uf, 'demo' => 1, 'criado_por' => $adminId]);
            }
            $clientesPj = [];
            foreach (['Construtora Horizonte (exemplo)', 'Marcenaria Bom Corte (exemplo)', 'Serralheria Aço Forte (exemplo)', 'Condomínio Jardim das Flores (exemplo)', 'Oficina Rota 10 (exemplo)', 'Reformas Casa Nova (exemplo)'] as $i => $nome) {
                $clientesPj[] = DB::insert('parceiros', [
                    'tipo_pessoa' => 'J', 'nome' => $nome, 'cliente' => 1, 'cidade' => ['São Paulo', 'Guarulhos', 'Osasco', 'Santo André', 'São Paulo', 'Barueri'][$i], 'uf' => 'SP',
                    'limite_credito' => '15000.00', 'vendedor_id' => $vendedores[2], 'origem' => ['Indicação', 'Google', 'Visita do vendedor', 'Indicação', 'Instagram', 'Google'][$i],
                    'demo' => 1, 'criado_por' => $adminId,
                ]);
            }
            $clientesPf = [];
            foreach (['Carlos Pereira (exemplo)', 'Mariana Souza (exemplo)', 'João Batista (exemplo)', 'Fernanda Lima (exemplo)', 'Ricardo Alves (exemplo)', 'Patrícia Gomes (exemplo)', 'Eduardo Martins (exemplo)', 'Luciana Rocha (exemplo)'] as $i => $nome) {
                $clientesPf[] = DB::insert('parceiros', [
                    'tipo_pessoa' => 'F', 'nome' => $nome, 'cliente' => 1, 'cidade' => 'São Paulo', 'uf' => 'SP',
                    'origem' => ['Instagram', 'Passou na loja', 'Indicação', 'Google', 'Passou na loja', 'Instagram', 'Indicação', 'Passou na loja'][$i],
                    'demo' => 1, 'criado_por' => $adminId,
                ]);
            }

            // Aporte inicial de capital
            Titulos::criar([
                'empresa_id' => $empresaId, 'tipo' => 'RECEBER', 'descricao' => 'Aporte de capital dos sócios', 'plano_conta_id' => $pc('11.6'),
                'valor_total' => 6_000_000, 'data_competencia' => $dia($inicio - 2), 'data_vencimento' => $dia($inicio - 2), 'demo' => 1,
                'liquidar' => ['data_pagamento' => $dia($inicio - 2), 'conta_financeira_id' => $banco],
            ], false);

            // Linha do tempo: compras, vendas, despesas e recebimentos em ordem cronológica.
            $eventos = [];
            $compraPlano = [
                [$inicio, 0, 1.0], [$inicio + 1, 2, 1.0], [$inicio + 1, 1, 1.0],
                [-44, 0, 0.6], [-40, 1, 0.5], [-38, 2, 0.5], [-14, 0, 0.5], [-12, 3, 0.4],
            ];
            foreach ($compraPlano as [$off, $forn, $fator]) {
                $eventos[] = [$off, 0, 'compra', ['fornecedor' => $fornecedores[$forn], 'fator' => $fator, 'grupo' => $forn]];
            }
            for ($o = $inicio + 3; $o <= 0; $o++) {
                $dow = (int) date('N', (int) strtotime($dia($o)));
                if ($dow === 7) {
                    continue;
                }
                $n = mt_rand(1, $dow === 6 ? 4 : 3) + ($o > -30 ? 1 : 0);
                for ($k = 0; $k < $n; $k++) {
                    $eventos[] = [$o, 2, 'venda', []];
                }
                if ($dow === 5) {
                    $eventos[] = [$o, 3, 'deposito', []];
                }
            }
            $eventos[] = [-60, 1, 'imobilizado', []];
            usort($eventos, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            $ccLoja = $cc('2.1');
            foreach ($eventos as [$off, , $tipo, $x]) {
                $data = $dia($off);
                if ($tipo === 'compra') {
                    $itens = [];
                    foreach ($produtos as $i => $p) {
                        if ($x['grupo'] !== 0 && ($i % 4) !== ($x['grupo'] % 4) && $x['grupo'] !== 0) {
                            continue;
                        }
                        $qtd = max(1, (int) round($p['peso'] * 6 * $x['fator']));
                        $custo = $p['custo'] + Dec::percentOf($p['custo'], mt_rand(-30000, 50000));
                        $itens[] = ['produto_id' => $p['id'], 'quantidade' => $qtd * 1000, 'custo_unitario' => $custo];
                    }
                    if (!$itens) {
                        continue;
                    }
                    $cid = Compras::salvar(null, ['fornecedor_id' => $x['fornecedor'], 'deposito_id' => $deposito, 'data_emissao' => $data, 'frete' => mt_rand(0, 1) ? mt_rand(8000, 25000) : 0, 'itens' => $itens, 'demo' => 1]);
                    $total = Dec::cents((string) DB::val('SELECT total FROM compras WHERE id = ?', [$cid]));
                    $partes = Dec::allocate($total, [1, 1, 1]);
                    Compras::salvar($cid, ['fornecedor_id' => $x['fornecedor'], 'deposito_id' => $deposito, 'data_emissao' => $data, 'frete' => DB::val('SELECT frete FROM compras WHERE id = ?', [$cid]),
                        'itens' => array_map(static fn (array $i): array => $i, $itens), 'demo' => 1,
                        'parcelas' => [['vencimento' => $dia($off + 28), 'valor' => $partes[0]], ['vencimento' => $dia($off + 56), 'valor' => $partes[1]], ['vencimento' => $dia($off + 84), 'valor' => $partes[2]]]]);
                    Compras::aprovar($cid);
                    Compras::receber($cid, $data);
                    foreach (DB::all("SELECT id, data_vencimento FROM lancamentos WHERE origem = 'COMPRA' AND origem_id = ?", [$cid]) as $t) {
                        if ((string) $t['data_vencimento'] <= $hoje) {
                            Titulos::baixar((int) $t['id'], ['data_pagamento' => (string) $t['data_vencimento'], 'conta_financeira_id' => $banco]);
                        }
                    }
                } elseif ($tipo === 'venda') {
                    self::vendaDemo($empresaId, $data, $off, $produtos, $servicos, $clientesPj, $clientesPf, $vendedores, $forma, $banco, $deposito);
                } elseif ($tipo === 'deposito') {
                    $saldo = Titulos::saldoConta($caixa, $data);
                    if ($saldo > 40_000) {
                        Titulos::transferir(['conta_origem_id' => $caixa, 'conta_destino_id' => $banco, 'valor' => $saldo - 30_000, 'data' => $data, 'descricao' => 'Depósito do dinheiro do caixa no banco']);
                    }
                } elseif ($tipo === 'imobilizado') {
                    $tid = Titulos::criar([
                        'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => 'Compressor de ar 50 L 2 HP (imobilizado)', 'plano_conta_id' => $pc('9.1'),
                        'valor_total' => 289_000, 'data_competencia' => $data, 'data_vencimento' => $data, 'parceiro_id' => $fornecedores[3],
                        'rateio' => [['centro_custo_id' => $cc('3.2'), 'percentual' => 1_000_000]], 'demo' => 1,
                        'liquidar' => ['data_pagamento' => $data, 'conta_financeira_id' => $banco],
                    ], false);
                    DB::insert('bens', [
                        'empresa_id' => $empresaId, 'codigo' => 'DEMO-PAT-001', 'nome' => 'Compressor de ar 50 L 2 HP', 'categoria' => 'EQUIPAMENTO',
                        'centro_custo_id' => $cc('3.2'), 'fornecedor_id' => $fornecedores[3], 'data_aquisicao' => $data, 'valor_aquisicao' => '2890.00',
                        'valor_residual' => '290.00', 'vida_util_meses' => 60, 'localizacao' => 'Assistência técnica', 'criado_por' => $adminId,
                        'observacoes' => 'Bem de demonstração (título #' . $tid . ').',
                    ]);
                }
            }

            // Outros bens (ferramentas da assistência e equipamentos)
            foreach ([
                ['DEMO-PAT-002', 'Notebook do escritório', 'INFORMATICA', '1', '4200.00', '400.00', 36, -150],
                ['DEMO-PAT-003', 'Balcão expositor de vidro', 'MOVEL', '2.1', '3600.00', '300.00', 120, -300],
                ['DEMO-PAT-004', 'Paleteira manual 2.500 kg', 'EQUIPAMENTO', '3.1', '2150.00', '200.00', 60, -200],
                ['DEMO-PAT-005', 'Furadeira de bancada (assistência)', 'FERRAMENTA', '3.2', '1890.00', '190.00', 60, -120],
            ] as [$codigo, $nome, $cat, $ccod, $valor, $residual, $vida, $off]) {
                DB::insert('bens', [
                    'empresa_id' => $empresaId, 'codigo' => $codigo, 'nome' => $nome, 'categoria' => $cat, 'centro_custo_id' => $cc($ccod),
                    'data_aquisicao' => $dia($off), 'valor_aquisicao' => $valor, 'valor_residual' => $residual, 'vida_util_meses' => $vida,
                    'criado_por' => $adminId, 'observacoes' => 'Bem de demonstração.',
                ]);
            }

            // Despesas fixas dos últimos meses (pagas no vencimento) e do mês corrente/seguinte (em aberto).
            $fixas = [
                ['5.2.1', 'Aluguel da loja', 450_000, 5, [['1', 1_000_000]]],
                ['5.2.2', 'Energia elétrica', 84_000, 12, [['1', 600_000], ['3.2', 400_000]]],
                ['5.3.1', 'Internet e telefonia', 24_990, 15, [['1', 1_000_000]]],
                ['5.3.2', 'Sistemas e softwares', 38_900, 10, [['1', 1_000_000]]],
                ['5.3.3', 'Honorários contábeis', 95_000, 10, [['4', 1_000_000]]],
                ['5.1.1', 'Folha de pagamento', 1_300_000, 5, [['2.1', 700_000], ['3.1', 300_000]]],
                ['5.1.2', 'Encargos sociais (INSS/FGTS)', 338_000, 20, [['2.1', 700_000], ['3.1', 300_000]]],
                ['5.1.3', 'Pró-labore dos sócios', 600_000, 5, [['1', 1_000_000]]],
                ['5.4.1', 'Anúncios e redes sociais', 150_000, 25, [['2.1', 500_000], ['2.2', 500_000]]],
            ];
            for ($m = -3; $m <= 0; $m++) {
                $comp = date('Y-m-01', (int) strtotime(date('Y-m-01') . " $m months"));
                foreach ($fixas as $fi => [$conta, $desc, $valor, $diaVenc, $rateio]) {
                    $v = $valor;
                    if ($conta === '5.2.2') {
                        $v = $valor + Dec::percentOf($valor, mt_rand(-80000, 120000));
                    }
                    if ($conta === '5.4.1' && $m === -1) {
                        $v = 210_000; // estouro do orçamento de marketing
                    }
                    $pagaNoMesSeguinte = in_array($conta, ['5.1.1', '5.1.2', '5.1.3'], true);
                    $venc = $pagaNoMesSeguinte ? Recorrencias::vencimento(date('Y-m-01', (int) strtotime($comp . ' +1 month')), $diaVenc) : Recorrencias::vencimento($comp, $diaVenc);
                    $tid = Titulos::criar([
                        'empresa_id' => $empresaId, 'tipo' => 'PAGAR', 'descricao' => $desc . ' — ' . date('m/Y', (int) strtotime($comp)),
                        'plano_conta_id' => $pc($conta), 'valor_total' => $v, 'data_competencia' => $comp, 'data_vencimento' => $venc,
                        'rateio' => array_map(static fn (array $r): array => ['centro_custo_id' => $cc($r[0]), 'percentual' => $r[1]], $rateio), 'demo' => 1,
                    ], false);
                    if ($venc <= $hoje && !($conta === '5.3.1' && $m === 0)) {
                        $atraso = ($conta === '5.2.2' && $m === -2) ? 3 : 0;
                        Titulos::baixar($tid, [
                            'data_pagamento' => date('Y-m-d', min(strtotime($hoje), (int) strtotime("$venc +$atraso days"))), 'conta_financeira_id' => $banco,
                            'juros' => $atraso ? 252 : 0, 'multa' => $atraso ? Dec::percentOf($v, 20000) : 0,
                        ]);
                    }
                }
                // DAS (impostos provisionados nas vendas) e comissões do mês anterior.
                if ($m <= 0) {
                    $ant = date('Y-m-01', (int) strtotime($comp . ' -1 month'));
                    $fimAnt = date('Y-m-t', (int) strtotime($ant));
                    foreach ([['impostos_vendas', 'impostos_recolher', 'DAS — Simples Nacional', 20], ['comissoes', 'comissoes_pagar', 'Comissões de vendedores', 10]] as [$papel, $passivo, $desc, $diaVenc]) {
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
            }

            // Recebimentos de cartão (D+30, com taxa) e boletos vencidos (a maioria paga; alguns em atraso).
            foreach (DB::all(
                "SELECT l.id, l.data_vencimento, l.valor_total, l.forma_pagamento_id, f.tipo AS forma_tipo FROM lancamentos l JOIN formas_pagamento f ON f.id = l.forma_pagamento_id
                 WHERE l.empresa_id = ? AND l.tipo = 'RECEBER' AND l.origem = 'VENDA' AND l.status = 'ABERTO' AND l.data_vencimento <= ? ORDER BY l.data_vencimento, l.id",
                [$empresaId, $hoje]
            ) as $i => $t) {
                $valor = Dec::cents((string) $t['valor_total']);
                if (in_array($t['forma_tipo'], ['CARTAO_CREDITO', 'CARTAO_DEBITO'], true)) {
                    Titulos::baixar((int) $t['id'], ['data_pagamento' => (string) $t['data_vencimento'], 'conta_financeira_id' => $banco, 'taxa' => Titulos::taxaSugerida((int) $t['forma_pagamento_id'], $valor)]);
                } elseif ($i % 6 !== 0) {
                    $atraso = $i % 4 === 0 ? 4 : 0;
                    $data = date('Y-m-d', min(strtotime($hoje), (int) strtotime($t['data_vencimento'] . " +$atraso days")));
                    Titulos::baixar((int) $t['id'], [
                        'data_pagamento' => $data, 'conta_financeira_id' => $banco, 'taxa' => Titulos::taxaSugerida((int) $t['forma_pagamento_id'], $valor),
                        'juros' => $atraso ? Dec::percentOf($valor, 1300) : 0, 'multa' => $atraso ? Dec::percentOf($valor, 20000) : 0,
                    ]);
                }
            }

            // Orçamentos em aberto, perdidos e pedidos aprovados (funil comercial).
            for ($k = 0; $k < 9; $k++) {
                $cliente = $clientesPj[$k % count($clientesPj)];
                $itens = [];
                foreach (array_rand($produtos, 3) as $pi) {
                    $itens[] = ['produto_id' => $produtos[$pi]['id'], 'quantidade' => mt_rand(2, 12) * 1000];
                }
                $vid = Vendas::salvar(null, [
                    'tipo' => 'ORCAMENTO', 'cliente_id' => $cliente, 'vendedor_id' => $vendedores[2 - ($k % 2)], 'data_emissao' => $dia(-mt_rand(0, 12)),
                    'condicao_pagamento' => 'Boleto 30/60 dias', 'itens' => $itens, 'demo' => 1, 'desconto_percentual' => mt_rand(0, 1) ? 30000 : 0,
                ]);
                if ($k >= 7) {
                    Vendas::perder($vid, ['Preço acima do concorrente', 'Cliente adiou a obra'][$k - 7]);
                } elseif ($k >= 5) {
                    Vendas::aprovar($vid);
                }
            }

            // Orçamento empresarial do ano (vigente) e metas de vendas.
            $ano = (int) date('Y');
            $versao = DB::insert('orcamentos_versoes', ['empresa_id' => $raiz, 'ano' => $ano, 'nome' => 'Orçamento ' . $ano . ' (demonstração)', 'status' => 'RASCUNHO', 'criado_por' => $adminId]);
            $valores = [];
            $orc = [
                ['1.1', '2.1', 9_500_000], ['3.1', '2.1', 5_000_000], ['4.1', '2.1', 280_000], ['4.2', '2.1', 160_000],
                ['5.2.1', '1', 450_000], ['5.2.2', '1', 55_000], ['5.2.2', '3.2', 36_000], ['5.3.1', '1', 25_000], ['5.3.2', '1', 40_000],
                ['5.3.3', '4', 95_000], ['5.1.1', '2.1', 910_000], ['5.1.1', '3.1', 390_000], ['5.1.2', '2.1', 236_600], ['5.1.2', '3.1', 101_400],
                ['5.1.3', '1', 600_000], ['5.4.1', '2.1', 75_000], ['5.4.1', '2.2', 75_000],
            ];
            foreach ($orc as [$conta, $ccod, $valor]) {
                for ($m = 1; $m <= 12; $m++) {
                    $valores[$pc($conta)][$cc($ccod)][$m] = $valor;
                }
            }
            Orcamento::salvarValores($versao, $valores);
            Orcamento::aprovarVersao($versao);
            for ($m = -3; $m <= 0; $m++) {
                $t = (int) strtotime(date('Y-m-01') . " $m months");
                DB::exec('INSERT IGNORE INTO metas_vendas (empresa_id, vendedor_id, ano, mes, valor_meta) VALUES (?, NULL, ?, ?, ?)', [$empresaId, (int) date('Y', $t), (int) date('n', $t), '90000.00']);
                foreach (array_slice($vendedores, 1) as $vid) {
                    DB::exec('INSERT IGNORE INTO metas_vendas (empresa_id, vendedor_id, ano, mes, valor_meta) VALUES (?, ?, ?, ?, ?)', [$empresaId, $vid, (int) date('Y', $t), (int) date('n', $t), '30000.00']);
                }
            }

            // Funil do CRM
            $etapas = array_map('intval', DB::col('SELECT id FROM crm_etapas ORDER BY ordem'));
            foreach ([
                ['Reforma do galpão — kit de ferramentas', 0, 0, 1_850_000], ['Troca de EPIs da equipe (40 colaboradores)', 3, 1, 640_000],
                ['Contrato de manutenção de ferramentas', 4, 2, 960_000], ['Abertura de obra — fixação e consumíveis', 0, 2, 420_000],
                ['Marcenaria — renovação de serras', 1, 3, 780_000], ['Condomínio — kit manutenção predial', 3, 0, 310_000],
            ] as $i => [$titulo, $cli, $etapa, $valor]) {
                DB::insert('oportunidades', [
                    'empresa_id' => $empresaId, 'titulo' => $titulo, 'parceiro_id' => $clientesPj[$cli], 'responsavel_id' => $vendedores[1 + ($i % 2)],
                    'etapa_id' => $etapas[min($etapa, count($etapas) - 1)], 'valor_estimado' => Dec::money($valor),
                    'previsao_fechamento' => $dia(mt_rand(5, 40)), 'origem' => 'Prospecção', 'ordem' => $i, 'demo' => 1, 'criado_por' => $adminId,
                ]);
            }

            // Depreciação dos meses já encerrados
            Patrimonio::depreciarPendentes();
            Audit::record('empresas_unidades', $empresaId, 'DADOS_DEMONSTRACAO', null, ['carregados' => true], 'Dados fictícios de demonstração carregados na instalação', $empresaId);
        });
    }

    private static function vendaDemo(int $empresaId, string $data, int $off, array $produtos, array $servicos, array $pj, array $pf, array $vendedores, callable $forma, int $banco, int $deposito): void
    {
        $r = mt_rand(1, 100);
        $pjVenda = $r <= 25;
        $cliente = $pjVenda ? $pj[mt_rand(0, count($pj) - 1)] : (mt_rand(1, 100) <= 55 ? $pf[mt_rand(0, count($pf) - 1)] : null);
        $nItens = mt_rand(1, $pjVenda ? 5 : 3);
        $itens = [];
        $usados = [];
        $somaPeso = array_sum(array_map(static fn (array $p): int => $p['peso'], $produtos));
        for ($k = 0; $k < $nItens; $k++) {
            $alvo = mt_rand(1, $somaPeso);
            foreach ($produtos as $i => $p) {
                $alvo -= $p['peso'];
                if ($alvo <= 0) {
                    break;
                }
            }
            if (isset($usados[$i])) {
                continue;
            }
            $usados[$i] = true;
            $saldo = Estoque::saldo($p['id'], $deposito)['disponivel'];
            $qtd = ($pjVenda ? mt_rand(2, 8) : mt_rand(1, 3)) * 1000;
            if ($p['kg']) {
                $qtd = mt_rand(500, 3000);
            }
            if ($saldo < $qtd) {
                continue;
            }
            $itens[] = ['produto_id' => $p['id'], 'quantidade' => $qtd, 'desconto_percentual' => $pjVenda && mt_rand(0, 2) === 0 ? 50000 : 0];
        }
        if (mt_rand(1, 100) <= 6) {
            $itens[] = ['produto_id' => $servicos[mt_rand(0, 1)], 'quantidade' => 1000];
        }
        if (!$itens) {
            return;
        }
        $vendedor = $pjVenda ? $vendedores[2] : $vendedores[mt_rand(0, 1)];
        $vid = Vendas::salvar(null, ['tipo' => 'PEDIDO', 'cliente_id' => $cliente, 'vendedor_id' => $vendedor, 'deposito_id' => $deposito, 'data_emissao' => $data, 'itens' => $itens, 'demo' => 1]);
        $total = Dec::cents((string) DB::val('SELECT total FROM vendas WHERE id = ?', [$vid]));
        $p = mt_rand(1, 100);
        if ($cliente === null) {
            $parcelas = [['forma_pagamento_id' => $p <= 45 ? $forma('PIX') : ($p <= 70 ? $forma('DINHEIRO') : ($p <= 85 ? $forma('CARTAO_DEBITO') : $forma('CARTAO_CREDITO'))), 'valor' => $total, 'parcelas' => 1]];
        } elseif ($pjVenda) {
            $parcelas = $p <= 70 ? [['forma_pagamento_id' => $forma('BOLETO'), 'valor' => $total, 'parcelas' => $total > 150_000 ? 2 : 1]] : [['forma_pagamento_id' => $forma('PIX'), 'valor' => $total]];
        } else {
            $parcelas = [['forma_pagamento_id' => $p <= 35 ? $forma('PIX') : ($p <= 50 ? $forma('DINHEIRO') : ($p <= 65 ? $forma('CARTAO_DEBITO') : $forma('CARTAO_CREDITO'))), 'valor' => $total, 'parcelas' => $total > 30_000 ? mt_rand(1, 3) : 1]];
        }
        Vendas::faturar($vid, ['data' => $data, 'parcelas' => $parcelas]);
        if ($off < -3 && mt_rand(1, 100) <= 70) {
            Vendas::entregar($vid);
        }
    }

    /**
     * Remove os dados de demonstração (antes de começar a usar de verdade). Só é permitido
     * enquanto nenhum período foi fechado.
     * @return array<string,int>
     */
    public static function removerDemonstracao(string $motivo): array
    {
        if (DB::val('SELECT 1 FROM empresas_unidades WHERE fechado_ate IS NOT NULL LIMIT 1')) {
            throw ValidationException::one('demo', 'Já existe período fechado; os dados de demonstração não podem mais ser removidos.');
        }
        if (!Auth::isAdmin()) {
            throw new HttpException(403, 'Somente administradores podem remover os dados de demonstração.');
        }
        return DB::tx(static function () use ($motivo): array {
            $n = [];
            $vendas = array_map('intval', DB::col('SELECT id FROM vendas WHERE demo = 1'));
            $compras = array_map('intval', DB::col('SELECT id FROM compras WHERE demo = 1'));
            $bens = array_map('intval', DB::col("SELECT id FROM bens WHERE codigo LIKE 'DEMO-%'"));
            $produtos = array_map('intval', DB::col('SELECT id FROM produtos WHERE demo = 1'));
            $parceiros = array_map('intval', DB::col('SELECT id FROM parceiros WHERE demo = 1'));
            $lanc = array_map('intval', DB::col('SELECT id FROM lancamentos WHERE demo = 1'));
            if ($bens) {
                $lanc = array_merge($lanc, array_map('intval', DB::col("SELECT id FROM lancamentos WHERE origem = 'DEPRECIACAO' AND origem_id IN (" . DB::in($bens) . ')', $bens)));
            }
            if ($vendas) {
                $lanc = array_merge($lanc, array_map('intval', DB::col("SELECT id FROM lancamentos WHERE origem = 'VENDA' AND origem_id IN (" . DB::in($vendas) . ')', $vendas)));
            }
            if ($compras) {
                $lanc = array_merge($lanc, array_map('intval', DB::col("SELECT id FROM lancamentos WHERE origem = 'COMPRA' AND origem_id IN (" . DB::in($compras) . ')', $compras)));
            }
            $lanc = array_values(array_unique($lanc));
            $del = static function (string $sql, array $ids) use (&$n): void {
                if (!$ids) {
                    return;
                }
                foreach (array_chunk($ids, 500) as $chunk) {
                    DB::exec(sprintf($sql, DB::in($chunk)), $chunk);
                }
            };
            if ($lanc) {
                $liqs = [];
                foreach (array_chunk($lanc, 500) as $chunk) {
                    $liqs = array_merge($liqs, array_map('intval', DB::col('SELECT id FROM lancamentos_liquidacoes WHERE lancamento_id IN (' . DB::in($chunk) . ')', $chunk)));
                }
                $ajustes = [];
                foreach (array_chunk($liqs, 500) as $chunk) {
                    $ajustes = array_merge($ajustes, array_map('intval', DB::col("SELECT id FROM lancamentos WHERE origem = 'BAIXA' AND origem_id IN (" . DB::in($chunk) . ')', $chunk)));
                }
                $lanc = array_values(array_unique(array_merge($lanc, $ajustes)));
                $del('DELETE FROM conciliacoes WHERE liquidacao_id IN (%s)', $liqs);
                $del('UPDATE lancamentos_liquidacoes SET estorno_de_id = NULL WHERE id IN (%s)', $liqs);
                $del('DELETE FROM lancamentos_liquidacoes WHERE id IN (%s)', $liqs);
                $del('UPDATE vendas_parcelas SET lancamento_id = NULL WHERE lancamento_id IN (%s)', $lanc);
                $del('UPDATE compras_parcelas SET lancamento_id = NULL WHERE lancamento_id IN (%s)', $lanc);
                $del('UPDATE solicitacoes_despesa SET lancamento_id = NULL WHERE lancamento_id IN (%s)', $lanc);
                $del('DELETE FROM depreciacoes WHERE lancamento_id IN (%s)', $lanc);
                $del('DELETE FROM lancamentos_rateio WHERE lancamento_id IN (%s)', $lanc);
                $del('UPDATE lancamentos SET estorno_de_id = NULL WHERE id IN (%s)', $lanc);
                $del('DELETE FROM lancamentos WHERE id IN (%s)', $lanc);
            }
            $n['lancamentos'] = count($lanc);
            $del('DELETE FROM oportunidades WHERE venda_id IN (%s)', $vendas);
            DB::exec('DELETE FROM oportunidades WHERE demo = 1');
            if ($vendas) {
                $del('UPDATE nfes SET venda_id = NULL WHERE venda_id IN (%s)', $vendas);
            }
            $del('DELETE FROM vendas WHERE id IN (%s)', $vendas);
            $n['vendas'] = count($vendas);
            $del('UPDATE nfe_importacoes SET compra_id = NULL, status = \'PENDENTE\' WHERE compra_id IN (%s)', $compras);
            $del('DELETE FROM compras WHERE id IN (%s)', $compras);
            $n['compras'] = count($compras);
            if ($produtos) {
                $del('UPDATE estoque_movimentos SET estorno_de_id = NULL WHERE produto_id IN (%s)', $produtos);
                $del('DELETE FROM estoque_movimentos WHERE produto_id IN (%s)', $produtos);
                $del('DELETE FROM estoque_saldos WHERE produto_id IN (%s)', $produtos);
                $del('DELETE FROM inventarios_itens WHERE produto_id IN (%s)', $produtos);
                $del('DELETE FROM tabelas_preco_itens WHERE produto_id IN (%s)', $produtos);
                $del('DELETE FROM produtos WHERE id IN (%s)', $produtos);
            }
            $n['produtos'] = count($produtos);
            DB::exec("DELETE FROM categorias_produto WHERE id NOT IN (SELECT categoria_id FROM produtos WHERE categoria_id IS NOT NULL) AND nome IN ('Ferramentas elétricas','Ferramentas manuais','EPI — proteção individual','Fixação','Acessórios e consumíveis','Serviços')");
            if ($bens) {
                $del('DELETE FROM emprestimos WHERE bem_id IN (%s)', $bens);
                $del('DELETE FROM manutencoes WHERE bem_id IN (%s)', $bens);
                $del('DELETE FROM depreciacoes WHERE bem_id IN (%s)', $bens);
                $del('DELETE FROM bens WHERE id IN (%s)', $bens);
            }
            $n['bens'] = count($bens);
            $del('DELETE FROM parceiros_contatos WHERE parceiro_id IN (%s)', $parceiros);
            $del('DELETE FROM parceiros WHERE id IN (%s)', $parceiros);
            $n['parceiros'] = count($parceiros);
            DB::exec("DELETE FROM transferencias WHERE descricao = 'Depósito do dinheiro do caixa no banco'");
            DB::exec("DELETE FROM orcamentos_versoes WHERE nome LIKE '%(demonstração)'");
            DB::exec("DELETE FROM metas_vendas WHERE vendedor_id IN (SELECT id FROM usuarios WHERE email LIKE '%.demo@exemplo.invalid')");
            Audit::record('configuracoes', 'demonstracao', 'REMOVER_DEMONSTRACAO', null, $n, $motivo);
            return $n;
        });
    }
}
