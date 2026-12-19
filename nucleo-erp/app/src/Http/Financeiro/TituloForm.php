<?php

declare(strict_types=1);

namespace Erp\Http\Financeiro;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Orcamento;
use Erp\Domain\PlanoContas;
use Erp\Domain\Rateio;
use Erp\Domain\Titulos;
use Erp\Platform\Empresa;
use Erp\Platform\Periodo;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Formulário de título (texto digitado em pt-BR): valida campo a campo e entrega ao motor (Titulos::criar/parcelar/editar).
 */
final class TituloForm
{
    /**
     * Valida o formulário de título (texto digitado em pt-BR) e devolve os dados prontos para criar()/parcelar().
     * Junta todos os erros por campo antes de recusar (o Kernel devolve ao formulário com os valores digitados).
     *
     * @param array<string,mixed> $in descricao, documento, parceiro_id, plano_conta_id, valor_total, data_competencia,
     *   data_emissao, data_vencimento, forma_pagamento_id, conta_financeira_id, observacoes, parcelas_qtd, intervalo,
     *   parcelas[i][vencimento|valor|descricao], rateio_modo (pct|valor), rateio[i][centro_custo_id|percentual|valor]
     * @return array{dados:array<string,mixed>,parcelas:list<array{vencimento:string,valor:int,descricao:?string}>|null}
     */
    public static function validar(string $tipo, array $in): array
    {
        if (!isset(Titulos::CONTAS_POR_TIPO[$tipo])) {
            throw ValidationException::one('tipo', 'Tipo de título inválido.');
        }
        $empresaId = Empresa::id();
        $e = [];
        $txt = static fn (string $k, int $max): ?string => Campos::texto($in[$k] ?? null, $max);
        $ref = static fn (string $k): ?int => is_scalar($in[$k] ?? null) && (int) $in[$k] > 0 ? (int) $in[$k] : null;

        $descricao = $txt('descricao', 255);
        if ($descricao === null || mb_strlen($descricao) < 3) {
            $e['descricao'] = 'Descreva o título (mínimo 3 caracteres). Ex.: "Molde 2 cavidades — pedido 1058".';
        }
        $papel = $tipo === 'RECEBER' ? 'cliente' : 'fornecedor';
        $parceiro = $ref('parceiro_id');
        if ($parceiro !== null && !DB::val('SELECT 1 FROM parceiros WHERE id = ?', [$parceiro])) {
            $e['parceiro_id'] = 'Cadastro não encontrado. Escolha o ' . $papel . ' na lista.';
        } elseif ($parceiro === null && $txt('parceiro_nome', 160) !== null) {
            $e['parceiro_id'] = 'Escolha o ' . $papel . ' na lista de sugestões (ou deixe o campo vazio).';
        }

        $plano = null;
        $planoId = $ref('plano_conta_id');
        if ($planoId === null) {
            $e['plano_conta_id'] = 'Escolha a conta do plano gerencial.';
        } else {
            try {
                $plano = PlanoContas::lancavel($planoId, $empresaId);
            } catch (ValidationException $x) {
                $e['plano_conta_id'] = $x->getMessage();
            }
            if ($plano !== null && !in_array((string) $plano['tipo'], Titulos::CONTAS_POR_TIPO[$tipo], true)) {
                $e['plano_conta_id'] = $tipo === 'RECEBER'
                    ? 'Esta conta é de custo ou despesa. Em contas a receber, escolha uma conta de receita.'
                    : 'Esta conta é de receita. Em contas a pagar, escolha uma conta de custo, despesa ou investimento.';
                $plano = null;
            }
        }

        $valor = Dec::parse((string) (Campos::texto($in['valor_total'] ?? null, 30) ?? ''), 2);
        if ($valor === null || $valor <= 0) {
            $e['valor_total'] = 'Informe um valor maior que zero.';
            $valor = null;
        } elseif ($valor > Titulos::VALOR_MAXIMO) {
            $e['valor_total'] = 'Valor acima do limite aceito (R$ 999.999.999,99).';
            $valor = null;
        }
        $competencia = Campos::data($in['data_competencia'] ?? null, 'data_competencia', 'Competência', 'Informe a competência (data do fato gerador).', $e);
        if ($competencia !== null) {
            try {
                Periodo::assertAberto($competencia, $empresaId, 'data_competencia', 'Competência');
            } catch (ValidationException $x) {
                $e['data_competencia'] = $x->getMessage();
            }
        }
        $emissao = Campos::data($in['data_emissao'] ?? null, 'data_emissao', 'Emissão', null, $e);
        $vencimento = Campos::data($in['data_vencimento'] ?? null, 'data_vencimento', 'Vencimento', 'Informe o vencimento.', $e);
        [$forma, $conta] = Campos::formaEConta($in, $empresaId, $e, false);

        $parcelas = null;
        $qtd = Campos::texto($in['parcelas_qtd'] ?? null, 5);
        $qtd = $qtd === null ? 1 : (ctype_digit($qtd) ? (int) $qtd : 0);
        if ($qtd < 1 || $qtd > Titulos::MAX_PARCELAS) {
            $e['parcelas_qtd'] = sprintf('Informe de 1 a %d parcelas.', Titulos::MAX_PARCELAS);
        } elseif ($qtd > 1 && $valor !== null && $vencimento !== null) {
            $linhas = is_array($in['parcelas'] ?? null) ? array_values(array_filter($in['parcelas'], 'is_array')) : [];
            if (count($linhas) !== $qtd) {
                $linhas = Titulos::planoParcelas($valor, $qtd, $vencimento, (string) (Campos::texto($in['intervalo'] ?? null, 12) ?? 'mensal'));
            }
            [$parcelas, $erro] = self::lerParcelas($linhas, $valor);
            if ($erro !== null) {
                $e['parcelas'] = $erro;
            }
        }

        $modo = ($in['rateio_modo'] ?? 'pct') === 'valor' ? 'valor' : 'pct';
        $campo = $modo === 'pct' ? 'percentual' : 'valor';
        $linhas = [];
        foreach (is_array($in['rateio'] ?? null) ? $in['rateio'] : [] as $l) {
            if (!is_array($l)) {
                continue;
            }
            $cc = is_scalar($l['centro_custo_id'] ?? null) ? (int) $l['centro_custo_id'] : 0;
            $q = Campos::texto($l[$campo] ?? null, 30) ?? '';
            if ($cc <= 0 && $q === '') {
                continue;
            }
            $linhas[] = ['centro_custo_id' => $cc, 'unidade_id' => null, $campo => $q];
        }
        $rateio = [];
        if ($plano !== null && $valor !== null) {
            try {
                foreach (Rateio::normalizar($linhas, $valor, $empresaId, (string) $plano['tipo'] !== 'PATRIMONIAL') as $r) {
                    // Guarda o que a pessoa digitou (percentual ou valor); criar()/parcelar() recalculam os centavos.
                    $rateio[] = ['centro_custo_id' => $r['centro_custo_id'], 'unidade_id' => $r['unidade_id'], $campo => $r[$campo]];
                }
            } catch (ValidationException $x) {
                $e['rateio'] = $x->getMessage();
            }
        }

        if ($e) {
            throw new ValidationException($e, count($e) === 1 ? (string) reset($e) : 'Verifique os campos destacados.');
        }
        return ['dados' => [
            'empresa_id' => $empresaId, 'tipo' => $tipo, 'descricao' => $descricao, 'documento' => $txt('documento', 60),
            'parceiro_id' => $parceiro, 'plano_conta_id' => $planoId, 'valor_total' => $valor,
            'data_competencia' => $competencia, 'data_emissao' => $emissao,
            'data_vencimento' => $parcelas ? $parcelas[0]['vencimento'] : $vencimento,
            'forma_pagamento_id' => $forma, 'conta_financeira_id' => $conta, 'observacoes' => $txt('observacoes', 5000), 'rateio' => $rateio,
        ], 'parcelas' => $parcelas];
    }

