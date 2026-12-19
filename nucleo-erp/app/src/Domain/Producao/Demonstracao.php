<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Domain\Estoque;
use Erp\Platform\Empresa;

/**
 * Dados de demonstração da produção (demo = 1): recursos ligados às máquinas DEMO-PAT-*, OPs dos pedidos de molde/estampo
 * em vários estágios, apontamentos e requisições coerentes com as datas, todos em período aberto.
 */
final class Demonstracao
{
    /** @var array<int,string> */
    private static array $livreRec = [];
    /** @var array<int,string> */
    private static array $livreCol = [];

    /** @return array<string,int> contagens criadas */
    public static function gerar(): array
    {
        if (DB::val('SELECT 1 FROM producao_ordens WHERE empresa_id = ? AND demo = 1 LIMIT 1', [Empresa::id()])) {
            return ['recursos' => 0, 'ordens' => 0, 'apontamentos' => 0, 'requisicoes' => 0];
        }
        self::$livreRec = self::$livreCol = [];
        Roteiros::garantirPadroes();
        $rec = self::recursos();
        $colab = self::colaboradores();
        $roteiros = array_column(Roteiros::listar(), 'id', 'nome');
        $forn = (int) DB::val('SELECT id FROM parceiros WHERE fornecedor = 1 AND ativo = 1 ORDER BY demo DESC, id LIMIT 1');
        $mats = DB::all("SELECT id, codigo FROM produtos WHERE codigo IN ('MAT-001','MAT-002','MAT-003','MAT-004','FER-001','FER-002')");
        $mat = array_column($mats, 'id', 'codigo');
        $clientes = DB::col('SELECT id FROM parceiros WHERE cliente = 1 AND ativo = 1 ORDER BY demo DESC, id LIMIT 8');
        $hoje = date('Y-m-d');
        $ontem = date('Y-m-d', strtotime('-1 day'));
        $ctx = ['rec' => $rec, 'colab' => $colab, 'forn' => $forn, 'mat' => $mat, 'ontem' => $ontem];

        // Pedidos entregues: OPs concluídas com o custo real gravado nos itens.
        $entregues = DB::all(
            "SELECT i.id AS item_id, i.venda_id, v.data_emissao, p.codigo FROM vendas_itens i JOIN vendas v ON v.id = i.venda_id JOIN produtos p ON p.id = i.produto_id
             WHERE v.empresa_id = ? AND v.status = 'ENTREGUE' AND p.codigo REGEXP '^(MLD|PEC)' AND NOT EXISTS (SELECT 1 FROM producao_ordens po WHERE po.venda_item_id = i.id AND po.status <> 'CANCELADA') ORDER BY v.data_emissao, v.id LIMIT 5",
            [Empresa::id()]
        );
        $fatores = [90, 108, 125, 97, 115];
        foreach ($entregues as $k => $x) {
            $rot = match (true) { str_starts_with($x['codigo'], 'PEC') => 'Peça usinada', $x['codigo'] === 'MLD-002' => 'Estampo progressivo', $x['codigo'] === 'MLD-003' => 'Dispositivo', default => 'Molde de injeção' };
            $inicio = max($x['data_emissao'], date('Y-m-d', strtotime('-80 days')));
            $id = Ordens::salvar(null, ['venda_id' => $x['venda_id'], 'item_id' => $x['item_id'], 'roteiro_id' => $roteiros[$rot] ?? null, 'prazo_entrega' => date('Y-m-d', strtotime($inicio . ' +60 days')),
                'prioridade' => 'NORMAL'], null, ['ignorar_status_pedido' => true, 'demo' => 1]);
            self::encolher($id);
            Ordens::liberar($id);
            $feito = self::executar($id, $inicio, $fatores[$k] / 100, 999, $ctx);
            if ($feito) {
                self::concluirDemo($id);
            }
        }

        // Pedidos aprovados: OPs em andamento.
        $aprovados = DB::all(
            "SELECT i.id AS item_id, i.venda_id, v.data_emissao, p.codigo FROM vendas_itens i JOIN vendas v ON v.id = i.venda_id JOIN produtos p ON p.id = i.produto_id
             WHERE v.empresa_id = ? AND v.status = 'APROVADO' AND p.codigo REGEXP '^(MLD|PEC)' AND NOT EXISTS (SELECT 1 FROM producao_ordens po WHERE po.venda_item_id = i.id AND po.status <> 'CANCELADA') ORDER BY v.data_emissao, v.id LIMIT 2",
            [Empresa::id()]
        );
        foreach ($aprovados as $k => $x) {
            $rot = $x['codigo'] === 'MLD-002' ? 'Estampo progressivo' : 'Molde de injeção';
            $id = Ordens::salvar(null, ['venda_id' => $x['venda_id'], 'item_id' => $x['item_id'], 'roteiro_id' => $roteiros[$rot] ?? null, 'prioridade' => $k === 0 ? 'ALTA' : 'NORMAL',
                'materiais' => self::materiaisPrevistos($mat, 60)], null, ['demo' => 1]);
            self::encolher($id);
            Ordens::liberar($id);
            self::executar($id, max($x['data_emissao'], date('Y-m-d', strtotime('-16 days'))), 1.05, $k === 0 ? 3 : 2, $ctx);
            self::reprogramar($id, $k * 3);
        }

        // OPs avulsas em outros estágios.
        $cli = static fn (int $i): ?int => $clientes[$i % max(1, count($clientes))] ?? null;
        $a = Ordens::salvar(null, ['descricao' => 'Manutenção de molde — reparo de cavidade e extratores', 'cliente_id' => $cli(0), 'quantidade' => '1', 'roteiro_id' => $roteiros['Manutenção de molde'] ?? null,
            'prazo_entrega' => date('Y-m-d', strtotime('+3 days')), 'prioridade' => 'ALTA', 'valor_venda' => '9800,00'], null, ['demo' => 1]);
        self::encolher($a);
        Ordens::liberar($a);
        self::executar($a, date('Y-m-d', strtotime('-8 days')), 1.0, 4, $ctx);
        self::reprogramar($a, 0);
        Ordens::enviarTryOut($a);

        $b = Ordens::salvar(null, ['descricao' => 'Peça usinada conforme desenho — lote de 40 buchas', 'cliente_id' => $cli(1), 'quantidade' => '40', 'roteiro_id' => $roteiros['Peça usinada'] ?? null,
            'prazo_entrega' => date('Y-m-d', strtotime('-4 days')), 'prioridade' => 'URGENTE', 'valor_venda' => '11600,00', 'materiais' => self::materiaisPrevistos($mat, 25)], null, ['demo' => 1]);
        self::encolher($b);
        Ordens::liberar($b);
        self::executar($b, date('Y-m-d', strtotime('-10 days')), 1.2, 1, $ctx);
        self::reprogramar($b, 0);

        $c = Ordens::salvar(null, ['descricao' => 'Dispositivo de controle dimensional — suporte de eixo', 'cliente_id' => $cli(2), 'quantidade' => '1', 'roteiro_id' => $roteiros['Dispositivo'] ?? null,
            'prazo_entrega' => date('Y-m-d', strtotime('+25 days')), 'valor_venda' => '14500,00'], null, ['demo' => 1]);
        self::encolher($c);
        Ordens::liberar($c);
        self::executar($c, date('Y-m-d', strtotime('-6 days')), 1.0, 1, $ctx);
        self::reprogramar($c, 7);
        Ordens::pausar($c, 'Aguardando aprovação do desenho pelo cliente');

        Ordens::salvar(null, ['descricao' => 'Molde de injeção — tampa técnica 4 cavidades', 'cliente_id' => $cli(3), 'quantidade' => '1', 'roteiro_id' => $roteiros['Molde de injeção'] ?? null,
            'prazo_entrega' => date('Y-m-d', strtotime('+70 days')), 'prioridade' => 'URGENTE', 'valor_venda' => '96000,00', 'materiais' => self::materiaisPrevistos($mat, 120)], null, ['demo' => 1]);

        $e = Ordens::salvar(null, ['descricao' => 'Estampo de corte e dobra — suporte de fixação', 'cliente_id' => $cli(4), 'quantidade' => '1', 'roteiro_id' => $roteiros['Estampo progressivo'] ?? null,
            'prazo_entrega' => date('Y-m-d', strtotime('+14 days')), 'prioridade' => 'ALTA', 'valor_venda' => '38000,00'], null, ['demo' => 1]);
        self::encolher($e);
        Ordens::liberar($e);
        self::reprogramar($e, 1);

        return [
            'recursos' => count($rec), 'ordens' => (int) DB::val('SELECT COUNT(*) FROM producao_ordens WHERE demo = 1 AND empresa_id = ?', [Empresa::id()]),
            'apontamentos' => (int) DB::val('SELECT COUNT(*) FROM producao_apontamentos WHERE demo = 1 AND empresa_id = ?', [Empresa::id()]),
            'requisicoes' => (int) DB::val('SELECT COUNT(*) FROM producao_requisicoes WHERE demo = 1 AND empresa_id = ?', [Empresa::id()]),
        ];
    }

