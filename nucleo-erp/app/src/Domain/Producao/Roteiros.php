<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Platform\Empresa;
use Erp\Platform\Repo;

/** Roteiros-modelo: sequência de operações com recurso e tempo sugeridos para cada tipo de ferramental. */
final class Roteiros
{
    /** nome => [descrição, [[operação, centro de custo, minutos, terceiro?], ...]] */
    private const PADROES = [
        'Molde de injeção' => ['Projeto, usinagem, eletroerosão, ajustagem e try-out de molde de injeção plástica.', [
            ['Projeto CAD', '3.1', 2400, 0], ['Programação CAM', '3.1', 960, 0], ['Desbaste CNC', '3.2', 2400, 0], ['Tratamento térmico', '3.2', 2400, 1],
            ['Acabamento CNC', '3.2', 1800, 0], ['Eletroerosão por penetração', '3.3', 1200, 0], ['Eletroerosão a fio', '3.3', 480, 0], ['Retífica', '3.4', 600, 0],
            ['Ajustagem e montagem', '3.5', 1920, 0], ['Try-out', '3.6', 480, 0], ['Correções pós try-out', '3.5', 480, 0], ['Inspeção dimensional', '3.6', 240, 0],
        ]],
        'Estampo progressivo' => ['Matriz de corte e dobra progressiva.', [
            ['Projeto CAD', '3.1', 1800, 0], ['Programação CAM', '3.1', 600, 0], ['Desbaste CNC', '3.2', 1500, 0], ['Tratamento térmico', '3.2', 2400, 1],
            ['Eletroerosão a fio', '3.3', 960, 0], ['Retífica', '3.4', 720, 0], ['Ajustagem e montagem', '3.5', 1440, 0], ['Try-out', '3.6', 480, 0], ['Inspeção dimensional', '3.6', 180, 0],
        ]],
        'Dispositivo' => ['Dispositivo de controle dimensional ou de solda.', [
            ['Projeto CAD', '3.1', 600, 0], ['Programação CAM', '3.1', 240, 0], ['Usinagem CNC', '3.2', 720, 0], ['Ajustagem e montagem', '3.5', 480, 0], ['Inspeção dimensional', '3.6', 180, 0],
        ]],
        'Peça usinada' => ['Peça usinada conforme desenho do cliente.', [
            ['Programação CAM', '3.1', 120, 0], ['Usinagem CNC', '3.2', 480, 0], ['Retífica', '3.4', 120, 0], ['Inspeção dimensional', '3.6', 60, 0],
        ]],
        'Manutenção de molde' => ['Reparo e revisão de molde do cliente.', [
            ['Desmontagem e diagnóstico', '3.5', 240, 0], ['Usinagem de reparo', '3.2', 360, 0], ['Eletroerosão de reparo', '3.3', 240, 0],
            ['Ajustagem e montagem', '3.5', 360, 0], ['Try-out', '3.6', 240, 0],
        ]],
    ];

    /** Cria os roteiros padrão da ferramentaria na primeira consulta da empresa. */
    public static function garantirPadroes(): void
    {
        $empresaId = Empresa::id();
        if (DB::val('SELECT 1 FROM producao_roteiros WHERE empresa_id = ? LIMIT 1', [$empresaId])) {
            return;
        }
        $centros = DB::all('SELECT id, codigo FROM centros_custo WHERE empresa_id = ?', [Empresa::raiz()]);
        $cc = array_column($centros, 'id', 'codigo');
        DB::tx(static function () use ($empresaId, $cc): void {
            foreach (self::PADROES as $nome => [$desc, $etapas]) {
                $id = Repo::insert('producao_roteiros', ['empresa_id' => $empresaId, 'nome' => $nome, 'descricao' => $desc]);
                foreach ($etapas as $i => [$op, $centro, $min, $terc]) {
                    DB::insert('producao_roteiros_etapas', [
                        'roteiro_id' => $id, 'sequencia' => $i + 1, 'operacao' => $op, 'centro_custo_id' => $cc[$centro] ?? null,
                        'terceiro' => $terc, 'minutos' => $min,
                    ]);
                }
            }
        });
    }

    /** @return list<array<string,mixed>> */
    public static function listar(): array
    {
        self::garantirPadroes();
        return DB::all(
            'SELECT r.*, (SELECT COUNT(*) FROM producao_roteiros_etapas e WHERE e.roteiro_id = r.id) AS etapas FROM producao_roteiros r WHERE r.empresa_id = ? AND r.ativo = 1 ORDER BY r.id',
            [Empresa::id()]
        );
    }

    /**
     * Etapas do roteiro prontas para a OP (recurso já escolhido: primeiro disponível do centro de custo).
     * @return list<array{operacao:string,recurso_id:?int,minutos:int,valor_terceiro:int}>
     */
    public static function etapasParaOrdem(int $roteiroId): array
    {
        $r = DB::one('SELECT id FROM producao_roteiros WHERE id = ? AND empresa_id = ?', [$roteiroId, Empresa::id()]);
        if (!$r) {
            return [];
        }
        $recursos = Recursos::listar(true);
        $out = [];
        foreach (DB::all('SELECT * FROM producao_roteiros_etapas WHERE roteiro_id = ? ORDER BY sequencia', [$roteiroId]) as $e) {
            $rid = $e['recurso_id'] !== null ? (int) $e['recurso_id'] : null;
            if ($rid === null) {
                $rid = self::escolherRecurso($recursos, $e['centro_custo_id'] !== null ? (int) $e['centro_custo_id'] : null, (bool) $e['terceiro']);
            }
            $out[] = ['operacao' => (string) $e['operacao'], 'recurso_id' => $rid, 'minutos' => (int) $e['minutos'], 'valor_terceiro' => 0];
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $recursos */
    private static function escolherRecurso(array $recursos, ?int $centro, bool $terceiro): ?int
    {
        $melhor = null;
        foreach ($recursos as $r) {
            if ($terceiro ? $r['tipo'] !== 'TERCEIRO' : ($r['tipo'] === 'TERCEIRO' || ($centro !== null && (int) $r['centro_custo_id'] !== $centro))) {
                continue;
            }
            if (!$r['indisponivel']) {
                return (int) $r['id'];
            }
            $melhor ??= (int) $r['id'];
        }
        return $melhor;
    }
}
