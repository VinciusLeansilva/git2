<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Erp\Core\DB;
use Erp\Core\Settings;

/**
 * SEFAZ simulada (homologação): recebe o mesmo XML assinado que iria para a SEFAZ e aplica as validações
 * mais comuns de verdade — esquema XSD, assinatura (resumo e RSA), chave de acesso, CNPJ do certificado,
 * ambiente, datas, CFOP × UF, totais, pagamentos, NCM, GTIN, CEST e duplicidade de número.
 * Responde no formato da SEFAZ (retEnviNFe/protNFe, retEnvEvento, retInutNFe), lido por RetornoSefaz.
 * Para treinar o fluxo, "fiscal_simulacao_rejeicao" força um código na próxima transmissão (uma vez).
 */
final class SefazSimulada implements SefazTransporte
{
    public const VER_APLIC = 'SIMULADOR-NUCLEO-1.0';

    public function nome(): string
    {
        return 'simulado';
    }

    public function autorizar(string $xmlNfeAssinado, int $ambiente, string $uf): RespostaSefaz
    {
        $inicio = hrtime(true);
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xmlNfeAssinado, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $cUF = (int) (Tabelas::cUF($uf) ?? 35);
        if (!$ok) {
            return $this->lote(243, $ambiente, $cUF, $inicio);
        }
        $erros = Esquema::validar($xmlNfeAssinado, Esquema::NFE);
        if ($erros) {
            return $this->lote(225, $ambiente, $cUF, $inicio, 'Rejeição: Falha no Schema XML da NFe [' . $erros[0] . ']');
        }
        $x = new DOMXPath($doc);
        $x->registerNamespace('n', MontadorNfe::NS);
        $v = static fn (string $q): string => trim((string) $x->evaluate('string(' . $q . ')'));
        $chave = substr($v('//n:infNFe/@Id'), 3);
        $forcado = $this->forcado();
        $cStat = $forcado ?? $this->validar($x, $v, $chave, $ambiente, $xmlNfeAssinado);
        if ($cStat === null) {
            $dup = $this->duplicidade($v, $chave, $ambiente);
            if ($dup !== null) {
                return $this->nota($dup['cstat'], $ambiente, $cUF, $chave, $xmlNfeAssinado, $inicio, $dup['motivo'], $dup['protocolo']);
            }
            $cStat = 100;
        }
        if (in_array($cStat, [108, 109], true)) {
            return $this->lote($cStat, $ambiente, $cUF, $inicio);
        }
        $motivo = null;
        if (is_array($cStat)) {
            [$cStat, $motivo] = $cStat;
        }
        return $this->nota($cStat, $ambiente, $cUF, $chave, $xmlNfeAssinado, $inicio, $motivo);
    }

    public function consultar(string $chave, int $ambiente, string $uf): RespostaSefaz
    {
        $inicio = hrtime(true);
        $n = preg_match('/^\d{44}$/', $chave) ? DB::one(
            "SELECT status, protocolo, xml_autorizado FROM nfes WHERE chave = ? AND ambiente = ? AND status IN ('AUTORIZADA','CANCELADA','DENEGADA')",
            [$chave, $ambiente]
        ) : null;
        $prot = $n ? (string) (preg_match('#<protNFe.*</protNFe>#s', (string) Arquivos::ler($n['xml_autorizado']), $m) ? $m[0] : '') : '';
        [$cStat, $motivo] = match (true) {
            $n === null => [217, Rejeicoes::textoOficial(217)],
            $n['status'] === 'CANCELADA' => [101, 'Cancelamento de NF-e homologado'],
            $n['status'] === 'DENEGADA' => [110, 'Uso Denegado'],
            default => [100, 'Autorizado o uso da NF-e'],
        };
        $xml = '<retConsSitNFe xmlns="' . MontadorNfe::NS . '" versao="4.00"><tpAmb>' . $ambiente . '</tpAmb><verAplic>' . self::VER_APLIC
            . '</verAplic><cStat>' . $cStat . '</cStat><xMotivo>' . $this->esc($motivo) . '</xMotivo><cUF>' . (int) substr($chave . '35', 0, 2)
            . '</cUF><dhRecbto>' . date('c') . '</dhRecbto><chNFe>' . $this->esc($chave) . '</chNFe>' . ($cStat !== 217 ? $prot : '') . '</retConsSitNFe>';
        $r = RetornoSefaz::interpretar($xml);
        if ($cStat === 101 || $cStat === 217) {
            $r = new RespostaSefaz($cStat, $motivo, $r->protocolo, $r->dhRecbto, $r->xmlProtocolo, $xml, $r->digVal, $chave);
        }
        return $r->comDuracao($this->ms($inicio));
    }

