<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Estoque;
use Erp\Platform\Audit;
use Erp\Platform\Empresa;
use Erp\Platform\Numeracao;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Ordens de produção de moldes, matrizes e peças: abertura (avulsa ou a partir do pedido), roteiro de etapas,
 * materiais previstos, ciclo de vida e conclusão com custo real gravado no item do pedido.
 */
final class Ordens
{
    /** @var array<string,array{0:string,1:string}> */
    public const STATUS = [
        'PLANEJADA' => ['Planejada', 'gray'], 'LIBERADA' => ['Liberada', 'blue'], 'EM_PRODUCAO' => ['Em produção', 'indigo'],
        'PAUSADA' => ['Pausada', 'yellow'], 'EM_TRY_OUT' => ['Em try-out', 'purple'], 'CONCLUIDA' => ['Concluída', 'green'], 'CANCELADA' => ['Cancelada', 'red'],
    ];
    public const ATIVAS = ['PLANEJADA', 'LIBERADA', 'EM_PRODUCAO', 'PAUSADA', 'EM_TRY_OUT'];
    public const PRIORIDADES = ['BAIXA' => 'Baixa', 'NORMAL' => 'Normal', 'ALTA' => 'Alta', 'URGENTE' => 'Urgente'];
    public const STATUS_ETAPA = ['PENDENTE' => ['Pendente', 'gray'], 'EM_ANDAMENTO' => ['Em andamento', 'indigo'], 'CONCLUIDA' => ['Concluída', 'green']];

