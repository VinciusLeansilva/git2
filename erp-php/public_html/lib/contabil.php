<?php
/**
 * Regras de controladoria: plano de contas, centros de custo, partidas dobradas, titulos e relatorios.
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

const COD_CAIXA = '1.1.01';
const COD_BANCOS = '1.1.02';
const COD_CLIENTES = '1.1.03';
const COD_FORNECEDORES = '2.1.01';
const COD_IMPOSTOS = '2.1.02';
const COD_RECEITA = '4.1.01';
const COD_DEDUCOES = '4.2.01';
const COD_DEPREC_ACUM = '1.2.02';
const COD_DEPREC_DESP = '6.1.02';

/** Tabelas permitidas em SQL dinamico (nomes sempre constantes internas, nunca entrada do usuario). */
const TABELAS = ['empresa', 'parceiros', 'produtos', 'contas', 'centros_custo', 'lancamentos', 'partidas', 'nfes',
    'nfe_itens', 'titulos', 'colaboradores', 'ferramentas', 'emprestimos', 'manutencoes', 'depreciacoes'];

function tabela(string $t): string
{
    if (!in_array($t, TABELAS, true)) {
        throw new LogicException('tabela invalida');
    }
    return $t;
}

function get_or_404(string $table, int $id, string $nome): array
{
    $r = q_one('SELECT * FROM ' . tabela($table) . ' WHERE id = ?', [$id]);
    if ($r === null) {
        throw new ApiError(404, "$nome nao encontrado(a)");
    }
    return $r;
}

function conta_por_codigo(string $codigo): int
{
    $id = q_val('SELECT id FROM contas WHERE codigo = ?', [$codigo]);
    if ($id === null) {
        throw new ApiError(409, "conta $codigo nao existe no plano de contas");
    }
    return (int)$id;
}

// ---------------------------------------------------------------- contas / centros de custo
function _conta_out(array $d): array
{
    $d['analitica'] = (bool)$d['analitica'];
    return $d;
}

function listar_contas(): array
{
    return array_map('_conta_out', q_all('SELECT * FROM contas ORDER BY codigo'));
}

function obter_conta(int $id): array
{
    return _conta_out(get_or_404('contas', $id, 'conta'));
}

function criar_conta(array $d): array
{
    try {
        q('INSERT INTO contas (codigo, nome, tipo, natureza, analitica) VALUES (?,?,?,?,?)',
            [$d['codigo'], $d['nome'], $d['tipo'], $d['natureza'], (int)$d['analitica']]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, 'codigo de conta ja existe');
    }
    return obter_conta(last_id());
}

function atualizar_conta(int $id, array $d): array
{
    obter_conta($id);
    try {
        q('UPDATE contas SET codigo=?, nome=?, tipo=?, natureza=?, analitica=? WHERE id=?',
            [$d['codigo'], $d['nome'], $d['tipo'], $d['natureza'], (int)$d['analitica'], $id]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, 'codigo de conta ja existe');
    }
    return obter_conta($id);
}

function excluir_conta(int $id): void
{
    obter_conta($id);
    if (q_one('SELECT 1 FROM partidas WHERE conta_id = ? LIMIT 1', [$id])) {
        throw new ApiError(409, 'conta possui lancamentos');
    }
    if (q_one('SELECT 1 FROM titulos WHERE conta_contrapartida_id = ? LIMIT 1', [$id])) {
        throw new ApiError(409, 'conta referenciada em titulos');
    }
    q('DELETE FROM contas WHERE id = ?', [$id]);
}

function _cc_out(array $d): array
{
    $d['ativo'] = (bool)$d['ativo'];
    return $d;
}

function listar_cc(): array
{
    return array_map('_cc_out', q_all('SELECT * FROM centros_custo ORDER BY codigo'));
}

function obter_cc(int $id): array
{
    return _cc_out(get_or_404('centros_custo', $id, 'centro de custo'));
}

