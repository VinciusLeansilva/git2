<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use DateTimeImmutable;
use Erp\Core\App;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;

/**
 * Eventos da NF-e: cancelamento (110111), carta de correção (110110) e inutilização de faixa de numeração.
 * Mesmo desenho da emissão: XML assinado e validado no XSD, envio fora da transação, retorno gravado com auditoria.
 */
final class Eventos
{
    public const PRAZO_CANCELAMENTO_H = 24;
    public const CANCELAMENTO = '110111';
    public const CARTA_CORRECAO = '110110';
    public const COND_USO = 'A Carta de Correcao e disciplinada pelo paragrafo 1o-A do art. 7o do Convenio S/N, de 15 de dezembro de 1970 e pode ser utilizada para regularizacao de erro ocorrido na emissao de documento fiscal, desde que o erro nao esteja relacionado com: I - as variaveis que determinam o valor do imposto tais como: base de calculo, aliquota, diferenca de preco, quantidade, valor da operacao ou da prestacao; II - a correcao de dados cadastrais que implique mudanca do remetente ou do destinatario; III - a data de emissao ou de saida.';

    /** Horas que ainda restam para cancelar (null = não cancelável). */
    public static function horasParaCancelar(array $n): ?int
    {
        if ($n['status'] !== 'AUTORIZADA' || !$n['autorizada_em']) {
            return null;
        }
        $limite = strtotime((string) $n['autorizada_em']) + self::PRAZO_CANCELAMENTO_H * 3600;
        return $limite > time() ? (int) ceil(($limite - time()) / 3600) : 0;
    }

    /** @return array{ok:bool,cstat:int,motivo:string,protocolo:?string} */
    public static function cancelar(int $nfeId, string $justificativa): array
    {
        self::exigir('fiscal.cancelar', 'Seu perfil não pode cancelar notas fiscais.');
        $n = Emissor::nota($nfeId);
        $just = self::texto($justificativa, 'justificativa', 15, 255, 'A justificativa do cancelamento precisa de 15 a 255 caracteres (ex.: "Pedido cancelado pelo cliente antes da entrega").');
        if ($n['status'] !== 'AUTORIZADA') {
            throw new HttpException(409, 'Só notas autorizadas podem ser canceladas. ' . ($n['status'] === 'CANCELADA' ? 'Esta já está cancelada.' : 'Notas não autorizadas não precisam de cancelamento: inutilize o número.'));
        }
        if (self::horasParaCancelar($n) === 0) {
            throw new HttpException(409, 'O prazo de ' . self::PRAZO_CANCELAMENTO_H . ' h para cancelar terminou em ' . date('d/m/Y H:i', (int) strtotime((string) $n['autorizada_em']) + self::PRAZO_CANCELAMENTO_H * 3600)
                . '. Agora a correção é por nota de devolução/entrada ou, se for só dado não fiscal, carta de correção.');
        }
        $det = '<descEvento>Cancelamento</descEvento><nProt>' . self::x((string) $n['protocolo']) . '</nProt><xJust>' . self::x($just) . '</xJust>';
        return self::evento($n, self::CANCELAMENTO, 1, $det, 'envEventoCancNFe_v1.00.xsd', 'CANCELAMENTO', $just);
    }

