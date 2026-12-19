<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use DOMDocument;

/**
 * Validação do XML contra os esquemas oficiais (XSD) do Portal Nacional da NF-e, pacote PL_009_V4.
 * Mesma checagem que a SEFAZ faz na recepção (rejeição 225), só que antes de transmitir e com
 * mensagens em português que dizem qual campo corrigir.
 */
final class Esquema
{
    public const NFE = 'nfe_v4.00.xsd';
    public const PROC_NFE = 'procNFe_v4.00.xsd';

    private const ROTULOS = [
        'natOp' => 'Natureza da operação', 'xNome' => 'Nome / razão social', 'xFant' => 'Nome fantasia', 'xLgr' => 'Logradouro',
        'nro' => 'Número do endereço', 'xCpl' => 'Complemento', 'xBairro' => 'Bairro', 'cMun' => 'Código IBGE do município',
        'xMun' => 'Município', 'UF' => 'UF', 'CEP' => 'CEP', 'fone' => 'Telefone', 'IE' => 'Inscrição estadual', 'IM' => 'Inscrição municipal',
        'CNAE' => 'CNAE', 'CNPJ' => 'CNPJ', 'CPF' => 'CPF', 'email' => 'E-mail', 'cProd' => 'Código do produto', 'cEAN' => 'Código de barras (GTIN)',
        'xProd' => 'Descrição do produto', 'NCM' => 'NCM', 'CEST' => 'CEST', 'CFOP' => 'CFOP', 'uCom' => 'Unidade', 'qCom' => 'Quantidade',
        'vUnCom' => 'Valor unitário', 'vProd' => 'Valor do produto', 'infCpl' => 'Informações complementares', 'xPag' => 'Descrição do pagamento',
        'nFat' => 'Número da fatura', 'nDup' => 'Número da duplicata', 'dVenc' => 'Vencimento da duplicata', 'esp' => 'Espécie dos volumes',
        'xContato' => 'Contato do responsável técnico', 'cMunFG' => 'Município do fato gerador', 'dhEmi' => 'Data de emissão',
    ];

    /** @return list<string> mensagens (lista vazia = XML válido) */
    public static function validar(string $xml, string $arquivo = self::NFE): array
    {
        $xsd = __DIR__ . '/schemas/PL_009_V4/' . $arquivo;
        if (!preg_match('/^[A-Za-z0-9_.]+\.xsd$/', $arquivo) || !is_file($xsd)) {
            throw new \InvalidArgumentException('Esquema XSD desconhecido: ' . $arquivo);
        }
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $doc = new DOMDocument();
        $ok = $doc->loadXML($xml, LIBXML_NONET) && $doc->schemaValidate($xsd);
        $erros = [];
        foreach (libxml_get_errors() as $e) {
            $erros[] = self::traduzir(trim($e->message));
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $ok ? [] : array_values(array_unique($erros ?: ['XML fora do leiaute 4.00.']));
    }

    /** "Element '{ns}xLgr': [facet 'minLength'] ..." → "Logradouro (xLgr): texto curto demais (mínimo 2 caracteres)." */
    public static function traduzir(string $msg): string
    {
        $campo = preg_match("/Element '(?:\{[^}]*\})?([A-Za-z0-9]+)'/", $msg, $m) ? $m[1] : null;
        $rotulo = $campo !== null ? (self::ROTULOS[$campo] ?? $campo) . ($campo !== (self::ROTULOS[$campo] ?? $campo) ? " ($campo)" : '') : 'XML';
        $motivo = match (true) {
            (bool) preg_match("/minLength'.*minimum length of '(\d+)'/", $msg, $x) => 'texto curto demais (mínimo ' . $x[1] . ' caracteres)',
            (bool) preg_match("/maxLength'.*maximum length of '(\d+)'/", $msg, $x) => 'texto longo demais (máximo ' . $x[1] . ' caracteres)',
            str_contains($msg, "[facet 'pattern']") => 'formato inválido' . (preg_match("/The value '([^']*)'/", $msg, $x) ? ' ("' . mb_substr($x[1], 0, 60) . '")' : ''),
            str_contains($msg, "[facet 'enumeration']") => 'valor não permitido' . (preg_match("/The value '([^']*)'/", $msg, $x) ? ' ("' . $x[1] . '")' : ''),
            str_contains($msg, 'This element is not expected') => 'fora da ordem do leiaute ou não permitido aqui',
            str_contains($msg, 'Missing child element') => 'falta informação obrigatória' . (preg_match('/Expected is[^(]*\(?\s*(?:\{[^}]*\})?([A-Za-z0-9]+)/', $msg, $x) ? ' (' . (self::ROTULOS[$x[1]] ?? $x[1]) . ')' : ''),
            str_contains($msg, 'is not a valid value') => 'valor inválido',
            default => $msg,
        };
        return $rotulo . ': ' . $motivo . '.';
    }
}