    public function evento(string $xmlEventoAssinado, int $ambiente, string $uf): RespostaSefaz
    {
        $inicio = hrtime(true);
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xmlEventoAssinado, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return new RespostaSefaz(243, Rejeicoes::textoOficial(243));
        }
        $x = new DOMXPath($doc);
        $x->registerNamespace('n', MontadorNfe::NS);
        $v = static fn (string $q): string => trim((string) $x->evaluate('string(' . $q . ')'));
        $chave = $v('//n:infEvento/n:chNFe');
        $tp = $v('//n:infEvento/n:tpEvento');
        $seq = (int) $v('//n:infEvento/n:nSeqEvento');
        $ass = Assinador::verificar($xmlEventoAssinado, 'infEvento');
        $cStat = 135;
        if (!$ass['ok']) {
            $cStat = (int) $ass['cstat'];
        } elseif ((int) $v('//n:infEvento/n:tpAmb') !== $ambiente) {
            $cStat = 252;
        } else {
            $nfe = DB::one('SELECT status, protocolo, autorizada_em FROM nfes WHERE chave = ? AND ambiente = ?', [$chave, $ambiente]);
            if ($nfe === null || !in_array($nfe['status'], ['AUTORIZADA', 'CANCELADA'], true)) {
                $cStat = 217;
            } elseif ($nfe['status'] === 'CANCELADA') {
                $cStat = $tp === '110111' ? 573 : 580;
            } elseif ($tp === '110111' && $v('//n:detEvento/n:nProt') !== (string) $nfe['protocolo']) {
                $cStat = 222;
            } elseif ($tp === '110111' && strtotime((string) $nfe['autorizada_em']) < time() - 24 * 3600) {
                $cStat = 501;
            } elseif ($tp === '110110' && $seq > 1 && !DB::val("SELECT 1 FROM nfes_eventos e JOIN nfes n ON n.id = e.nfe_id WHERE n.chave = ? AND e.tipo = 'CARTA_CORRECAO' AND e.cstat = 135 AND e.sequencia = ?", [$chave, $seq - 1])) {
                $cStat = 594;
            }
        }
        $prot = $cStat === 135 ? $this->protocolo((int) substr($chave . '35', 0, 2)) : null;
        $motivo = $cStat === 135 ? 'Evento registrado e vinculado a NF-e' : Rejeicoes::textoOficial($cStat);
        $xml = '<retEnvEvento xmlns="' . MontadorNfe::NS . '" versao="1.00"><idLote>1</idLote><tpAmb>' . $ambiente . '</tpAmb><verAplic>' . self::VER_APLIC
            . '</verAplic><cOrgao>' . (int) substr($chave . '35', 0, 2) . '</cOrgao><cStat>128</cStat><xMotivo>Lote de Evento Processado</xMotivo>'
            . '<retEvento versao="1.00"><infEvento><tpAmb>' . $ambiente . '</tpAmb><verAplic>' . self::VER_APLIC . '</verAplic><cOrgao>' . (int) substr($chave . '35', 0, 2)
            . '</cOrgao><cStat>' . $cStat . '</cStat><xMotivo>' . $this->esc($motivo) . '</xMotivo><chNFe>' . $this->esc($chave) . '</chNFe><tpEvento>' . $this->esc($tp)
            . '</tpEvento><nSeqEvento>' . $seq . '</nSeqEvento><dhRegEvento>' . date('c') . '</dhRegEvento>' . ($prot ? '<nProt>' . $prot . '</nProt>' : '')
            . '</infEvento></retEvento></retEnvEvento>';
        return RetornoSefaz::interpretar($xml)->comDuracao($this->ms($inicio));
    }

    public function inutilizar(string $xmlInutAssinado, int $ambiente, string $uf): RespostaSefaz
    {
        $inicio = hrtime(true);
        $ass = Assinador::verificar($xmlInutAssinado, 'infInut');
        $cStat = $ass['ok'] ? 102 : (int) $ass['cstat'];
        if ($cStat === 102) {
            $d = new DOMDocument();
            $d->loadXML($xmlInutAssinado, LIBXML_NONET);
            $x = new DOMXPath($d);
            $x->registerNamespace('n', MontadorNfe::NS);
            $v = static fn (string $q): string => trim((string) $x->evaluate('string(//n:infInut/n:' . $q . ')'));
            $p = [$v('CNPJ'), (int) $v('serie'), (int) $v('tpAmb'), (int) $v('nNFFin'), (int) $v('nNFIni')];
            if ((int) $v('tpAmb') !== $ambiente) {
                $cStat = 252;
            } elseif (DB::val("SELECT 1 FROM nfes n JOIN empresas_unidades u ON u.id = n.empresa_id WHERE u.cnpj = ? AND n.serie = ? AND n.ambiente = ?
                    AND n.numero <= ? AND n.numero >= ? AND n.status IN ('AUTORIZADA','CANCELADA','DENEGADA')", $p)) {
                $cStat = 241;
            } elseif (DB::val("SELECT 1 FROM nfes_inutilizacoes i JOIN empresas_unidades u ON u.id = i.empresa_id WHERE u.cnpj = ? AND i.serie = ? AND i.ambiente = ?
                    AND i.numero_inicial <= ? AND i.numero_final >= ? AND i.status = 'HOMOLOGADA'", $p)) {
                $cStat = 256;
            }
        }
        $cUF = (int) (Tabelas::cUF($uf) ?? 35);
        $prot = $cStat === 102 ? $this->protocolo($cUF) : null;
        $motivo = $cStat === 102 ? 'Inutilização de número homologado' : Rejeicoes::textoOficial($cStat);
        $xml = '<retInutNFe xmlns="' . MontadorNfe::NS . '" versao="4.00"><infInut><tpAmb>' . $ambiente . '</tpAmb><verAplic>' . self::VER_APLIC . '</verAplic><cStat>'
            . $cStat . '</cStat><xMotivo>' . $this->esc($motivo) . '</xMotivo><cUF>' . $cUF . '</cUF><dhRecbto>' . date('c') . '</dhRecbto>'
            . ($prot ? '<nProt>' . $prot . '</nProt>' : '') . '</infInut></retInutNFe>';
        return RetornoSefaz::interpretar($xml)->comDuracao($this->ms($inicio));
    }

    public function status(int $ambiente, string $uf): RespostaSefaz
    {
        return new RespostaSefaz(107, 'Serviço em Operação', dhRecbto: date('c'));
    }

    /**
     * Regras de validação aplicadas pela SEFAZ (subconjunto mais frequente).
     * @param callable(string):string $v
     * @return int|array{0:int,1:string}|null null = sem rejeição
     */
    private function validar(DOMXPath $x, callable $v, string $chave, int $ambiente, string $xml): int|array|null
    {
        $ass = Assinador::verificar($xml, 'infNFe');
        if (!$ass['ok']) {
            return (int) $ass['cstat'];
        }
        if (!Chave::valida($chave)) {
            return 236;
        }
        $p = Chave::partes($chave);
        $dhEmi = $v('//n:ide/n:dhEmi');
        $tsEmi = (int) strtotime($dhEmi);
        if ($p['cUF'] !== (int) $v('//n:ide/n:cUF') || $p['cnpj'] !== $v('//n:emit/n:CNPJ') || $p['serie'] !== (int) $v('//n:ide/n:serie')
            || $p['numero'] !== (int) $v('//n:ide/n:nNF') || $p['cNF'] !== $v('//n:ide/n:cNF') || $p['aamm'] !== date('ym', $tsEmi)) {
            return 502;
        }
        if ((int) $v('//n:ide/n:tpAmb') !== $ambiente) {
            return 252;
        }
        $cert = openssl_x509_parse((string) $ass['certificado']);
        $cnpjCert = is_array($cert) && preg_match('/(\d{14})/', (string) ($cert['subject']['CN'] ?? '') . ' ' . (string) ($cert['extensions']['subjectAltName'] ?? ''), $m) ? $m[1] : '';
        if ($cnpjCert === '' || substr($cnpjCert, 0, 8) !== substr($p['cnpj'], 0, 8)) {
            return 213;
        }
        if (is_array($cert) && (int) $cert['validTo_time_t'] < time()) {
            return 291;
        }
        if ($tsEmi > time() + 300) {
            return 703;
        }
        if ($tsEmi < time() - 30 * 86400) {
            return 228;
        }
        if ($ambiente === 2 && $v('//n:dest/n:xNome') !== Tabelas::DEST_HOMOLOGACAO) {
            return 598;
        }
        if ($v('//n:dest/n:indIEDest') === '9' && $v('//n:ide/n:indFinal') !== '1') {
            return 696;
        }
        $crt = (int) $v('//n:emit/n:CRT');
        $ufEmit = $v('//n:emit/n:enderEmit/n:UF');
        $ufDest = $v('//n:dest/n:enderDest/n:UF');
        $soma = ['vProd' => 0, 'vDesc' => 0, 'vFrete' => 0, 'vOutro' => 0, 'vBC' => 0, 'vICMS' => 0, 'vIPI' => 0, 'vPIS' => 0, 'vCOFINS' => 0];
        foreach ($x->query('//n:det') ?: [] as $det) {
            if (!$det instanceof DOMElement) {
                continue;
            }
            $n = (int) $det->getAttribute('nItem');
            $d = static fn (string $q): string => trim((string) $x->evaluate('string(' . $q . ')', $det));
            $cfop = $d('n:prod/n:CFOP');
            $entrada = $v('//n:ide/n:tpNF') === '0';
            if (!$entrada && in_array($cfop[0], ['1', '2', '3'], true)) {
                return [518, Rejeicoes::textoOficial(518) . " [nItem:$n]"];
            }
            if ($entrada && in_array($cfop[0], ['5', '6', '7'], true)) {
                return [519, Rejeicoes::textoOficial(519) . " [nItem:$n]"];
            }
            if ($ufEmit === $ufDest && in_array($cfop[0], ['6', '2'], true)) {
                return [523, Rejeicoes::textoOficial(523) . " [nItem:$n]"];
            }
            if ($ufEmit !== $ufDest && in_array($cfop[0], ['5', '1'], true)) {
                return [524, Rejeicoes::textoOficial(524) . " [nItem:$n]"];
            }
            $ncm = $d('n:prod/n:NCM');
            $cap = (int) substr($ncm, 0, 2);
            if ($cap < 1 || $cap > 97 || $cap === 77) {
                return [778, Rejeicoes::textoOficial(778) . " [nItem:$n]"];
            }
            $gtin = $d('n:prod/n:cEAN');
            if ($gtin !== 'SEM GTIN' && !self::gtinValido($gtin)) {
                return [611, Rejeicoes::textoOficial(611) . " [nItem:$n]"];
            }
            $csosn = $d('.//n:ICMS/*/n:CSOSN');
            $cst = $d('.//n:ICMS/*/n:CST');
            if (in_array($crt, [1, 4], true) && $cst !== '') {
                return [591, Rejeicoes::textoOficial(591) . " [nItem:$n]"];
            }
            if (!in_array($crt, [1, 4], true) && $csosn !== '') {
                return [590, Rejeicoes::textoOficial(590) . " [nItem:$n]"];
            }
            if (($csosn === '500' || $cst === '60') && $d('n:prod/n:CEST') === '') {
                return [806, Rejeicoes::textoOficial(806) . " [nItem:$n]"];
            }
            $q = self::escala($d('n:prod/n:qCom'), 4);
            $vUn = self::c($d('n:prod/n:vUnCom'));
            $vProd = self::c($d('n:prod/n:vProd'));
            if (abs(intdiv($q * $vUn + 5000, 10000) - $vProd) > 1) {
                return [629, Rejeicoes::textoOficial(629) . " [nItem:$n]"];
            }
            $soma['vProd'] += $vProd;
            $soma['vDesc'] += self::c($d('n:prod/n:vDesc'));
            $soma['vFrete'] += self::c($d('n:prod/n:vFrete'));
            $soma['vOutro'] += self::c($d('n:prod/n:vOutro'));
            $soma['vBC'] += self::c($d('.//n:ICMS/*/n:vBC'));
            $soma['vICMS'] += self::c($d('.//n:ICMS/*/n:vICMS'));
            $soma['vIPI'] += self::c($d('.//n:IPI/n:IPITrib/n:vIPI'));
            $soma['vPIS'] += self::c($d('.//n:PIS/*/n:vPIS'));
            $soma['vCOFINS'] += self::c($d('.//n:COFINS/*/n:vCOFINS'));
        }
        $t = static fn (string $campo): int => self::c($v('//n:total/n:ICMSTot/n:' . $campo));
        foreach (['vProd' => 564, 'vDesc' => 537, 'vFrete' => 535, 'vBC' => 531, 'vICMS' => 532, 'vIPI' => 538, 'vPIS' => 602, 'vCOFINS' => 603] as $campo => $codigo) {
            if ($t($campo) !== $soma[$campo]) {
                return $codigo;
            }
        }
        $vNF = $t('vNF');
        if ($vNF !== $t('vProd') - $t('vDesc') - $t('vICMSDeson') + $t('vST') + $t('vFCPST') + $t('vFrete') + $t('vSeg') + $t('vOutro') + $t('vII') + $t('vIPI') + $t('vIPIDevol')) {
            return 610;
        }
        $pago = 0;
        foreach ($x->query('//n:pag/n:detPag/n:vPag') ?: [] as $vp) {
            $pago += self::c(trim($vp->textContent));
        }
        $semPagamento = (int) $x->evaluate("count(//n:pag/n:detPag[n:tPag='90'])") > 0;
        if (!$semPagamento && $pago < $vNF) {
            return 865;
        }
        return null;
    }

    /** @param callable(string):string $v @return array{cstat:int,motivo:string,protocolo:?string}|null */
    private function duplicidade(callable $v, string $chave, int $ambiente): ?array
    {
        $ja = DB::one(
            "SELECT n.chave, n.protocolo, n.autorizada_em FROM nfes n JOIN empresas_unidades e ON e.id = n.empresa_id
             WHERE e.cnpj = ? AND n.ambiente = ? AND n.modelo = 55 AND n.serie = ? AND n.numero = ? AND n.status IN ('AUTORIZADA','CANCELADA','DENEGADA') LIMIT 1",
            [$v('//n:emit/n:CNPJ'), $ambiente, (int) $v('//n:ide/n:serie'), (int) $v('//n:ide/n:nNF')]
        );
        if ($ja === null) {
            return null;
        }
        if ($ja['chave'] === $chave) {
            return ['cstat' => 204, 'motivo' => 'Rejeição: Duplicidade de NF-e [nProt:' . $ja['protocolo'] . '][dhAut:' . date('c', (int) strtotime((string) $ja['autorizada_em'])) . ']', 'protocolo' => null];
        }
        return ['cstat' => 539, 'motivo' => 'Rejeição: Duplicidade de NF-e com diferença na Chave de Acesso [chNFe:' . $ja['chave'] . ']', 'protocolo' => null];
    }

    /** Código forçado pela tela de configurações (uma única vez). @return int|array{0:int,1:string}|null */
    private function forcado(): int|array|null
    {
        $c = (int) Settings::get('fiscal_simulacao_rejeicao', '');
        if ($c <= 0) {
            return null;
        }
        Settings::set('fiscal_simulacao_rejeicao', '');
        return in_array($c, [778, 806, 611], true) ? [$c, Rejeicoes::textoOficial($c) . ' [nItem:1]'] : $c;
    }

    /** Retorno do lote sem processamento da nota (erro de esquema, SEFAZ fora do ar). */
    private function lote(int $cStat, int $ambiente, int $cUF, int $inicio, ?string $motivo = null): RespostaSefaz
    {
        $xml = '<retEnviNFe xmlns="' . MontadorNfe::NS . '" versao="4.00"><tpAmb>' . $ambiente . '</tpAmb><verAplic>' . self::VER_APLIC . '</verAplic><cStat>'
            . $cStat . '</cStat><xMotivo>' . $this->esc($motivo ?? Rejeicoes::textoOficial($cStat)) . '</xMotivo><cUF>' . $cUF . '</cUF><dhRecbto>' . date('c') . '</dhRecbto></retEnviNFe>';
        return RetornoSefaz::interpretar($xml)->comDuracao($this->ms($inicio));
    }

    /** Lote processado (104) com o protocolo da nota: autorizada, denegada ou rejeitada. */
    private function nota(int $cStat, int $ambiente, int $cUF, string $chave, string $xmlNfe, int $inicio, ?string $motivo = null, ?string $protocolo = null): RespostaSefaz
    {
        $dh = date('c');
        $comProtocolo = in_array($cStat, [100, 110, 301, 302, 303], true);
        $prot = $comProtocolo ? ($protocolo ?? $this->protocolo($cUF)) : null;
        $motivo ??= $cStat === 100 ? 'Autorizado o uso da NF-e' : Rejeicoes::textoOficial($cStat);
        $digVal = Assinador::digestValue($xmlNfe);
        $infProt = '<infProt Id="ID' . ($prot ?? '0' . substr($chave, -14)) . '"><tpAmb>' . $ambiente . '</tpAmb><verAplic>' . self::VER_APLIC . '</verAplic><chNFe>'
            . $this->esc($chave) . '</chNFe><dhRecbto>' . $dh . '</dhRecbto>' . ($prot ? '<nProt>' . $prot . '</nProt>' : '')
            . ($digVal ? '<digVal>' . $this->esc($digVal) . '</digVal>' : '') . '<cStat>' . $cStat . '</cStat><xMotivo>' . $this->esc($motivo) . '</xMotivo></infProt>';
        $xml = '<retEnviNFe xmlns="' . MontadorNfe::NS . '" versao="4.00"><tpAmb>' . $ambiente . '</tpAmb><verAplic>' . self::VER_APLIC
            . '</verAplic><cStat>104</cStat><xMotivo>Lote processado</xMotivo><cUF>' . $cUF . '</cUF><dhRecbto>' . $dh . '</dhRecbto><protNFe versao="4.00">'
            . $infProt . '</protNFe></retEnviNFe>';
        return RetornoSefaz::interpretar($xml)->comDuracao($this->ms($inicio));
    }

    /** Protocolo de 15 dígitos: tipo (1) + cUF + ano + sequência. */
    private function protocolo(int $cUF): string
    {
        return '1' . sprintf('%02d', $cUF) . date('y') . sprintf('%010d', random_int(1, 9_999_999_999));
    }

    /** Valor decimal com ponto ("123.45") → centavos, sem ponto flutuante. */
    private static function c(string $valor): int
    {
        return self::escala($valor, 2);
    }

    /** "1.5000" com 4 casas → 15000 (casas extras são truncadas). */
    private static function escala(string $valor, int $casas): int
    {
        if ($valor === '' || !preg_match('/^(\d+)(?:\.(\d+))?$/', $valor, $m)) {
            return 0;
        }
        return (int) $m[1] * 10 ** $casas + (int) str_pad(substr($m[2] ?? '', 0, $casas), $casas, '0');
    }

    public static function gtinValido(string $gtin): bool
    {
        if (!preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $gtin)) {
            return false;
        }
        $soma = 0;
        $dig = strrev(substr($gtin, 0, -1));
        for ($i = 0, $n = strlen($dig); $i < $n; $i++) {
            $soma += (int) $dig[$i] * ($i % 2 === 0 ? 3 : 1);
        }
        return (10 - $soma % 10) % 10 === (int) substr($gtin, -1);
    }

    private function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function ms(int $inicio): int
    {
        return (int) ((hrtime(true) - $inicio) / 1_000_000);
    }
}
