<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use DateTimeImmutable;
use Erp\Core\App;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\Settings;
use Erp\Core\ValidationException;
use Erp\Platform\Audit;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Platform\Numeracao;
use Erp\Support\Dec;
use Erp\Support\Status;

/**
 * Emissão da NF-e a partir da venda faturada:
 * 1) reserva o número (sem lacunas), monta o XML 4.00, valida no XSD e grava a nota (transação curta);
 * 2) com certificado A1: assina e transmite fora da transação; registra o retorno (autorizada, rejeitada, denegada
 *    ou sem resposta). Sem certificado: a nota fica "pronta para transmitir" (RASCUNHO, XML validado sem assinatura).
 * Rejeitada ou pronta → reemitir com o MESMO número depois de corrigir os dados.
 */
final class Emissor
{
    public const ROTULOS = [
        'RASCUNHO' => 'Pronta para transmitir', 'ASSINADA' => 'Assinada — aguardando transmissão', 'ENVIADA' => 'Enviada — sem resposta da SEFAZ',
        'AUTORIZADA' => 'Autorizada', 'REJEITADA' => 'Rejeitada', 'DENEGADA' => 'Denegada', 'CANCELADA' => 'Cancelada', 'INUTILIZADA' => 'Número inutilizado',
    ];

    /** @param array<string,mixed> $op @return array{nfe_id:int,status:string,cstat:?int,motivo:?string,protocolo:?string} */
    public static function emitir(int $vendaId, array $op = []): array
    {
        self::exigir();
        $op = self::validarOpcoes($op);
        $prev = Previa::montar($vendaId, $op);
        if ($prev['existente']) {
            throw new HttpException(409, sprintf('Esta venda já tem a NF-e nº %s (%s). Abra a nota para continuar.', $prev['existente']['numero'], self::ROTULOS[$prev['existente']['status']] ?? $prev['existente']['status']));
        }
        return self::emitirPrevia($prev, $vendaId);
    }

    /**
     * Reserva o número, gera/valida/assina o XML e grava a nota a partir de uma prévia já montada
     * (venda: Previa::montar; remessa/retorno: Remessa::previa). Transmite em seguida quando há certificado.
     * @param array<string,mixed> $prev
     * @param array<string,mixed> $colunas colunas extras de nfes (operação, OP, bem...)
     * @return array{nfe_id:int,status:string,cstat:?int,motivo:?string,protocolo:?string}
     */
    public static function emitirPrevia(array $prev, ?int $vendaId, array $colunas = []): array
    {
        self::exigir();
        self::bloquearPendencias($prev);
        $cert = Certificado::info() !== null ? Certificado::carregar() : null;
        $empresaId = (int) $prev['emitente']['id'];
        $arquivo = null;
        try {
            $id = DB::tx(static function () use ($vendaId, $prev, $cert, $empresaId, $colunas, &$arquivo): int {
                if ($vendaId !== null) {
                    DB::one('SELECT id FROM vendas WHERE id = ? FOR UPDATE', [$vendaId]);
                    $ja = DB::one('SELECT numero, status FROM nfes WHERE venda_id = ? AND operacao = \'VENDA\' AND status IN (' . DB::in(Previa::ATIVAS) . ') LIMIT 1', array_merge([$vendaId], Previa::ATIVAS));
                    if ($ja) {
                        throw new HttpException(409, 'Esta venda acabou de ganhar a NF-e nº ' . $ja['numero'] . '. Abra a nota para continuar.');
                    }
                }
                $serie = (int) $prev['serie'];
                $amb = (int) $prev['ambiente'];
                $numero = Numeracao::proximo(Configuracao::sequencia($serie, $amb), $empresaId);
                if (DB::val('SELECT 1 FROM nfes WHERE empresa_id = ? AND modelo = 55 AND serie = ? AND numero = ? AND ambiente = ?', [$empresaId, $serie, $numero, $amb])) {
                    throw new HttpException(409, "O número $numero da série $serie já foi usado. Ajuste o próximo número em Fiscal › Configurações.");
                }
                $g = self::gerar($prev, $numero, Chave::codigoNumerico($numero), $cert);
                $arquivo = Arquivos::gravarNfe($g['xml'], $g['chave'], $cert ? 'nfe' : 'previa');
                $id = DB::insert('nfes', self::cabecalho($prev, $g) + $colunas + [
                    'empresa_id' => $empresaId, 'venda_id' => $vendaId, 'modelo' => 55, 'serie' => $serie, 'numero' => $numero,
                    'xml_arquivo' => $arquivo, 'criado_por' => Auth::id(),
                ]);
                self::gravarItens($id, $prev['itens']);
                Audit::record('nfes', $id, 'EMITIR', null, ['numero' => $numero, 'serie' => $serie, 'chave' => $g['chave'], 'venda_id' => $vendaId,
                    'operacao' => $colunas['operacao'] ?? 'VENDA', 'valor_total' => Dec::money($prev['totais']['vNF']), 'status' => $g['status']], null, $empresaId);
                return $id;
            });
        } catch (\Throwable $e) {
            Arquivos::remover($arquivo);
            throw $e;
        }
        return $cert ? self::transmitirAgora($id) : self::resultado($id);
    }