    /** @return array{ok:bool,cstat:int,motivo:string,protocolo:?string} */
    public static function cartaCorrecao(int $nfeId, string $correcao, bool $confirmado = false): array
    {
        self::exigir('fiscal.emitir', 'Seu perfil não pode emitir carta de correção.');
        $n = Emissor::nota($nfeId);
        $txt = self::texto($correcao, 'correcao', 15, 1000, 'Descreva a correção com 15 a 1000 caracteres (ex.: "Onde se lê volume 1, leia-se volumes 2").');
        if ($n['status'] !== 'AUTORIZADA') {
            throw new HttpException(409, 'Carta de correção só vale para nota autorizada e não cancelada.');
        }
        $vedadas = self::vedacoesCce($txt);
        if ($vedadas && !$confirmado) {
            throw new ValidationException([
                'correcao' => 'Pelo texto, a correção mexe em ' . self::lista($vedadas) . ' — a carta de correção não pode alterar isso (Convênio SINIEF s/nº de 1970, art. 7º, § 1º-A). '
                    . 'Para valor ou quantidade a maior, emita nota complementar; a menor ou destinatário errado: cancele em até 24 h e emita outra, ou faça a devolução.',
                'confirmar_vedacao' => 'Se o texto só cita esses dados sem alterá-los, marque a confirmação e registre de novo.',
            ], 'A carta de correção não pode alterar ' . self::lista($vedadas) . '. Veja as alternativas no formulário.');
        }
        $seq = (int) DB::val("SELECT COALESCE(MAX(sequencia), 0) FROM nfes_eventos WHERE nfe_id = ? AND tipo = 'CARTA_CORRECAO' AND cstat IN (135, 136)", [$nfeId]) + 1;
        if ($seq > 20) {
            throw new HttpException(409, 'A nota já tem 20 cartas de correção, o limite da SEFAZ.');
        }
        $det = '<descEvento>Carta de Correcao</descEvento><xCorrecao>' . self::x($txt) . '</xCorrecao><xCondUso>' . self::COND_USO . '</xCondUso>';
        return self::evento($n, self::CARTA_CORRECAO, $seq, $det, 'envCCe_v1.00.xsd', 'CARTA_CORRECAO', $txt);
    }

