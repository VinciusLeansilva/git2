<?php

declare(strict_types=1);

namespace Erp\Http\Financeiro;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Domain\Titulos;
use Erp\Platform\Empresa;
use Erp\Platform\Periodo;
use Erp\Support\Dec;

/**
 * Formulários de baixa individual e em lote: valida campo a campo contra o saldo e entrega a Titulos::baixar/baixarLote.
 */
final class BaixaForm
{
    /**
     * Valida o formulário de baixa (valores em pt-BR) contra o saldo do título.
     * @param array<string,mixed> $t linha de lancamentos
     * @param array<string,mixed> $in data_pagamento, conta_financeira_id, forma_pagamento_id, valor, juros, multa, desconto, taxa, observacao
     * @return array<string,mixed> dados para baixar()
     */
    public static function dados(array $t, array $in): array
    {
        $e = [];
        $empresaId = (int) $t['empresa_id'];
        $receber = $t['tipo'] === 'RECEBER';
        $saldo = Dec::cents((string) $t['valor_total']) - Dec::cents((string) $t['valor_liquidado']);
        $bruto = Campos::texto($in['valor'] ?? null, 30);
        $valor = $bruto === null ? $saldo : Dec::parse($bruto, 2);
        if ($valor === null || $valor <= 0) {
            $e['valor'] = 'Informe o valor principal da baixa.';
        } elseif ($valor > $saldo) {
            $e['valor'] = sprintf('O valor (R$ %s) passa do saldo do título (R$ %s). O que vier a mais é juros ou multa.', Dec::format($valor, 2, 2), Dec::format($saldo, 2, 2));
        }
        $extras = [];
        foreach (['juros' => 'Juros', 'multa' => 'Multa', 'desconto' => 'Desconto', 'taxa' => $receber ? 'Taxa' : 'Tarifa'] as $k => $rot) {
            $bruto = Campos::texto($in[$k] ?? null, 30);
            $v = $bruto === null ? 0 : Dec::parse($bruto, 2);
            if ($v === null || $v < 0) {
                $e[$k] = $rot . ': valor inválido.';
                $v = 0;
            }
            $extras[$k] = $v;
        }
        $data = Campos::data($in['data_pagamento'] ?? null, 'data_pagamento', 'Data do pagamento', 'Informe a data do pagamento.', $e);
        if ($data !== null) {
            if ($data > date('Y-m-d')) {
                $e['data_pagamento'] = 'A data do pagamento não pode estar no futuro.';
            } else {
                try {
                    Periodo::assertAberto($data, $empresaId, 'data_pagamento', 'Data do pagamento');
                } catch (ValidationException $x) {
                    $e['data_pagamento'] = $x->getMessage();
                }
            }
        }
        [$forma, $conta] = Campos::formaEConta($in, $empresaId, $e, true);
        if (!isset($e['valor']) && $valor !== null) {
            $mov = $receber
                ? $valor + $extras['juros'] + $extras['multa'] - $extras['desconto'] - $extras['taxa']
                : $valor + $extras['juros'] + $extras['multa'] + $extras['taxa'] - $extras['desconto'];
            if ($mov < 0) {
                $e['desconto'] = 'Desconto e taxa não podem superar o valor da baixa.';
            }
        }
        if ($e) {
            throw new ValidationException($e, count($e) === 1 ? (string) reset($e) : 'Verifique os dados da baixa.');
        }
        return ['data_pagamento' => $data, 'conta_financeira_id' => $conta, 'forma_pagamento_id' => $forma, 'valor' => $valor]
            + $extras + ['observacao' => Campos::texto($in['observacao'] ?? null, 255)];
    }

    /**
     * Baixa pela tela (valida o formulário e baixa).
     * @param array<string,mixed> $in
     */
    public static function registrar(int $id, array $in): int
    {
        $t = DB::one('SELECT * FROM lancamentos WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Título não encontrado.');
        if ($t['tipo'] === 'PROVISAO' || !in_array($t['status'], ['ABERTO', 'PARCIAL'], true) || (int) $t['estornado'] === 1 || (int) $t['sinal'] !== 1) {
            throw new HttpException(409, 'Este título não está em aberto (situação: ' . mb_strtolower(Titulos::STATUS[$t['status']] ?? $t['status']) . '). Atualize a página.');
        }
        return Titulos::baixar($id, self::dados($t, $in));
    }

    /**
     * Baixa em lote pela tela: confere que todos são do tipo, da empresa ativa, visíveis ao usuário e ainda em aberto.
     * @param list<int|string> $ids
     * @param array<string,mixed> $in data_pagamento, conta_financeira_id, forma_pagamento_id, observacao
     * @return array{lote:string,quantidade:int,total:int,liquidacoes:list<int>}
     */
    public static function lote(string $tipo, array $ids, array $in): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if (!$ids) {
            throw ValidationException::one('ids', 'Selecione ao menos um título em aberto.');
        }
        if (count($ids) > 200) {
            throw ValidationException::one('ids', 'Baixe no máximo 200 títulos por vez.');
        }
        $rows = DB::all('SELECT id, tipo, status, estornado, sinal, empresa_id FROM lancamentos WHERE id IN (' . DB::in($ids) . ')', $ids);
        if (count($rows) !== count($ids)) {
            throw new HttpException(404, 'Algum título selecionado não existe mais. Atualize a lista.');
        }
        $fora = [];
        foreach ($rows as $r) {
            if ($r['tipo'] !== $tipo || !Titulos::visivel($r)) {
                throw new HttpException(403, 'A seleção tem títulos que você não pode baixar nesta tela.');
            }
            if (!in_array($r['status'], ['ABERTO', 'PARCIAL'], true) || (int) $r['estornado'] === 1 || (int) $r['sinal'] !== 1) {
                $fora[] = '#' . $r['id'];
            }
        }
        if ($fora) {
            throw ValidationException::one('ids', 'Já não estão em aberto: ' . implode(', ', array_slice($fora, 0, 10)) . '. Atualize a lista e selecione de novo.');
        }
        $e = [];
        $empresaId = Empresa::id();
        $data = Campos::data($in['data_pagamento'] ?? null, 'data_pagamento', 'Data do pagamento', 'Informe a data do pagamento.', $e);
        if ($data !== null) {
            if ($data > date('Y-m-d')) {
                $e['data_pagamento'] = 'A data do pagamento não pode estar no futuro.';
            } else {
                try {
                    Periodo::assertAberto($data, $empresaId, 'data_pagamento', 'Data do pagamento');
                } catch (ValidationException $x) {
                    $e['data_pagamento'] = $x->getMessage();
                }
            }
        }
        [$forma, $conta] = Campos::formaEConta($in, $empresaId, $e, true);
        if ($e) {
            throw new ValidationException($e, count($e) === 1 ? (string) reset($e) : 'Verifique os dados da baixa em lote.');
        }
        return Titulos::baixarLote($ids, [
            'data_pagamento' => $data, 'conta_financeira_id' => $conta, 'forma_pagamento_id' => $forma,
            'observacao' => Campos::texto($in['observacao'] ?? null, 255) ?? 'Baixa em lote',
        ]);
    }
}
