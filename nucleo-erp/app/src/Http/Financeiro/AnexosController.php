<?php

declare(strict_types=1);

namespace Erp\Http\Financeiro;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Core\ValidationException;
use Erp\Domain\Titulos;
use Erp\Platform\Empresa;

/** Documento do título (boleto, nota, contrato): enviar, abrir e remover com justificativa. */
final class AnexosController extends Controller
{
    public function enviar(Request $req): Response
    {
        $t = Tela::carregar($req);
        $arquivo = Tela::upload($req, 'anexo') ?? throw ValidationException::one('anexo', 'Escolha o arquivo do documento (PDF ou imagem).');
        Titulos::anexar((int) $t['id'], $arquivo);
        $this->flash('success', 'Documento anexado.');
        return $this->redirect('/financeiro/' . Tela::rota((string) $t['tipo']) . '/' . (int) $t['id'] . '#anexos');
    }

    public function abrir(Request $req): Response
    {
        $a = $this->anexo($req);
        $path = Titulos::caminhoAnexo($a) ?? throw new HttpException(404, 'O arquivo deste anexo não foi encontrado no servidor.');
        $inline = str_starts_with((string) $a['mime'], 'image/') || $a['mime'] === 'application/pdf';
        $nome = str_replace(['"', '\\'], '', (string) $a['nome_original']);
        return new Response((string) file_get_contents($path), 200, [
            'Content-Type' => (string) $a['mime'],
            'Content-Length' => (string) filesize($path),
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $nome . '"; filename*=UTF-8\'\'' . rawurlencode((string) $a['nome_original']),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, max-age=0, no-store',
        ]);
    }

    public function remover(Request $req): Response
    {
        $a = $this->anexo($req);
        $lancamentoId = Titulos::removerAnexo((int) $a['id'], $req->str('motivo'));
        $tipo = (string) DB::val('SELECT tipo FROM lancamentos WHERE id = ?', [$lancamentoId]);
        $this->flash('success', 'Anexo removido. O motivo ficou no histórico do título.');
        return $this->redirect('/financeiro/' . Tela::rota($tipo) . '/' . $lancamentoId . '#anexos');
    }

    /** @return array<string,mixed> anexo ativo de um título visível ao usuário */
    private function anexo(Request $req): array
    {
        $a = DB::one("SELECT a.*, l.tipo, l.empresa_id AS l_empresa FROM anexos a JOIN lancamentos l ON l.id = a.entidade_id
                      WHERE a.id = ? AND a.entidade = 'lancamentos' AND a.removido_em IS NULL", [(int) $req->param('id')]);
        if (!$a || (int) $a['l_empresa'] !== Empresa::id()) {
            throw new HttpException(404, 'Anexo não encontrado.');
        }
        if (!Titulos::visivel(['id' => (int) $a['entidade_id'], 'empresa_id' => (int) $a['l_empresa']])) {
            throw new HttpException(403, 'Este título é de um centro de custo que você não acompanha.');
        }
        return $a;
    }
}
