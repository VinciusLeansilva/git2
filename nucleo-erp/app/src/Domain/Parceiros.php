<?php

declare(strict_types=1);

namespace Erp\Domain;

use Erp\Core\DB;
use Erp\Core\ValidationException;
use Erp\Core\Validator;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Clientes, fornecedores e transportadoras (cadastro único: o mesmo parceiro pode ter
 * vários papéis). O documento (CPF/CNPJ) é único no sistema.
 */
final class Parceiros
{
    public const PAPEIS = ['cliente' => 'Cliente', 'fornecedor' => 'Fornecedor', 'transportadora' => 'Transportadora'];
    public const TIPOS_PESSOA = ['J' => 'Pessoa jurídica', 'F' => 'Pessoa física', 'E' => 'Estrangeiro'];
    public const IE_INDICADOR = [1 => 'Contribuinte do ICMS', 2 => 'Contribuinte isento', 9 => 'Não contribuinte'];
    public const ORIGENS = ['Indicação', 'Cliente da carteira', 'Feira/evento', 'Visita do vendedor', 'Prospecção ativa', 'LinkedIn', 'Google', 'Site', 'Instagram', 'WhatsApp', 'Passou na loja', 'Outro'];

    /**
     * Valida e normaliza o formulário. Lança ValidationException com todos os campos inválidos.
     * @param array<string,mixed> $in
     * @return array<string,mixed> colunas de parceiros
     */
    public static function normalizar(array $in, ?int $id = null): array
    {
        $e = [];
        $txt = static fn (string $k, int $max): ?string => ($v = mb_substr(trim((string) ($in[$k] ?? '')), 0, $max)) !== '' ? $v : null;
        $dig = static fn (string $k): string => preg_replace('/\D/', '', (string) ($in[$k] ?? '')) ?? '';

        $tipo = in_array($in['tipo_pessoa'] ?? 'J', ['F', 'J', 'E'], true) ? (string) $in['tipo_pessoa'] : 'J';
        $nome = $txt('nome', 160);
        if ($nome === null || mb_strlen($nome) < 2) {
            $e['nome'] = $tipo === 'F' ? 'Informe o nome completo.' : 'Informe a razão social.';
        }
        $doc = $dig('documento');
        if ($doc !== '') {
            if ($tipo === 'F' && !Validator::cpf($doc)) {
                $e['documento'] = 'CPF inválido.';
            } elseif ($tipo === 'J' && !Validator::cnpj($doc)) {
                $e['documento'] = 'CNPJ inválido.';
            } elseif ($tipo === 'E') {
                $doc = '';
            }
            if (!isset($e['documento']) && $doc !== '') {
                $outro = DB::one('SELECT id, nome FROM parceiros WHERE documento = ? AND id <> ?', [$doc, $id ?? 0]);
                if ($outro) {
                    $e['documento'] = sprintf('Este documento já está cadastrado para "%s" (código %d).', $outro['nome'], $outro['id']);
                }
            }
        }
        $papeis = [];
        foreach (array_keys(self::PAPEIS) as $p) {
            $papeis[$p] = !empty($in[$p]) ? 1 : 0;
        }
        if (!array_sum($papeis)) {
            $e['cliente'] = 'Marque ao menos um papel: cliente, fornecedor ou transportadora.';
        }
        $email = $txt('email', 190);
        if ($email !== null && !Validator::email($email)) {
            $e['email'] = 'E-mail inválido.';
        }
        $emailNfe = $txt('email_nfe', 190);
        if ($emailNfe !== null && !Validator::email($emailNfe)) {
            $e['email_nfe'] = 'E-mail inválido.';
        }
        foreach (['telefone', 'celular'] as $k) {
            if ($dig($k) !== '' && !Validator::phone($dig($k))) {
                $e[$k] = 'Telefone inválido (DDD + número).';
            }
        }
        $cep = $dig('cep');
        if ($cep !== '' && !Validator::cep($cep)) {
            $e['cep'] = 'CEP inválido.';
        }
        $uf = strtoupper((string) ($in['uf'] ?? ''));
        if ($uf !== '' && !Validator::uf($uf)) {
            $e['uf'] = 'UF inválida.';
        }
        $ieInd = (int) ($in['ie_indicador'] ?? 9);
        if (!isset(self::IE_INDICADOR[$ieInd])) {
            $ieInd = 9;
        }
        $ie = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) ($in['ie'] ?? '')) ?? '');
        if ($ieInd === 1 && $ie === '') {
            $e['ie'] = 'Contribuinte do ICMS precisa da inscrição estadual.';
        }
        $limite = null;
        if (trim((string) ($in['limite_credito'] ?? '')) !== '') {
            $limite = Dec::parse((string) $in['limite_credito'], 2);
            if ($limite === null || $limite < 0) {
                $e['limite_credito'] = 'Limite de crédito inválido.';
            }
        }
        $prazo = trim((string) ($in['prazo_padrao_dias'] ?? ''));
        if ($prazo !== '' && (!ctype_digit($prazo) || (int) $prazo > 365)) {
            $e['prazo_padrao_dias'] = 'Prazo em dias (0 a 365).';
        }
        $nasc = null;
        if (trim((string) ($in['nascimento'] ?? '')) !== '') {
            $nasc = self::data((string) $in['nascimento']);
            if ($nasc === null || $nasc > date('Y-m-d')) {
                $e['nascimento'] = 'Data inválida.';
            }
        }
        $fk = static function (string $k, string $tabela) use ($in, &$e): ?int {
            $v = (int) ($in[$k] ?? 0);
            if ($v <= 0) {
                return null;
            }
            if (!DB::val("SELECT 1 FROM `$tabela` WHERE id = ?", [$v])) {
                $e[$k] = 'Opção inválida.';
            }
            return $v;
        };
        $dados = [
            'tipo_pessoa' => $tipo, 'nome' => $nome, 'fantasia' => $txt('fantasia', 120), 'documento' => $doc !== '' ? $doc : null,
            'ie' => $ie !== '' ? mb_substr($ie, 0, 20) : null, 'ie_indicador' => $tipo === 'F' && $ieInd === 1 ? 9 : $ieInd, 'im' => $txt('im', 20),
            'email' => $email !== null ? mb_strtolower($email) : null, 'email_nfe' => $emailNfe !== null ? mb_strtolower($emailNfe) : null,
            'telefone' => $dig('telefone') ?: null, 'celular' => $dig('celular') ?: null,
            'cep' => $cep ?: null, 'logradouro' => $txt('logradouro', 160), 'numero' => $txt('numero', 20), 'complemento' => $txt('complemento', 80),
            'bairro' => $txt('bairro', 80), 'cidade' => $txt('cidade', 80), 'uf' => $uf ?: null,
            'codigo_municipio' => ($cm = $dig('codigo_municipio')) !== '' && strlen($cm) === 7 ? $cm : null,
            'vendedor_id' => $fk('vendedor_id', 'usuarios'), 'tabela_preco_id' => $fk('tabela_preco_id', 'tabelas_preco'),
            'forma_pagamento_id' => $fk('forma_pagamento_id', 'formas_pagamento'),
            'prazo_padrao_dias' => $prazo !== '' && ctype_digit($prazo) ? (int) $prazo : null,
            'limite_credito' => $limite !== null && $limite >= 0 ? Dec::money($limite) : null,
            'nascimento' => $nasc, 'origem' => $txt('origem', 40),
            'tags' => ($t = implode(', ', array_slice(array_unique(array_filter(array_map(static fn ($x) => mb_substr(trim($x), 0, 30), explode(',', (string) ($in['tags'] ?? ''))))), 0, 10))) !== '' ? $t : null,
            'observacoes' => $txt('observacoes', 5000),
        ] + $papeis;
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        return $dados;
    }

    /** @param array<string,mixed> $in */
    public static function salvar(?int $id, array $in, ?int $versao = null): int
    {
        $dados = self::normalizar($in, $id);
        if ($id === null) {
            return Repo::insert('parceiros', $dados);
        }
        Repo::update('parceiros', $id, $dados, $versao);
        return $id;
    }

    /**
     * Situação financeira e comercial do parceiro.
     * @return array<string,int|string|null>
     */
    public static function resumo(int $id): array
    {
        $r = DB::one(
            "SELECT
               COALESCE(SUM(CASE WHEN tipo = 'RECEBER' THEN valor_total - valor_liquidado END), 0) AS receber,
               COALESCE(SUM(CASE WHEN tipo = 'RECEBER' AND data_vencimento < CURDATE() THEN valor_total - valor_liquidado END), 0) AS receber_vencido,
               COALESCE(SUM(CASE WHEN tipo = 'PAGAR' THEN valor_total - valor_liquidado END), 0) AS pagar,
               COALESCE(SUM(CASE WHEN tipo = 'PAGAR' AND data_vencimento < CURDATE() THEN valor_total - valor_liquidado END), 0) AS pagar_vencido
             FROM lancamentos WHERE parceiro_id = ? AND status IN ('ABERTO','PARCIAL') AND sinal = 1 AND estornado = 0",
            [$id]
        ) ?? [];
        $v = DB::one(
            "SELECT COUNT(*) AS qtd, COALESCE(SUM(total), 0) AS total, MAX(data_emissao) AS ultima, MIN(data_emissao) AS primeira
             FROM vendas WHERE cliente_id = ? AND status IN ('FATURADO','ENTREGUE') AND data_emissao >= ?",
            [$id, date('Y-m-d', (int) strtotime('-12 months'))]
        ) ?? [];
        $ultima = DB::val("SELECT MAX(data_emissao) FROM vendas WHERE cliente_id = ? AND status IN ('FATURADO','ENTREGUE')", [$id]);
        $c = DB::one("SELECT COUNT(*) AS qtd, COALESCE(SUM(total), 0) AS total, MAX(data_emissao) AS ultima FROM compras WHERE fornecedor_id = ? AND status = 'RECEBIDO'", [$id]) ?? [];
        $limite = DB::val('SELECT limite_credito FROM parceiros WHERE id = ?', [$id]);
        $receber = Dec::cents((string) ($r['receber'] ?? '0'));
        return [
            'receber' => $receber, 'receber_vencido' => Dec::cents((string) ($r['receber_vencido'] ?? '0')),
            'pagar' => Dec::cents((string) ($r['pagar'] ?? '0')), 'pagar_vencido' => Dec::cents((string) ($r['pagar_vencido'] ?? '0')),
            'vendas_12m_qtd' => (int) ($v['qtd'] ?? 0), 'vendas_12m_total' => Dec::cents((string) ($v['total'] ?? '0')),
            'ticket_medio' => (int) ($v['qtd'] ?? 0) > 0 ? intdiv(Dec::cents((string) $v['total']), (int) $v['qtd']) : 0,
            'ultima_compra' => $ultima ? (string) $ultima : null,
            'dias_sem_comprar' => $ultima ? (int) ((time() - strtotime((string) $ultima)) / 86400) : null,
            'compras_qtd' => (int) ($c['qtd'] ?? 0), 'compras_total' => Dec::cents((string) ($c['total'] ?? '0')), 'ultima_compra_fornecedor' => $c['ultima'] ?? null,
            'limite' => $limite !== null ? Dec::cents((string) $limite) : null,
            'limite_disponivel' => $limite !== null ? Dec::cents((string) $limite) - $receber : null,
        ];
    }

    private static function data(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "$m[3]-$m[2]-$m[1]";
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $dt && $dt->format('Y-m-d') === $v ? $v : null;
    }
}
