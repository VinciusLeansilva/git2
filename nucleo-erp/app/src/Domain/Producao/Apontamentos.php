<?php

declare(strict_types=1);

namespace Erp\Domain\Producao;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Periodo;
use Erp\Platform\Repo;
use Erp\Support\Dec;

/**
 * Apontamento de horas (cronômetro ou lançamento manual). Imutável: a correção é o estorno com justificativa.
 * Custo = minutos × custo-hora do recurso (copiado no início) ÷ 60, em centavos exatos.
 */
final class Apontamentos
{
    public const TIPOS = ['PRODUCAO' => 'Produção', 'SETUP' => 'Preparação (setup)', 'RETRABALHO' => 'Retrabalho'];
    public const MAX_MINUTOS = 960;

    /** Liga o cronômetro com o início gravado no servidor. */
    public static function iniciar(int $ordemId, int $etapaId, int $recursoId, int $colaboradorId, string $tipo = 'PRODUCAO', ?string $observacao = null): int
    {
        return DB::tx(static function () use ($ordemId, $etapaId, $recursoId, $colaboradorId, $tipo, $observacao): int {
            [$o, $e, $r, $c] = self::validarBase($ordemId, $etapaId, $recursoId, $colaboradorId, $tipo);
            $agora = date('Y-m-d H:i:s');
            Periodo::assertAberto($agora, null, 'data', 'Data do apontamento');
            self::checarSobreposicao($recursoId, $colaboradorId, $agora, null, null);
            self::colocarEmProducao($o);
            $id = DB::insert('producao_apontamentos', [
                'empresa_id' => Empresa::id(), 'ordem_id' => $ordemId, 'etapa_id' => $etapaId, 'recurso_id' => $recursoId, 'colaborador_id' => $colaboradorId,
                'usuario_id' => Auth::id(), 'inicio' => $agora, 'tipo' => $tipo, 'custo_hora' => $r['custo_hora'], 'observacao' => self::obs($observacao), 'criado_por' => Auth::id(),
            ]);
            self::marcarEtapa($e);
            Audit::record('producao_apontamentos', $id, 'CRIAR', null, ['ordem' => $o['numero'], 'etapa' => $e['operacao'], 'recurso' => $r['codigo'], 'colaborador' => $c['nome'], 'inicio' => $agora]);
            return $id;
        });
    }

    /** Para o cronômetro e calcula minutos e custo. */
    public static function parar(int $id): array
    {
        return DB::tx(static function () use ($id): array {
            $a = DB::one('SELECT * FROM producao_apontamentos WHERE id = ? AND empresa_id = ? FOR UPDATE', [$id, Empresa::id()]) ?? throw new HttpException(404, 'Apontamento não encontrado.');
            if ($a['fim'] !== null) {
                throw new HttpException(409, 'Este apontamento já foi encerrado.');
            }
            if ((int) $a['estornado']) {
                throw new HttpException(409, 'Este apontamento foi estornado.');
            }
            $fim = date('Y-m-d H:i:s');
            $seg = max(1, strtotime($fim) - strtotime((string) $a['inicio']));
            $min = max(1, (int) round($seg / 60));
            if ($min > self::MAX_MINUTOS) {
                throw new HttpException(409, 'O cronômetro passou de 16 horas. Estorne este apontamento e lance manualmente o período correto.');
            }
            Periodo::assertAberto($fim, null, 'data', 'Data do apontamento');
            $custo = Dec::mulDiv($min, Dec::cents((string) $a['custo_hora']), 60);
            DB::update('producao_apontamentos', ['fim' => $fim, 'minutos' => $min, 'custo' => Dec::money($custo)], 'id = ?', [$id]);
            Audit::record('producao_apontamentos', $id, 'EDITAR', ['fim' => null], ['fim' => $fim, 'minutos' => $min, 'custo' => Dec::money($custo)], 'Cronômetro parado');
            return ['minutos' => $min, 'custo' => $custo];
        });
    }

