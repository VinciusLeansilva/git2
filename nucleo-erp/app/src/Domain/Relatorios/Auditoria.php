<?php

declare(strict_types=1);

namespace Erp\Domain\Relatorios;

use Erp\Core\DB;
use Erp\Platform\Audit;

/**
 * Relatório da trilha de auditoria: filtros de busca, exportação e verificação da cadeia em blocos
 * (para mostrar o progresso em cadeias grandes sem estourar o tempo da requisição).
 */
final class Auditoria
{
    public const BLOCO = 5000;

    /** Rótulos das tabelas mais comuns (o resto aparece pelo nome técnico). */
    public const TABELAS = [
        'usuarios' => 'Usuários', 'perfis' => 'Perfis de acesso', 'empresas_unidades' => 'Empresas', 'configuracoes' => 'Configurações',
        'parceiros' => 'Clientes e fornecedores', 'produtos' => 'Produtos', 'vendas' => 'Vendas', 'compras' => 'Compras', 'lancamentos' => 'Títulos financeiros',
        'liquidacoes' => 'Baixas', 'estoque_movimentos' => 'Movimentos de estoque', 'nfes' => 'Notas fiscais', 'fechamentos' => 'Fechamentos', 'audit_logs' => 'Trilha de auditoria',
    ];

    /**
     * Monta o WHERE a partir dos filtros da tela (todos opcionais).
     * @param array<string,string> $f tabela, registro, usuario_id, acao, de, ate, ip, q
     * @return array{0:string,1:list<mixed>}
     */
    public static function filtros(array $f): array
    {
        $w = ['1 = 1'];
        $p = [];
        if (($t = trim($f['tabela'] ?? '')) !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $t)) {
            $w[] = 'a.tabela = ?';
            $p[] = $t;
        }
        if (($r = trim($f['registro'] ?? '')) !== '') {
            $w[] = 'a.registro_id = ?';
            $p[] = mb_substr($r, 0, 64);
        }
        if (($u = (int) ($f['usuario_id'] ?? 0)) > 0) {
            $w[] = 'a.usuario_id = ?';
            $p[] = $u;
        }
        if (($a = strtoupper(trim($f['acao'] ?? ''))) !== '' && preg_match('/^[A-Z0-9_]{1,30}$/', $a)) {
            $w[] = 'a.acao = ?';
            $p[] = $a;
        }
        if (($de = self::data($f['de'] ?? '')) !== null) {
            $w[] = 'a.criado_em >= ?';
            $p[] = $de . ' 00:00:00';
        }
        if (($ate = self::data($f['ate'] ?? '')) !== null) {
            $w[] = 'a.criado_em < ?';
            $p[] = date('Y-m-d', (int) strtotime($ate . ' +1 day')) . ' 00:00:00';
        }
        if (($ip = trim($f['ip'] ?? '')) !== '' && preg_match('/^[0-9a-fA-F.:]{2,45}$/', $ip)) {
            $w[] = 'a.ip LIKE ?';
            $p[] = addcslashes($ip, '%_\\') . '%';
        }
        if (($q = trim($f['q'] ?? '')) !== '') {
            $w[] = '(a.motivo LIKE ? OR a.usuario_nome LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($p, $like, $like);
        }
        return [implode(' AND ', $w), $p];
    }

    /**
     * Verifica um bloco da cadeia a partir do id informado.
     * @return array{ok:bool,verificados:int,total:int,proximo:?int,primeiro_erro:?int,detalhe:?string,concluido:bool}
     */
    public static function verificarBloco(int $desde = 0, int $limite = self::BLOCO): array
    {
        $limite = max(100, min(50000, $limite));
        $total = (int) DB::val('SELECT COUNT(*) FROM audit_logs');
        $desde = max(1, $desde);
        $fimBloco = DB::val('SELECT id FROM audit_logs WHERE id >= ? ORDER BY id LIMIT 1 OFFSET ' . ($limite - 1), [$desde]);
        $proximo = $fimBloco !== null ? DB::val('SELECT id FROM audit_logs WHERE id > ? ORDER BY id LIMIT 1', [(int) $fimBloco]) : null;
        // Último bloco: verifica tudo o que restar, inclusive o estado final da cadeia (remoção dos registros mais recentes).
        $r = Audit::verify($desde, $proximo === null ? 0 : $limite);
        $concluido = !$r['ok'] || $proximo === null;
        return [
            'ok' => $r['ok'], 'verificados' => $r['verificados'], 'total' => $total,
            'proximo' => $r['ok'] && $proximo !== null ? (int) $proximo : null,
            'primeiro_erro' => $r['primeiro_erro'], 'detalhe' => $r['detalhe'], 'concluido' => $concluido,
        ];
    }

    /**
     * Verificação completa (linha de comando, testes e cadeias pequenas): percorre os blocos e registra o resultado.
     * @return array{ok:bool,verificados:int,total:int,primeiro_erro:?int,detalhe:?string}
     */
    public static function verificar(int $bloco = self::BLOCO): array
    {
        $desde = 1;
        $soma = 0;
        do {
            $r = self::verificarBloco($desde, $bloco);
            $soma += $r['verificados'];
            $desde = (int) $r['proximo'];
        } while (!$r['concluido']);
        $res = ['ok' => $r['ok'], 'verificados' => $soma, 'total' => $r['total'], 'primeiro_erro' => $r['primeiro_erro'], 'detalhe' => $r['detalhe']];
        self::registrar($res);
        return $res;
    }

    /** @param array<string,mixed> $res */
    public static function registrar(array $res): void
    {
        Audit::record('audit_logs', $res['primeiro_erro'] ?? null, $res['ok'] ? 'VERIFICAR_CADEIA' : 'CADEIA_DIVERGENTE', null, [
            'resultado' => $res['ok'] ? 'íntegra' : 'divergente', 'verificados' => (int) $res['verificados'],
            'primeiro_erro' => $res['primeiro_erro'] ?? null, 'detalhe' => $res['detalhe'] ?? null,
        ]);
    }

    /** Último resultado registrado de verificação da cadeia. @return array<string,mixed>|null */
    public static function ultimaVerificacao(): ?array
    {
        $r = DB::one("SELECT id, acao, dados_novos, usuario_nome, criado_em FROM audit_logs WHERE tabela = 'audit_logs' AND acao IN ('VERIFICAR_CADEIA','CADEIA_DIVERGENTE') ORDER BY id DESC LIMIT 1");
        if (!$r) {
            return null;
        }
        $r['dados'] = json_decode((string) $r['dados_novos'], true) ?: [];
        return $r;
    }

    /** O próprio registro confere com o hash gravado? */
    public static function seloRegistro(array $row): bool
    {
        return hash_equals((string) $row['hash'], Audit::hash($row));
    }

    /** Link para a tela do registro auditado, quando existir. */
    public static function link(string $tabela, ?string $id): ?string
    {
        if ($id === null || $id === '' || !preg_match('/^[A-Za-z0-9_]+$/', $id)) {
            return null;
        }
        return match ($tabela) {
            'usuarios' => '/admin/usuarios/' . $id, 'perfis' => '/admin/perfis/' . $id, 'empresas_unidades' => '/admin/empresas/' . $id,
            'parceiros' => '/cadastros/parceiros/' . $id, 'produtos' => '/cadastros/produtos/' . $id, 'vendas' => '/vendas/' . $id,
            'compras' => '/compras/' . $id, 'nfes' => '/fiscal/nfe/' . $id, 'audit_logs' => ctype_digit($id) ? '/admin/auditoria/' . $id : null,
            'configuracoes' => '/admin/configuracoes#' . $id,
            default => null,
        };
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
