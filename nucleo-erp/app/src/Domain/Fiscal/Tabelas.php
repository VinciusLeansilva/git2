<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

/** Tabelas de códigos da NF-e (Manual de Orientação do Contribuinte) com rótulos para a tela. */
final class Tabelas
{
    /** Código IBGE de cada UF (cUF). */
    public const UF_CODIGO = [
        'RO' => 11, 'AC' => 12, 'AM' => 13, 'RR' => 14, 'PA' => 15, 'AP' => 16, 'TO' => 17, 'MA' => 21, 'PI' => 22, 'CE' => 23,
        'RN' => 24, 'PB' => 25, 'PE' => 26, 'AL' => 27, 'SE' => 28, 'BA' => 29, 'MG' => 31, 'ES' => 32, 'RJ' => 33, 'SP' => 35,
        'PR' => 41, 'SC' => 42, 'RS' => 43, 'MS' => 50, 'MT' => 51, 'GO' => 52, 'DF' => 53,
    ];

    public const AMBIENTES = [1 => 'Produção', 2 => 'Homologação'];

    public const CRT = [
        1 => 'Simples Nacional',
        2 => 'Simples Nacional — excesso de sublimite de receita bruta',
        3 => 'Regime normal (lucro presumido ou real)',
        4 => 'Simples Nacional — microempreendedor individual (MEI)',
    ];

    public const MODALIDADE_FRETE = [
        0 => 'Por conta do emitente (CIF)',
        1 => 'Por conta do destinatário (FOB)',
        2 => 'Por conta de terceiros',
        3 => 'Transporte próprio do emitente',
        4 => 'Transporte próprio do destinatário',
        9 => 'Sem transporte (cliente retira)',
    ];

    public const MEIO_PAGAMENTO = [
        '01' => 'Dinheiro', '02' => 'Cheque', '03' => 'Cartão de crédito', '04' => 'Cartão de débito', '05' => 'Crédito loja',
        '10' => 'Vale-alimentação', '11' => 'Vale-refeição', '12' => 'Vale-presente', '13' => 'Vale-combustível',
        '15' => 'Boleto bancário', '16' => 'Depósito bancário', '17' => 'PIX', '18' => 'Transferência bancária',
        '19' => 'Programa de fidelidade', '90' => 'Sem pagamento', '99' => 'Outros',
    ];

    public const ORIGEM = [
        0 => 'Nacional', 1 => 'Estrangeira — importação direta', 2 => 'Estrangeira — adquirida no mercado interno',
        3 => 'Nacional com mais de 40% de conteúdo importado', 4 => 'Nacional — processos produtivos básicos',
        5 => 'Nacional com até 40% de conteúdo importado', 6 => 'Estrangeira — importação direta sem similar (CAMEX)',
        7 => 'Estrangeira — mercado interno sem similar (CAMEX)', 8 => 'Nacional com mais de 70% de conteúdo importado',
    ];

    /** CSOSN aceitos (Simples Nacional) e o que significam. */
    public const CSOSN = [
        '101' => 'Tributada com permissão de crédito',
        '102' => 'Tributada sem permissão de crédito',
        '103' => 'Isenção do ICMS para faixa de receita bruta',
        '300' => 'Imune',
        '400' => 'Não tributada',
        '500' => 'ICMS cobrado anteriormente por substituição tributária',
        '900' => 'Outros',
    ];

    /** CST de ICMS aceitos (regime normal). */
    public const CST_ICMS = [
        '00' => 'Tributada integralmente', '20' => 'Com redução de base de cálculo', '40' => 'Isenta', '41' => 'Não tributada',
        '50' => 'Suspensão', '60' => 'ICMS cobrado anteriormente por substituição tributária', '90' => 'Outras',
    ];

    public const INDICADOR_IE = [1 => 'Contribuinte do ICMS', 2 => 'Contribuinte isento de inscrição', 9 => 'Não contribuinte'];

    /** Nome obrigatório do destinatário em homologação (regra 598 da SEFAZ). */
    public const DEST_HOMOLOGACAO = 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL';

    /** Texto obrigatório para optantes do Simples Nacional (LC 123/2006, art. 23; Resolução CGSN 140/2018, art. 59). */
    public const TEXTO_SIMPLES = 'DOCUMENTO EMITIDO POR ME OU EPP OPTANTE PELO SIMPLES NACIONAL. NÃO GERA DIREITO A CRÉDITO FISCAL DE IPI.';

    public static function cUF(?string $uf): ?int
    {
        return self::UF_CODIGO[strtoupper((string) $uf)] ?? null;
    }

    /** Autorizador que atende a UF (SEFAZ própria ou virtual). */
    public static function autorizador(string $uf): string
    {
        $proprias = ['AM', 'BA', 'GO', 'MG', 'MS', 'MT', 'PE', 'PR', 'RS', 'SP'];
        $uf = strtoupper($uf);
        return in_array($uf, $proprias, true) ? $uf : ($uf === 'MA' ? 'SVAN' : 'SVRS');
    }

    public static function ehCsosn(string $codigo): bool
    {
        return strlen($codigo) === 3;
    }

    public static function rotuloTributacao(string $codigo): string
    {
        return self::CSOSN[$codigo] ?? self::CST_ICMS[$codigo] ?? 'Código não suportado';
    }
}