function criar_cc(array $d): array
{
    try {
        q('INSERT INTO centros_custo (codigo, nome, ativo) VALUES (?,?,?)', [$d['codigo'], $d['nome'], (int)$d['ativo']]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, 'codigo de centro de custo ja existe');
    }
    return obter_cc(last_id());
}

function atualizar_cc(int $id, array $d): array
{
    obter_cc($id);
    try {
        q('UPDATE centros_custo SET codigo=?, nome=?, ativo=? WHERE id=?', [$d['codigo'], $d['nome'], (int)$d['ativo'], $id]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, 'codigo de centro de custo ja existe');
    }
    return obter_cc($id);
}

function excluir_cc(int $id): void
{
    obter_cc($id);
    $usado = q_one('SELECT 1 FROM partidas WHERE centro_custo_id = ? UNION ALL '
        . 'SELECT 1 FROM ferramentas WHERE centro_custo_id = ? LIMIT 1', [$id, $id]);
    if ($usado) {
        throw new ApiError(409, 'centro de custo em uso');
    }
    q('DELETE FROM centros_custo WHERE id = ?', [$id]);
}

// ---------------------------------------------------------------- lancamentos
/**
 * Cria lancamento + partidas na transacao corrente.
 * $partidas: lista de ['conta_id', 'tipo', 'valor_cents', 'centro_custo_id'?].
 */
function criar_lancamento(string $data, string $historico, string $origem, ?int $origemId, array $partidas): int
{
    if (count($partidas) < 2) {
        throw new ApiError(422, 'lancamento exige ao menos 2 partidas');
    }
    $deb = $cred = 0;
    foreach ($partidas as $p) {
        if ($p['tipo'] === 'D') {
            $deb += $p['valor_cents'];
        } else {
            $cred += $p['valor_cents'];
        }
    }
    if ($deb !== $cred) {
        throw new ApiError(422, "partidas desbalanceadas: D=$deb C=$cred");
    }
    foreach ($partidas as $p) {
        if ($p['valor_cents'] <= 0) {
            throw new ApiError(422, 'valor da partida deve ser positivo');
        }
        $c = q_one('SELECT analitica FROM contas WHERE id = ?', [$p['conta_id']]);
        if ($c === null) {
            throw new ApiError(422, "conta {$p['conta_id']} inexistente");
        }
        if (!$c['analitica']) {
            throw new ApiError(422, "conta {$p['conta_id']} e sintetica; use contas analiticas");
        }
        $cc = $p['centro_custo_id'] ?? null;
        if ($cc !== null && q_one('SELECT 1 FROM centros_custo WHERE id = ?', [$cc]) === null) {
            throw new ApiError(422, "centro de custo $cc inexistente");
        }
    }
    q('INSERT INTO lancamentos (data, historico, origem, origem_id) VALUES (?,?,?,?)',
        [$data, $historico, $origem, $origemId]);
    $lid = last_id();
    $st = db()->prepare('INSERT INTO partidas (lancamento_id, conta_id, centro_custo_id, tipo, valor_cents) VALUES (?,?,?,?,?)');
    foreach ($partidas as $p) {
        $st->execute([$lid, $p['conta_id'], $p['centro_custo_id'] ?? null, $p['tipo'], $p['valor_cents']]);
    }
    return $lid;
}

function obter_lancamento(int $id): array
{
    $l = get_or_404('lancamentos', $id, 'lancamento');
    $l['partidas'] = q_all('SELECT * FROM partidas WHERE lancamento_id = ? ORDER BY id', [$id]);
    return $l;
}

function criar_lancamento_manual(array $d): array
{
    $lid = criar_lancamento($d['data'], $d['historico'], 'MANUAL', null, $d['partidas']);
    return obter_lancamento($lid);
}