    /** @param array<string,mixed> $in ordem_id, etapa_id, recurso_id, colaborador_id, inicio, fim, tipo?, observacao? */
    public static function lancar(array $in): int
    {
        return DB::tx(static function () use ($in): int {
            $ordemId = (int) ($in['ordem_id'] ?? 0);
            $etapaId = (int) ($in['etapa_id'] ?? 0);
            $recursoId = (int) ($in['recurso_id'] ?? 0);
            $colabId = (int) ($in['colaborador_id'] ?? 0);
            $tipo = (string) ($in['tipo'] ?? 'PRODUCAO');
            $erros = [];
            $ini = self::dataHora((string) ($in['inicio'] ?? ''));
            $fim = self::dataHora((string) ($in['fim'] ?? ''));
            if ($ini === null) {
                $erros['inicio'] = 'Informe o início.';
            }
            if ($fim === null) {
                $erros['fim'] = 'Informe o fim.';
            }
            if ($ini !== null && $fim !== null) {
                if ($fim <= $ini) {
                    $erros['fim'] = 'O fim precisa ser depois do início.';
                } elseif ((strtotime($fim) - strtotime($ini)) / 60 > self::MAX_MINUTOS) {
                    $erros['fim'] = 'Um apontamento pode ter no máximo 16 horas. Divida em dois lançamentos.';
                } elseif ($fim > date('Y-m-d H:i:s')) {
                    $erros['fim'] = 'O fim não pode estar no futuro.';
                }
            }
            if (!$erros) {
                try {
                    Periodo::assertAberto($ini, null, 'inicio', 'Data do apontamento');
                    Periodo::assertAberto($fim, null, 'fim', 'Data do apontamento');
                } catch (ValidationException $e) {
                    $erros += $e->errors;
                }
            }
            if ($erros) {
                throw new ValidationException($erros, 'Verifique os campos destacados.');
            }
            [$o, $e, $r, $c] = self::validarBase($ordemId, $etapaId, $recursoId, $colabId, $tipo);
            self::checarSobreposicao($recursoId, $colabId, $ini, $fim, null);
            self::colocarEmProducao($o);
            $min = (int) round((strtotime($fim) - strtotime($ini)) / 60);
            $min = max(1, $min);
            $custo = Dec::mulDiv($min, Dec::cents((string) $r['custo_hora']), 60);
            $id = DB::insert('producao_apontamentos', [
                'empresa_id' => Empresa::id(), 'ordem_id' => $ordemId, 'etapa_id' => $etapaId, 'recurso_id' => $recursoId, 'colaborador_id' => $colabId, 'usuario_id' => Auth::id(),
                'inicio' => $ini, 'fim' => $fim, 'minutos' => $min, 'tipo' => $tipo, 'custo_hora' => $r['custo_hora'], 'custo' => Dec::money($custo),
                'observacao' => self::obs($in['observacao'] ?? null), 'demo' => (int) (bool) ($in['demo'] ?? 0), 'criado_por' => Auth::id(),
            ]);
            self::marcarEtapa($e);
            Audit::record('producao_apontamentos', $id, 'CRIAR', null, ['ordem' => $o['numero'], 'etapa' => $e['operacao'], 'recurso' => $r['codigo'], 'colaborador' => $c['nome'], 'inicio' => $ini, 'fim' => $fim, 'minutos' => $min, 'custo' => Dec::money($custo)]);
            return $id;
        });
    }

    public static function estornar(int $id, string $motivo): void
    {
        $motivo = Repo::motivo($motivo);
        DB::tx(static function () use ($id, $motivo): void {
            $a = DB::one('SELECT * FROM producao_apontamentos WHERE id = ? AND empresa_id = ? FOR UPDATE', [$id, Empresa::id()]) ?? throw new HttpException(404, 'Apontamento não encontrado.');
            if ((int) $a['estornado']) {
                throw new HttpException(409, 'Este apontamento já foi estornado.');
            }
            if ($a['fim'] === null) {
                throw new HttpException(409, 'Pare o cronômetro antes de estornar o apontamento.');
            }
            $o = Ordens::travar((int) $a['ordem_id']);
            if (!in_array($o['status'], Ordens::ATIVAS, true)) {
                throw new HttpException(409, 'A OP está ' . mb_strtolower(Ordens::STATUS[$o['status']][0]) . ' e não aceita estornos.');
            }
            DB::update('producao_apontamentos', ['estornado' => 1, 'motivo_estorno' => $motivo, 'estornado_em' => DB::now(), 'estornado_por' => Auth::id()], 'id = ?', [$id]);
            Audit::record('producao_apontamentos', $id, 'ESTORNAR', ['estornado' => 0], ['estornado' => 1], $motivo);
            Audit::record('producao_ordens', (int) $a['ordem_id'], 'ESTORNAR_APONTAMENTO', null, ['apontamento' => $id, 'minutos' => $a['minutos'], 'custo' => $a['custo']], $motivo);
            $e = DB::one('SELECT * FROM producao_ordens_etapas WHERE id = ?', [(int) $a['etapa_id']]);
            if ($e && $e['status'] === 'EM_ANDAMENTO' && !DB::val('SELECT 1 FROM producao_apontamentos WHERE etapa_id = ? AND estornado = 0 LIMIT 1', [(int) $e['id']])) {
                DB::update('producao_ordens_etapas', ['status' => 'PENDENTE'], 'id = ?', [(int) $e['id']]);
            }
        });
    }

