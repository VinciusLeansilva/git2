<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;
use Loja\Core\Settings;
use Loja\Core\Validator;

/**
 * Indicadores do painel: vendas, funil, alertas operacionais e checklist de lançamento.
 */
final class Dashboard
{
    public const PERIODS = ['hoje' => 'Hoje', '7d' => 'Últimos 7 dias', '30d' => 'Últimos 30 dias', '90d' => 'Últimos 90 dias', 'mes' => 'Este mês', 'ano' => 'Este ano'];

    /** @return array{key:string,label:string,from:string,to:string,days:int,prev_from:string,prev_to:string} */
    public static function period(string $key): array
    {
        $key = isset(self::PERIODS[$key]) ? $key : '30d';
        $today = date('Y-m-d');
        $from = match ($key) {
            'hoje' => $today,
            '7d' => date('Y-m-d', strtotime('-6 days')),
            '90d' => date('Y-m-d', strtotime('-89 days')),
            'mes' => date('Y-m-01'),
            'ano' => date('Y-01-01'),
            default => date('Y-m-d', strtotime('-29 days')),
        };
        $days = (int) ((strtotime($today) - strtotime($from)) / 86400) + 1;
        return [
            'key' => $key,
            'label' => self::PERIODS[$key],
            'from' => $from,
            'to' => $today,
            'days' => $days,
            'prev_from' => date('Y-m-d', strtotime($from . ' -' . $days . ' days')),
            'prev_to' => date('Y-m-d', strtotime($from . ' -1 day')),
        ];
    }