    /**
     * Reemite com o mesmo número uma nota rejeitada ou pronta para transmitir (dados corrigidos, nova data/hora).
     * @param array<string,mixed> $op
     * @return array{nfe_id:int,status:string,cstat:?int,motivo:?string,protocolo:?string}
     */
    public static function reemitir(int $nfeId, array $op = []): array
    {
        self::exigir();
        $n = self::nota($nfeId);
        if (!in_array($n['status'], ['REJEITADA', 'RASCUNHO'], true)) {
            throw new HttpException(409, 'Só notas rejeitadas ou prontas para transmitir podem ser geradas de novo (situação atual: ' . (self::ROTULOS[$n['status']] ?? $n['status']) . ').');
        }
        $op = self::validarOpcoes($op);
        if (($n['operacao'] ?? 'VENDA') !== 'VENDA') {
            $prev = Remessa::previaDaNota($n, $op);
        } elseif ($n['venda_id']) {
            $prev = Previa::montar((int) $n['venda_id'], $op, $n);
        } else {
            throw new HttpException(409, 'Esta nota não está ligada a uma venda.');
        }
        if ((int) $prev['ambiente'] !== (int) $n['ambiente'] || (int) $prev['serie'] !== (int) $n['serie']) {
            throw new HttpException(409, 'O ambiente ou a série mudou desde a primeira tentativa. Inutilize este número (ou volte a configuração) antes de emitir de novo.');
        }
        self::bloquearPendencias($prev);
        $cert = Certificado::info() !== null ? Certificado::carregar() : null;
        $arquivo = null;
        try {
            DB::tx(static function () use ($nfeId, $prev, $cert, &$arquivo): void {
                $atual = DB::one('SELECT * FROM nfes WHERE id = ? FOR UPDATE', [$nfeId]);
                if (!$atual || !in_array($atual['status'], ['REJEITADA', 'RASCUNHO'], true)) {
                    throw new HttpException(409, 'A situação da nota mudou. Recarregue a página.');
                }
                $g = self::gerar($prev, (int) $atual['numero'], (string) ($atual['codigo_numerico'] ?: Chave::codigoNumerico((int) $atual['numero'])), $cert);
                $arquivo = Arquivos::gravarNfe($g['xml'], $g['chave'], $cert ? 'nfe' : 'previa');
                DB::update('nfes', self::cabecalho($prev, $g) + [
                    'xml_arquivo' => $arquivo, 'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $atual['versao'] + 1,
                ], 'id = ?', [$nfeId]);
                DB::exec('DELETE FROM nfes_itens WHERE nfe_id = ?', [$nfeId]);
                self::gravarItens($nfeId, $prev['itens']);
                Audit::record('nfes', $nfeId, 'REEMITIR', ['status' => $atual['status'], 'chave' => $atual['chave'], 'valor_total' => $atual['valor_total']],
                    ['status' => $g['status'], 'chave' => $g['chave'], 'valor_total' => Dec::money($prev['totais']['vNF'])], null, (int) $atual['empresa_id']);
            });
        } catch (\Throwable $e) {
            Arquivos::remover($arquivo);
            throw $e;
        }
        return $cert ? self::transmitirAgora($nfeId) : self::resultado($nfeId);
    }

