<?php

declare(strict_types=1);

namespace Erp\Http\Fiscal;

use Erp\Core\Controller;
use Erp\Core\HttpException;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Fiscal\Arquivos;
use Erp\Domain\Fiscal\Danfe;
use Erp\Domain\Fiscal\EnvioEmail;

/** XML e DANFE abertos pelo destinatário a partir dos links assinados do e-mail (sem login). */
final class PublicoController extends Controller
{
    public function xml(Request $req): Response
    {
        $n = $this->nota($req);
        $conteudo = Arquivos::ler((string) $n['xml_autorizado']);
        if ($conteudo === null) {
            throw new HttpException(404, 'O XML desta nota não está disponível. Fale com quem emitiu a nota.');
        }
        return (new Response($conteudo))->header('Content-Type', 'application/xml; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="' . $n['chave'] . '-procNFe.xml"')
            ->header('X-Content-Type-Options', 'nosniff')->header('X-Robots-Tag', 'noindex')->noCache();
    }

    public function danfe(Request $req): Response
    {
        $n = $this->nota($req);
        return $this->view('fiscal/nfe/danfe', [
            'title' => 'DANFE NF-e ' . $n['numero'], 'n' => $n, 'd' => Danfe::dados($n),
            'layout' => 'fiscal/publico', 'linkXml' => EnvioEmail::link($n, 'xml', (int) $req->param('exp')),
        ])->header('X-Robots-Tag', 'noindex')->noCache();
    }

    /** @return array<string,mixed> */
    private function nota(Request $req): array
    {
        $n = EnvioEmail::notaDoLink((int) $req->param('id'), (int) $req->param('exp'), (string) $req->param('sig'));
        if (!$n['xml_autorizado']) {
            throw new HttpException(404, 'Link inválido.');
        }
        return $n;
    }
}
