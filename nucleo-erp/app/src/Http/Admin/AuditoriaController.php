<?php

declare(strict_types=1);

namespace Erp\Http\Admin;

use Erp\Core\Controller;
use Erp\Core\Csv;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Relatorios\Auditoria;
use Erp\Http\Lista;
use Erp\Platform\Audit;

/** Trilha de auditoria: busca, detalhe antes/depois, verificação da cadeia e exportação. */
final class AuditoriaController extends Controller
{
    private const CAMPOS = ['tabela', 'registro', 'usuario_id', 'acao', 'de', 'ate', 'ip', 'q'];

    public function index(Request $req): Response
    {
        $f = $this->f($req);
        [$where, $params] = Auditoria::filtros($f);
        $lista = Lista::paginar($req, 'FROM audit_logs a WHERE ' . $where, $params,
            'a.id, a.empresa_id, a.tabela, a.registro_id, a.acao, a.motivo, a.usuario_id, a.usuario_nome, a.ip, a.criado_em,
             (a.dados_anteriores IS NOT NULL) AS tem_antes, (a.dados_novos IS NOT NULL) AS tem_depois',
            ['id' => 'a.id', 'quando' => 'a.criado_em', 'tabela' => 'a.tabela', 'usuario' => 'a.usuario_nome'], '-id', 50);
        return $this->view('admin/auditoria/index', [
            'title' => 'Auditoria', 'lista' => $lista, 'f' => $f,
            'tabelas' => DB::col('SELECT DISTINCT tabela FROM audit_logs ORDER BY tabela'),
            'acoes' => DB::col('SELECT DISTINCT acao FROM audit_logs ORDER BY acao'),
            'usuarios' => array_column(DB::all('SELECT id, nome FROM usuarios ORDER BY nome'), 'nome', 'id'),
            'total' => (int) DB::val('SELECT COUNT(*) FROM audit_logs'),
            'ultima' => Auditoria::ultimaVerificacao(),
        ]);
    }

    public function ver(Request $req): Response
    {
        $row = DB::one('SELECT a.*, e.nome AS empresa_nome FROM audit_logs a LEFT JOIN empresas_unidades e ON e.id = a.empresa_id WHERE a.id = ?', [(int) $req->param('id')])
            ?? $this->notFound();
        $base = $row;
        unset($base['empresa_nome']);
        return $this->view('admin/auditoria/show', [
            'title' => 'Registro de auditoria nº ' . $row['id'], 'a' => $row,
            'diff' => Audit::diff($row['dados_anteriores'], $row['dados_novos']),
            'antes' => $row['dados_anteriores'] ? (array) json_decode((string) $row['dados_anteriores'], true) : null,
            'depois' => $row['dados_novos'] ? (array) json_decode((string) $row['dados_novos'], true) : null,
            'selo' => Auditoria::seloRegistro($base),
            'elo' => $row['hash_anterior'] === (DB::val('SELECT hash FROM audit_logs WHERE id < ? ORDER BY id DESC LIMIT 1', [(int) $row['id']]) ?? str_repeat('0', 64)),
            'link' => Auditoria::link((string) $row['tabela'], $row['registro_id'] !== null ? (string) $row['registro_id'] : null),
            'anterior' => DB::val('SELECT MAX(id) FROM audit_logs WHERE id < ?', [(int) $row['id']]),
            'seguinte' => DB::val('SELECT MIN(id) FROM audit_logs WHERE id > ?', [(int) $row['id']]),
            'doRegistro' => $row['registro_id'] !== null ? (int) DB::val('SELECT COUNT(*) FROM audit_logs WHERE tabela = ? AND registro_id = ?', [$row['tabela'], $row['registro_id']]) : 0,
        ]);
    }

    /** POST JSON {desde}: verifica um bloco e devolve o progresso; no último bloco registra o resultado na trilha. */
    public function verificar(Request $req): Response
    {
        @set_time_limit(120);
        $desde = (int) ($req->json()['desde'] ?? $req->int('desde', 1));
        $r = Auditoria::verificarBloco(max(1, $desde));
        if ($r['concluido']) {
            $verificados = $r['ok'] ? $r['total'] : (int) DB::val('SELECT COUNT(*) FROM audit_logs WHERE id <= ?', [(int) $r['primeiro_erro']]);
            Auditoria::registrar($r + ['verificados' => $verificados]);
            $r['verificados_total'] = $verificados;
        }
        return $this->json(['ok' => true, 'resultado' => $r]);
    }

    public function exportar(Request $req): Response
    {
        [$where, $params] = Auditoria::filtros($this->f($req));
        $stmt = DB::run('SELECT a.id, a.criado_em, a.tabela, a.registro_id, a.acao, a.usuario_nome, a.ip, a.motivo, a.dados_anteriores, a.dados_novos, a.hash
                           FROM audit_logs a WHERE ' . $where . ' ORDER BY a.id DESC LIMIT 50000', $params);
        return Csv::response('auditoria-' . date('Y-m-d') . '.csv',
            ['Nº', 'Data e hora', 'Tabela', 'Registro', 'Ação', 'Usuário', 'IP', 'Justificativa', 'Antes', 'Depois', 'Hash'],
            (static function () use ($stmt): \Generator {
                while ($r = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                    yield [$r['id'], dt($r['criado_em'], 'd/m/Y H:i:s'), $r['tabela'], $r['registro_id'], $r['acao'], $r['usuario_nome'], $r['ip'], $r['motivo'],
                        $r['dados_anteriores'], $r['dados_novos'], $r['hash']];
                }
            })());
    }

    /** @return array<string,string> */
    private function f(Request $req): array
    {
        $f = [];
        foreach (self::CAMPOS as $c) {
            $f[$c] = trim($req->query($c));
        }
        return $f;
    }
}