    /** Transmite de novo a nota assinada que ficou sem resposta ou com a SEFAZ fora do ar. */
    public static function transmitir(int $nfeId): array
    {
        self::exigir();
        $n = self::nota($nfeId);
        if ($n['status'] !== 'ASSINADA') {
            throw new HttpException(409, $n['status'] === 'ENVIADA'
                ? 'A nota foi enviada e a SEFAZ não respondeu. Use "Consultar na SEFAZ" antes de transmitir de novo.'
                : 'Esta nota não está aguardando transmissão.');
        }
        return self::transmitirAgora($nfeId);
    }

    /** Consulta a situação na SEFAZ pela chave (recupera o protocolo de uma autorização cuja resposta se perdeu). */
    public static function consultar(int $nfeId): array
    {
        self::exigir();
        $n = self::nota($nfeId);
        if (!in_array($n['status'], ['ENVIADA', 'ASSINADA', 'REJEITADA'], true)) {
            throw new HttpException(409, 'Não há o que consultar para esta nota.');
        }
        $emit = Configuracao::emitente((int) $n['empresa_id']);
        $t = Sefaz::transporte();
        $r = self::chamar(static fn (): RespostaSefaz => $t->consultar((string) $n['chave'], (int) $n['ambiente'], (string) $emit['uf']));
        if ($r->autorizada()) {
            return self::registrar($nfeId, $r, $t->nome(), 'CONSULTA');
        }
        return DB::tx(static function () use ($nfeId, $n, $r, $t): array {
            self::logTransmissao($n, 'CONSULTA', $r, $t->nome());
            if ($r->cStat === 217 && $n['status'] === 'ENVIADA') {
                DB::update('nfes', ['status' => 'ASSINADA', 'motivo_rejeicao' => 'A SEFAZ não recebeu esta nota: transmita novamente.', 'cstat' => 217], 'id = ?', [$nfeId]);
                Audit::record('nfes', $nfeId, 'CONSULTAR', ['status' => 'ENVIADA'], ['status' => 'ASSINADA', 'cstat' => 217], null, (int) $n['empresa_id']);
            }
            return self::resultado($nfeId, $r);
        });
    }

    /** procNFe (NF-e + protocolo), o XML que vale juridicamente. */
    public static function procNfe(string $xmlNfe, string $protNFe): string
    {
        $nfe = trim((string) preg_replace('/^\s*<\?xml[^>]*\?>/', '', $xmlNfe));
        return '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="' . MontadorNfe::NS . '" versao="4.00">' . $nfe . $protNFe . '</nfeProc>';
    }

    /** @return array<string,mixed> */
    public static function nota(int $id): array
    {
        $n = DB::one('SELECT * FROM nfes WHERE id = ? AND empresa_id = ?', [$id, Empresa::id()]);
        if (!$n) {
            throw new HttpException(404, 'Nota fiscal não encontrada nesta empresa.');
        }
        return $n;
    }

    /** @return array{nfe_id:int,status:string,cstat:?int,motivo:?string,protocolo:?string} */
    private static function transmitirAgora(int $nfeId): array
    {
        $n = DB::one('SELECT * FROM nfes WHERE id = ?', [$nfeId]) ?? [];
        $xml = Arquivos::ler($n['xml_arquivo'] ?? null);
        if ($xml === null) {
            throw new HttpException(409, 'O XML assinado desta nota não foi encontrado no servidor. Gere a nota de novo.');
        }
        $emit = Configuracao::emitente((int) $n['empresa_id']);
        $t = Sefaz::transporte();
        $r = self::chamar(static fn (): RespostaSefaz => $t->autorizar($xml, (int) $n['ambiente'], (string) $emit['uf']));
        if ($r->cStat === 204) {
            $c = self::chamar(static fn (): RespostaSefaz => $t->consultar((string) $n['chave'], (int) $n['ambiente'], (string) $emit['uf']));
            if ($c->autorizada()) {
                $r = $c;
            }
        }
        return self::registrar($nfeId, $r, $t->nome(), 'AUTORIZACAO');
    }