    /** @return array<string,int> */
    public static function remover(): array
    {
        $emp = Empresa::id();
        return DB::tx(static function () use ($emp): array {
            $ordens = DB::col('SELECT id FROM producao_ordens WHERE empresa_id = ? AND demo = 1', [$emp]);
            $n = ['apontamentos' => 0, 'requisicoes' => 0, 'ordens' => count($ordens), 'recursos' => 0];
            if ($ordens) {
                $in = DB::in($ordens);
                // Devolve ao estoque o que as requisições de demonstração consumiram.
                foreach (DB::col('SELECT estoque_movimento_id FROM producao_requisicoes WHERE ordem_id IN (' . $in . ') AND estornado = 0 AND estoque_movimento_id IS NOT NULL', $ordens) as $mov) {
                    Estoque::estornar((int) $mov, 'Remoção dos dados de demonstração da produção');
                }
                DB::exec('UPDATE vendas_itens SET custo_unitario = NULL WHERE id IN (SELECT venda_item_id FROM producao_ordens WHERE id IN (' . $in . ') AND venda_item_id IS NOT NULL)', $ordens);
                $n['apontamentos'] = DB::exec('DELETE FROM producao_apontamentos WHERE ordem_id IN (' . $in . ')', $ordens);
                $n['requisicoes'] = DB::exec('DELETE FROM producao_requisicoes WHERE ordem_id IN (' . $in . ')', $ordens);
                DB::exec("DELETE r FROM lancamentos_rateio r JOIN lancamentos l ON l.id = r.lancamento_id WHERE l.origem = 'PRODUCAO' AND l.demo = 1 AND l.origem_id IN (" . $in . ')', $ordens);
                DB::exec("DELETE FROM lancamentos WHERE origem = 'PRODUCAO' AND demo = 1 AND origem_id IN (" . $in . ')', $ordens);
                DB::exec('DELETE FROM producao_ordens_materiais WHERE ordem_id IN (' . $in . ')', $ordens);
                DB::exec('DELETE FROM producao_ordens_etapas WHERE ordem_id IN (' . $in . ')', $ordens);
                DB::exec('DELETE FROM producao_ordens WHERE id IN (' . $in . ')', $ordens);
            }
            DB::exec('DELETE FROM producao_roteiros_etapas WHERE recurso_id IN (SELECT id FROM producao_recursos WHERE demo = 1 AND empresa_id = ?)', [$emp]);
            $n['recursos'] = DB::exec('DELETE FROM producao_recursos WHERE empresa_id = ? AND demo = 1', [$emp]);
            return $n;
        });
    }

