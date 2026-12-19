<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Domain\CentrosCusto;
use Erp\Domain\Estoque;
use Erp\Domain\PlanoContas;
use Erp\Domain\Titulos;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Periodo;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Requisição de material para a OP: saída do estoque (origem PRODUCAO, pelo custo médio) mais a provisão de consumo
 * na conta de matéria-prima ou insumos, rateada 100% no centro de custo do recurso. O estorno desfaz os dois.
 */
final class Requisicoes
{
    public const CLASSES = ['MATERIA_PRIMA' => 'Matéria-prima', 'INSUMO' => 'Insumo / ferramenta de corte'];
    private const PAPEL = ['MATERIA_PRIMA' => 'materia_prima', 'INSUMO' => 'insumos_producao'];

    /** @param array<string,mixed> $in produto_id, quantidade, etapa_id?, classificacao?, data?, observacao? */
    public static function requisitar(int $ordemId, array $in): int
    {
        return DB::tx(static function () use ($ordemId, $in): int {
            $o = Ordens::travar($ordemId);
            if ($o['status'] === 'PLANEJADA') {
                Ordens::liberar($ordemId);
                $o = Ordens::travar($ordemId);
            }
            if (!in_array($o['status'], ['LIBERADA', 'EM_PRODUCAO', 'EM_TRY_OUT'], true)) {
                throw new HttpException(409, sprintf('A OP %d está "%s": só ordens liberadas, em produção ou em try-out recebem material.', $o['numero'], mb_strtolower(Ordens::STATUS[$o['status']][0])));
            }
            $erros = [];
            $pid = (int) ($in['produto_id'] ?? 0);
            $prod = $pid > 0 ? DB::one("SELECT id, codigo, nome, categoria_id, controla_estoque FROM produtos WHERE id = ? AND tipo = 'PRODUTO' AND ativo = 1", [$pid]) : null;
            if (!$prod) {
                $erros['produto_id'] = 'Escolha o material na lista.';
            } elseif (!(int) $prod['controla_estoque']) {
                $erros['produto_id'] = 'Este produto não controla estoque; não há o que requisitar.';
            }
            $qtd = Dec::parse((string) ($in['quantidade'] ?? ''), 3);
            if ($qtd === null || $qtd <= 0) {
                $erros['quantidade'] = 'Informe a quantidade (maior que zero).';
            }
            $data = trim((string) ($in['data'] ?? '')) ?: date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
                $erros['data'] = 'Data inválida.';
            } elseif ($data > date('Y-m-d')) {
                $erros['data'] = 'A data da requisição não pode ser futura.';
            }
            if (!$erros) {
                try {
                    Periodo::assertAberto($data, null, 'data', 'Data da requisição');
                } catch (ValidationException $e) {
                    $erros = $erros + $e->errors;
                }
            }
            $etapa = (int) ($in['etapa_id'] ?? 0) ?: null;
            $ccEtapa = null;
            if ($etapa !== null) {
                $e = DB::one('SELECT e.id, r.centro_custo_id FROM producao_ordens_etapas e LEFT JOIN producao_recursos r ON r.id = e.recurso_id WHERE e.id = ? AND e.ordem_id = ?', [$etapa, $ordemId]);
                if (!$e) {
                    $erros['etapa_id'] = 'Etapa inválida.';
                } else {
                    $ccEtapa = $e['centro_custo_id'] !== null ? (int) $e['centro_custo_id'] : null;
                }
            }
            $classe = (string) ($in['classificacao'] ?? '') ?: ($prod ? self::classificacaoSugerida((int) $prod['id']) : 'MATERIA_PRIMA');
            if (!isset(self::CLASSES[$classe])) {
                $erros['classificacao'] = 'Classificação inválida.';
            }
            if ($erros) {
                throw new ValidationException($erros, 'Verifique os campos destacados.');
            }
            $cc = $ccEtapa ?? self::centroDaOrdem($ordemId);
            $dep = Estoque::depositoPadrao();
            $hora = $data === date('Y-m-d') ? date('H:i:s') : '12:00:00';
            $mov = Estoque::movimentar((int) $prod['id'], $dep, -(int) $qtd, 'SAIDA', null, 'PRODUCAO', $ordemId, 'OP ' . $o['numero'], trim((string) ($in['observacao'] ?? '')) ?: null, $data . ' ' . $hora);
            if ($mov === null) {
                throw ValidationException::one('produto_id', 'Este produto não controla estoque.');
            }
            $custo = (int) $mov['custo_total'];
            $tituloId = null;
            if ($custo > 0) {
                $tituloId = Titulos::criar([
                    'tipo' => 'PROVISAO', 'natureza' => 'D', 'descricao' => mb_substr(sprintf('Consumo na OP %d · %s %s', $o['numero'], $prod['codigo'], $prod['nome']), 0, 255),
                    'plano_conta_id' => PlanoContas::papel(self::PAPEL[$classe]), 'valor_total' => $custo, 'data_competencia' => $data, 'documento' => 'OP ' . $o['numero'],
                    'origem' => 'PRODUCAO', 'origem_id' => $ordemId, 'rateio' => [['centro_custo_id' => $cc, 'percentual' => '100']], 'demo' => (int) (bool) ($in['demo'] ?? 0),
                ], false);
            }
            $id = DB::insert('producao_requisicoes', [
                'empresa_id' => Empresa::id(), 'ordem_id' => $ordemId, 'etapa_id' => $etapa, 'produto_id' => (int) $prod['id'], 'deposito_id' => $dep, 'centro_custo_id' => $cc,
                'data' => $data, 'quantidade' => Dec::qty((int) $qtd), 'custo' => Dec::money($custo), 'classificacao' => $classe, 'estoque_movimento_id' => (int) $mov['movimento_id'],
                'titulo_id' => $tituloId, 'observacao' => trim((string) ($in['observacao'] ?? '')) ?: null, 'demo' => (int) (bool) ($in['demo'] ?? 0), 'criado_por' => Auth::id(),
            ]);
            if ($prod['categoria_id'] !== null) {
                Settings::set('producao_classe_cat_' . (int) $prod['categoria_id'], $classe);
            }
            Audit::record('producao_requisicoes', $id, 'CRIAR', null, ['ordem' => $o['numero'], 'produto' => $prod['codigo'], 'quantidade' => Dec::qty((int) $qtd), 'custo' => Dec::money($custo), 'classificacao' => $classe]);
            Audit::record('producao_ordens', $ordemId, 'REQUISITAR', null, ['produto' => $prod['codigo'], 'quantidade' => Dec::qty((int) $qtd), 'custo' => Dec::money($custo)]);
            return $id;
        });
    }

    public static function estornar(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $r = DB::one('SELECT * FROM producao_requisicoes WHERE id = ? AND empresa_id = ? FOR UPDATE', [$id, Empresa::id()]) ?? throw new HttpException(404, 'Requisição não encontrada.');
            if ((int) $r['estornado']) {
                throw new HttpException(409, 'Esta requisição já foi estornada.');
            }
            $data = Periodo::dataEstorno();
            $est = Estoque::estornar((int) $r['estoque_movimento_id'], $motivo, $data . ' ' . date('H:i:s'));
            if ($r['titulo_id'] !== null) {
                Titulos::estornar((int) $r['titulo_id'], $motivo, null, true);
            }
            DB::update('producao_requisicoes', [
                'estornado' => 1, 'motivo_estorno' => $motivo, 'estornado_em' => DB::now(), 'estornado_por' => Auth::id(), 'estorno_movimento_id' => $est['movimento_id'] ?? null,
            ], 'id = ?', [$id]);
            Audit::record('producao_requisicoes', $id, 'ESTORNAR', ['estornado' => 0], ['estornado' => 1], $motivo);
            Audit::record('producao_ordens', (int) $r['ordem_id'], 'ESTORNAR_REQUISICAO', null, ['requisicao' => $id, 'custo' => $r['custo']], $motivo);
        });
    }

    /** Classificação lembrada por categoria; senão, ferramentas de corte são insumo e o resto é matéria-prima. */
    public static function classificacaoSugerida(int $produtoId): string
    {
        $p = DB::one('SELECT p.codigo, p.categoria_id, c.nome AS categoria FROM produtos p LEFT JOIN categorias_produto c ON c.id = p.categoria_id WHERE p.id = ?', [$produtoId]);
        if (!$p) {
            return 'MATERIA_PRIMA';
        }
        if ($p['categoria_id'] !== null) {
            $lembrada = Settings::get('producao_classe_cat_' . (int) $p['categoria_id'], '');
            if (isset(self::CLASSES[$lembrada])) {
                return $lembrada;
            }
        }
        return str_starts_with(mb_strtoupper((string) $p['codigo']), 'FER-') || mb_stripos((string) $p['categoria'], 'ferramenta') !== false || mb_stripos((string) $p['categoria'], 'insumo') !== false
            ? 'INSUMO' : 'MATERIA_PRIMA';
    }

    /** Centro de custo onde o consumo é apropriado: o da etapa em curso, senão o de qualquer etapa, senão o padrão. */
    public static function centroDaOrdem(int $ordemId): int
    {
        $cc = DB::val(
            "SELECT r.centro_custo_id FROM producao_ordens_etapas e JOIN producao_recursos r ON r.id = e.recurso_id
             WHERE e.ordem_id = ? AND r.centro_custo_id IS NOT NULL AND r.tipo <> 'TERCEIRO' ORDER BY (e.status = 'EM_ANDAMENTO') DESC, (e.status = 'PENDENTE') DESC, e.sequencia LIMIT 1",
            [$ordemId]
        );
        if ($cc !== null) {
            return (int) $cc;
        }
        return CentrosCusto::padrao(Empresa::id()) ?? throw new ValidationException(['centro_custo_id' => 'Não há centro de custo para apropriar o consumo.'], 'Não há centro de custo para apropriar o consumo.');
    }

    /** @return list<array<string,mixed>> */
    public static function da(int $ordemId): array
    {
        return DB::all(
            'SELECT q.*, p.codigo, p.nome AS produto, p.unidade, cc.codigo AS cc_codigo, e.operacao FROM producao_requisicoes q
             JOIN produtos p ON p.id = q.produto_id JOIN centros_custo cc ON cc.id = q.centro_custo_id LEFT JOIN producao_ordens_etapas e ON e.id = q.etapa_id
             WHERE q.ordem_id = ? ORDER BY q.data DESC, q.id DESC',
            [$ordemId]
        );
    }
}