    /**
     * Cria ou altera a OP (cabeçalho, etapas e materiais previstos).
     * @param array<string,mixed> $in
     * @param array<string,mixed> $opcoes ignorar_status_pedido (dados de demonstração), demo
     */
    public static function salvar(?int $id, array $in, ?int $versao = null, array $opcoes = []): int
    {
        return DB::tx(static function () use ($id, $in, $versao, $opcoes): int {
            $empresaId = Empresa::id();
            $atual = $id !== null ? self::travar($id) : null;
            if ($atual !== null) {
                if (!in_array($atual['status'], self::ATIVAS, true)) {
                    throw new HttpException(409, 'Ordem ' . mb_strtolower(self::STATUS[$atual['status']][0]) . ' não pode mais ser alterada.');
                }
                if ($versao !== null && (int) $atual['versao'] !== $versao) {
                    throw new HttpException(409, 'Esta ordem foi alterada por outra pessoa enquanto você editava. Recarregue a página e refaça a alteração.');
                }
            }
            $erros = [];
            $origem = null;
            if ($atual === null && (int) ($in['item_id'] ?? 0) > 0) {
                $origem = self::itemDoPedido((int) $in['item_id'], (int) ($in['venda_id'] ?? 0), (bool) ($opcoes['ignorar_status_pedido'] ?? false));
            }

            $descricao = trim((string) ($in['descricao'] ?? ($origem['descricao'] ?? '')));
            if (mb_strlen($descricao) < 3) {
                $erros['descricao'] = 'Descreva o que será produzido (mínimo 3 caracteres).';
            }
            $qtdTxt = $in['quantidade'] ?? ($origem !== null ? Dec::qty($origem['quantidade']) : '1');
            $qtd = Dec::parse(is_scalar($qtdTxt) ? (string) $qtdTxt : '', 3);
            if ($qtd === null || $qtd <= 0) {
                $erros['quantidade'] = 'Informe uma quantidade maior que zero.';
            }
            $prioridade = (string) ($in['prioridade'] ?? 'NORMAL');
            if (!isset(self::PRIORIDADES[$prioridade])) {
                $erros['prioridade'] = 'Prioridade inválida.';
            }
            $prazo = trim((string) ($in['prazo_entrega'] ?? ($origem['prazo'] ?? '')));
            if ($prazo !== '' && !self::dataValida($prazo)) {
                $erros['prazo_entrega'] = 'Data de prazo inválida.';
            }
            $cliente = $atual !== null ? ($atual['cliente_id'] !== null ? (int) $atual['cliente_id'] : null) : ($origem['cliente_id'] ?? ((int) ($in['cliente_id'] ?? 0) ?: null));
            if ($cliente !== null && !DB::val('SELECT 1 FROM parceiros WHERE id = ? AND cliente = 1', [$cliente])) {
                $erros['cliente_id'] = 'Cliente inválido.';
            }
            $produto = $atual !== null ? ($atual['produto_id'] !== null ? (int) $atual['produto_id'] : null) : ($origem['produto_id'] ?? ((int) ($in['produto_id'] ?? 0) ?: null));
            $roteiro = (int) ($in['roteiro_id'] ?? 0) ?: null;
            if ($roteiro !== null && !DB::val('SELECT 1 FROM producao_roteiros WHERE id = ? AND empresa_id = ?', [$roteiro, $empresaId])) {
                $erros['roteiro_id'] = 'Roteiro inválido.';
            }
            $resp = (int) ($in['responsavel_id'] ?? 0) ?: null;
            if ($resp !== null && !DB::val('SELECT 1 FROM usuarios WHERE id = ? AND ativo = 1', [$resp])) {
                $erros['responsavel_id'] = 'Responsável inválido.';
            }

            // Etapas: do formulário; sem etapas informadas na criação, vêm do roteiro escolhido.
            $linhas = isset($in['etapas']) && is_array($in['etapas']) ? array_values($in['etapas']) : [];
            if ($atual === null && !$linhas && $roteiro !== null) {
                $linhas = Roteiros::etapasParaOrdem($roteiro);
            }
            $etapas = self::normalizarEtapas($linhas, $atual !== null ? (int) $atual['id'] : null, $erros);
            $materiais = self::normalizarMateriais(isset($in['materiais']) && is_array($in['materiais']) ? array_values($in['materiais']) : [], $erros);
            if ($erros) {
                throw new ValidationException($erros, 'Verifique os campos destacados.');
            }

            $dados = [
                'descricao' => mb_substr($descricao, 0, 200), 'quantidade' => Dec::qty((int) $qtd), 'prioridade' => $prioridade,
                'prazo_entrega' => $prazo !== '' ? $prazo : null, 'roteiro_id' => $roteiro, 'responsavel_id' => $resp,
                'observacoes' => trim((string) ($in['observacoes'] ?? '')) ?: null,
            ];
            $congelado = $atual !== null && $atual['status'] !== 'PLANEJADA';
            if (!$congelado) {
                $o = self::calcularOrcado($etapas, $materiais);
                $dados += ['orcado_minutos' => $o['minutos'], 'orcado_horas_valor' => Dec::money($o['horas']), 'orcado_material' => Dec::money($o['material']), 'orcado_terceiros' => Dec::money($o['terceiros'])];
            }
            if ($atual === null) {
                $dados += [
                    'empresa_id' => $empresaId, 'numero' => self::proximoNumero(), 'venda_id' => $origem['venda_id'] ?? null, 'venda_item_id' => $origem['item_id'] ?? null,
                    'cliente_id' => $cliente, 'produto_id' => $produto, 'status' => 'PLANEJADA', 'data_abertura' => date('Y-m-d'),
                    'valor_venda' => isset($origem['valor']) ? Dec::money((int) $origem['valor']) : (isset($in['valor_venda']) && Dec::parse((string) $in['valor_venda'], 2) ? Dec::money((int) Dec::parse((string) $in['valor_venda'], 2)) : null),
                    'demo' => (int) (bool) ($opcoes['demo'] ?? 0),
                ];
                $novoId = Repo::insert('producao_ordens', $dados);
                self::gravarEtapas($novoId, $etapas, false);
                self::gravarMateriais($novoId, $materiais);
                return $novoId;
            }
            Repo::update('producao_ordens', (int) $atual['id'], $dados, $versao);
            self::gravarEtapas((int) $atual['id'], $etapas, true);
            self::gravarMateriais((int) $atual['id'], $materiais);
            return (int) $atual['id'];
        });
    }