    /** @return array<string,int> código => id */
    private static function recursos(): array
    {
        $defs = [
            ['CNC-01', 'Centro de usinagem CNC 1.020 × 520', 'MAQUINA', 'DEMO-PAT-001', '3.2', '185.00'],
            ['CNC-02', 'Centro de usinagem CNC compacto 4 eixos', 'MAQUINA', 'DEMO-PAT-016', '3.2', '165.00'],
            ['EDM-01', 'Eletroerosão por penetração', 'MAQUINA', 'DEMO-PAT-002', '3.3', '150.00'],
            ['EDM-02', 'Eletroerosão a fio', 'MAQUINA', 'DEMO-PAT-003', '3.3', '160.00'],
            ['RET-01', 'Retífica plana tangencial', 'MAQUINA', 'DEMO-PAT-004', '3.4', '120.00'],
            ['FRE-01', 'Fresadora ferramenteira', 'MAQUINA', 'DEMO-PAT-005', '3.5', '95.00'],
            ['TOR-01', 'Torno mecânico universal', 'MAQUINA', 'DEMO-PAT-006', '3.5', '90.00'],
            ['CAD-01', 'Estação CAD/CAM', 'POSTO', 'DEMO-PAT-008', '3.1', '130.00'],
            ['BAN-01', 'Bancada de ajustagem e montagem', 'POSTO', null, '3.5', '85.00'],
            ['TRY-01', 'Posto de try-out e inspeção', 'POSTO', 'DEMO-PAT-017', '3.6', '140.00'],
            ['TER-01', 'Tratamento térmico (terceiro)', 'TERCEIRO', null, '3.2', '0.00'],
        ];
        $cc = array_column(DB::all('SELECT id, codigo FROM centros_custo WHERE empresa_id = ?', [Empresa::raiz()]), 'id', 'codigo');
        $bens = array_column(DB::all('SELECT id, codigo FROM bens WHERE empresa_id = ?', [Empresa::id()]), 'id', 'codigo');
        $out = [];
        foreach ($defs as [$cod, $nome, $tipo, $bem, $centro, $custo]) {
            $existe = DB::val('SELECT id FROM producao_recursos WHERE empresa_id = ? AND codigo = ?', [Empresa::id(), $cod]);
            if ($existe) {
                $out[$cod] = (int) $existe;
                continue;
            }
            $id = Recursos::salvar(null, ['codigo' => $cod, 'nome' => $nome, 'tipo' => $tipo, 'centro_custo_id' => $cc[$centro] ?? 0, 'bem_id' => $bem !== null ? ($bens[$bem] ?? null) : null,
                'capacidade_min_dia' => 480, 'dias_trabalho' => ['1', '2', '3', '4', '5'], 'custo_hora' => $custo]);
            DB::update('producao_recursos', ['demo' => 1], 'id = ?', [$id]);
            $out[$cod] = $id;
        }
        return $out;
    }