    /**
     * Lança o título do formulário (um título ou N parcelas). Despesa acima do orçamento com política de
     * bloqueio lança OrcamentoExcedido (a tela oferece "Solicitar aprovação").
     * @param array<string,mixed> $in
     * @return list<int> ids criados
     */
    public static function lancar(string $tipo, array $in): array
    {
        $f = self::validar($tipo, $in);
        return $f['parcelas'] !== null ? Titulos::parcelar($f['dados'], $f['parcelas']) : [Titulos::criar($f['dados'])];
    }

    /**
     * Pede aprovação ao controller para uma despesa bloqueada pelo orçamento (mesmo formulário do título).
     * O título só nasce quando a solicitação for aprovada (Orcamento::aprovar).
     * @param array<string,mixed> $in
     * @return int id da solicitação
     */
    public static function solicitarAprovacao(string $tipo, array $in, string $justificativa): int
    {
        $justificativa = Repo::motivo($justificativa, 'justificativa');
        $f = self::validar($tipo, $in);
        $d = $f['dados'];
        $plano = PlanoContas::lancavel((int) $d['plano_conta_id'], (int) $d['empresa_id']);
        $alertas = [];
        if ($tipo === 'PAGAR' && in_array((string) $plano['tipo'], PlanoContas::TIPOS_DESPESA, true)) {
            $rateio = Rateio::normalizar($d['rateio'], (int) $d['valor_total'], (int) $d['empresa_id']);
            $alertas = Orcamento::verificar((int) $d['empresa_id'], (int) $d['plano_conta_id'], $rateio, (string) $d['data_competencia']);
        }
        if (!Orcamento::bloqueia($alertas)) {
            throw ValidationException::one('orcamento', 'Esta despesa não está bloqueada pelo orçamento: salve o título normalmente.');
        }
        if ($f['parcelas'] !== null) {
            $d['parcelas_lista'] = $f['parcelas'];
        }
        return Orcamento::solicitar($d, $justificativa, $alertas);
    }