    /**
     * Item de pedido elegível para abrir OP (aprovado/faturado, sob encomenda, sem OP ativa).
     * @return array{venda_id:int,item_id:int,cliente_id:?int,produto_id:int,descricao:string,quantidade:int,prazo:?string,valor:int,numero_venda:int}
     */
    public static function itemDoPedido(int $itemId, int $vendaId = 0, bool $ignorarStatus = false): array
    {
        $i = DB::one(
            'SELECT i.id, i.venda_id, i.produto_id, i.descricao, i.quantidade, i.total, v.numero, v.status, v.tipo, v.cliente_id, v.previsao_entrega, v.empresa_id, p.controla_estoque, p.tipo AS produto_tipo
             FROM vendas_itens i JOIN vendas v ON v.id = i.venda_id JOIN produtos p ON p.id = i.produto_id WHERE i.id = ? FOR UPDATE',
            [$itemId]
        );
        if (!$i || (int) $i['empresa_id'] !== Empresa::id() || ($vendaId > 0 && (int) $i['venda_id'] !== $vendaId)) {
            throw ValidationException::one('item_id', 'Item do pedido não encontrado.');
        }
        if (!$ignorarStatus && !in_array($i['status'], ['APROVADO', 'FATURADO'], true)) {
            throw ValidationException::one('item_id', 'Só é possível abrir OP de pedido aprovado ou faturado (este pedido está ' . mb_strtolower((string) (\Erp\Support\Status::VENDA[$i['status']][0] ?? $i['status'])) . ').');
        }
        if ($i['tipo'] === 'PDV' || $i['produto_tipo'] !== 'PRODUTO' || (int) $i['controla_estoque'] === 1) {
            throw ValidationException::one('item_id', 'Só itens sob encomenda (molde, estampo, dispositivo, peça usinada) abrem ordem de produção.');
        }
        $ativa = DB::one('SELECT numero FROM producao_ordens WHERE venda_item_id = ? AND status IN (' . DB::in(self::ATIVAS) . ') LIMIT 1', array_merge([$itemId], self::ATIVAS));
        if ($ativa) {
            throw ValidationException::one('item_id', 'Este item já tem a OP ' . $ativa['numero'] . ' em andamento. Conclua ou cancele a OP antes de abrir outra.');
        }
        return [
            'venda_id' => (int) $i['venda_id'], 'item_id' => (int) $i['id'], 'cliente_id' => $i['cliente_id'] !== null ? (int) $i['cliente_id'] : null,
            'produto_id' => (int) $i['produto_id'], 'descricao' => (string) $i['descricao'], 'quantidade' => Dec::milli((string) $i['quantidade']),
            'prazo' => $i['previsao_entrega'], 'valor' => Dec::cents((string) $i['total']), 'numero_venda' => (int) $i['numero'],
        ];
    }

    /**
     * @param list<mixed> $linhas
     * @param array<string,string> $erros
     * @return list<array{id:?int,operacao:string,recurso_id:?int,minutos:int,valor_terceiro:int,inicio_prog:?string,fim_prog:?string}>
     */
    private static function normalizarEtapas(array $linhas, ?int $ordemId, array &$erros): array
    {
        $out = [];
        $recursos = [];
        foreach (DB::all('SELECT id, tipo, ativo FROM producao_recursos WHERE empresa_id = ?', [Empresa::id()]) as $r) {
            $recursos[(int) $r['id']] = $r;
        }
        foreach ($linhas as $i => $l) {
            if (!is_array($l)) {
                continue;
            }
            $k = 'etapas[' . $i . ']';
            $op = trim((string) ($l['operacao'] ?? ''));
            if ($op === '' && (int) ($l['id'] ?? 0) === 0 && trim((string) ($l['horas'] ?? '')) === '' && (int) ($l['recurso_id'] ?? 0) === 0) {
                continue; // linha em branco
            }
            if (mb_strlen($op) < 2) {
                $erros[$k . '[operacao]'] = 'Informe a operação.';
            }
            $rid = (int) ($l['recurso_id'] ?? 0) ?: null;
            if ($rid !== null && (!isset($recursos[$rid]) || (!(int) $recursos[$rid]['ativo'] && !self::etapaJaUsa((int) ($l['id'] ?? 0), $rid)))) {
                $erros[$k . '[recurso_id]'] = 'Recurso inválido ou inativo.';
            }
            if (isset($l['horas']) && trim((string) $l['horas']) !== '') {
                $h = Dec::parse((string) $l['horas'], 2);
                $min = $h === null || $h < 0 ? null : Dec::mulDiv($h, 60, 100);
            } else {
                $min = isset($l['minutos']) ? Dec::parse((string) $l['minutos'], 0) : 0;
            }
            if ($min === null || $min < 0 || $min > 600_000) {
                $erros[$k . '[horas]'] = 'Informe as horas previstas (zero ou mais).';
                $min = 0;
            }
            $vt = isset($l['valor_terceiro']) && trim((string) $l['valor_terceiro']) !== '' ? Dec::parse((string) $l['valor_terceiro'], 2) : 0;
            if ($vt === null || $vt < 0) {
                $erros[$k . '[valor_terceiro]'] = 'Valor inválido.';
                $vt = 0;
            }
            $ini = trim((string) ($l['inicio_prog'] ?? ''));
            $fim = trim((string) ($l['fim_prog'] ?? ''));
            if ($ini !== '' && !self::dataValida($ini)) {
                $erros[$k . '[inicio_prog]'] = 'Data inválida.';
            } elseif ($fim !== '' && !self::dataValida($fim)) {
                $erros[$k . '[fim_prog]'] = 'Data inválida.';
            } elseif ($ini !== '' && $fim !== '' && $fim < $ini) {
                $erros[$k . '[fim_prog]'] = 'O término não pode ser antes do início.';
            }
            if ($ini !== '' && $fim === '') {
                $fim = $ini;
            }
            $out[] = ['id' => (int) ($l['id'] ?? 0) ?: null, 'operacao' => mb_substr($op, 0, 100), 'recurso_id' => $rid, 'minutos' => (int) $min, 'valor_terceiro' => (int) $vt,
                'inicio_prog' => $ini !== '' ? $ini : null, 'fim_prog' => $fim !== '' ? $fim : null];
        }
        return $out;
    }