    /** @return array<int,int> centro de custo => colaborador */
    private static function colaboradores(): array
    {
        $out = [];
        foreach (DB::all('SELECT id, centro_custo_id FROM colaboradores WHERE empresa_id = ? AND ativo = 1 ORDER BY demo DESC, id', [Empresa::raiz()]) as $c) {
            $out[(int) $c['centro_custo_id']] ??= (int) $c['id'];
        }
        return $out;
    }

    /** @param array<string,int> $mat @return list<array{produto_id:int,quantidade:string}> */
    private static function materiaisPrevistos(array $mat, int $kg): array
    {
        $out = [];
        foreach ([['MAT-001', $kg], ['MAT-004', (int) ($kg / 8)], ['FER-001', 3]] as [$cod, $q]) {
            if (isset($mat[$cod]) && $q > 0) {
                $out[] = ['produto_id' => $mat[$cod], 'quantidade' => (string) $q];
            }
        }
        return $out;
    }

    /**
     * Apontamentos sequenciais nas primeiras $quantas etapas (a última pode ficar em andamento) com consumo de material e terceiros.
     * @param array<string,mixed> $ctx @return bool true se todas as etapas pedidas foram apontadas por completo
     */
    private static function executar(int $ordemId, string $desde, float $fator, int $quantas, array $ctx): bool
    {
        $etapas = DB::all('SELECT e.*, r.codigo AS rcod, r.tipo AS rtipo, r.centro_custo_id AS rcc FROM producao_ordens_etapas e LEFT JOIN producao_recursos r ON r.id = e.recurso_id WHERE e.ordem_id = ? ORDER BY e.sequencia', [$ordemId]);
        $cursor = $desde;
        $completo = true;
        foreach (array_slice($etapas, 0, $quantas) as $i => $e) {
            if ($e['recurso_id'] === null) {
                continue;
            }
            if ($e['rtipo'] === 'TERCEIRO') {
                if ($ctx['forn'] > 0) {
                    try {
                        Terceiros::lancar($ordemId, ['fornecedor_id' => $ctx['forn'], 'valor' => '1.450,00', 'descricao' => $e['operacao'] . ' do ferramental', 'etapa_id' => $e['id'],
                            'data_competencia' => min($cursor, $ctx['ontem']), 'demo' => 1]);
                    } catch (ValidationException) {
                    }
                }
                Ordens::concluirEtapa((int) $e['id']);
                $cursor = min(Calendario::somar($cursor, 5), $ctx['ontem']);
                continue;
            }
            $col = $ctx['colab'][(int) $e['rcc']] ?? (int) (reset($ctx['colab']) ?: 0);
            if ($col === 0) {
                continue;
            }
            $min = (int) round((int) $e['minutos_previstos'] * $fator);
            $fim = self::apontar($ordemId, (int) $e['id'], (int) $e['recurso_id'], $col, $min, $cursor, $ctx['ontem']);
            if ($fim === null || $fim['restante'] > 0) {
                $completo = false;
                break;
            }
            $cursor = substr($fim['fim'], 0, 10);
            if ($i === 0 || str_contains(mb_strtolower((string) $e['operacao']), 'desbaste') || str_contains(mb_strtolower((string) $e['operacao']), 'usinagem')) {
                self::consumir($ordemId, (int) $e['id'], $ctx, $cursor);
            }
            if ($i < $quantas - 1 || $quantas >= 999) {
                Ordens::concluirEtapa((int) $e['id']);
            }
        }
        return $completo && $quantas >= 999;
    }

