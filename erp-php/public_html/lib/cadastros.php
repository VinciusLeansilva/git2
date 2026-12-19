<?php
/**
 * Cadastros: empresa (singleton), parceiros e produtos (CRUD generico parametrizado).
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

function obter_empresa(): array
{
    return q_one('SELECT * FROM empresa WHERE id = 1');
}

function atualizar_empresa(array $d): array
{
    q('UPDATE empresa SET cnpj=?, ie=?, razao_social=?, nome_fantasia=?, crt=?, logradouro=?, numero=?,'
        . ' bairro=?, cod_municipio=?, municipio=?, uf=?, cep=?, serie_nfe=?,'
        . ' prox_numero_nfe=COALESCE(?, prox_numero_nfe) WHERE id=1',
        [$d['cnpj'], $d['ie'], $d['razao_social'], $d['nome_fantasia'], $d['crt'], $d['logradouro'], $d['numero'],
            $d['bairro'], $d['cod_municipio'], $d['municipio'], $d['uf'], $d['cep'], $d['serie_nfe'],
            $d['prox_numero_nfe']]);
    return obter_empresa();
}

/** Definicao dos CRUDs padrao: tabela, nome, schema, colunas, referencias que impedem exclusao. */
function crud_defs(): array
{
    return [
        'parceiros' => ['table' => 'parceiros', 'nome' => 'parceiro', 'schema' => 'schema_parceiro',
            'cols' => ['tipo', 'cpf_cnpj', 'nome', 'ie', 'ind_ie_dest', 'logradouro', 'numero', 'bairro',
                'cod_municipio', 'municipio', 'uf', 'cep', 'email'],
            'refs' => [['titulos', 'parceiro_id'], ['nfes', 'parceiro_id']]],
        'produtos' => ['table' => 'produtos', 'nome' => 'produto', 'schema' => 'schema_produto',
            'cols' => ['codigo', 'descricao', 'ncm', 'cfop', 'unidade', 'preco_cents', 'cst_icms', 'aliq_icms',
                'cst_pis', 'aliq_pis', 'cst_cofins', 'aliq_cofins'],
            'refs' => [['nfe_itens', 'produto_id']]],
    ];
}

function crud_listar(array $def): array
{
    return q_all('SELECT * FROM ' . tabela($def['table']) . ' ORDER BY id');
}

function crud_obter(array $def, int $id): array
{
    return get_or_404($def['table'], $id, $def['nome']);
}

function crud_criar(array $def, array $d): array
{
    $cols = $def['cols'];
    $sql = 'INSERT INTO ' . tabela($def['table']) . ' (' . implode(', ', $cols) . ') VALUES ('
        . implode(', ', array_fill(0, count($cols), '?')) . ')';
    try {
        q($sql, array_map(fn($c) => $d[$c], $cols));
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, "{$def['nome']} duplicado(a)");
    }
    return crud_obter($def, last_id());
}

function crud_atualizar(array $def, int $id, array $d): array
{
    crud_obter($def, $id);
    $cols = $def['cols'];
    $sql = 'UPDATE ' . tabela($def['table']) . ' SET ' . implode(', ', array_map(fn($c) => "$c=?", $cols)) . ' WHERE id=?';
    try {
        q($sql, array_merge(array_map(fn($c) => $d[$c], $cols), [$id]));
    } catch (PDOException $e) {
        if (!is_integrity_error($e)) {
            throw $e;
        }
        throw new ApiError(409, "{$def['nome']} duplicado(a)");
    }
    return crud_obter($def, $id);
}

function crud_excluir(array $def, int $id): void
{
    crud_obter($def, $id);
    foreach ($def['refs'] as [$t, $col]) {
        // $t/$col sao constantes internas
        if (q_one('SELECT 1 FROM ' . tabela($t) . " WHERE $col = ? LIMIT 1", [$id])) {
            throw new ApiError(409, "{$def['nome']} referenciado(a) em $t");
        }
    }
    q('DELETE FROM ' . tabela($def['table']) . ' WHERE id = ?', [$id]);
}