    /**
     * Edição pela tela: título manual valida o formulário completo; título gerado por venda/compra/produção
     * só altera vencimento, conta prevista, forma, documento e observações.
     * @param array<string,mixed> $in
     */
    public static function editar(int $id, array $in, ?int $versao): void
    {
        $t = DB::one('SELECT * FROM lancamentos WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Título não encontrado.');
        if ($t['origem'] === 'MANUAL') {
            $in['parcelas_qtd'] = '1';
            $d = self::validar((string) $t['tipo'], $in)['dados'];
            unset($d['empresa_id'], $d['tipo']);
            if ($d['data_emissao'] === null) {
                unset($d['data_emissao']);
            }
        } else {
            $e = [];
            $venc = Campos::data($in['data_vencimento'] ?? null, 'data_vencimento', 'Vencimento', 'Informe o vencimento.', $e);
            [$forma, $conta] = Campos::formaEConta($in, (int) $t['empresa_id'], $e, false);
            if ($e) {
                throw new ValidationException($e, count($e) === 1 ? (string) reset($e) : 'Verifique os campos destacados.');
            }
            $d = ['data_vencimento' => $venc, 'forma_pagamento_id' => $forma, 'conta_financeira_id' => $conta,
                'documento' => Campos::texto($in['documento'] ?? null, 60), 'observacoes' => Campos::texto($in['observacoes'] ?? null, 5000)];
        }
        Titulos::editar($id, $d, $versao);
    }

    /**
     * @param list<array<string,mixed>> $linhas
     * @return array{0:list<array{vencimento:string,valor:int,descricao:?string}>,1:?string} parcelas e erro (null = ok)
     */
    private static function lerParcelas(array $linhas, int $total): array
    {
        $out = [];
        $erros = [];
        $soma = 0;
        foreach (array_values($linhas) as $i => $l) {
            $n = $i + 1;
            $venc = '';
            try {
                $venc = Titulos::validarData((string) (Campos::texto($l['vencimento'] ?? null, 20) ?? ''), 'parcelas', 'Vencimento');
            } catch (ValidationException) {
                $erros[] = "parcela $n sem vencimento válido";
            }
            $v = $l['valor'] ?? null;
            $v = is_int($v) ? $v : Dec::parse((string) (Campos::texto($v, 30) ?? ''), 2);
            if ($v === null || $v <= 0) {
                $erros[] = "parcela $n sem valor";
                $v = 0;
            }
            $soma += $v;
            $out[] = ['vencimento' => $venc, 'valor' => $v, 'descricao' => Campos::texto($l['descricao'] ?? null, 80)];
        }
        if ($erros) {
            return [$out, 'Confira as parcelas: ' . implode('; ', array_slice($erros, 0, 4)) . '.'];
        }
        if ($soma !== $total) {
            return [$out, sprintf('A soma das parcelas (R$ %s) difere do valor total (R$ %s). Ajuste os valores ou use "Redistribuir".', Dec::format($soma, 2, 2), Dec::format($total, 2, 2))];
        }
        return [$out, null];
    }
}
