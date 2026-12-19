<?php

declare(strict_types=1);

namespace Erp\Http\Fiscal;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Fiscal\Configuracao;
use Erp\Domain\Fiscal\Eventos;
use Erp\Domain\Fiscal\Rejeicoes;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;

/** Inutilização de faixas de numeração da NF-e (números pulados ou de notas abandonadas). */
final class InutilizacoesController extends Controller
{
    public function index(Request $req): Response
    {
        $empresa = Empresa::id();
        $amb = Configuracao::ambiente();
        $serie = Configuracao::serie();
        // Lacunas: números reservados que nunca foram autorizados (prontos/rejeitados) — candidatos à inutilização.
        $abandonadas = DB::all("SELECT id, numero, serie, status, data_emissao FROM nfes WHERE empresa_id = ? AND ambiente = ? AND status IN ('RASCUNHO','REJEITADA')
            AND data_emissao < DATE_SUB(NOW(), INTERVAL 1 DAY) ORDER BY numero LIMIT 50", [$empresa, $amb]);
        return $this->view('fiscal/inutilizacoes', [
            'title' => 'Inutilização de numeração',
            'lista' => DB::all('SELECT i.*, u.nome AS usuario FROM nfes_inutilizacoes i LEFT JOIN usuarios u ON u.id = i.criado_por
                WHERE i.empresa_id = ? ORDER BY i.id DESC LIMIT 100', [$empresa]),
            'abandonadas' => $abandonadas, 'ambiente' => $amb, 'serie' => $serie,
            'sugestao' => [
                'serie' => $req->query('serie', (string) $serie),
                'numero_inicial' => $req->query('numero', ''),
                'numero_final' => $req->query('numero', ''),
            ],
            'podeInutilizar' => Auth::can('fiscal.cancelar'),
        ]);
    }

    public function criar(Request $req): Response
    {
        $num = static fn (string $k): int => ctype_digit(trim($req->str($k))) ? (int) trim($req->str($k)) : -1;
        $r = Eventos::inutilizar($num('serie'), $num('numero_inicial'), $num('numero_final'), $req->str('justificativa'));
        $this->flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Numeração inutilizada (protocolo ' . $r['protocolo'] . ').'
            : 'A SEFAZ recusou a inutilização (' . $r['cstat'] . '): ' . Rejeicoes::explicar($r['cstat'], $r['motivo'])['acao']);
        return $this->redirect('/fiscal/inutilizacoes');
    }
}
