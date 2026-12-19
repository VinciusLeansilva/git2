<?php

declare(strict_types=1);

namespace Erp\Http\Fiscal;

use Erp\Core\Controller;
use Erp\Core\DB;
use Erp\Core\Request;
use Erp\Core\Response;
use Erp\Domain\Fiscal\Arquivos;
use Erp\Domain\Fiscal\Certificado;
use Erp\Domain\Fiscal\Chave;
use Erp\Domain\Fiscal\Configuracao;
use Erp\Domain\Fiscal\Danfe;
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\EnvioEmail;
use Erp\Domain\Fiscal\Eventos;
use Erp\Domain\Fiscal\Previa;
use Erp\Domain\Fiscal\Rejeicoes;
use Erp\Domain\Fiscal\Remessa;
use Erp\Domain\Producao\Ordens;
use Erp\Support\Dec;
use Erp\Http\Lista;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Historico;

/** NF-e modelo 55: lista, prévia/emissão a partir da venda, ficha e arquivos. */
final class NfeController extends Controller
{
    private const CAMPOS_OPCOES = ['natureza_operacao', 'consumidor_final', 'modalidade_frete', 'transportadora_id', 'volumes', 'especie',
        'peso_bruto', 'peso_liquido', 'informacoes_complementares'];

    public function index(Request $req): Response
    {
        $aba = $req->query('aba') === 'pendentes' ? 'pendentes' : 'notas';
        $f = ['q' => trim($req->query('q')), 'status' => $req->query('status'), 'de' => $req->query('de'), 'ate' => $req->query('ate')];
        $where = 'n.empresa_id = ?';
        $params = [Empresa::id()];
        if ($f['q'] !== '') {
            $dig = preg_replace('/\D/', '', $f['q']);
            $where .= ' AND (n.numero = ? OR n.chave = ? OR p.nome LIKE ? OR p.documento = ? OR v.numero = ?)';
            array_push($params, ctype_digit($f['q']) ? (int) $f['q'] : -1, $dig, Lista::like($f['q']), $dig, ctype_digit($f['q']) ? (int) $f['q'] : -1);
        }
        if (isset(Emissor::ROTULOS[$f['status']])) {
            $where .= ' AND n.status = ?';
            $params[] = $f['status'];
        }
        foreach (['de' => '>=', 'ate' => '<='] as $k => $op) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f[$k])) {
                $where .= " AND DATE(n.data_emissao) $op ?";
                $params[] = $f[$k];
            }
        }
        $lista = Lista::paginar($req, 'FROM nfes n LEFT JOIN parceiros p ON p.id = n.destinatario_id LEFT JOIN vendas v ON v.id = n.venda_id WHERE ' . $where, $params,
            'n.*, p.nome AS destinatario, p.documento AS destinatario_doc, v.numero AS venda_numero',
            ['numero' => 'n.numero', 'emissao' => 'n.data_emissao', 'valor' => 'n.valor_total', 'destinatario' => 'p.nome'], '-numero');
        $resumo = DB::one("SELECT SUM(status = 'AUTORIZADA' AND data_emissao >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS autorizadas_mes,
                COALESCE(SUM(CASE WHEN status = 'AUTORIZADA' AND data_emissao >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN valor_total END), 0) AS valor_mes,
                SUM(status IN ('RASCUNHO','ASSINADA','ENVIADA','REJEITADA')) AS pendentes FROM nfes WHERE empresa_id = ?", [Empresa::id()]) ?? [];
        $semNota = self::vendasSemNota();
        return $this->view('fiscal/nfe/index', [
            'title' => 'Notas fiscais', 'aba' => $aba, 'f' => $f, 'lista' => $lista, 'resumo' => $resumo, 'semNota' => $semNota,
            'certificado' => Certificado::info(), 'ambiente' => Configuracao::ambiente(), 'podeEmitir' => Auth::can('fiscal.emitir'),
            'podeConfigurar' => Auth::can('fiscal.configurar'),
        ]);
    }

    public function nova(Request $req): Response
    {
        $vendaId = $req->int('venda_id');
        if ($vendaId <= 0) {
            $this->flash('info', 'Escolha a venda faturada que vai virar nota.');
            return $this->redirect('/fiscal/nfe?aba=pendentes');
        }
        $p = Previa::montar($vendaId);
        if ($p['existente']) {
            $this->flash('info', 'Esta venda já tem nota: abrimos a NF-e nº ' . $p['existente']['numero'] . '.');
            return $this->redirect('/fiscal/nfe/' . (int) $p['existente']['id']);
        }
        return $this->view('fiscal/nfe/nova', ['title' => 'Emitir NF-e', 'p' => $p, 'transportadoras' => self::transportadoras()]);
    }

    public function emitir(Request $req): Response
    {
        $r = Emissor::emitir($req->int('venda_id'), self::opcoes($req));
        $this->flash(...self::mensagem($r));
        return $this->redirect('/fiscal/nfe/' . $r['nfe_id']);
    }

    public function ver(Request $req): Response
    {
        $n = DB::one('SELECT n.*, v.numero AS venda_numero, v.status AS venda_status, p.nome AS destinatario, p.documento AS destinatario_doc, p.ie AS destinatario_ie,
                p.cidade AS destinatario_cidade, p.uf AS destinatario_uf, COALESCE(NULLIF(p.email_nfe, \'\'), p.email) AS destinatario_email, t.nome AS transportadora, u.nome AS criado_por_nome, b.codigo AS bem_codigo, b.nome AS bem_nome
            FROM nfes n LEFT JOIN vendas v ON v.id = n.venda_id LEFT JOIN parceiros p ON p.id = n.destinatario_id LEFT JOIN parceiros t ON t.id = n.transportadora_id
            LEFT JOIN usuarios u ON u.id = n.criado_por LEFT JOIN bens b ON b.id = n.bem_id WHERE n.id = ? AND n.empresa_id = ?', [(int) $req->param('id'), Empresa::id()]) ?? $this->notFound();
        $id = (int) $n['id'];
        $editavel = in_array($n['status'], ['RASCUNHO', 'REJEITADA'], true);
        return $this->view('fiscal/nfe/show', [
            'title' => 'NF-e ' . $n['numero'], 'n' => $n,
            'itens' => DB::all('SELECT * FROM nfes_itens WHERE nfe_id = ? ORDER BY numero_item', [$id]),
            'eventos' => DB::all('SELECT e.*, u.nome AS usuario FROM nfes_eventos e LEFT JOIN usuarios u ON u.id = e.criado_por WHERE e.nfe_id = ? ORDER BY e.id DESC', [$id]),
            'horasCancelar' => Eventos::horasParaCancelar($n),
            'saldo' => str_starts_with((string) $n['operacao'], 'REMESSA') && $n['status'] === 'AUTORIZADA' ? Remessa::saldo($id) : [],
            'retornos' => DB::all('SELECT r.*, i.descricao, u.nome AS usuario FROM nfes_retornos r JOIN nfes_itens i ON i.id = r.nfe_item_id
                LEFT JOIN usuarios u ON u.id = r.criado_por WHERE r.nfe_id = ? ORDER BY r.id DESC', [$id]),
            'ordem' => $n['ordem_id'] ? Ordens::leitura((int) $n['ordem_id']) : null,
            'podeCancelar' => Auth::can('fiscal.cancelar'),
            'transmissoes' => DB::all('SELECT t.*, u.nome AS usuario FROM nfes_transmissoes t LEFT JOIN usuarios u ON u.id = t.criado_por WHERE t.nfe_id = ? ORDER BY t.id DESC', [$id]),
            'historico' => Historico::de('nfes', $id),
            'explicacao' => $n['cstat'] && in_array($n['status'], ['REJEITADA', 'DENEGADA', 'ASSINADA', 'ENVIADA'], true) ? Rejeicoes::explicar((int) $n['cstat'], (string) $n['motivo_rejeicao']) : null,
            'previa' => $editavel && Auth::can('fiscal.emitir') ? ($n['operacao'] !== 'VENDA' ? self::previaRemessa($n) : ($n['venda_id'] ? Previa::montar((int) $n['venda_id'], [], $n) : null)) : null,
            'chaveFmt' => $n['chave'] ? Chave::formatar((string) $n['chave']) : '',
            'temXml' => Arquivos::existe($n['xml_autorizado'] ?: $n['xml_arquivo']),
            'certificado' => Certificado::info(),
            'transportadoras' => $editavel ? self::transportadoras() : [],
            'podeEmitir' => Auth::can('fiscal.emitir'),
        ]);
    }

    public function xml(Request $req): Response
    {
        $n = Emissor::nota((int) $req->param('id'));
        $autorizado = $n['xml_autorizado'] && in_array($n['status'], ['AUTORIZADA', 'DENEGADA', 'CANCELADA'], true);
        $conteudo = Arquivos::ler($autorizado ? $n['xml_autorizado'] : $n['xml_arquivo']);
        if ($conteudo === null) {
            $this->flash('error', 'O arquivo XML desta nota não foi encontrado no servidor. Gere a nota de novo ou fale com o suporte.');
            return $this->redirect('/fiscal/nfe/' . (int) $n['id']);
        }
        $sufixo = $autorizado ? '-procNFe' : ($n['status'] === 'RASCUNHO' ? '-nao-assinada' : '-assinada');
        return (new Response($conteudo))->header('Content-Type', 'application/xml; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="' . $n['chave'] . $sufixo . '.xml"')
            ->header('X-Content-Type-Options', 'nosniff')->noCache();
    }

    public function danfe(Request $req): Response
    {
        $n = Emissor::nota((int) $req->param('id'));
        if ($n['status'] === 'REJEITADA') {
            $this->flash('warning', 'Nota rejeitada não tem DANFE: corrija e reemita primeiro.');
            return $this->redirect('/fiscal/nfe/' . (int) $n['id']);
        }
        return $this->view('fiscal/nfe/danfe', ['title' => 'DANFE NF-e ' . $n['numero'], 'n' => $n, 'd' => Danfe::dados($n)]);
    }

    public function email(Request $req): Response
    {
        $id = (int) $req->param('id');
        $r = EnvioEmail::enviar($id, $req->str('email'));
        $this->flash('success', 'E-mail com o XML e o DANFE colocado na fila para ' . $r['para'] . '. Os links valem por ' . EnvioEmail::VALIDADE_DIAS . ' dias.');
        return $this->redirect('/fiscal/nfe/' . $id);
    }

    public function cancelar(Request $req): Response
    {
        $id = (int) $req->param('id');
        $r = Eventos::cancelar($id, $req->str('justificativa'));
        $this->flash($r['ok'] ? 'success' : 'error', $r['ok']
            ? 'NF-e cancelada (protocolo ' . $r['protocolo'] . '). A venda e o estoque não mudam: cancele a venda se for o caso.'
            : 'A SEFAZ recusou o cancelamento (' . $r['cstat'] . '): ' . Rejeicoes::explicar($r['cstat'], $r['motivo'])['acao']);
        return $this->redirect('/fiscal/nfe/' . $id);
    }

    public function cartaCorrecao(Request $req): Response
    {
        $id = (int) $req->param('id');
        $r = Eventos::cartaCorrecao($id, $req->str('correcao'));
        $this->flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Carta de correção registrada (protocolo ' . $r['protocolo'] . ').'
            : 'A SEFAZ recusou a carta de correção (' . $r['cstat'] . '): ' . $r['motivo']);
        return $this->redirect('/fiscal/nfe/' . $id . '#eventos');
    }

    public function eventoXml(Request $req): Response
    {
        $n = Emissor::nota((int) $req->param('id'));
        $ev = DB::one('SELECT * FROM nfes_eventos WHERE id = ? AND nfe_id = ?', [(int) $req->param('ev'), (int) $n['id']]) ?? $this->notFound();
        $xml = Arquivos::ler($ev['xml_arquivo']);
        if ($xml === null) {
            $this->notFound();
        }
        $nome = $n['chave'] . '-' . ($ev['tipo'] === 'CANCELAMENTO' ? 'cancelamento' : 'cce-' . $ev['sequencia']) . '.xml';
        return (new Response($xml))->header('Content-Type', 'application/xml; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="' . $nome . '"')->header('X-Content-Type-Options', 'nosniff')->noCache();
    }

    public function reemitir(Request $req): Response
    {
        $r = Emissor::reemitir((int) $req->param('id'), self::opcoes($req));
        $this->flash(...self::mensagem($r));
        return $this->redirect('/fiscal/nfe/' . $r['nfe_id']);
    }

    public function transmitir(Request $req): Response
    {
        $r = Emissor::transmitir((int) $req->param('id'));
        $this->flash(...self::mensagem($r));
        return $this->redirect('/fiscal/nfe/' . $r['nfe_id']);
    }

    public function consultar(Request $req): Response
    {
        $r = Emissor::consultar((int) $req->param('id'));
        $this->flash(...self::mensagem($r));
        return $this->redirect('/fiscal/nfe/' . $r['nfe_id']);
    }

    /** Prévia de reemissão de remessa; dados que deixaram de valer viram pendência em vez de erro na tela. @param array<string,mixed> $n */
    private static function previaRemessa(array $n): ?array
    {
        try {
            return Remessa::previaDaNota($n, []);
        } catch (\Erp\Core\ValidationException $e) {
            return ['pendencias' => array_map(static fn (string $m): array => ['texto' => $m, 'link' => null, 'acao' => null], array_values($e->errors)),
                'avisos' => [], 'pagamentos' => ['avisos' => []], 'opcoes' => ['natureza_operacao' => $n['natureza_operacao'], 'consumidor_final' => (int) $n['consumidor_final'],
                'modalidade_frete' => (int) $n['modalidade_frete'], 'transportadora_id' => $n['transportadora_id'], 'volumes' => 1, 'especie' => 'VOLUME', 'peso_bruto' => 0,
                'peso_liquido' => 0, 'informacoes_complementares' => (string) $n['informacoes_complementares']], 'totais' => ['vNF' => Dec::cents((string) $n['valor_total'])]];
        }
    }

    /** @return array<string,mixed> */
    private static function opcoes(Request $req): array
    {
        $o = [];
        foreach (self::CAMPOS_OPCOES as $k) {
            if (array_key_exists($k, $req->post)) {
                $o[$k] = is_string($req->post[$k]) ? $req->post[$k] : '';
            }
        }
        if (array_key_exists('natureza_operacao', $o)) {
            $o['consumidor_final'] = $req->bool('consumidor_final') ? '1' : '0';
        }
        return $o;
    }

    /** @param array{status:string,cstat:?int,motivo:?string} $r @return array{0:string,1:string} */
    private static function mensagem(array $r): array
    {
        return match ($r['status']) {
            'AUTORIZADA' => ['success', 'NF-e autorizada pela SEFAZ. O XML e o DANFE já podem ser baixados.'],
            'RASCUNHO' => ['success', 'XML da NF-e gerado e validado no leiaute 4.00. Instale o certificado A1 para assinar e transmitir.'],
            'REJEITADA' => ['error', 'A SEFAZ rejeitou a nota (' . $r['cstat'] . '). Veja abaixo o que corrigir; o número foi mantido.'],
            'DENEGADA' => ['error', 'Uso denegado pela SEFAZ (' . $r['cstat'] . '): o número fica registrado e a nota não tem valor.'],
            'ENVIADA' => ['warning', 'A SEFAZ não respondeu. Use "Consultar na SEFAZ" em alguns minutos antes de transmitir de novo.'],
            default => ['warning', 'A nota está assinada, mas a SEFAZ está indisponível (' . ($r['motivo'] ?? 'sem resposta') . '). Transmita novamente em instantes.'],
        };
    }

    /** @return list<array<string,mixed>> */
    private static function vendasSemNota(): array
    {
        return DB::all("SELECT v.id, v.numero, v.data_faturamento, v.total, v.status, p.nome AS cliente, p.uf
            FROM vendas v LEFT JOIN parceiros p ON p.id = v.cliente_id
            WHERE v.empresa_id = ? AND v.status IN ('FATURADO','ENTREGUE')
              AND EXISTS (SELECT 1 FROM vendas_itens vi JOIN produtos pr ON pr.id = vi.produto_id WHERE vi.venda_id = v.id AND pr.tipo <> 'SERVICO')
              AND NOT EXISTS (SELECT 1 FROM nfes n WHERE n.venda_id = v.id AND n.status IN ('RASCUNHO','ASSINADA','ENVIADA','AUTORIZADA','REJEITADA'))
            ORDER BY v.data_faturamento DESC, v.id DESC LIMIT 100", [Empresa::id()]);
    }

    /** @return array<int,string> */
    private static function transportadoras(): array
    {
        $out = [];
        foreach (DB::all('SELECT id, nome FROM parceiros WHERE transportadora = 1 AND ativo = 1 ORDER BY nome LIMIT 200') as $t) {
            $out[(int) $t['id']] = (string) $t['nome'];
        }
        return $out;
    }
}