    /** @param callable():RespostaSefaz $fn */
    private static function chamar(callable $fn): RespostaSefaz
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            App::logException($e, ['while' => 'sefaz']);
            return RespostaSefaz::semResposta('Falha na comunicação com a SEFAZ. Tente novamente em instantes.');
        }
    }

    /** Grava o retorno da SEFAZ na nota. @return array{nfe_id:int,status:string,cstat:?int,motivo:?string,protocolo:?string} */
    private static function registrar(int $nfeId, RespostaSefaz $r, string $transporte, string $servico): array
    {
        return DB::tx(static function () use ($nfeId, $r, $transporte, $servico): array {
            $n = DB::one('SELECT * FROM nfes WHERE id = ? FOR UPDATE', [$nfeId]) ?? [];
            self::logTransmissao($n, $servico, $r, $transporte);
            $upd = ['tentativas' => (int) $n['tentativas'] + 1, 'transmitida_em' => DB::now(), 'transporte' => $transporte, 'cstat' => $r->cStat ?: null,
                'atualizado_em' => DB::now(), 'atualizado_por' => Auth::id(), 'versao' => (int) $n['versao'] + 1];
            if ($r->autorizada() || $r->denegada()) {
                $xml = (string) Arquivos::ler($n['xml_arquivo']);
                $upd += [
                    'status' => $r->autorizada() ? 'AUTORIZADA' : 'DENEGADA', 'protocolo' => $r->protocolo,
                    'autorizada_em' => $r->dhRecbto ? date('Y-m-d H:i:s', (int) strtotime($r->dhRecbto)) : DB::now(),
                    'motivo_rejeicao' => $r->autorizada() ? null : mb_substr($r->xMotivo, 0, 500),
                    'xml_autorizado' => Arquivos::gravarNfe(self::procNfe($xml, (string) $r->xmlProtocolo), (string) $n['chave'], 'proc'),
                ];
                $acao = $r->autorizada() ? 'AUTORIZAR' : 'DENEGAR';
            } elseif ($r->indisponivel()) {
                $upd += ['status' => $r->comunicou ? 'ASSINADA' : 'ENVIADA', 'motivo_rejeicao' => mb_substr($r->xMotivo, 0, 500)];
                $acao = 'TRANSMITIR';
            } else {
                $upd += ['status' => 'REJEITADA', 'motivo_rejeicao' => mb_substr($r->xMotivo, 0, 500)];
                $acao = 'REJEITAR';
            }
            DB::update('nfes', $upd, 'id = ?', [$nfeId]);
            if ($acao === 'AUTORIZAR') {
                Remessa::baixarPorRetorno($upd + $n);
            }
            Audit::record('nfes', $nfeId, $acao, ['status' => $n['status']], ['status' => $upd['status'], 'cstat' => $r->cStat, 'protocolo' => $r->protocolo],
                $acao === 'REJEITAR' || $acao === 'DENEGAR' ? mb_substr($r->cStat . ' — ' . $r->xMotivo, 0, 500) : null, (int) $n['empresa_id']);
            return self::resultado($nfeId, $r);
        });
    }

    /** @param array<string,mixed> $n */
    private static function logTransmissao(array $n, string $servico, RespostaSefaz $r, string $transporte): void
    {
        DB::insert('nfes_transmissoes', [
            'empresa_id' => (int) $n['empresa_id'], 'nfe_id' => (int) $n['id'], 'servico' => $servico, 'ambiente' => (int) $n['ambiente'], 'transporte' => $transporte,
            'chave' => $n['chave'], 'sucesso' => (int) ($r->autorizada() || $r->cStat === 217 && $servico === 'CONSULTA'), 'cstat' => $r->cStat ?: null,
            'motivo' => mb_substr($r->xMotivo, 0, 500), 'protocolo' => $r->protocolo, 'duracao_ms' => $r->duracaoMs, 'criado_por' => Auth::id(),
        ]);
    }

    /** @return array{nfe_id:int,status:string,cstat:?int,motivo:?string,protocolo:?string} */
    private static function resultado(int $nfeId, ?RespostaSefaz $r = null): array
    {
        $n = DB::one('SELECT status, cstat, motivo_rejeicao, protocolo FROM nfes WHERE id = ?', [$nfeId]) ?? [];
        return ['nfe_id' => $nfeId, 'status' => (string) $n['status'], 'cstat' => $r?->cStat ?? ($n['cstat'] !== null ? (int) $n['cstat'] : null),
            'motivo' => $r?->xMotivo ?? $n['motivo_rejeicao'], 'protocolo' => $n['protocolo']];
    }

    /**
     * Monta, valida no XSD e (com certificado) assina o XML.
     * @param array<string,mixed> $prev
     * @param array{pkey:\OpenSSLAsymmetricKey,cert:string}|null $cert
     * @return array{xml:string,chave:string,cNF:string,data:string,status:string}
     */
    private static function gerar(array $prev, int $numero, string $cNF, ?array $cert): array
    {
        $agora = new DateTimeImmutable('now');
        $e = $prev['emitente'];
        $chave = Chave::montar((int) Tabelas::cUF((string) $e['uf']), $agora->format('ym'), (string) $e['cnpj'], 55, (int) $prev['serie'], $numero, 1, $cNF);
        $d = $prev['dest'];
        $o = $prev['opcoes'];
        $tr = $prev['transportadora'];
        $simples = in_array((int) $prev['crt'], [1, 4], true);
        $inf = trim($o['informacoes_complementares']);
        if ($simples && !str_contains(mb_strtoupper($inf), 'SIMPLES NACIONAL')) {
            $inf = Tabelas::TEXTO_SIMPLES . ($inf !== '' ? ' ' . $inf : '');
        }
        $rt = Settings::get('fiscal_resp_tec_cnpj', '');
        $n = [
            'chave' => $chave, 'cUF' => (int) Tabelas::cUF((string) $e['uf']), 'cNF' => $cNF, 'natOp' => $o['natureza_operacao'], 'serie' => (int) $prev['serie'],
            'nNF' => $numero, 'dhEmi' => $agora->format('Y-m-d\TH:i:sP'), 'idDest' => $prev['id_dest'], 'cMunFG' => (string) $e['codigo_municipio'],
            'tpAmb' => (int) $prev['ambiente'], 'indFinal' => (int) $o['consumidor_final'], 'indPres' => (int) $prev['ind_pres'],
            'emit' => [
                'CNPJ' => (string) $e['cnpj'], 'xNome' => (string) $e['razao_social'], 'xFant' => (string) ($e['nome'] !== $e['razao_social'] ? $e['nome'] : ''),
                'ender' => ['xLgr' => (string) $e['logradouro'], 'nro' => (string) $e['numero'], 'xCpl' => (string) $e['complemento'], 'xBairro' => (string) $e['bairro'],
                    'cMun' => (string) $e['codigo_municipio'], 'xMun' => Municipios::nome((string) $e['codigo_municipio']) ?? (string) $e['cidade'], 'UF' => (string) $e['uf'],
                    'CEP' => (string) $e['cep'], 'fone' => (string) $e['telefone']],
                'IE' => (string) $e['ie'], 'IM' => (string) $e['im'], 'CNAE' => (string) $e['cnae'], 'CRT' => (int) $e['crt'],
            ],
            'dest' => $d,
            'autXML' => array_values(array_filter(explode(',', Settings::get('fiscal_aut_xml', '')))),
            'itens' => $prev['itens'],
            'transp' => [
                'modFrete' => (int) $o['modalidade_frete'],
                'transporta' => $tr ? ['doc' => Texto::digitos((string) $tr['documento']), 'xNome' => (string) $tr['nome'], 'IE' => Texto::digitos((string) $tr['ie']),
                    'xEnder' => trim($tr['logradouro'] . ', ' . $tr['numero'], ', '), 'xMun' => (string) $tr['cidade'], 'UF' => (string) $tr['uf']] : null,
                'vol' => ['qVol' => (int) $o['volumes'], 'esp' => $o['especie'], 'pesoB' => (int) $o['peso_bruto'], 'pesoL' => (int) $o['peso_liquido']],
            ],
            'cobr' => $prev['pagamentos']['cobr'],
            'pag' => $prev['pagamentos']['pag'],
            'infAdic' => ['infCpl' => $inf],
            'tpNF' => (int) ($prev['tpNF'] ?? 1), 'finNFe' => (int) ($prev['finNFe'] ?? 1), 'NFref' => $prev['refs'] ?? [],
            'infRespTec' => $rt !== '' ? ['CNPJ' => $rt, 'xContato' => Settings::get('fiscal_resp_tec_contato'), 'email' => Settings::get('fiscal_resp_tec_email'),
                'fone' => Settings::get('fiscal_resp_tec_fone')] : null,
        ];
        $xml = MontadorNfe::xml($n);
        if ($cert !== null) {
            $xml = Assinador::assinar($xml, 'infNFe', $cert['pkey'], $cert['cert']);
            $erros = Esquema::validar($xml);
        } else {
            // Sem certificado: valida uma cópia assinada com chave descartável (o leiaute exige a assinatura);
            // o arquivo gravado continua sem assinatura, pronto para assinar e transmitir.
            [$k, $c] = self::chaveDescartavel();
            $erros = Esquema::validar(Assinador::assinar($xml, 'infNFe', $k, $c));
        }
        if ($erros) {
            throw new ValidationException(['nfe' => implode(' ', array_slice($erros, 0, 3))], 'O XML da nota ficou fora do leiaute 4.00: ' . $erros[0]);
        }
        return ['xml' => '<?xml version="1.0" encoding="UTF-8"?>' . $xml, 'chave' => $chave, 'cNF' => $cNF, 'data' => $agora->format('Y-m-d H:i:s'),
            'status' => $cert ? 'ASSINADA' : 'RASCUNHO'];
    }

    /** @return array{0:\OpenSSLAsymmetricKey,1:string} */
    private static function chaveDescartavel(): array
    {
        static $par = null;
        if ($par === null) {
            $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $csr = openssl_csr_new(['commonName' => 'VALIDACAO LOCAL'], $k, ['digest_alg' => 'sha256']);
            if ($k === false || $csr === false || !openssl_x509_export(openssl_csr_sign($csr, null, $k, 1, ['digest_alg' => 'sha256']), $pem)) {
                throw new \RuntimeException('Não foi possível preparar a validação local do XML.');
            }
            $par = [$k, $pem];
        }
        return $par;
    }

    /** @param array<string,mixed> $prev @param array<string,mixed> $g @return array<string,mixed> */
    private static function cabecalho(array $prev, array $g): array
    {
        $t = $prev['totais'];
        $o = $prev['opcoes'];
        return [
            'chave' => $g['chave'], 'codigo_numerico' => $g['cNF'], 'tipo_operacao' => 1, 'finalidade' => 1,
            'natureza_operacao' => mb_substr($o['natureza_operacao'], 0, 60), 'consumidor_final' => (int) $o['consumidor_final'],
            'modalidade_frete' => (int) $o['modalidade_frete'], 'transportadora_id' => $o['transportadora_id'],
            'destinatario_id' => $prev['dest']['id'] ?? null, 'data_emissao' => $g['data'], 'ambiente' => (int) $prev['ambiente'],
            'valor_produtos' => Dec::money($t['vProd']), 'valor_desconto' => Dec::money($t['vDesc']), 'valor_frete' => Dec::money($t['vFrete']),
            'valor_outros' => Dec::money($t['vOutro']), 'valor_icms' => Dec::money($t['vICMS']), 'valor_ipi' => Dec::money($t['vIPI']),
            'valor_pis' => Dec::money($t['vPIS']), 'valor_cofins' => Dec::money($t['vCOFINS']), 'valor_total' => Dec::money($t['vNF']),
            'valor_servicos_fora' => Dec::money((int) $prev['valor_servicos']), 'status' => $g['status'], 'protocolo' => null, 'cstat' => null,
            'motivo_rejeicao' => null, 'informacoes_complementares' => $o['informacoes_complementares'] ?: null, 'xml_autorizado' => null,
        ];
    }

    /** @param list<array<string,mixed>> $itens */
    private static function gravarItens(int $nfeId, array $itens): void
    {
        foreach ($itens as $i => $it) {
            DB::insert('nfes_itens', [
                'nfe_id' => $nfeId, 'numero_item' => $i + 1, 'produto_id' => $it['produto_id'], 'remessa_item_id' => $it['remessa_item_id'] ?? null, 'codigo' => mb_substr($it['cProd'], 0, 60),
                'gtin' => $it['cEAN'] !== 'SEM GTIN' ? $it['cEAN'] : null, 'descricao' => mb_substr(Texto::limpar($it['xProd']), 0, 120), 'ncm' => $it['NCM'],
                'cest' => $it['CEST'] ?: null, 'cfop' => $it['CFOP'], 'unidade' => mb_substr($it['uCom'], 0, 6), 'quantidade' => Dec::qty($it['qCom']),
                'valor_unitario' => Dec::fromScaled($it['vUnCom'] * 100, 4), 'valor_total' => Dec::money($it['vProd']), 'valor_desconto' => Dec::money($it['vDesc']),
                'valor_frete' => Dec::money($it['vFrete']), 'valor_outros' => Dec::money($it['vOutro']), 'origem' => (int) $it['icms']['orig'],
                'icms_cst' => $it['icms']['cst'], 'icms_base' => Dec::money($it['icms']['vBC']), 'icms_aliquota' => Dec::fromE4($it['icms']['pICMS']),
                'icms_valor' => Dec::money($it['icms']['vICMS']), 'pis_cst' => $it['pis']['cst'], 'pis_base' => Dec::money($it['pis']['vBC']),
                'pis_aliquota' => Dec::fromE4($it['pis']['p']), 'pis_valor' => Dec::money($it['pis']['v']), 'cofins_cst' => $it['cofins']['cst'],
                'cofins_base' => Dec::money($it['cofins']['vBC']), 'cofins_aliquota' => Dec::fromE4($it['cofins']['p']), 'cofins_valor' => Dec::money($it['cofins']['v']),
                'ipi_cst' => $it['ipi']['cst'] ?? null, 'ipi_aliquota' => Dec::fromE4((int) ($it['ipi']['p'] ?? 0)), 'ipi_valor' => Dec::money((int) ($it['ipi']['v'] ?? 0)),
            ]);
        }
    }

    /** @param array<string,mixed> $prev */
    private static function bloquearPendencias(array $prev): void
    {
        if ($prev['pendencias']) {
            $n = count($prev['pendencias']);
            throw ValidationException::one('pendencias', sprintf('A nota tem %s: %s', plural($n, 'pendência', 'pendências'), $prev['pendencias'][0]['texto']));
        }
    }

    /** @param array<string,mixed> $op @return array<string,mixed> */
    private static function validarOpcoes(array $op): array
    {
        $out = [];
        $e = [];
        if (array_key_exists('natureza_operacao', $op)) {
            $nat = Texto::limpar((string) $op['natureza_operacao']);
            if (mb_strlen($nat) < 3 || mb_strlen($nat) > 60) {
                $e['natureza_operacao'] = 'Natureza da operação com 3 a 60 caracteres.';
            }
            $out['natureza_operacao'] = $nat;
        }
        if (array_key_exists('consumidor_final', $op)) {
            $out['consumidor_final'] = (int) ((string) $op['consumidor_final'] === '1');
        }
        if (array_key_exists('modalidade_frete', $op)) {
            $m = (string) $op['modalidade_frete'];
            if (!ctype_digit($m) || !isset(Tabelas::MODALIDADE_FRETE[(int) $m])) {
                $e['modalidade_frete'] = 'Escolha a modalidade do frete.';
            }
            $out['modalidade_frete'] = (int) $m;
        }
        if (array_key_exists('transportadora_id', $op)) {
            $out['transportadora_id'] = (int) $op['transportadora_id'];
        }
        if (array_key_exists('volumes', $op)) {
            $v = trim((string) $op['volumes']);
            if ($v !== '' && (!ctype_digit($v) || (int) $v > 99999)) {
                $e['volumes'] = 'Quantidade de volumes inválida.';
            }
            $out['volumes'] = (int) $v;
        }
        if (array_key_exists('especie', $op)) {
            $out['especie'] = (string) $op['especie'];
        }
        foreach (['peso_bruto', 'peso_liquido'] as $k) {
            if (array_key_exists($k, $op)) {
                $p = trim((string) $op[$k]);
                if ($p !== '' && (Dec::parse($p, 3) === null || Dec::parse($p, 3) < 0)) {
                    $e[$k] = 'Peso inválido (use kg, ex.: 125,500).';
                }
                $out[$k] = $p === '' ? '0' : $p;
            }
        }
        if (array_key_exists('informacoes_complementares', $op)) {
            $inf = trim((string) $op['informacoes_complementares']);
            if (mb_strlen($inf) > 4800) {
                $e['informacoes_complementares'] = 'Use no máximo 4.800 caracteres.';
            }
            $out['informacoes_complementares'] = $inf;
        }
        if ($e) {
            throw new ValidationException($e, 'Verifique os campos destacados.');
        }
        return $out;
    }

    private static function exigir(): void
    {
        if (!Auth::sistema() && !Auth::can('fiscal.emitir')) {
            throw new HttpException(403, 'Seu perfil não pode emitir notas fiscais.');
        }
    }

    public static function rotulo(string $status): string
    {
        return self::ROTULOS[$status] ?? (Status::NFE[$status][0] ?? $status);
    }
}