    private static function etapaJaUsa(int $etapaId, int $recursoId): bool
    {
        return $etapaId > 0 && (bool) DB::val('SELECT 1 FROM producao_ordens_etapas WHERE id = ? AND recurso_id = ?', [$etapaId, $recursoId]);
    }

    /**
     * @param list<mixed> $linhas
     * @param array<string,string> $erros
     * @return list<array{produto_id:int,quantidade:int}>
     */
    private static function normalizarMateriais(array $linhas, array &$erros): array
    {
        $out = [];
        foreach ($linhas as $i => $l) {
            if (!is_array($l) || ((int) ($l['produto_id'] ?? 0) === 0 && trim((string) ($l['quantidade'] ?? '')) === '')) {
                continue;
            }
            $k = 'materiais[' . $i . ']';
            $pid = (int) ($l['produto_id'] ?? 0);
            if ($pid <= 0 || !DB::val("SELECT 1 FROM produtos WHERE id = ? AND tipo = 'PRODUTO' AND ativo = 1", [$pid])) {
                $erros[$k . '[produto_id]'] = 'Escolha o material na lista.';
                continue;
            }
            $q = Dec::parse((string) ($l['quantidade'] ?? ''), 3);
            if ($q === null || $q <= 0) {
                $erros[$k . '[quantidade]'] = 'Quantidade maior que zero.';
                continue;
            }
            $out[] = ['produto_id' => $pid, 'quantidade' => $q];
        }
        return $out;
    }

    /**
     * Orçado = horas × custo-hora do recurso + materiais pelo custo médio + terceiros informados.
     * @param list<array<string,mixed>> $etapas @param list<array{produto_id:int,quantidade:int}> $materiais
     * @return array{minutos:int,horas:int,material:int,terceiros:int,total:int}
     */
    public static function calcularOrcado(array $etapas, array $materiais): array
    {
        $recursos = [];
        foreach (DB::all('SELECT id, tipo, custo_hora FROM producao_recursos WHERE empresa_id = ?', [Empresa::id()]) as $r) {
            $recursos[(int) $r['id']] = $r;
        }
        $minutos = $horas = $terc = 0;
        foreach ($etapas as $e) {
            $r = $recursos[(int) ($e['recurso_id'] ?? 0)] ?? null;
            if ($r !== null && $r['tipo'] === 'TERCEIRO') {
                $terc += (int) $e['valor_terceiro'];
                continue;
            }
            $min = (int) ($e['minutos'] ?? $e['minutos_previstos'] ?? 0);
            $minutos += $min;
            if ($r !== null) {
                $horas += Dec::mulDiv($min, Dec::cents((string) $r['custo_hora']), 60);
            }
            $terc += (int) ($e['valor_terceiro'] ?? 0);
        }
        $mat = 0;
        $dep = Estoque::depositoPadrao();
        foreach ($materiais as $m) {
            $mat += Dec::lineTotal((int) $m['quantidade'], self::custoUnitario((int) $m['produto_id'], $dep), 4);
        }
        return ['minutos' => $minutos, 'horas' => $horas, 'material' => $mat, 'terceiros' => $terc, 'total' => $horas + $mat + $terc];
    }

    /** Custo médio (e4) do material no depósito, ou o custo de referência quando ainda não há saldo. */
    public static function custoUnitario(int $produtoId, int $depositoId): int
    {
        $c = Estoque::custoMedio($produtoId, $depositoId);
        if ($c > 0) {
            return $c;
        }
        return Dec::e4((string) DB::val('SELECT custo_referencia FROM produtos WHERE id = ?', [$produtoId]));
    }

