<?php

declare(strict_types=1);

namespace Erp\Http\Financeiro;

use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Domain\CentrosCusto;
use Erp\Domain\PlanoContas;
use Erp\Domain\Titulos;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

/** Apoio comum às telas de títulos: tipo pela rota, carga com permissão, opções dos selects e textos. */
final class Tela
{
    private const ROTAS = ['receber' => 'RECEBER', 'pagar' => 'PAGAR'];

    public static function tipo(Request $req): string
    {
        return self::ROTAS[$req->param('tipo')] ?? throw new HttpException(404);
    }

    public static function rota(string $tipo): string
    {
        return $tipo === 'RECEBER' ? 'receber' : 'pagar';
    }

    public static function titulo(string $tipo): string
    {
        return $tipo === 'RECEBER' ? 'Contas a receber' : 'Contas a pagar';
    }

    /**
     * Título da rota com os nomes para a ficha. 404 se não existe, é de outra empresa ou de outro tipo;
     * 403 se for de um centro de custo que o usuário não acompanha.
     * @return array<string,mixed>
     */
    public static function carregar(Request $req): array
    {
        $t = DB::one(
            'SELECT l.*, p.nome AS parceiro, p.fantasia, p.documento AS parceiro_documento, pc.codigo AS pc_codigo, pc.nome AS pc_nome, pc.papel AS pc_papel,
                    fp.nome AS forma, fp.tipo AS forma_tipo, cf.nome AS conta, uc.nome AS criado_por_nome, ux.nome AS cancelado_por_nome
             FROM lancamentos l
             LEFT JOIN parceiros p ON p.id = l.parceiro_id
             LEFT JOIN plano_contas pc ON pc.id = l.plano_conta_id
             LEFT JOIN formas_pagamento fp ON fp.id = l.forma_pagamento_id
             LEFT JOIN contas_financeiras cf ON cf.id = l.conta_financeira_id
             LEFT JOIN usuarios uc ON uc.id = l.criado_por
             LEFT JOIN usuarios ux ON ux.id = l.cancelado_por
             WHERE l.id = ?',
            [(int) $req->param('id')]
        );
        if (!$t || (int) $t['empresa_id'] !== Empresa::id() || $t['tipo'] !== self::tipo($req)) {
            throw new HttpException(404, 'Título não encontrado nesta empresa.');
        }
        if (!Titulos::visivel($t)) {
            throw new HttpException(403, 'Este título é de um centro de custo que você não acompanha.');
        }
        return $t;
    }

    /** @param array<string,mixed> $t */
    public static function aberto(array $t): bool
    {
        return in_array($t['status'], ['ABERTO', 'PARCIAL'], true) && !(int) ($t['estornado'] ?? 0) && (int) ($t['sinal'] ?? 1) === 1;
    }

    /** Só em aberto e sem baixa (mesma regra de Titulos::editar). @param array<string,mixed> $t */
    public static function editavel(array $t): bool
    {
        return $t['status'] === 'ABERTO' && !(int) $t['estornado'] && (int) $t['sinal'] === 1 && Dec::cents((string) $t['valor_liquidado']) === 0;
    }

    /**
     * Opções dos selects das telas (plano de contas do tipo certo, centros visíveis, formas e contas com saldo).
     * @return array{planos:array<string,array<int,string>>,centros:array<int,string>,formas:list<array<string,mixed>>,contas:list<array<string,mixed>>}
     */
    public static function opcoes(string $tipo): array
    {
        static $cache = [];
        if (isset($cache[$tipo])) {
            return $cache[$tipo];
        }
        $planos = [];
        foreach (PlanoContas::analiticas(Empresa::id(), Titulos::CONTAS_POR_TIPO[$tipo]) as $c) {
            $planos[(string) ($c['grupo'] ?? 'Outras')][(int) $c['id']] = $c['codigo'] . ' ' . $c['nome'];
        }
        $centros = [];
        foreach (CentrosCusto::opcoes() as $c) {
            $centros[(int) $c['id']] = $c['codigo'] . ' ' . $c['nome'];
        }
        $formas = DB::all('SELECT id, nome, tipo, conta_financeira_id, taxa_percentual, taxa_fixa FROM formas_pagamento WHERE ativo = 1 ORDER BY ordem, nome');
        $contas = array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'nome' => (string) $c['nome'], 'tipo' => (string) $c['tipo'], 'saldo' => (int) $c['saldo']],
            Titulos::contasComSaldo());
        return $cache[$tipo] = ['planos' => $planos, 'centros' => $centros, 'formas' => $formas, 'contas' => $contas];
    }

    public static function parceiroNome(int $id): string
    {
        return (string) (DB::val('SELECT nome FROM parceiros WHERE id = ?', [$id]) ?? '');
    }

    /** @param list<array<string,mixed>> $alertas */
    public static function resumoAlertas(array $alertas): string
    {
        $partes = [];
        foreach ($alertas as $a) {
            $partes[] = $a['tipo'] === 'NAO_ORCADO'
                ? sprintf('%s sem orçamento para esta conta em %02d/%d', $a['centro_custo_nome'], $a['mes'], $a['ano'])
                : sprintf('%s passa do previsto (%s) em %s', $a['centro_custo_nome'], money($a['previsto']), money($a['excedente']));
        }
        return implode('; ', $partes) . '.';
    }

    /**
     * Arquivo enviado no campo, ou null quando nenhum foi escolhido.
     * @return array<string,mixed>|null
     */
    public static function upload(Request $req, string $campo): ?array
    {
        $f = $req->files[$campo] ?? null;
        return is_array($f) && is_scalar($f['error'] ?? null) && (int) $f['error'] !== UPLOAD_ERR_NO_FILE ? $f : null;
    }

    /**
     * Texto curto do prazo de um título em aberto ("Vence hoje", "Vencido há 3 dias").
     * @return array{0:string,1:string} texto e classe de cor
     */
    public static function prazo(?string $vencimento): array
    {
        if (!$vencimento) {
            return ['', ''];
        }
        $dias = (int) (new \DateTimeImmutable(date('Y-m-d')))->diff(new \DateTimeImmutable($vencimento))->format('%r%a');
        return match (true) {
            $dias < 0 => ['Vencido há ' . plural(-$dias, 'dia', 'dias'), 'text-bad'],
            $dias === 0 => ['Vence hoje', 'text-warn'],
            $dias === 1 => ['Vence amanhã', 'text-warn'],
            $dias <= 7 => ['Vence em ' . $dias . ' dias', 'text-ink-soft'],
            default => ['', ''],
        };
    }
}
