<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Support\Dec;

/**
 * Tributos de cada item da NF-e a partir do grupo tributário do produto e do regime do emitente (CRT).
 * Valores em centavos e alíquotas em escala 4 (18% = 180000). Sem ponto flutuante.
 *
 * Suportado: Simples Nacional (CSOSN 101, 102, 103, 300, 400, 500, 900) e regime normal (CST 00, 20, 40, 41, 50, 60, 90 sem ST);
 * PIS/COFINS por alíquota (01, 02), não tributados (04 a 09) e outras operações (49 a 99); IPI tributado ou não tributado.
 */
final class Tributos
{
    private const PIS_NT = ['04', '05', '06', '07', '08', '09'];
    private const IPI_TRIB = ['00', '49', '50', '99'];
    private const IPI_NT = ['01', '02', '03', '04', '05', '51', '52', '53', '54', '55'];

    /**
     * @param array<string,mixed>|null $grupo linha de grupos_tributarios (null = padrão do regime)
     * @return array{icms:array<string,mixed>,pis:array<string,mixed>,cofins:array<string,mixed>,ipi:?array<string,mixed>,erros:list<string>}
     */
    public static function item(?array $grupo, int $crt, int $vProd, int $vDesc, int $vFrete, int $vOutro, int $origem): array
    {
        $erros = [];
        $simples = in_array($crt, [1, 4], true);
        $cst = (string) ($grupo['icms_cst'] ?? ($simples ? '102' : ''));
        $aliq = Dec::e4((string) ($grupo['icms_aliquota'] ?? '0'));
        $reducao = Dec::e4((string) ($grupo['icms_reducao_bc'] ?? '0'));
        $operacao = $vProd - $vDesc + $vFrete + $vOutro;
        $icms = ['cst' => $cst, 'orig' => $origem, 'vBC' => 0, 'pICMS' => 0, 'vICMS' => 0, 'pRedBC' => 0, 'pCredSN' => 0, 'vCredICMSSN' => 0];

        if ($cst === '') {
            $erros[] = 'sem tributação de ICMS definida (regime normal exige CST no grupo tributário)';
        } elseif ($simples && !Tabelas::ehCsosn($cst)) {
            $erros[] = "usa o CST $cst do regime normal, mas a empresa é do Simples Nacional (use um CSOSN, ex.: 102)";
        } elseif (!$simples && Tabelas::ehCsosn($cst)) {
            $erros[] = "usa o CSOSN $cst do Simples Nacional, mas a empresa é do regime normal (use um CST, ex.: 00)";
        } elseif (!isset(Tabelas::CSOSN[$cst]) && !isset(Tabelas::CST_ICMS[$cst])) {
            $erros[] = "usa o código de ICMS $cst, que ainda não é suportado na emissão (substituição tributária com retenção)";
        } elseif ($cst === '101') {
            $icms['pCredSN'] = $aliq;
            $icms['vCredICMSSN'] = Dec::percentOf($operacao, $aliq);
        } elseif (in_array($cst, ['00', '20', '90'], true) && $aliq > 0) {
            $base = $operacao;
            if ($cst === '20' || ($cst === '90' && $reducao > 0)) {
                $icms['pRedBC'] = $reducao;
                $base -= Dec::percentOf($base, $reducao);
            }
            $icms['vBC'] = $base;
            $icms['pICMS'] = $aliq;
            $icms['vICMS'] = Dec::percentOf($base, $aliq);
        } elseif ($cst === '20' && $aliq === 0) {
            $erros[] = 'CST 20 exige alíquota de ICMS no grupo tributário';
        }

        $baseContrib = $vProd - $vDesc;
        $pis = self::contribuicao((string) ($grupo['pis_cst'] ?? '49'), Dec::e4((string) ($grupo['pis_aliquota'] ?? '0')), $baseContrib, 'PIS', $erros);
        $cofins = self::contribuicao((string) ($grupo['cofins_cst'] ?? '49'), Dec::e4((string) ($grupo['cofins_aliquota'] ?? '0')), $baseContrib, 'COFINS', $erros);

        $ipi = null;
        $ipiCst = (string) ($grupo['ipi_cst'] ?? '');
        if ($ipiCst !== '') {
            $enq = preg_match('/^\d{3}$/', (string) ($grupo['ipi_enquadramento'] ?? '')) ? (string) $grupo['ipi_enquadramento'] : '999';
            if (in_array($ipiCst, self::IPI_TRIB, true)) {
                $p = Dec::e4((string) ($grupo['ipi_aliquota'] ?? '0'));
                $base = $p > 0 ? $operacao : 0;
                $ipi = ['cst' => $ipiCst, 'cEnq' => $enq, 'trib' => true, 'vBC' => $base, 'p' => $p, 'v' => Dec::percentOf($base, $p)];
            } elseif (in_array($ipiCst, self::IPI_NT, true)) {
                $ipi = ['cst' => $ipiCst, 'cEnq' => $enq, 'trib' => false, 'vBC' => 0, 'p' => 0, 'v' => 0];
            } else {
                $erros[] = "CST de IPI $ipiCst inválido";
            }
        }
        return ['icms' => $icms, 'pis' => $pis, 'cofins' => $cofins, 'ipi' => $ipi, 'erros' => $erros];
    }

    /** @param list<string> $erros @return array{cst:string,grupo:string,vBC:int,p:int,v:int} */
    private static function contribuicao(string $cst, int $aliq, int $base, string $nome, array &$erros): array
    {
        if (in_array($cst, ['01', '02'], true)) {
            return ['cst' => $cst, 'grupo' => 'Aliq', 'vBC' => $base, 'p' => $aliq, 'v' => Dec::percentOf($base, $aliq)];
        }
        if (in_array($cst, self::PIS_NT, true)) {
            return ['cst' => $cst, 'grupo' => 'NT', 'vBC' => 0, 'p' => 0, 'v' => 0];
        }
        if (preg_match('/^\d{2}$/', $cst) && (int) $cst >= 49 && (int) $cst <= 99) {
            $b = $aliq > 0 ? $base : 0;
            return ['cst' => $cst, 'grupo' => 'Outr', 'vBC' => $b, 'p' => $aliq, 'v' => Dec::percentOf($b, $aliq)];
        }
        $erros[] = "CST de $nome $cst não suportado (use 01, 02, 04 a 09 ou 49 a 99)";
        return ['cst' => $cst, 'grupo' => 'NT', 'vBC' => 0, 'p' => 0, 'v' => 0];
    }
}