function listar_lancamentos(?string $inicio, ?string $fim): array
{
    $sql = 'SELECT id FROM lancamentos WHERE 1=1';
    $params = [];
    if ($inicio) {
        $sql .= ' AND data >= ?';
        $params[] = $inicio;
    }
    if ($fim) {
        $sql .= ' AND data <= ?';
        $params[] = $fim;
    }
    $sql .= ' ORDER BY data, id';
    return array_map(fn($r) => obter_lancamento((int)$r['id']), q_all($sql, $params));
}

// ---------------------------------------------------------------- titulos
function obter_titulo(int $id): array
{
    return get_or_404('titulos', $id, 'titulo');
}

function listar_titulos(?string $tipo, ?string $status): array
{
    $sql = 'SELECT * FROM titulos WHERE 1=1';
    $params = [];
    if ($tipo) {
        $sql .= ' AND tipo = ?';
        $params[] = $tipo;
    }
    if ($status) {
        $sql .= ' AND status = ?';
        $params[] = $status;
    }
    return q_all($sql . ' ORDER BY vencimento, id', $params);
}

function criar_titulo(array $d): array
{
    get_or_404('parceiros', $d['parceiro_id'], 'parceiro');
    if ($d['conta_contrapartida_id'] !== null) {
        get_or_404('contas', $d['conta_contrapartida_id'], 'conta');
    }
    q('INSERT INTO titulos (tipo, parceiro_id, descricao, valor_cents, vencimento, conta_contrapartida_id, nfe_id)'
        . ' VALUES (?,?,?,?,?,?,?)',
        [$d['tipo'], $d['parceiro_id'], $d['descricao'], $d['valor_cents'], $d['vencimento'],
            $d['conta_contrapartida_id'], null]);
    return obter_titulo(last_id());
}

function baixar_titulo(int $id, array $d): array
{
    $t = obter_titulo($id);
    if ($t['status'] !== 'ABERTO') {
        throw new ApiError(409, "titulo esta {$t['status']}; so titulos ABERTO podem ser baixados");
    }
    $permitidas = [conta_por_codigo(COD_CAIXA), conta_por_codigo(COD_BANCOS)];
    if (!in_array($d['conta_id'], $permitidas, true)) {
        throw new ApiError(422, 'conta de baixa deve ser Caixa ou Bancos');
    }
    $contra = $t['conta_contrapartida_id']
        ?: conta_por_codigo($t['tipo'] === 'RECEBER' ? COD_CLIENTES : COD_FORNECEDORES);
    $v = $t['valor_cents'];
    if ($t['tipo'] === 'RECEBER') {
        $partidas = [['conta_id' => $d['conta_id'], 'tipo' => 'D', 'valor_cents' => $v],
            ['conta_id' => $contra, 'tipo' => 'C', 'valor_cents' => $v]];
    } else {
        $partidas = [['conta_id' => $contra, 'tipo' => 'D', 'valor_cents' => $v],
            ['conta_id' => $d['conta_id'], 'tipo' => 'C', 'valor_cents' => $v]];
    }
    criar_lancamento($d['data_pagamento'], "Baixa titulo $id: {$t['descricao']}", 'TITULO', $id, $partidas);
    q("UPDATE titulos SET status='PAGO', data_pagamento=?, conta_contrapartida_id=? WHERE id=?",
        [$d['data_pagamento'], $contra, $id]);
    return obter_titulo($id);
}

function cancelar_titulo(int $id): array
{
    $t = obter_titulo($id);
    if ($t['status'] !== 'ABERTO') {
        throw new ApiError(409, "titulo esta {$t['status']}; so titulos ABERTO podem ser cancelados");
    }
    q("UPDATE titulos SET status='CANCELADO' WHERE id=?", [$id]);
    return obter_titulo($id);
}

