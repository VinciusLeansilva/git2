<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

/**
 * Comunicação com a SEFAZ. Duas implementações:
 * - SefazSoap: web services reais (SOAP 1.2 por HTTPS com o certificado A1 do emitente);
 * - SefazSimulada: responde como a SEFAZ de homologação, validando esquema, assinatura e regras comuns
 *   (sem rede; usada no desenvolvimento, na demonstração e sempre nos testes).
 * $ambiente: 1 produção, 2 homologação. $uf: UF do emitente (define o autorizador).
 */
interface SefazTransporte
{
    /** 'real' ou 'simulado'. */
    public function nome(): string;

    /** Envia uma NF-e assinada (lote síncrono com uma nota). */
    public function autorizar(string $xmlNfeAssinado, int $ambiente, string $uf): RespostaSefaz;

    /** Situação de uma NF-e pela chave de acesso (recupera o protocolo quando a resposta da autorização se perdeu). */
    public function consultar(string $chave, int $ambiente, string $uf): RespostaSefaz;

    /** Envia um evento assinado (cancelamento, carta de correção). */
    public function evento(string $xmlEventoAssinado, int $ambiente, string $uf): RespostaSefaz;

    /** Inutiliza uma faixa de números (pedido assinado). */
    public function inutilizar(string $xmlInutAssinado, int $ambiente, string $uf): RespostaSefaz;

    /** Situação do serviço de autorização. */
    public function status(int $ambiente, string $uf): RespostaSefaz;
}