    /** @param array<string,mixed> $ctx */
    private static function consumir(int $ordemId, int $etapaId, array $ctx, string $data): void
    {
        foreach ([['MAT-001', '38,5'], ['FER-001', '2']] as [$cod, $q]) {
            if (!isset($ctx['mat'][$cod])) {
                continue;
            }
            try {
                Requisicoes::requisitar($ordemId, ['produto_id' => $ctx['mat'][$cod], 'quantidade' => $q, 'etapa_id' => $etapaId, 'data' => min($data, $ctx['ontem']), 'demo' => 1]);
            } catch (ValidationException) {
                // sem saldo suficiente no estoque de demonstração: segue sem o consumo
            }
        }
    }

    /** @return array{fim:string,restante:int}|null */
    private static function apontar(int $ordemId, int $etapaId, int $recursoId, int $colabId, int $minutos, string $desde, string $limite): ?array
    {
        $restante = $minutos;
        $ultimo = null;
        $dia = Calendario::proximoUtil($desde);
        $guarda = 0;
        while ($restante > 0 && $guarda++ < 400) {
            $ini = self::livre($recursoId, $colabId, $dia . ' 08:00:00');
            $d = substr($ini, 0, 10);
            if (!Calendario::trabalha($d, '12345') || substr($ini, 11, 5) >= '17:00') {
                $dia = Calendario::proximoUtil(Calendario::somar($d, 1));
                continue;
            }
            if ($d > $limite) {
                break;
            }
            $ateFim = (int) ((strtotime($d . ' 17:00:00') - strtotime($ini)) / 60);
            $chunk = min($restante, 480, $ateFim);
            if ($chunk <= 0) {
                $dia = Calendario::proximoUtil(Calendario::somar($d, 1));
                continue;
            }
            $fim = date('Y-m-d H:i:s', strtotime($ini) + $chunk * 60);
            Apontamentos::lancar(['ordem_id' => $ordemId, 'etapa_id' => $etapaId, 'recurso_id' => $recursoId, 'colaborador_id' => $colabId, 'inicio' => $ini, 'fim' => $fim,
                'tipo' => 'PRODUCAO', 'demo' => 1]);
            $ultimo = $fim;
            $restante -= $chunk;
            $dia = $d;
        }
        return $ultimo === null ? null : ['fim' => $ultimo, 'restante' => $restante];
    }

    /** Primeiro instante a partir de $ini em que a máquina e o operador estão livres (ignora apontamentos já gravados). */
    private static function livre(int $recursoId, int $colabId, string $ini): string
    {
        for ($i = 0; $i < 200; $i++) {
            $fim = DB::val(
                'SELECT MAX(fim) FROM producao_apontamentos WHERE estornado = 0 AND (recurso_id = ? OR colaborador_id = ?) AND fim > ? AND inicio < ?',
                [$recursoId, $colabId, $ini, date('Y-m-d H:i:s', strtotime($ini) + 60)]
            );
            if ($fim === null) {
                return $ini;
            }
            $ini = (string) $fim;
        }
        return $ini;
    }

    /** Reprograma as etapas pendentes a partir da segunda-feira da semana (+ deslocamento), para a grade não ficar vazia. */
    private static function reprogramar(int $ordemId, int $deslocamento): void
    {
        DB::exec("UPDATE producao_ordens_etapas SET inicio_prog = NULL, fim_prog = NULL WHERE ordem_id = ? AND status <> 'CONCLUIDA'", [$ordemId]);
        Programacao::sequenciar($ordemId, Calendario::somar(Calendario::segunda(date('Y-m-d')), $deslocamento));
    }

    /** Ferramental de demonstração é menor que o roteiro-modelo: reduz as horas previstas (o orçado é recalculado ao liberar). */
    private static function encolher(int $ordemId): void
    {
        DB::exec('UPDATE producao_ordens_etapas SET minutos_previstos = ROUND(minutos_previstos * 0.45) WHERE ordem_id = ?', [$ordemId]);
    }

    private static function concluirDemo(int $ordemId): void
    {
        foreach (DB::col("SELECT id FROM producao_ordens_etapas WHERE ordem_id = ? AND status <> 'CONCLUIDA'", [$ordemId]) as $e) {
            Ordens::concluirEtapa((int) $e);
        }
        Ordens::concluir($ordemId);
    }
}
