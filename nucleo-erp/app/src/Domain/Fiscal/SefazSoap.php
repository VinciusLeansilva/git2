<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\App;

/**
 * Transporte real: web services da NF-e 4.00 (SOAP 1.2 sobre HTTPS com autenticação mútua pelo certificado A1).
 * Endereços por autorizador e ambiente em dados/webservices.php. A cadeia ICP-Brasil para conferir o servidor
 * da SEFAZ pode ser instalada em storage/private/certificados/cadeia-icp-brasil.pem.
 */
final class SefazSoap implements SefazTransporte
{
    /** @var array<string,array<int,array<string,array{0:string,1:string,2:string}>>>|null */
    private static ?array $ws = null;

    /** @param array{pkey:\OpenSSLAsymmetricKey,cert:string} $certificado */
    public function __construct(private readonly array $certificado, private readonly int $timeout = 30)
    {
    }

    public function nome(): string
    {
        return 'real';
    }

    public function autorizar(string $xmlNfeAssinado, int $ambiente, string $uf): RespostaSefaz
    {
        $corpo = '<enviNFe xmlns="' . MontadorNfe::NS . '" versao="4.00"><idLote>' . self::idLote() . '</idLote><indSinc>1</indSinc>'
            . self::semDeclaracao($xmlNfeAssinado) . '</enviNFe>';
        return $this->chamar('NfeAutorizacao', $corpo, $ambiente, $uf);
    }

    public function consultar(string $chave, int $ambiente, string $uf): RespostaSefaz
    {
        $corpo = '<consSitNFe xmlns="' . MontadorNfe::NS . '" versao="4.00"><tpAmb>' . $ambiente . '</tpAmb><xServ>CONSULTAR</xServ><chNFe>'
            . preg_replace('/\D/', '', $chave) . '</chNFe></consSitNFe>';
        return $this->chamar('NfeConsultaProtocolo', $corpo, $ambiente, $uf);
    }

    public function evento(string $xmlEventoAssinado, int $ambiente, string $uf): RespostaSefaz
    {
        $corpo = '<envEvento xmlns="' . MontadorNfe::NS . '" versao="1.00"><idLote>' . self::idLote() . '</idLote>' . self::semDeclaracao($xmlEventoAssinado) . '</envEvento>';
        return $this->chamar('RecepcaoEvento', $corpo, $ambiente, $uf);
    }

    public function inutilizar(string $xmlInutAssinado, int $ambiente, string $uf): RespostaSefaz
    {
        return $this->chamar('NfeInutilizacao', self::semDeclaracao($xmlInutAssinado), $ambiente, $uf);
    }

    public function status(int $ambiente, string $uf): RespostaSefaz
    {
        $corpo = '<consStatServ xmlns="' . MontadorNfe::NS . '" versao="4.00"><tpAmb>' . $ambiente . '</tpAmb><cUF>' . (int) Tabelas::cUF($uf)
            . '</cUF><xServ>STATUS</xServ></consStatServ>';
        return $this->chamar('NfeStatusServico', $corpo, $ambiente, $uf);
    }

    private function chamar(string $servico, string $corpo, int $ambiente, string $uf): RespostaSefaz
    {
        self::$ws ??= (array) require __DIR__ . '/dados/webservices.php';
        $ws = self::$ws[Tabelas::autorizador($uf)][$ambiente][$servico] ?? null;
        if ($ws === null) {
            return RespostaSefaz::semResposta("O serviço $servico não está disponível para a UF $uf neste ambiente.");
        }
        [$url, $operacao, $metodo] = $ws;
        $ns = 'http://www.portalfiscal.inf.br/nfe/wsdl/' . $operacao;
        $envelope = '<?xml version="1.0" encoding="utf-8"?><soap12:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" '
            . 'xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:soap12="http://www.w3.org/2003/05/soap-envelope"><soap12:Body>'
            . '<nfeDadosMsg xmlns="' . $ns . '">' . $corpo . '</nfeDadosMsg></soap12:Body></soap12:Envelope>';

        $certFile = $this->temporario($this->certificado['cert']);
        $keyPem = '';
        openssl_pkey_export($this->certificado['pkey'], $keyPem);
        $keyFile = $this->temporario($keyPem);
        $inicio = hrtime(true);
        try {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $envelope, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/soap+xml; charset=utf-8; action="' . $ns . '/' . $metodo . '"', 'Content-Length: ' . strlen($envelope)],
                CURLOPT_SSLCERT => $certFile, CURLOPT_SSLKEY => $keyFile, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $this->timeout, CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            ];
            $cadeia = App::storagePath('private/certificados/cadeia-icp-brasil.pem');
            if (is_file($cadeia)) {
                $opts[CURLOPT_CAINFO] = $cadeia;
            }
            curl_setopt_array($ch, $opts);
            $resp = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $erro = curl_error($ch);
            curl_close($ch);
        } finally {
            @unlink($certFile);
            @unlink($keyFile);
        }
        $ms = (int) ((hrtime(true) - $inicio) / 1_000_000);
        if (!is_string($resp) || $resp === '') {
            return RespostaSefaz::semResposta('Sem comunicação com a SEFAZ' . ($erro !== '' ? ': ' . $erro : '.'), $ms);
        }
        if ($http >= 500 && !str_contains($resp, 'cStat')) {
            return RespostaSefaz::semResposta("A SEFAZ respondeu com erro HTTP $http.", $ms);
        }
        return RetornoSefaz::interpretar($resp)->comDuracao($ms);
    }

    /** Arquivo temporário legível só pelo processo (certificado e chave para o cURL), apagado após a chamada. */
    private function temporario(string $conteudo): string
    {
        $f = tempnam(sys_get_temp_dir(), 'nfe');
        if ($f === false) {
            throw new \RuntimeException('Não foi possível preparar o certificado para a transmissão.');
        }
        chmod($f, 0600);
        file_put_contents($f, $conteudo);
        return $f;
    }

    private static function semDeclaracao(string $xml): string
    {
        return trim((string) preg_replace('/^\s*<\?xml[^>]*\?>/', '', $xml));
    }

    private static function idLote(): string
    {
        return substr(date('ymdHis') . random_int(100, 999), 0, 15);
    }
}
