<?php
/**
 * Esquemas dos corpos JSON (equivalentes aos modelos Pydantic de app/schemas.py).
 * Valores monetarios sempre em centavos inteiros (*_cents).
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

function s_str(int $max, ?int $min = null, ?string $default = null, ?callable $check = null, ?string $pattern = null): array
{
    $s = ['type' => 'str', 'max' => $max];
    if ($min !== null) {
        $s['min'] = $min;
    }
    if ($default !== null) {
        $s['default'] = $default;
    }
    if ($check !== null) {
        $s['check'] = $check;
    }
    if ($pattern !== null) {
        $s['pattern'] = $pattern;
    }
    return $s;
}

function s_id(bool $optional = false): array
{
    $s = ['type' => 'int', 'ge' => 1, 'le' => MAX_ID];
    return $optional ? $s + ['nullable' => true, 'default' => null] : $s;
}

function s_cents(bool $positive = false, ?int $default = null): array
{
    $s = ['type' => 'int', 'le' => MAX_CENTS] + ($positive ? ['gt' => 0] : ['ge' => 0]);
    return $default === null ? $s : $s + ['default' => $default];
}

function s_aliq(): array
{
    return ['type' => 'float', 'ge' => 0, 'le' => 100, 'default' => 0.0];
}

function s_date(): array
{
    return ['type' => 'date'];
}

function s_lit(array $values, mixed $default = '__none__'): array
{
    $s = ['type' => 'literal', 'values' => $values];
    return $default === '__none__' ? $s : $s + ['default' => $default];
}

function s_bool(bool $default): array
{
    return ['type' => 'bool', 'default' => $default];
}

function endereco_schema(): array
{
    return [
        'logradouro' => s_str(60, null, ''),
        'numero' => s_str(60, null, ''),
        'bairro' => s_str(60, null, ''),
        'cod_municipio' => s_str(20, null, '', fn($x) => digits_field($x, 7, 'cod_municipio')),
        'municipio' => s_str(60, null, ''),
        'uf' => s_str(10, null, '', 'check_uf'),
        'cep' => s_str(20, null, '', fn($x) => digits_field($x, 8, 'cep')),
    ];
}

function schema_empresa(): array
{
    return array_merge(endereco_schema(), [
        'cnpj' => s_str(30, null, null, function ($x) {
            if (!valid_cnpj($x)) {
                throw new FieldError('CNPJ invalido');
            }
            return only_digits($x);
        }),
        'razao_social' => s_str(60, 1),
        'crt' => s_lit([1, 2, 3]),
        'ie' => s_str(30, null, '', 'check_ie'),
        'nome_fantasia' => s_str(60, null, ''),
        'serie_nfe' => ['type' => 'int', 'ge' => 1, 'le' => 999, 'default' => 1],
        'prox_numero_nfe' => ['type' => 'int', 'ge' => 1, 'le' => 999_999_999, 'nullable' => true, 'default' => null],
        'uf' => s_str(10, 2, null, 'check_uf'),
        'cod_municipio' => s_str(20, 7, null, fn($x) => digits_field($x, 7, 'cod_municipio')),
    ]);
}

function schema_parceiro(): array
{
    return array_merge(endereco_schema(), [
        'tipo' => s_lit(['CLIENTE', 'FORNECEDOR', 'AMBOS']),
        'cpf_cnpj' => s_str(30, null, null, function ($x) {
            if (!valid_cpf_cnpj($x)) {
                throw new FieldError('CPF/CNPJ invalido');
            }
            return only_digits($x);
        }),
        'nome' => s_str(60, 1),
        'ie' => s_str(30, null, '', 'check_ie'),
        'ind_ie_dest' => s_lit([1, 2, 9], 9),
        'email' => s_str(60, null, ''),
    ]);
}

function schema_produto(): array
{
    $pc = function ($x) {
        if (!in_array($x, PIS_COFINS_CST, true)) {
            throw new FieldError('CST de PIS/COFINS nao suportado; aceitos: ' . implode(', ', PIS_COFINS_CST));
        }
        return $x;
    };
    return [
        'codigo' => s_str(60, 1),
        'descricao' => s_str(120, 1),
        'ncm' => s_str(20, null, null, function ($x) {
            if (!valid_ncm($x)) {
                throw new FieldError('NCM deve ter 8 digitos');
            }
            return $x;
        }),
        'cfop' => s_str(20, null, null, function ($x) {
            if (!valid_cfop($x)) {
                throw new FieldError('CFOP deve ter 4 digitos');
            }
            return $x;
        }),
        'unidade' => s_str(6, 1, 'UN'),
        'preco_cents' => s_cents(),
        'cst_icms' => s_str(10, null, '00', function ($x) {
            if (!in_array($x, array_merge(ICMS_CST, ICMS_CSOSN), true)) {
                throw new FieldError('CST/CSOSN de ICMS nao suportado; aceitos: CST ' . implode(', ', ICMS_CST)
                    . ' (CRT 3) e CSOSN ' . implode(', ', ICMS_CSOSN) . ' (CRT 1/2)');
            }
            return $x;
        }),
        'aliq_icms' => s_aliq(),
        'cst_pis' => s_str(10, null, '01', $pc),
        'aliq_pis' => s_aliq(),
        'cst_cofins' => s_str(10, null, '01', $pc),
        'aliq_cofins' => s_aliq(),
    ];
}

function schema_conta(): array
{
    return [
        'codigo' => s_str(20, 1),
        'nome' => s_str(120, 1),
        'tipo' => s_lit(['ATIVO', 'PASSIVO', 'PL', 'RECEITA', 'DEDUCAO', 'CUSTO', 'DESPESA']),
        'natureza' => s_lit(['D', 'C']),
        'analitica' => s_bool(true),
    ];
}

function schema_centro_custo(): array
{
    return ['codigo' => s_str(20, 1), 'nome' => s_str(120, 1), 'ativo' => s_bool(true)];
}

function schema_lancamento(): array
{
    return [
        'data' => s_date(),
        'historico' => s_str(500, null, ''),
        'partidas' => ['type' => 'list', 'min_items' => 2, 'max_items' => 200, 'items' => [
            'conta_id' => s_id(),
            'centro_custo_id' => s_id(true),
            'tipo' => s_lit(['D', 'C']),
            'valor_cents' => s_cents(true),
        ]],
        '__model' => function (array $d): ?string {
            $deb = $cred = 0;
            foreach ($d['partidas'] as $p) {
                if ($p['tipo'] === 'D') {
                    $deb += $p['valor_cents'];
                } else {
                    $cred += $p['valor_cents'];
                }
            }
            return $deb !== $cred ? "partidas desbalanceadas: debitos=$deb creditos=$cred" : null;
        },
    ];
}

function schema_titulo(): array
{
    return [
        'tipo' => s_lit(['PAGAR', 'RECEBER']),
        'parceiro_id' => s_id(),
        'descricao' => s_str(120, null, ''),
        'valor_cents' => s_cents(true),
        'vencimento' => s_date(),
        'conta_contrapartida_id' => s_id(true),
        '__model' => fn(array $d) => ($d['tipo'] === 'PAGAR' && $d['conta_contrapartida_id'] === null)
            ? 'conta_contrapartida_id e obrigatoria para titulos PAGAR' : null,
    ];
}

function schema_baixa(): array
{
    return ['data_pagamento' => s_date(), 'conta_id' => s_id()];
}

function schema_nfe(): array
{
    return [
        'parceiro_id' => s_id(),
        'itens' => ['type' => 'list', 'min_items' => 1, 'max_items' => 990, 'items' => [
            'produto_id' => s_id(),
            'qtd' => ['type' => 'float', 'gt' => 0, 'le' => 1e9, 'check' => function ($x) {
                [, $exp] = dec_parse($x);
                if ($exp < -4) {
                    throw new FieldError('qtd admite no maximo 4 casas decimais');
                }
                return $x;
            }],
            'valor_unit_cents' => s_cents(true) + ['nullable' => true, 'default' => null],
        ]],
        'vencimento' => s_date(),
        'forma_pag' => s_str(PHP_INT_MAX, null, '01', null, '/^[0-9]{2}$/D'),
        'natureza_op' => s_str(60, 1, 'VENDA DE MERCADORIA'),
    ];
}

function schema_login(): array
{
    return ['usuario' => s_str(100), 'senha' => s_str(200)];
}

function schema_setup(): array
{
    return [
        'usuario' => s_str(100, 1, null, function ($x) {
            $x = trim($x);
            if (!preg_match('/^[A-Za-z0-9._@-]{1,100}$/D', $x)) {
                throw new FieldError('usuario deve conter apenas letras, numeros e . _ @ -');
            }
            return $x;
        }),
        'senha' => s_str(200, 8),
        // codigo de instalacao (data/setup_token.txt), exigido quando o arquivo existe
        'codigo' => s_str(200, null, ''),
    ];
}

function schema_colaborador(): array
{
    return ['matricula' => s_str(30, 1), 'nome' => s_str(120, 1), 'ativo' => s_bool(true)];
}

function schema_ferramenta(): array
{
    return [
        'codigo_patrimonial' => s_str(30, 1),
        'descricao' => s_str(120, 1),
        'centro_custo_id' => s_id(true),
        'valor_aquisicao_cents' => s_cents(),
        'valor_residual_cents' => s_cents(false, 0),
        'vida_util_meses' => ['type' => 'int', 'gt' => 0, 'le' => 1200],
        'data_aquisicao' => s_date(),
        '__model' => fn(array $d) => $d['valor_residual_cents'] > $d['valor_aquisicao_cents']
            ? 'valor residual maior que valor de aquisicao' : null,
    ];
}

function schema_emprestimo(): array
{
    return ['colaborador_id' => s_id(), 'previsao_devolucao' => s_date(), 'obs' => s_str(500, null, '')];
}

function schema_manutencao_iniciar(): array
{
    return ['descricao' => s_str(500, null, '')];
}

function schema_manutencao_concluir(): array
{
    return ['custo_cents' => s_cents()];
}
