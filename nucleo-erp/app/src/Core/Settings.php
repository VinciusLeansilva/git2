<?php

declare(strict_types=1);

namespace Erp\Core;

/**
 * Configurações gerais editáveis no sistema (tabela configuracoes). Segredos ficam cifrados.
 */
final class Settings
{
    public const ENCRYPTED = ['smtp_pass', 'fiscal_certificado_senha'];

    public const DEFAULTS = [
        'app_nome' => 'Núcleo ERP',
        'cor_primaria' => '#4338ca',
        'logo' => '',
        'empresa_email' => '',
        // Segurança
        'seg_2fa_obrigatorio_admin' => '0',
        'seg_inatividade_minutos' => '120',
        'seg_sessao_max_horas' => '12',
        // Estoque
        'estoque_permite_negativo' => '0',
        // Vendas
        'vendas_desconto_max_percentual' => '10',
        'vendas_validade_orcamento_dias' => '15',
        'vendas_aliquota_impostos' => '6.00',
        'vendas_reserva_estoque' => '1',
        // Orçamento empresarial
        'orcamento_politica' => 'ALERTA',
        'orcamento_tolerancia_percentual' => '0',
        // Contas contábeis padrão (ids do plano de contas, definidos na instalação)
        'conta_receita_vendas' => '',
        'conta_receita_servicos' => '',
        'conta_impostos_vendas' => '',
        'conta_cmv' => '',
        'conta_comissoes' => '',
        'conta_estoque_compras' => '',
        'conta_juros_pagos' => '',
        'conta_juros_recebidos' => '',
        'conta_descontos_concedidos' => '',
        'conta_descontos_obtidos' => '',
        'conta_taxas_cartao' => '',
        'conta_quebra_caixa' => '',
        'conta_depreciacao' => '',
        // Fiscal (NF-e)
        'fiscal_ambiente' => '2',
        'fiscal_serie' => '1',
        'fiscal_natureza_operacao' => 'Venda de mercadoria',
        'fiscal_cfop_interno' => '5102',
        'fiscal_cfop_interestadual' => '6102',
        'fiscal_certificado_arquivo' => '',
        'fiscal_certificado_senha' => '',
        'fiscal_certificado_validade' => '',
        'fiscal_info_complementar' => '',
        // E-mail
        'mail_transport' => 'mail',
        'smtp_host' => '',
        'smtp_port' => '465',
        'smtp_user' => '',
        'smtp_pass' => '',
        'smtp_encryption' => 'ssl',
        'mail_from' => '',
        'mail_from_name' => '',
        'mail_batch_size' => '40',
        'mail_tested_at' => '',
        // Lembretes
        'lembrete_vencimentos' => '1',
        'instalado_em' => '',
    ];

    /** @var array<string,string>|null */
    private static ?array $cache = null;

    /** @return array<string,string> */
    public static function all(): array
    {
        if (self::$cache === null) {
            $rows = [];
            try {
                foreach (DB::all('SELECT chave, valor FROM configuracoes') as $r) {
                    $rows[(string) $r['chave']] = (string) ($r['valor'] ?? '');
                }
            } catch (\PDOException) {
                $rows = [];
            }
            self::$cache = array_merge(self::DEFAULTS, $rows);
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): string
    {
        $all = self::all();
        $value = $all[$key] ?? $default ?? '';
        if (in_array($key, self::ENCRYPTED, true) && $value !== '') {
            return Crypto::decrypt($value) ?? '';
        }
        return (string) $value;
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);
        return is_numeric($v) ? (int) $v : $default;
    }

    public static function bool(string $key): bool
    {
        return self::get($key) === '1';
    }

    public static function set(string $key, string $value): void
    {
        if (in_array($key, self::ENCRYPTED, true) && $value !== '') {
            $value = Crypto::encrypt($value);
        }
        DB::exec('INSERT INTO configuracoes (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)', [$key, $value]);
        self::$cache = null;
    }

    /** @param array<string,string> $values */
    public static function setMany(array $values): void
    {
        DB::tx(static function () use ($values): void {
            foreach ($values as $k => $v) {
                self::set((string) $k, (string) $v);
            }
        });
        self::$cache = null;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    public static function appName(): string
    {
        return self::get('app_nome') ?: 'Núcleo ERP';
    }

    /** Id de conta contábil padrão configurada (0 se ausente). */
    public static function conta(string $nome): int
    {
        return self::int('conta_' . $nome);
    }

    /** "#4338ca" → "67 56 202" para variáveis CSS. */
    public static function rgb(string $hex, string $fallback): string
    {
        $hex = ltrim(trim($hex), '#');
        if (!preg_match('/^[0-9a-f]{6}$/i', $hex)) {
            $hex = ltrim($fallback, '#');
        }
        return hexdec(substr($hex, 0, 2)) . ' ' . hexdec(substr($hex, 2, 2)) . ' ' . hexdec(substr($hex, 4, 2));
    }

    public static function rgbShade(string $hex, float $factor, string $fallback): string
    {
        $rgb = array_map('intval', explode(' ', self::rgb($hex, $fallback)));
        $out = array_map(static fn (int $c): int => (int) max(0, min(255, round($factor < 1 ? $c * $factor : $c + (255 - $c) * ($factor - 1)))), $rgb);
        return implode(' ', $out);
    }
}