    /** @return array<string,int> */
    public static function kpis(string $from, string $to): array
    {
        $paid = DB::one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(total_cents), 0) AS revenue FROM orders
             WHERE paid_at IS NOT NULL AND paid_at >= ? AND paid_at < ? + INTERVAL 1 DAY AND status <> 'refunded'",
            [$from, $to]
        ) ?? ['n' => 0, 'revenue' => 0];
        $items = (int) DB::val(
            "SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id
             WHERE o.paid_at IS NOT NULL AND o.paid_at >= ? AND o.paid_at < ? + INTERVAL 1 DAY AND o.status <> 'refunded'",
            [$from, $to]
        );
        $created = (int) DB::val('SELECT COUNT(*) FROM orders WHERE created_at >= ? AND created_at < ? + INTERVAL 1 DAY', [$from, $to]);
        $visitors = (int) DB::val(
            "SELECT COUNT(DISTINCT session_hash) FROM analytics_events WHERE day BETWEEN ? AND ? AND type IN ('page_view','product_view')",
            [$from, $to]
        );
        $newCustomers = (int) DB::val('SELECT COUNT(*) FROM customers WHERE first_order_at >= ? AND first_order_at < ? + INTERVAL 1 DAY', [$from, $to]);
        $n = (int) $paid['n'];
        $revenue = (int) $paid['revenue'];
        return [
            'revenue' => $revenue,
            'orders' => $n,
            'orders_created' => $created,
            'avg_ticket' => $n > 0 ? intdiv($revenue, $n) : 0,
            'items' => $items,
            'visitors' => $visitors,
            'conversion_bp' => $visitors > 0 ? (int) round($n * 10000 / $visitors) : 0,
            'new_customers' => $newCustomers,
        ];
    }

    /** Variação percentual (em pontos-base) entre dois valores; null se não houver base. */
    public static function change(int $now, int $before): ?int
    {
        if ($before <= 0) {
            return null;
        }
        return (int) round(($now - $before) * 10000 / $before);
    }

    /** @return list<array{day:string,cents:int,orders:int}> */
    public static function revenueSeries(string $from, string $to): array
    {
        $rows = DB::all(
            "SELECT DATE(paid_at) AS d, COALESCE(SUM(total_cents), 0) AS cents, COUNT(*) AS n FROM orders
             WHERE paid_at IS NOT NULL AND paid_at >= ? AND paid_at < ? + INTERVAL 1 DAY AND status <> 'refunded'
             GROUP BY DATE(paid_at)",
            [$from, $to]
        );
        $byDay = [];
        foreach ($rows as $r) {
            $byDay[(string) $r['d']] = ['cents' => (int) $r['cents'], 'orders' => (int) $r['n']];
        }
        $out = [];
        $span = (int) ((strtotime($to) - strtotime($from)) / 86400);
        if ($span > 92) {
            // Agrupa por mês para períodos longos.
            $months = [];
            foreach ($byDay as $day => $v) {
                $m = substr($day, 0, 7);
                $months[$m]['cents'] = ($months[$m]['cents'] ?? 0) + $v['cents'];
                $months[$m]['orders'] = ($months[$m]['orders'] ?? 0) + $v['orders'];
            }
            for ($t = strtotime(substr($from, 0, 7) . '-01'); $t <= strtotime($to); $t = strtotime('+1 month', $t)) {
                $m = date('Y-m', $t);
                $out[] = ['day' => $m . '-01', 'cents' => $months[$m]['cents'] ?? 0, 'orders' => $months[$m]['orders'] ?? 0];
            }
            return $out;
        }
        for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) {
            $d = date('Y-m-d', $t);
            $out[] = ['day' => $d, 'cents' => $byDay[$d]['cents'] ?? 0, 'orders' => $byDay[$d]['orders'] ?? 0];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function topProducts(string $from, string $to, int $limit = 6): array
    {
        return DB::all(
            "SELECT oi.product_id, MAX(oi.name) AS name, SUM(oi.quantity) AS qty, SUM(oi.total_cents) AS revenue
             FROM order_items oi JOIN orders o ON o.id = oi.order_id
             WHERE o.paid_at IS NOT NULL AND o.paid_at >= ? AND o.paid_at < ? + INTERVAL 1 DAY AND o.status <> 'refunded'
             GROUP BY oi.product_id ORDER BY revenue DESC LIMIT ?",
            [$from, $to, $limit]
        );
    }

    /** @return array<string,int> contadores do que precisa de ação agora */
    public static function attention(): array
    {
        return [
            'to_ship' => (int) DB::val("SELECT COUNT(*) FROM orders WHERE status IN ('paid','processing') AND requires_shipping = 1"),
            'says_paid' => (int) DB::val("SELECT COUNT(*) FROM orders WHERE status = 'pending' AND customer_says_paid_at IS NOT NULL"),
            'whatsapp' => (int) DB::val("SELECT COUNT(*) FROM orders WHERE status = 'pending' AND payment_method = 'whatsapp'"),
            'low_stock' => (int) DB::val(
                "SELECT COUNT(*) FROM product_variants v JOIN products p ON p.id = v.product_id
                 WHERE p.status = 'active' AND p.is_demo = 0 AND v.active = 1 AND v.track_stock = 1 AND v.stock <= v.low_stock_threshold"
            ),
            'reviews' => (int) DB::val("SELECT COUNT(*) FROM reviews WHERE status = 'pending'"),
            'mismatch' => (int) DB::val("SELECT COUNT(*) FROM order_events WHERE type IN ('payment_mismatch','stock_warning') AND created_at > NOW() - INTERVAL 14 DAY"),
            'emails_failed' => (int) DB::val("SELECT COUNT(*) FROM email_queue WHERE status = 'failed' AND created_at > NOW() - INTERVAL 7 DAY"),
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function lowStock(int $limit = 8): array
    {
        return DB::all(
            "SELECT v.id, v.title, v.stock, v.low_stock_threshold, v.sku, p.id AS product_id, p.name FROM product_variants v JOIN products p ON p.id = v.product_id
             WHERE p.status = 'active' AND p.is_demo = 0 AND v.active = 1 AND v.track_stock = 1 AND v.stock <= v.low_stock_threshold
             ORDER BY v.stock, p.sales_count DESC LIMIT ?",
            [$limit]
        );
    }

    /**
     * Itens que a loja precisa para abrir. 'required' bloqueia o lançamento.
     * @return list<array{key:string,label:string,help:string,url:string,done:bool,required:bool}>
     */
    public static function checklist(): array
    {
        $realActive = (int) DB::val("SELECT COUNT(*) FROM products WHERE status = 'active' AND is_demo = 0");
        $physicalActive = (int) DB::val("SELECT COUNT(*) FROM products WHERE status = 'active' AND is_demo = 0 AND type = 'physical'");
        $digitalNoFile = (int) DB::val(
            "SELECT COUNT(*) FROM products p WHERE p.status = 'active' AND p.is_demo = 0 AND p.type = 'digital'
             AND NOT EXISTS (SELECT 1 FROM product_files f WHERE f.product_id = p.id)"
        );
        $noImage = (int) DB::val(
            "SELECT COUNT(*) FROM products p WHERE p.status = 'active' AND p.is_demo = 0
             AND NOT EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id)"
        );
        $shippingRules = (int) DB::val('SELECT COUNT(*) FROM shipping_rules WHERE active = 1');
        $pages = array_map('strval', DB::col("SELECT slug FROM pages WHERE active = 1 AND slug IN ('politica-de-privacidade','trocas-e-devolucoes','termos-de-uso')"));
        $demo = (int) DB::val('SELECT COUNT(*) FROM products WHERE is_demo = 1 AND status <> \'archived\'');
        $tick = DB::val("SELECT last_run_at FROM job_runs WHERE name = '_tick'");
        $owner2fa = (int) DB::val("SELECT COUNT(*) FROM admins WHERE role = 'owner' AND active = 1 AND totp_secret IS NOT NULL");
        $contact = Validator::email(Settings::get('store_email')) || Settings::get('whatsapp_number') !== '';
        $company = Settings::get('company_name') !== '' && (Validator::cnpj(Settings::get('cnpj')) || Validator::cpf(Settings::get('cnpj'))) && Settings::get('address') !== '';

        $items = [
            ['contact', 'Contato da loja', 'E-mail ou WhatsApp para atendimento aparecem no site e nos e-mails.', '/admin/configuracoes#loja', $contact, true],
            ['company', 'Dados da empresa', 'Razão social, CNPJ (ou CPF) e endereço são obrigatórios no rodapé de lojas virtuais (Decreto 7.962/2013).', '/admin/configuracoes#loja', $company, true],
            ['payment', 'Forma de pagamento', 'Ative o Mercado Pago (Pix, cartão e boleto) ou informe sua chave Pix.', '/admin/configuracoes#pagamentos', Payments::available() !== [], true],
            ['products', 'Produtos reais publicados', $realActive > 0 ? plural($realActive, 'produto publicado', 'produtos publicados') . '.' : 'Cadastre e publique pelo menos um produto.', '/admin/produtos', $realActive > 0, true],
            ['digital_files', 'Arquivos dos produtos digitais', $digitalNoFile > 0 ? plural($digitalNoFile, 'produto digital está', 'produtos digitais estão') . ' sem arquivo para download.' : 'Todos os produtos digitais têm arquivo.', '/admin/produtos?tipo=digital', $digitalNoFile === 0, true],
            ['shipping', 'Frete revisado', $physicalActive === 0 ? 'Sem produtos físicos publicados.' : 'Confira as tabelas de frete e prazos (ou ative a retirada na loja).', '/admin/frete',
                $physicalActive === 0 || (($shippingRules > 0 || Settings::bool('pickup_enabled')) && Settings::get('shipping_reviewed_at') !== ''), true],
            ['policies', 'Políticas publicadas', 'Privacidade, trocas e devoluções e termos de uso.', '/admin/paginas', count($pages) === 3, true],
            ['images', 'Fotos dos produtos', $noImage > 0 ? plural($noImage, 'produto publicado está', 'produtos publicados estão') . ' sem foto.' : 'Todos os produtos têm foto.', '/admin/produtos', $noImage === 0, false],
            ['email', 'E-mails funcionando', 'Envie um e-mail de teste para confirmar que confirmações de pedido chegam aos clientes.', '/admin/configuracoes#email', Settings::get('mail_tested_at') !== '', false],
            ['demo', 'Produtos de demonstração removidos', 'Eles só aparecem para administradores, mas é melhor removê-los antes de vender.', '/admin', $demo === 0, false],
            ['cron', 'Tarefas automáticas', 'Expiração de pedidos, e-mails e lembretes rodam pelo agendador (cron).', '/admin/configuracoes#avancado', $tick !== null && strtotime((string) $tick) > time() - 1800, false],
            ['2fa', 'Verificação em duas etapas', 'Proteja a conta do proprietário com um aplicativo autenticador.', '/admin/conta', $owner2fa > 0, false],
        ];
        return array_map(static fn (array $i): array => [
            'key' => $i[0], 'label' => $i[1], 'help' => $i[2], 'url' => $i[3], 'done' => (bool) $i[4], 'required' => (bool) $i[5],
        ], $items);
    }

    public static function canLaunch(): bool
    {
        foreach (self::checklist() as $item) {
            if ($item['required'] && !$item['done']) {
                return false;
            }
        }
        return true;
    }
}
