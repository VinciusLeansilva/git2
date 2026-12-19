<?php
/**
 * Controle de ferramentas: colaboradores, maquina de estados, emprestimos, manutencao e depreciacao linear.
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

function hoje(): string
{
    return date('Y-m-d');
}

// ---------------------------------------------------------------- colaboradores
function _col_out(array $d): array
{
    $d['ativo'] = (bool)$d['ativo'];
    return $d;
}

function listar_colaboradores(): array
{
    return array_map('_col_out', q_all('SELECT * FROM colaboradores ORDER BY nome, id'));
}

function obter_colaborador(int $id): array
{
    return _col_out(get_or_404('colaboradores', $id, 'colaborador'));
}

function criar_colaborador(array $d): array
{
    try {
        q('INSERT INTO colaboradores (matricula, nome, ativo) VALUES (?,?,?)', [$d['matricula'], $d['nome'], (int)$d['ativo']]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, 'matricula ja existe');
    }
    return obter_colaborador(last_id());
}

function atualizar_colaborador(int $id, array $d): array
{
    obter_colaborador($id);
    try {
        q('UPDATE colaboradores SET matricula=?, nome=?, ativo=? WHERE id=?',
            [$d['matricula'], $d['nome'], (int)$d['ativo'], $id]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, 'matricula ja existe');
    }
    return obter_colaborador($id);
}

function excluir_colaborador(int $id): void
{
    obter_colaborador($id);
    if (q_one('SELECT 1 FROM emprestimos WHERE colaborador_id = ? LIMIT 1', [$id])) {
        throw new ApiError(409, 'colaborador possui historico de emprestimos');
    }
    q('DELETE FROM colaboradores WHERE id = ?', [$id]);
}

// ---------------------------------------------------------------- ferramentas
function _acumulada(int $id): int
{
    return (int)q_val('SELECT COALESCE(SUM(valor_cents),0) FROM depreciacoes WHERE ferramenta_id = ?', [$id]);
}

function _atrasada(int $id, string $hoje): bool
{
    return q_one('SELECT 1 FROM emprestimos WHERE ferramenta_id = ? AND data_devolucao IS NULL AND previsao_devolucao < ?',
            [$id, $hoje]) !== null;
}

function _enriquecer(array $f, ?string $hoje = null): array
{
    $f['atrasada'] = _atrasada((int)$f['id'], $hoje ?? hoje());
    $f['depreciacao_acumulada_cents'] = _acumulada((int)$f['id']);
    return $f;
}

function obter_ferramenta(int $id, ?string $hoje = null): array
{
    return _enriquecer(get_or_404('ferramentas', $id, 'ferramenta'), $hoje);
}

function listar_ferramentas(?string $hoje): array
{
    return array_map(fn($f) => _enriquecer($f, $hoje), q_all('SELECT * FROM ferramentas ORDER BY id'));
}

function _check_cc(?int $cc): void
{
    if ($cc !== null && q_one('SELECT 1 FROM centros_custo WHERE id = ?', [$cc]) === null) {
        throw new ApiError(422, "centro de custo $cc inexistente");
    }
}

function criar_ferramenta(array $d): array
{
    _check_cc($d['centro_custo_id']);
    try {
        q('INSERT INTO ferramentas (codigo_patrimonial, descricao, centro_custo_id, valor_aquisicao_cents,'
            . ' valor_residual_cents, vida_util_meses, data_aquisicao) VALUES (?,?,?,?,?,?,?)',
            [$d['codigo_patrimonial'], $d['descricao'], $d['centro_custo_id'], $d['valor_aquisicao_cents'],
                $d['valor_residual_cents'], $d['vida_util_meses'], $d['data_aquisicao']]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, 'codigo patrimonial ja existe');
    }
    return obter_ferramenta(last_id());
}

function atualizar_ferramenta(int $id, array $d): array
{
    obter_ferramenta($id);
    _check_cc($d['centro_custo_id']);
    try {
        q('UPDATE ferramentas SET codigo_patrimonial=?, descricao=?, centro_custo_id=?, valor_aquisicao_cents=?,'
            . ' valor_residual_cents=?, vida_util_meses=?, data_aquisicao=? WHERE id=?',
            [$d['codigo_patrimonial'], $d['descricao'], $d['centro_custo_id'], $d['valor_aquisicao_cents'],
                $d['valor_residual_cents'], $d['vida_util_meses'], $d['data_aquisicao'], $id]);
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, 'codigo patrimonial ja existe');
    }
    return obter_ferramenta($id);
}

function excluir_ferramenta(int $id): void
{
    $f = obter_ferramenta($id);
    if ($f['status'] === 'EMPRESTADA') {
        throw new ApiError(409, 'ferramenta emprestada nao pode ser excluida');
    }
    foreach (['emprestimos', 'manutencoes', 'depreciacoes'] as $t) {
        if (q_one('SELECT 1 FROM ' . tabela($t) . ' WHERE ferramenta_id = ? LIMIT 1', [$id])) {
            throw new ApiError(409, "ferramenta possui historico em $t; use baixar");
        }
    }
    q('DELETE FROM ferramentas WHERE id = ?', [$id]);
}

// ---------------------------------------------------------------- maquina de estados
function _exigir_status(array $f, string $esperado, string $acao): void
{
    if ($f['status'] !== $esperado) {
        throw new ApiError(409, "nao e possivel $acao: ferramenta esta {$f['status']} (esperado $esperado)");
    }
}

function emprestar(int $id, array $d): array
{
    $f = obter_ferramenta($id);
    $col = obter_colaborador($d['colaborador_id']);
    _exigir_status($f, 'DISPONIVEL', 'emprestar');
    if (!$col['ativo']) {
        throw new ApiError(409, 'colaborador inativo');
    }
    q('INSERT INTO emprestimos (ferramenta_id, colaborador_id, data_saida, previsao_devolucao, obs) VALUES (?,?,?,?,?)',
        [$id, $col['id'], hoje(), $d['previsao_devolucao'], $d['obs']]);
    q("UPDATE ferramentas SET status='EMPRESTADA' WHERE id=?", [$id]);
    return obter_ferramenta($id);
}

function devolver(int $id): array
{
    $f = obter_ferramenta($id);
    _exigir_status($f, 'EMPRESTADA', 'devolver');
    q('UPDATE emprestimos SET data_devolucao=? WHERE ferramenta_id=? AND data_devolucao IS NULL', [hoje(), $id]);
    q("UPDATE ferramentas SET status='DISPONIVEL' WHERE id=?", [$id]);
    return obter_ferramenta($id);
}

function iniciar_manutencao(int $id, array $d): array
{
    $f = obter_ferramenta($id);
    _exigir_status($f, 'DISPONIVEL', 'iniciar manutencao');
    q('INSERT INTO manutencoes (ferramenta_id, data_inicio, descricao) VALUES (?,?,?)', [$id, hoje(), $d['descricao']]);
    q("UPDATE ferramentas SET status='MANUTENCAO' WHERE id=?", [$id]);
    return obter_ferramenta($id);
}

function concluir_manutencao(int $id, array $d): array
{
    $f = obter_ferramenta($id);
    _exigir_status($f, 'MANUTENCAO', 'concluir manutencao');
    q('UPDATE manutencoes SET data_fim=?, custo_cents=? WHERE ferramenta_id=? AND data_fim IS NULL',
        [hoje(), $d['custo_cents'], $id]);
    q("UPDATE ferramentas SET status='DISPONIVEL' WHERE id=?", [$id]);
    return obter_ferramenta($id);
}

function baixar_ferramenta(int $id): array
{
    $f = obter_ferramenta($id);
    if ($f['status'] === 'EMPRESTADA' || $f['status'] === 'BAIXADA') {
        throw new ApiError(409, "nao e possivel baixar ferramenta {$f['status']}");
    }
    if ($f['status'] === 'MANUTENCAO') {
        q('UPDATE manutencoes SET data_fim=? WHERE ferramenta_id=? AND data_fim IS NULL', [hoje(), $id]);
    }
    q("UPDATE ferramentas SET status='BAIXADA' WHERE id=?", [$id]);
    return obter_ferramenta($id);
}

function historico_ferramenta(int $id): array
{
    obter_ferramenta($id);
    return [
        'emprestimos' => q_all('SELECT * FROM emprestimos WHERE ferramenta_id = ? ORDER BY id', [$id]),
        'manutencoes' => q_all('SELECT * FROM manutencoes WHERE ferramenta_id = ? ORDER BY id', [$id]),
        'depreciacoes' => q_all('SELECT * FROM depreciacoes WHERE ferramenta_id = ? ORDER BY competencia', [$id]),
    ];
}

function atrasadas(?string $hoje): array
{
    $hoje = $hoje ?? hoje();
    $ids = q_all('SELECT DISTINCT e.ferramenta_id AS fid FROM emprestimos e WHERE e.data_devolucao IS NULL'
        . ' AND e.previsao_devolucao < ? ORDER BY e.ferramenta_id', [$hoje]);
    $out = [];
    foreach ($ids as $r) {
        $fid = (int)$r['fid'];
        $f = obter_ferramenta($fid, $hoje);
        $e = q_one('SELECT * FROM emprestimos WHERE ferramenta_id = ? AND data_devolucao IS NULL', [$fid]);
        $f['emprestimo'] = $e;
        $nome = q_val('SELECT nome FROM colaboradores WHERE id = ?', [$e['colaborador_id']]);
        $f['colaborador_id'] = $e['colaborador_id'];
        $f['colaborador_nome'] = $nome;
        $f['previsao_devolucao'] = $e['previsao_devolucao'];
        $out[] = $f;
    }
    return $out;
}

// ---------------------------------------------------------------- depreciacao
function _meses_entre(string $aquisicao, string $competencia): int
{
    $a = (int)substr($aquisicao, 0, 4) * 12 + (int)substr($aquisicao, 5, 2);
    $c = (int)substr($competencia, 0, 4) * 12 + (int)substr($competencia, 5, 2);
    return $c - $a;
}

/**
 * Depreciacao linear mensal, idempotente por (ferramenta, competencia).
 * mensal = round_half_up(depreciavel / vida); valor = min(mensal, saldo); no ultimo mes, o saldo restante.
 * Nunca ultrapassa o valor depreciavel.
 */