    /**
     * Assuntos vedados à CC-e citados no texto (art. 7º, § 1º-A do Convênio SINIEF s/nº/70): variáveis que determinam o valor do imposto
     * (base, alíquota, preço, quantidade, valor), dados cadastrais que mudem o remetente ou o destinatário e a data de emissão ou de saída.
     * @return list<string>
     */
    public static function vedacoesCce(string $texto): array
    {
        $t = mb_strtolower(strtr($texto, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ç' => 'c',
            'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ç' => 'c', 'Ã' => 'a', 'Õ' => 'o', 'Â' => 'a', 'Ê' => 'e', 'Ô' => 'o']));
        $regras = [
            'valor ou preço' => '/\b(valor(es)?|preco|vlr|vl\.?\s?unit|total da nota|desconto|acrescimo)\b|r\$\s*\d/u',
            'quantidade' => '/\b(quantidades?|qtde?s?|qtd\.?|quant\.)(?=\W|$)/u',
            'base de cálculo, alíquota ou imposto' => '/\b(base de calculo|aliquotas?|icms|ipi|pis|cofins|substituicao tributaria|cst|csosn)\b/u',
            'data de emissão ou de saída' => '/\bdata (de |da )?(emissao|saida|entrada)\b|\bdt\.? ?(emissao|saida)\b/u',
            'emitente ou destinatário' => '/\b(cnpj|cpf|inscricao estadual|razao social)\b|\b(outro|trocar?|mudar|substituir|alterar) (o |de )?(destinatario|cliente|emitente)\b|\bdestinatario (errado|correto|e o)\b/u',
        ];
        $out = [];
        foreach ($regras as $rotulo => $re) {
            if (preg_match($re, $t)) {
                $out[] = $rotulo;
            }
        }
        return $out;
    }

    /** @param list<string> $itens */
    private static function lista(array $itens): string
    {
        return count($itens) > 1 ? implode(', ', array_slice($itens, 0, -1)) . ' e ' . end($itens) : (string) ($itens[0] ?? '');
    }

    /**
     * Inutiliza uma faixa de números nunca autorizados (pulos de numeração, notas rejeitadas abandonadas).
     * @return array{ok:bool,cstat:int,motivo:string,protocolo:?string,id:int}
     */
    public static function inutilizar(int $serie, int $inicial, int $final, string $justificativa): array
    {
        self::exigir('fiscal.cancelar', 'Seu perfil não pode inutilizar numeração.');
        $e = [];
        if ($serie < 0 || $serie > 889) {
            $e['serie'] = 'Série de 0 a 889.';
        }
        if ($inicial < 1 || $inicial > 999_999_999) {
            $e['numero_inicial'] = 'Número inicial inválido.';
        }
        if ($final < $inicial || $final > 999_999_999) {
            $e['numero_final'] = 'O número final precisa ser igual ou maior que o inicial.';
        } elseif ($final - $inicial >= 10_000) {
            $e['numero_final'] = 'Inutilize no máximo 10.000 números por pedido.';
        }
        $just = trim(Texto::limpar($justificativa, 0));
        if (mb_strlen($just) < 15 || mb_strlen($just) > 255) {
            $e['justificativa'] = 'Justificativa com 15 a 255 caracteres (ex.: "Numeração pulada por falha do sistema").';
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        $empresaId = Empresa::id();
        $amb = Configuracao::ambiente();
        $usadas = DB::all("SELECT numero, status FROM nfes WHERE empresa_id = ? AND modelo = 55 AND serie = ? AND ambiente = ? AND numero BETWEEN ? AND ?
            AND status IN ('ASSINADA','ENVIADA','AUTORIZADA','CANCELADA','DENEGADA','INUTILIZADA') ORDER BY numero LIMIT 5", [$empresaId, $serie, $amb, $inicial, $final]);
        if ($usadas) {
            throw Campo::erro('numero_inicial', sprintf('O número %d já foi %s. Ajuste a faixa.', $usadas[0]['numero'],
                in_array($usadas[0]['status'], ['ASSINADA', 'ENVIADA'], true) ? 'enviado à SEFAZ (consulte a nota antes)' : 'usado (' . mb_strtolower(Emissor::rotulo($usadas[0]['status'])) . ')'));
        }
        if (DB::val("SELECT 1 FROM nfes_inutilizacoes WHERE empresa_id = ? AND serie = ? AND ambiente = ? AND status = 'HOMOLOGADA' AND numero_inicial <= ? AND numero_final >= ?",
            [$empresaId, $serie, $amb, $final, $inicial])) {
            throw Campo::erro('numero_inicial', 'Parte desta faixa já foi inutilizada.');
        }
        $cert = Certificado::carregar();
        $emit = Configuracao::emitente($empresaId);
        $cUF = (int) Tabelas::cUF((string) $emit['uf']);
        $ano = date('y');
        $cnpj = (string) $emit['cnpj'];
        $id = 'ID' . $cUF . $ano . $cnpj . '55' . str_pad((string) $serie, 3, '0', STR_PAD_LEFT) . str_pad((string) $inicial, 9, '0', STR_PAD_LEFT) . str_pad((string) $final, 9, '0', STR_PAD_LEFT);
        $xml = '<inutNFe xmlns="' . MontadorNfe::NS . '" versao="4.00"><infInut Id="' . $id . '"><tpAmb>' . $amb . '</tpAmb><xServ>INUTILIZAR</xServ><cUF>' . $cUF
            . '</cUF><ano>' . $ano . '</ano><CNPJ>' . $cnpj . '</CNPJ><mod>55</mod><serie>' . $serie . '</serie><nNFIni>' . $inicial . '</nNFIni><nNFFin>' . $final
            . '</nNFFin><xJust>' . self::x($just) . '</xJust></infInut></inutNFe>';
        $xml = Assinador::assinar($xml, 'infInut', $cert['pkey'], $cert['cert']);
        self::validarXsd($xml, 'inutNFe_v4.00.xsd');
        $t = Sefaz::transporte();
        $r = self::chamar(static fn (): RespostaSefaz => $t->inutilizar($xml, $amb, (string) $emit['uf']));
        $ok = $r->cStat === 102;
        $idInut = $id;
        return DB::tx(static function () use ($ok, $r, $t, $xml, $empresaId, $amb, $serie, $inicial, $final, $ano, $just, $idInut): array {
            $arq = Arquivos::gravarNfe('<?xml version="1.0" encoding="UTF-8"?><procInutNFe xmlns="' . MontadorNfe::NS . '" versao="4.00">' . $xml
                . preg_replace('/^\s*<\?xml[^>]*\?>/', '', (string) $r->xmlRetorno) . '</procInutNFe>', substr($idInut, 2), 'inut');
            $id = DB::insert('nfes_inutilizacoes', [
                'empresa_id' => $empresaId, 'ambiente' => $amb, 'serie' => $serie, 'numero_inicial' => $inicial, 'numero_final' => $final, 'ano' => $ano,
                'justificativa' => $just, 'status' => $ok ? 'HOMOLOGADA' : 'REJEITADA', 'cstat' => $r->cStat ?: null, 'motivo' => mb_substr($r->xMotivo, 0, 500),
                'protocolo' => $r->protocolo, 'xml_arquivo' => $arq, 'transporte' => $t->nome(), 'criado_por' => Auth::id(),
            ]);
            DB::insert('nfes_transmissoes', ['empresa_id' => $empresaId, 'nfe_id' => null, 'servico' => 'INUTILIZACAO', 'ambiente' => $amb, 'transporte' => $t->nome(),
                'sucesso' => (int) $ok, 'cstat' => $r->cStat ?: null, 'motivo' => mb_substr($r->xMotivo, 0, 500), 'protocolo' => $r->protocolo, 'duracao_ms' => $r->duracaoMs,
                'criado_por' => Auth::id()]);
            if ($ok) {
                // Notas abandonadas (prontas ou rejeitadas) da faixa passam a inutilizadas.
                foreach (DB::all("SELECT id, status FROM nfes WHERE empresa_id = ? AND modelo = 55 AND serie = ? AND ambiente = ? AND numero BETWEEN ? AND ?
                    AND status IN ('RASCUNHO','REJEITADA')", [$empresaId, $serie, $amb, $inicial, $final]) as $nf) {
                    DB::update('nfes', ['status' => 'INUTILIZADA', 'protocolo' => $r->protocolo, 'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id()], 'id = ?', [(int) $nf['id']]);
                    Audit::record('nfes', (int) $nf['id'], 'INUTILIZAR', ['status' => $nf['status']], ['status' => 'INUTILIZADA', 'protocolo' => $r->protocolo], $just, $empresaId);
                }
            }
            Audit::record('nfes_inutilizacoes', $id, $ok ? 'INUTILIZAR' : 'REJEITAR', null,
                ['serie' => $serie, 'faixa' => $inicial . '–' . $final, 'cstat' => $r->cStat, 'protocolo' => $r->protocolo], $just, $empresaId);
            return ['ok' => $ok, 'cstat' => $r->cStat, 'motivo' => $r->xMotivo, 'protocolo' => $r->protocolo, 'id' => $id];
        });
    }

    /**
     * @param array<string,mixed> $n
     * @return array{ok:bool,cstat:int,motivo:string,protocolo:?string}
     */
    private static function evento(array $n, string $tp, int $seq, string $det, string $xsd, string $tipo, string $texto): array
    {
        $cert = Certificado::carregar();
        $emit = Configuracao::emitente((int) $n['empresa_id']);
        $chave = (string) $n['chave'];
        $amb = (int) $n['ambiente'];
        $id = 'ID' . $tp . $chave . str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
        $xml = '<evento xmlns="' . MontadorNfe::NS . '" versao="1.00"><infEvento Id="' . $id . '"><cOrgao>' . (int) substr($chave, 0, 2) . '</cOrgao><tpAmb>' . $amb
            . '</tpAmb><CNPJ>' . $emit['cnpj'] . '</CNPJ><chNFe>' . $chave . '</chNFe><dhEvento>' . (new DateTimeImmutable())->format('Y-m-d\TH:i:sP') . '</dhEvento><tpEvento>'
            . $tp . '</tpEvento><nSeqEvento>' . $seq . '</nSeqEvento><verEvento>1.00</verEvento><detEvento versao="1.00">' . $det . '</detEvento></infEvento></evento>';
        $xml = Assinador::assinar($xml, 'infEvento', $cert['pkey'], $cert['cert']);
        self::validarXsd('<envEvento xmlns="' . MontadorNfe::NS . '" versao="1.00"><idLote>1</idLote>' . $xml . '</envEvento>', $xsd);
        $t = Sefaz::transporte();
        $r = self::chamar(static fn (): RespostaSefaz => $t->evento($xml, $amb, (string) $emit['uf']));
        $ok = in_array($r->cStat, [135, 136, 155], true);
        return DB::tx(static function () use ($n, $tp, $seq, $tipo, $texto, $xml, $r, $t, $ok, $amb, $chave): array {
            $atual = DB::one('SELECT * FROM nfes WHERE id = ? FOR UPDATE', [(int) $n['id']]) ?? [];
            $arq = $ok ? Arquivos::gravarNfe('<?xml version="1.0" encoding="UTF-8"?><procEventoNFe xmlns="' . MontadorNfe::NS . '" versao="1.00">' . $xml
                . (string) $r->xmlProtocolo . '</procEventoNFe>', $chave, $tp === self::CANCELAMENTO ? 'cancelamento' : 'cce') : null;
            DB::insert('nfes_eventos', [
                'empresa_id' => (int) $n['empresa_id'], 'nfe_id' => (int) $n['id'], 'tipo' => $tipo, 'ambiente' => $amb, 'sequencia' => $seq, 'texto' => mb_substr($texto, 0, 1000),
                'protocolo' => $r->protocolo, 'cstat' => $r->cStat ?: null, 'motivo' => mb_substr($r->xMotivo, 0, 500), 'registrado_em' => $ok ? DB::now() : null,
                'transporte' => $t->nome(), 'xml_arquivo' => $arq, 'criado_por' => Auth::id(),
            ]);
            DB::insert('nfes_transmissoes', ['empresa_id' => (int) $n['empresa_id'], 'nfe_id' => (int) $n['id'], 'servico' => $tipo, 'ambiente' => $amb, 'transporte' => $t->nome(),
                'chave' => $chave, 'sucesso' => (int) $ok, 'cstat' => $r->cStat ?: null, 'motivo' => mb_substr($r->xMotivo, 0, 500), 'protocolo' => $r->protocolo,
                'duracao_ms' => $r->duracaoMs, 'criado_por' => Auth::id()]);
            if ($ok && $tp === self::CANCELAMENTO) {
                DB::update('nfes', ['status' => 'CANCELADA', 'cancelamento_motivo' => $texto, 'cancelada_em' => DB::now(), 'atualizado_em' => DB::now(),
                    'atualizado_por' => Auth::id(), 'versao' => (int) $atual['versao'] + 1], 'id = ?', [(int) $n['id']]);
                Remessa::estornarRetorno($n);
            }
            Audit::record('nfes', (int) $n['id'], $ok ? ($tp === self::CANCELAMENTO ? 'CANCELAR' : 'CORRIGIR') : 'REJEITAR',
                ['status' => $atual['status'] ?? null], ['evento' => $tipo, 'sequencia' => $seq, 'cstat' => $r->cStat, 'protocolo' => $r->protocolo], mb_substr($texto, 0, 500), (int) $n['empresa_id']);
            return ['ok' => $ok, 'cstat' => $r->cStat, 'motivo' => $r->xMotivo, 'protocolo' => $r->protocolo];
        });
    }

    private static function validarXsd(string $xml, string $xsd): void
    {
        $erros = Esquema::validar($xml, $xsd);
        if ($erros) {
            throw new ValidationException(['evento' => $erros[0]], 'O XML do evento ficou fora do leiaute: ' . $erros[0]);
        }
    }

    /** @param callable():RespostaSefaz $fn */
    private static function chamar(callable $fn): RespostaSefaz
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            App::logException($e, ['while' => 'sefaz-evento']);
            return RespostaSefaz::semResposta('Falha na comunicação com a SEFAZ. Tente novamente em instantes.');
        }
    }

    private static function texto(string $s, string $campo, int $min, int $max, string $msg): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', Texto::limpar($s, 0)));
        if (mb_strlen($t) < $min || mb_strlen($t) > $max) {
            throw Campo::erro($campo, $msg);
        }
        return $t;
    }

    private static function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function exigir(string $perm, string $msg): void
    {
        if (!Auth::sistema() && !Auth::can($perm)) {
            throw new HttpException(403, $msg);
        }
    }
}