    /** @param list<array<string,mixed>> $etapas */
    private static function gravarEtapas(int $ordemId, array $etapas, bool $auditar): void
    {
        $antes = DB::all('SELECT id, sequencia, operacao, recurso_id, minutos_previstos, valor_terceiro, inicio_prog, fim_prog, status FROM producao_ordens_etapas WHERE ordem_id = ? ORDER BY sequencia', [$ordemId]);
        $existentes = array_column($antes, null, 'id');
        $mantidos = [];
        foreach ($etapas as $i => $e) {
            $dados = ['sequencia' => $i + 1, 'operacao' => $e['operacao'], 'recurso_id' => $e['recurso_id'], 'minutos_previstos' => $e['minutos'],
                'valor_terceiro' => Dec::money($e['valor_terceiro']), 'inicio_prog' => $e['inicio_prog'], 'fim_prog' => $e['fim_prog']];
            if ($e['id'] !== null && isset($existentes[$e['id']])) {
                DB::update('producao_ordens_etapas', $dados, 'id = ? AND ordem_id = ?', [$e['id'], $ordemId]);
                $mantidos[(int) $e['id']] = true;
            } else {
                DB::insert('producao_ordens_etapas', $dados + ['ordem_id' => $ordemId]);
            }
        }
        foreach ($existentes as $eid => $ex) {
            if (isset($mantidos[(int) $eid])) {
                continue;
            }
            if ($ex['status'] !== 'PENDENTE' || DB::val('SELECT 1 FROM producao_apontamentos WHERE etapa_id = ? LIMIT 1', [$eid]) || DB::val('SELECT 1 FROM producao_requisicoes WHERE etapa_id = ? LIMIT 1', [$eid])) {
                throw ValidationException::one('etapas', 'A etapa "' . $ex['operacao'] . '" já tem apontamentos ou foi iniciada e não pode ser removida.');
            }
            DB::exec('DELETE FROM producao_ordens_etapas WHERE id = ?', [$eid]);
        }
        $depois = DB::all('SELECT id, sequencia, operacao, recurso_id, minutos_previstos, valor_terceiro, inicio_prog, fim_prog, status FROM producao_ordens_etapas WHERE ordem_id = ? ORDER BY sequencia', [$ordemId]);
        if ($auditar && json_encode($antes) !== json_encode($depois)) {
            Audit::record('producao_ordens', $ordemId, 'EDITAR', ['etapas' => self::resumoEtapas($antes)], ['etapas' => self::resumoEtapas($depois)], 'Roteiro da ordem alterado');
        }
    }

    /** @param list<array<string,mixed>> $rows @return list<string> */
    private static function resumoEtapas(array $rows): array
    {
        return array_map(static fn (array $r): string => sprintf('%d. %s (%s min)', $r['sequencia'], $r['operacao'], $r['minutos_previstos']), $rows);
    }

    /** @param list<array{produto_id:int,quantidade:int}> $materiais */
    private static function gravarMateriais(int $ordemId, array $materiais): void
    {
        DB::exec('DELETE FROM producao_ordens_materiais WHERE ordem_id = ?', [$ordemId]);
        $dep = Estoque::depositoPadrao();
        foreach ($materiais as $m) {
            DB::insert('producao_ordens_materiais', [
                'ordem_id' => $ordemId, 'produto_id' => $m['produto_id'], 'quantidade' => Dec::qty($m['quantidade']),
                'custo_unitario' => Dec::fromE4(self::custoUnitario($m['produto_id'], $dep)),
            ]);
        }
    }

    public static function proximoNumero(): int
    {
        if (!DB::val("SELECT 1 FROM sequencias WHERE empresa_id = ? AND tipo = 'OP'", [Empresa::id()])) {
            Numeracao::definir('OP', 1001);
        }
        return Numeracao::proximo('OP');
    }

    /** @return array<string,mixed> */
    public static function travar(int $id): array
    {
        $o = DB::one('SELECT * FROM producao_ordens WHERE id = ? AND empresa_id = ? FOR UPDATE', [$id, Empresa::id()]);
        return $o ?? throw new HttpException(404, 'Ordem de produção não encontrada.');
    }

    // ---------------------------------------------------------------- ciclo de vida

    public static function liberar(int $id): void
    {
        DB::tx(static function () use ($id): void {
            $o = self::travar($id);
            self::exigirStatus($o, ['PLANEJADA'], 'liberada');
            $n = (int) DB::val('SELECT COUNT(*) FROM producao_ordens_etapas WHERE ordem_id = ?', [$id]);
            if ($n === 0) {
                throw new HttpException(409, 'Inclua ao menos uma etapa no roteiro antes de liberar a ordem.');
            }
            self::recalcularOrcado($id);
            Programacao::sequenciar($id);
            Repo::update('producao_ordens', $id, ['status' => 'LIBERADA'], null, 'LIBERAR');
        });
    }