function depreciar(string $competencia): array
{
    $ano = (int)substr($competencia, 0, 4);
    $mes = (int)substr($competencia, 5, 2);
    $ultimoDia = cal_days($ano, $mes);
    $dataLanc = sprintf('%s-%02d', $competencia, $ultimoDia);
    $contaDesp = conta_por_codigo(COD_DEPREC_DESP);
    $contaAcum = conta_por_codigo(COD_DEPREC_ACUM);
    $gerados = [];
    $ignoradas = 0;
    foreach (q_all("SELECT * FROM ferramentas WHERE status <> 'BAIXADA' ORDER BY id") as $f) {
        $fid = (int)$f['id'];
        $vida = (int)$f['vida_util_meses'];
        $n = _meses_entre($f['data_aquisicao'], $competencia);
        if ($n < 1 || $n > $vida) {
            continue;
        }
        if (q_one('SELECT 1 FROM depreciacoes WHERE ferramenta_id=? AND competencia=?', [$fid, $competencia])) {
            $ignoradas++;
            continue;
        }
        $depreciavel = (int)$f['valor_aquisicao_cents'] - (int)$f['valor_residual_cents'];
        $mensal = intdiv(2 * $depreciavel + $vida, 2 * $vida); // half-up
        $saldo = $depreciavel - _acumulada($fid);              // nunca ultrapassa o valor depreciavel
        $valor = $n === $vida ? $saldo : min($mensal, $saldo);  // ultimo mes leva o saldo
        if ($valor <= 0) {
            continue;
        }
        $lid = criar_lancamento($dataLanc, "Depreciacao $competencia - {$f['codigo_patrimonial']}", 'DEPREC', $fid, [
            ['conta_id' => $contaDesp, 'tipo' => 'D', 'valor_cents' => $valor,
                'centro_custo_id' => $f['centro_custo_id'] === null ? null : (int)$f['centro_custo_id']],
            ['conta_id' => $contaAcum, 'tipo' => 'C', 'valor_cents' => $valor]]);
        q('INSERT INTO depreciacoes (ferramenta_id, competencia, valor_cents, lancamento_id) VALUES (?,?,?,?)',
            [$fid, $competencia, $valor, $lid]);
        $gerados[] = ['ferramenta_id' => $fid, 'valor_cents' => $valor, 'lancamento_id' => $lid];
    }
    $total = 0;
    foreach ($gerados as $g) {
        $total += $g['valor_cents'];
    }
    return ['competencia' => $competencia, 'gerados' => $gerados, 'ja_existentes' => $ignoradas, 'total_cents' => $total];
}

/** Dias do mes (sem depender da extensao calendar). */
function cal_days(int $ano, int $mes): int
{
    return (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $ano, $mes)))->format('t');
}
