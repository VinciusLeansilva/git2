<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

/** Resposta de um serviço da SEFAZ (autorização, consulta, evento, inutilização, status). */
final class RespostaSefaz
{
    public function __construct(
        public readonly int $cStat,
        public readonly string $xMotivo,
        public readonly ?string $protocolo = null,
        public readonly ?string $dhRecbto = null,
        public readonly ?string $xmlProtocolo = null,
        public readonly string $xmlRetorno = '',
        public readonly ?string $digVal = null,
        public readonly ?string $chave = null,
        public readonly bool $comunicou = true,
        public readonly int $duracaoMs = 0,
    ) {
    }

    /** Sem resposta (rede, certificado de transmissão, tempo esgotado): não se sabe se a SEFAZ processou. */
    public static function semResposta(string $motivo, int $duracaoMs = 0): self
    {
        return new self(0, $motivo, comunicou: false, duracaoMs: $duracaoMs);
    }

    public function comDuracao(int $ms): self
    {
        return new self($this->cStat, $this->xMotivo, $this->protocolo, $this->dhRecbto, $this->xmlProtocolo, $this->xmlRetorno,
            $this->digVal, $this->chave, $this->comunicou, $ms);
    }

    public function autorizada(): bool
    {
        return in_array($this->cStat, [100, 150], true);
    }

    public function denegada(): bool
    {
        return in_array($this->cStat, [110, 301, 302, 303], true);
    }

    /** SEFAZ fora do ar (108/109) ou sem comunicação: a nota não foi processada ou a situação é desconhecida. */
    public function indisponivel(): bool
    {
        return !$this->comunicou || in_array($this->cStat, [108, 109], true);
    }

    public function rejeitada(): bool
    {
        return !$this->autorizada() && !$this->denegada() && !$this->indisponivel();
    }

    /** Evento (cancelamento, CC-e) registrado: 135 vinculado, 136 não vinculado, 155 cancelamento fora do prazo. */
    public function eventoRegistrado(): bool
    {
        return in_array($this->cStat, [135, 136, 155], true);
    }
}