    public static function pausar(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $o = self::travar($id);
            self::exigirStatus($o, ['LIBERADA', 'EM_PRODUCAO', 'EM_TRY_OUT'], 'pausada');
            if (DB::val('SELECT 1 FROM producao_apontamentos WHERE ordem_id = ? AND fim IS NULL AND estornado = 0 LIMIT 1', [$id])) {
                throw new HttpException(409, 'Há um apontamento em andamento nesta ordem. Pare o cronômetro antes de pausar.');
            }
            Repo::update('producao_ordens', $id, ['status' => 'PAUSADA', 'motivo_pausa' => $motivo], null, 'PAUSAR', $motivo);
        });
    }

    /** Retoma uma ordem pausada ou devolve do try-out para a produção (correções). */
    public static function retomar(int $id): void
    {
        DB::tx(static function () use ($id): void {
            $o = self::travar($id);
            self::exigirStatus($o, ['PAUSADA', 'EM_TRY_OUT'], 'retomada');
            $comApont = $o['status'] === 'EM_TRY_OUT' || DB::val('SELECT 1 FROM producao_apontamentos WHERE ordem_id = ? AND estornado = 0 LIMIT 1', [$id]);
            Repo::update('producao_ordens', $id, ['status' => $comApont ? 'EM_PRODUCAO' : 'LIBERADA', 'motivo_pausa' => null], null, $o['status'] === 'EM_TRY_OUT' ? 'RETORNAR_PRODUCAO' : 'RETOMAR');
        });
    }

    public static function enviarTryOut(int $id): void
    {
        DB::tx(static function () use ($id): void {
            self::exigirStatus(self::travar($id), ['EM_PRODUCAO'], 'enviada a try-out');
            Repo::update('producao_ordens', $id, ['status' => 'EM_TRY_OUT'], null, 'TRY_OUT');
        });
    }

    /** Conclui a OP. Com etapas pendentes exige justificativa (mín. 10 caracteres). Grava o custo real no item do pedido. */
    public static function concluir(int $id, ?string $justificativa = null): void
    {
        DB::tx(static function () use ($id, $justificativa): void {
            $o = self::travar($id);
            self::exigirStatus($o, ['LIBERADA', 'EM_PRODUCAO', 'EM_TRY_OUT'], 'concluída');
            if (DB::val('SELECT 1 FROM producao_apontamentos WHERE ordem_id = ? AND fim IS NULL AND estornado = 0 LIMIT 1', [$id])) {
                throw new HttpException(409, 'Há um apontamento em andamento nesta ordem. Pare o cronômetro antes de concluir.');
            }
            $pend = DB::col("SELECT operacao FROM producao_ordens_etapas WHERE ordem_id = ? AND status <> 'CONCLUIDA' ORDER BY sequencia", [$id]);
            $just = null;
            if ($pend) {
                if (trim((string) $justificativa) === '') {
                    throw ValidationException::one('motivo', 'Há etapas não concluídas (' . implode(', ', array_slice($pend, 0, 3)) . (count($pend) > 3 ? '…' : '') . '). Conclua-as ou informe a justificativa (mínimo 10 caracteres).');
                }
                $just = Repo::motivo($justificativa);
            }
            Repo::update('producao_ordens', $id, ['status' => 'CONCLUIDA', 'concluida_em' => DB::now(), 'justificativa_conclusao' => $just], null, 'CONCLUIR', $just);
            if ($o['venda_item_id'] !== null) {
                Custos::gravarNoItem((int) $o['venda_item_id']);
            }
        });
    }

    public static function cancelar(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $o = self::travar($id);
            self::exigirStatus($o, self::ATIVAS, 'cancelada');
            if (DB::val('SELECT 1 FROM producao_apontamentos WHERE ordem_id = ? AND estornado = 0 LIMIT 1', [$id])) {
                throw new HttpException(409, 'A ordem tem apontamentos de horas. Estorne os apontamentos (com justificativa) antes de cancelar.');
            }
            if (DB::val('SELECT 1 FROM producao_requisicoes WHERE ordem_id = ? AND estornado = 0 LIMIT 1', [$id])) {
                throw new HttpException(409, 'A ordem tem material requisitado. Estorne as requisições (devolvendo ao estoque) antes de cancelar.');
            }
            if (DB::val("SELECT 1 FROM lancamentos WHERE origem = 'PRODUCAO' AND origem_id = ? AND tipo = 'PAGAR' AND sinal = 1 AND estornado = 0 AND status <> 'CANCELADO' LIMIT 1", [$id])) {
                throw new HttpException(409, 'A ordem tem custo de terceiro lançado. Cancele o título a pagar antes de cancelar a ordem.');
            }
            Repo::update('producao_ordens', $id, ['status' => 'CANCELADA', 'motivo_cancelamento' => $motivo], null, 'CANCELAR', $motivo);
        });
    }

    public static function concluirEtapa(int $etapaId): void
    {
        DB::tx(static function () use ($etapaId): void {
            $e = self::etapaTravada($etapaId);
            if ($e['status'] === 'CONCLUIDA') {
                return;
            }
            if (DB::val('SELECT 1 FROM producao_apontamentos WHERE etapa_id = ? AND fim IS NULL AND estornado = 0 LIMIT 1', [$etapaId])) {
                throw new HttpException(409, 'Há um apontamento em andamento nesta etapa. Pare o cronômetro primeiro.');
            }
            DB::update('producao_ordens_etapas', ['status' => 'CONCLUIDA', 'concluida_em' => DB::now(), 'versao' => (int) $e['versao'] + 1], 'id = ?', [$etapaId]);
            Audit::record('producao_ordens', (int) $e['ordem_id'], 'CONCLUIR_ETAPA', ['etapa' => $e['operacao'], 'status' => $e['status']], ['etapa' => $e['operacao'], 'status' => 'CONCLUIDA']);
        });
    }

    public static function reabrirEtapa(int $etapaId): void
    {
        DB::tx(static function () use ($etapaId): void {
            $e = self::etapaTravada($etapaId);
            if ($e['status'] !== 'CONCLUIDA') {
                return;
            }
            $novo = DB::val('SELECT 1 FROM producao_apontamentos WHERE etapa_id = ? AND estornado = 0 LIMIT 1', [$etapaId]) ? 'EM_ANDAMENTO' : 'PENDENTE';
            DB::update('producao_ordens_etapas', ['status' => $novo, 'concluida_em' => null, 'versao' => (int) $e['versao'] + 1], 'id = ?', [$etapaId]);
            Audit::record('producao_ordens', (int) $e['ordem_id'], 'REABRIR_ETAPA', ['etapa' => $e['operacao'], 'status' => 'CONCLUIDA'], ['etapa' => $e['operacao'], 'status' => $novo]);
        });
    }

    /** @return array<string,mixed> etapa com a ordem travada e ainda ativa */
    private static function etapaTravada(int $etapaId): array
    {
        $e = DB::one('SELECT e.* FROM producao_ordens_etapas e WHERE e.id = ?', [$etapaId]) ?? throw new HttpException(404, 'Etapa não encontrada.');
        $o = self::travar((int) $e['ordem_id']);
        if (!in_array($o['status'], self::ATIVAS, true)) {
            throw new HttpException(409, 'A ordem está ' . mb_strtolower(self::STATUS[$o['status']][0]) . ' e não aceita mais mudanças nas etapas.');
        }
        return DB::one('SELECT * FROM producao_ordens_etapas WHERE id = ? FOR UPDATE', [$etapaId]) ?? $e;
    }

    /** @param array<string,mixed> $o @param list<string> $permitidos */
    private static function exigirStatus(array $o, array $permitidos, string $verbo): void
    {
        if (!in_array($o['status'], $permitidos, true)) {
            throw new HttpException(409, sprintf('A OP %d está "%s" e não pode ser %s.', $o['numero'], mb_strtolower(self::STATUS[$o['status']][0]), $verbo));
        }
    }

    /** Recalcula o orçado a partir das etapas e materiais atuais (usado ao liberar). */
    public static function recalcularOrcado(int $id): void
    {
        $etapas = DB::all('SELECT recurso_id, minutos_previstos, valor_terceiro FROM producao_ordens_etapas WHERE ordem_id = ?', [$id]);
        $etapas = array_map(static fn (array $e): array => ['recurso_id' => $e['recurso_id'], 'minutos' => (int) $e['minutos_previstos'], 'valor_terceiro' => Dec::cents((string) $e['valor_terceiro'])], $etapas);
        $mats = array_map(static fn (array $m): array => ['produto_id' => (int) $m['produto_id'], 'quantidade' => Dec::milli((string) $m['quantidade'])], DB::all('SELECT produto_id, quantidade FROM producao_ordens_materiais WHERE ordem_id = ?', [$id]));
        $o = self::calcularOrcado($etapas, $mats);
        Repo::update('producao_ordens', $id, ['orcado_minutos' => $o['minutos'], 'orcado_horas_valor' => Dec::money($o['horas']), 'orcado_material' => Dec::money($o['material']), 'orcado_terceiros' => Dec::money($o['terceiros'])]);
    }

    // ---------------------------------------------------------------- leitura

    /**
     * Leitura simples da OP para outras frentes (ex.: NF-e de remessa para tratamento térmico).
     * @return array{id:int,numero:int,status:string,descricao:string,quantidade:string,cliente_id:?int,cliente_nome:?string,produto_id:?int,produto_codigo:?string,produto_nome:?string,venda_id:?int,venda_numero:?int,prazo_entrega:?string}|null
     */
    public static function leitura(int $id): ?array
    {
        $o = DB::one(
            'SELECT o.id, o.numero, o.status, o.descricao, o.quantidade, o.cliente_id, p.nome AS cliente_nome, o.produto_id, pr.codigo AS produto_codigo, pr.nome AS produto_nome,
                    o.venda_id, v.numero AS venda_numero, o.prazo_entrega
             FROM producao_ordens o LEFT JOIN parceiros p ON p.id = o.cliente_id LEFT JOIN produtos pr ON pr.id = o.produto_id LEFT JOIN vendas v ON v.id = o.venda_id
             WHERE o.id = ? AND o.empresa_id = ?',
            [$id, Empresa::id()]
        );
        if (!$o) {
            return null;
        }
        foreach (['id', 'numero'] as $k) {
            $o[$k] = (int) $o[$k];
        }
        foreach (['cliente_id', 'produto_id', 'venda_id', 'venda_numero'] as $k) {
            $o[$k] = $o[$k] !== null ? (int) $o[$k] : null;
        }
        return $o;
    }

    /** Progresso (0–100) por minutos previstos das etapas concluídas. */
    public static function progresso(int $id): int
    {
        $r = DB::one("SELECT COALESCE(SUM(minutos_previstos), 0) AS total, COALESCE(SUM(CASE WHEN status = 'CONCLUIDA' THEN minutos_previstos ELSE 0 END), 0) AS feito,
                      COUNT(*) AS n, SUM(status = 'CONCLUIDA') AS nf FROM producao_ordens_etapas WHERE ordem_id = ?", [$id]) ?? [];
        if ((int) ($r['n'] ?? 0) === 0) {
            return 0;
        }
        if ((int) $r['total'] === 0) {
            return (int) round((int) $r['nf'] * 100 / (int) $r['n']);
        }
        return (int) round((int) $r['feito'] * 100 / (int) $r['total']);
    }

    /** Dias até o prazo (negativo = atrasada) ou null sem prazo. */
    public static function diasParaPrazo(?string $prazo, ?string $hoje = null): ?int
    {
        return $prazo === null || $prazo === '' ? null : Calendario::diferencaDias($hoje ?? date('Y-m-d'), $prazo);
    }

    public static function atrasada(array $o, ?string $hoje = null): bool
    {
        return in_array($o['status'], self::ATIVAS, true) && ($d = self::diasParaPrazo($o['prazo_entrega'] ?? null, $hoje)) !== null && $d < 0;
    }

    /** Etapas da OP com minutos apontados (sem estornos). @return list<array<string,mixed>> */
    public static function etapas(int $ordemId): array
    {
        return DB::all(
            "SELECT e.*, r.codigo AS recurso_codigo, r.nome AS recurso_nome, r.tipo AS recurso_tipo, r.custo_hora AS recurso_custo_hora, r.bem_id,
                    COALESCE((SELECT SUM(a.minutos) FROM producao_apontamentos a WHERE a.etapa_id = e.id AND a.estornado = 0 AND a.fim IS NOT NULL), 0) AS minutos_apontados,
                    COALESCE((SELECT SUM(a.custo) FROM producao_apontamentos a WHERE a.etapa_id = e.id AND a.estornado = 0 AND a.fim IS NOT NULL), 0) AS custo_apontado
             FROM producao_ordens_etapas e LEFT JOIN producao_recursos r ON r.id = e.recurso_id WHERE e.ordem_id = ? ORDER BY e.sequencia",
            [$ordemId]
        );
    }

    /** Contadores da lista por status (e atrasadas). @return array<string,int> */
    public static function contadores(): array
    {
        $out = array_fill_keys(array_keys(self::STATUS), 0);
        foreach (DB::all('SELECT status, COUNT(*) AS n FROM producao_ordens WHERE empresa_id = ? GROUP BY status', [Empresa::id()]) as $r) {
            $out[$r['status']] = (int) $r['n'];
        }
        $out['ATRASADAS'] = (int) DB::val(
            'SELECT COUNT(*) FROM producao_ordens WHERE empresa_id = ? AND status IN (' . DB::in(self::ATIVAS) . ') AND prazo_entrega < CURDATE()',
            array_merge([Empresa::id()], self::ATIVAS)
        );
        return $out;
    }

    private static function dataValida(string $d): bool
    {
        $t = \DateTimeImmutable::createFromFormat('Y-m-d', $d);
        return $t !== false && $t->format('Y-m-d') === $d;
    }
}