    /** @return list<array<string,mixed>> cronômetros rodando */
    public static function emAndamento(?int $ordemId = null): array
    {
        return DB::all(
            'SELECT a.*, o.numero, o.descricao AS ordem_descricao, e.operacao, r.codigo AS recurso_codigo, r.nome AS recurso_nome, c.nome AS colaborador_nome,
                    UNIX_TIMESTAMP(a.inicio) AS inicio_ts
             FROM producao_apontamentos a JOIN producao_ordens o ON o.id = a.ordem_id JOIN producao_ordens_etapas e ON e.id = a.etapa_id
             JOIN producao_recursos r ON r.id = a.recurso_id JOIN colaboradores c ON c.id = a.colaborador_id
             WHERE a.empresa_id = ? AND a.fim IS NULL AND a.estornado = 0' . ($ordemId ? ' AND a.ordem_id = ?' : '') . ' ORDER BY a.inicio',
            $ordemId ? [Empresa::id(), $ordemId] : [Empresa::id()]
        );
    }

    /** @return list<array<string,mixed>> */
    public static function doDia(string $dia, ?int $colaboradorId = null): array
    {
        return DB::all(
            'SELECT a.*, o.numero, e.operacao, r.codigo AS recurso_codigo, c.nome AS colaborador_nome FROM producao_apontamentos a
             JOIN producao_ordens o ON o.id = a.ordem_id JOIN producao_ordens_etapas e ON e.id = a.etapa_id JOIN producao_recursos r ON r.id = a.recurso_id JOIN colaboradores c ON c.id = a.colaborador_id
             WHERE a.empresa_id = ? AND DATE(a.inicio) = ?' . ($colaboradorId ? ' AND a.colaborador_id = ?' : '') . ' ORDER BY a.inicio DESC, a.id DESC',
            $colaboradorId ? [Empresa::id(), $dia, $colaboradorId] : [Empresa::id(), $dia]
        );
    }

    /** @return list<array<string,mixed>> */
    public static function da(int $ordemId): array
    {
        return DB::all(
            'SELECT a.*, e.operacao, r.codigo AS recurso_codigo, c.nome AS colaborador_nome FROM producao_apontamentos a
             JOIN producao_ordens_etapas e ON e.id = a.etapa_id JOIN producao_recursos r ON r.id = a.recurso_id JOIN colaboradores c ON c.id = a.colaborador_id
             WHERE a.ordem_id = ? ORDER BY a.inicio DESC, a.id DESC',
            [$ordemId]
        );
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,mixed>,3:array<string,mixed>} */
    private static function validarBase(int $ordemId, int $etapaId, int $recursoId, int $colabId, string $tipo): array
    {
        $erros = [];
        $o = Ordens::travar($ordemId);
        if (!isset(self::TIPOS[$tipo])) {
            $erros['tipo'] = 'Tipo de apontamento inválido.';
        }
        if (!in_array($o['status'], ['PLANEJADA', 'LIBERADA', 'EM_PRODUCAO', 'EM_TRY_OUT'], true)) {
            throw new HttpException(409, sprintf('A OP %d está "%s" e não aceita apontamentos.', $o['numero'], mb_strtolower(Ordens::STATUS[$o['status']][0])));
        }
        $e = DB::one('SELECT * FROM producao_ordens_etapas WHERE id = ? AND ordem_id = ?', [$etapaId, $ordemId]);
        if (!$e) {
            $erros['etapa_id'] = 'Escolha a etapa da OP.';
        } elseif ($e['status'] === 'CONCLUIDA') {
            $erros['etapa_id'] = 'Esta etapa já está concluída. Reabra a etapa para apontar nela.';
        }
        $r = DB::one('SELECT * FROM producao_recursos WHERE id = ? AND empresa_id = ?', [$recursoId, Empresa::id()]);
        if (!$r) {
            $erros['recurso_id'] = 'Escolha a máquina ou posto.';
        } elseif ($r['tipo'] === 'TERCEIRO') {
            $erros['recurso_id'] = 'Serviço de terceiro não leva apontamento de horas; lance o custo do terceiro na OP.';
        } elseif (($m = Recursos::indisponivel($r)) !== null) {
            $erros['recurso_id'] = 'Recurso indisponível: ' . $m . '.';
        }
        $c = DB::one('SELECT * FROM colaboradores WHERE id = ? AND empresa_id = ? AND ativo = 1', [$colabId, Empresa::raiz()]);
        if (!$c) {
            $erros['colaborador_id'] = 'Escolha o operador.';
        }
        if ($erros) {
            throw new ValidationException($erros, reset($erros));
        }
        return [$o, $e, $r, $c];
    }