// ---------------------------------------------------------------- relatorios
/** @return array<int, array{0:int,1:int,2:int,3:int}> conta_id => [deb_antes, cred_antes, deb_periodo, cred_periodo] */
function _movimento(?string $inicio, ?string $fim, ?int $cc = null): array
{
    $ini = $inicio ?: '0000-01-01';
    $f = $fim ?: '9999-12-31';
    $sql = 'SELECT p.conta_id,'
        . " COALESCE(SUM(CASE WHEN l.data < ? AND p.tipo='D' THEN p.valor_cents END),0) da,"
        . " COALESCE(SUM(CASE WHEN l.data < ? AND p.tipo='C' THEN p.valor_cents END),0) ca,"
        . " COALESCE(SUM(CASE WHEN l.data >= ? AND l.data <= ? AND p.tipo='D' THEN p.valor_cents END),0) dp,"
        . " COALESCE(SUM(CASE WHEN l.data >= ? AND l.data <= ? AND p.tipo='C' THEN p.valor_cents END),0) cp"
        . ' FROM partidas p JOIN lancamentos l ON l.id = p.lancamento_id WHERE 1=1';
    $params = [$ini, $ini, $ini, $f, $ini, $f];
    if ($cc !== null) {
        $sql .= ' AND p.centro_custo_id = ?';
        $params[] = $cc;
    }
    $sql .= ' GROUP BY p.conta_id';
    $out = [];
    foreach (q_all($sql, $params) as $r) {
        $out[(int)$r['conta_id']] = [(int)$r['da'], (int)$r['ca'], (int)$r['dp'], (int)$r['cp']];
    }
    return $out;
}

function balancete(?string $inicio, ?string $fim): array
{
    $mov = _movimento($inicio, $fim);
    $out = [];
    $td = $tc = 0;
    foreach (q_all('SELECT * FROM contas WHERE analitica = 1 ORDER BY codigo') as $c) {
        [$da, $ca, $dp, $cp] = $mov[(int)$c['id']] ?? [0, 0, 0, 0];
        if (!($da || $ca || $dp || $cp)) {
            continue;
        }
        $sinal = $c['natureza'] === 'D' ? 1 : -1;
        $anterior = $sinal * ($da - $ca);
        $final = $anterior + $sinal * ($dp - $cp);
        $out[] = ['conta_id' => $c['id'], 'codigo' => $c['codigo'], 'nome' => $c['nome'], 'natureza' => $c['natureza'],
            'saldo_anterior_cents' => $anterior, 'debitos_cents' => $dp, 'creditos_cents' => $cp,
            'saldo_final_cents' => $final];
        $td += $dp;
        $tc += $cp;
    }
    return ['inicio' => $inicio, 'fim' => $fim, 'contas' => $out, 'total_debitos_cents' => $td,
        'total_creditos_cents' => $tc];
}

function dre(?string $inicio, ?string $fim, ?int $cc): array
{
    $mov = _movimento($inicio, $fim, $cc);
    $tot = ['RECEITA' => 0, 'DEDUCAO' => 0, 'CUSTO' => 0, 'DESPESA' => 0];
    foreach (q_all("SELECT id, tipo, natureza FROM contas WHERE tipo IN ('RECEITA','DEDUCAO','CUSTO','DESPESA')") as $c) {
        [, , $dp, $cp] = $mov[(int)$c['id']] ?? [0, 0, 0, 0];
        $tot[$c['tipo']] += $c['natureza'] === 'C' ? ($cp - $dp) : ($dp - $cp);
    }
    $liquida = $tot['RECEITA'] - $tot['DEDUCAO'];
    $bruto = $liquida - $tot['CUSTO'];
    return ['inicio' => $inicio, 'fim' => $fim, 'centro_custo_id' => $cc,
        'receita_bruta_cents' => $tot['RECEITA'], 'deducoes_cents' => $tot['DEDUCAO'],
        'receita_liquida_cents' => $liquida, 'custos_cents' => $tot['CUSTO'], 'lucro_bruto_cents' => $bruto,
        'despesas_cents' => $tot['DESPESA'], 'resultado_cents' => $bruto - $tot['DESPESA']];
}