    /** Recusa períodos que se cruzam no mesmo recurso ou no mesmo colaborador (cronômetro aberto vale até agora). */
    private static function checarSobreposicao(int $recursoId, int $colabId, string $ini, ?string $fim, ?int $ignorar): void
    {
        DB::val('SELECT id FROM producao_recursos WHERE id = ? FOR UPDATE', [$recursoId]);
        DB::val('SELECT id FROM colaboradores WHERE id = ? FOR UPDATE', [$colabId]);
        $fimEf = $fim ?? '9999-12-31 00:00:00';
        foreach (['recurso_id' => [$recursoId, 'A máquina'], 'colaborador_id' => [$colabId, 'O operador']] as $col => [$val, $quem]) {
            $x = DB::one(
                "SELECT a.inicio, a.fim, o.numero FROM producao_apontamentos a JOIN producao_ordens o ON o.id = a.ordem_id
                 WHERE a.$col = ? AND a.estornado = 0 AND a.id <> ? AND a.inicio < ? AND COALESCE(a.fim, '9999-12-31 00:00:00') > ? LIMIT 1",
                [$val, $ignorar ?? 0, $fimEf, $ini]
            );
            if ($x) {
                $campo = $col === 'recurso_id' ? 'recurso_id' : 'colaborador_id';
                $per = $x['fim'] === null ? 'desde ' . date('d/m H:i', strtotime((string) $x['inicio'])) . ' (cronômetro em andamento)' : date('d/m H:i', strtotime((string) $x['inicio'])) . ' a ' . date('d/m H:i', strtotime((string) $x['fim']));
                throw ValidationException::one($campo, sprintf('%s já tem apontamento na OP %d em %s. Ajuste os horários ou estorne o outro apontamento.', $quem, $x['numero'], $per));
            }
        }
    }

    /** @param array<string,mixed> $o */
    private static function colocarEmProducao(array $o): void
    {
        if ($o['status'] === 'PLANEJADA') {
            Ordens::liberar((int) $o['id']);
            $o['status'] = 'LIBERADA';
        }
        if ($o['status'] === 'LIBERADA') {
            Repo::update('producao_ordens', (int) $o['id'], ['status' => 'EM_PRODUCAO'], null, 'INICIAR_PRODUCAO');
        }
    }

    /** @param array<string,mixed> $e */
    private static function marcarEtapa(array $e): void
    {
        if ($e['status'] === 'PENDENTE') {
            DB::update('producao_ordens_etapas', ['status' => 'EM_ANDAMENTO'], 'id = ?', [(int) $e['id']]);
        }
    }

    private static function obs(mixed $v): ?string
    {
        $t = trim((string) $v);
        return $t === '' ? null : mb_substr($t, 0, 255);
    }

    private static function dataHora(string $v): ?string
    {
        $v = str_replace('T', ' ', trim($v));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v)) {
            $v .= ':00';
        }
        $t = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v);
        return $t !== false && $t->format('Y-m-d H:i:s') === $v ? $v : null;
    }
}
