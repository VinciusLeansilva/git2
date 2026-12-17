<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\App;
use Loja\Core\Csv;
use Loja\Core\DB;
use Loja\Core\HtmlSanitizer;
use Loja\Core\Mailer;
use Loja\Core\RateLimiter;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Session;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Core\View;
use Loja\Domain\Auth;

final class MarketingController extends AdminController
{
    /** Carrinho conta como abandonado depois deste tempo parado (mesmo critério do lembrete). */
    private const ABANDONED_AFTER = 'INTERVAL 1 HOUR';

    public function carts(Request $req): Response
    {
        $days = in_array($req->int('dias', 30), [7, 30, 90], true) ? $req->int('dias', 30) : 30;
        $pg = $this->paging($req, 30);
        $base = "FROM carts c
                 WHERE c.status = 'active' AND c.email IS NOT NULL
                   AND c.last_activity_at < NOW() - " . self::ABANDONED_AFTER . '
                   AND c.last_activity_at >= NOW() - INTERVAL ? DAY
                   AND EXISTS (SELECT 1 FROM cart_items ci WHERE ci.cart_id = c.id)';
        $total = (int) DB::val("SELECT COUNT(*) {$base}", [$days]);
        $carts = DB::all(
            "SELECT c.*,
                    (SELECT COALESCE(SUM(ci.quantity), 0) FROM cart_items ci WHERE ci.cart_id = c.id) AS items,
                    (SELECT COALESCE(SUM(ci.quantity * v.price_cents), 0) FROM cart_items ci JOIN product_variants v ON v.id = ci.variant_id WHERE ci.cart_id = c.id) AS value_cents,
                    (SELECT GROUP_CONCAT(p.name ORDER BY ci.added_at SEPARATOR ', ') FROM cart_items ci
                       JOIN product_variants v ON v.id = ci.variant_id JOIN products p ON p.id = v.product_id WHERE ci.cart_id = c.id) AS products
             {$base} ORDER BY c.last_activity_at DESC LIMIT ? OFFSET ?",
            [$days, $pg['per'], $pg['offset']]
        );
        $stats = DB::one(
            "SELECT COUNT(*) AS carts,
                    SUM(c.recovery_sent_at IS NOT NULL) AS reminded,
                    SUM(c.recovered_order_id IS NOT NULL) AS recovered
             FROM carts c
             WHERE c.email IS NOT NULL AND c.created_at >= NOW() - INTERVAL ? DAY
               AND (c.recovery_sent_at IS NOT NULL OR (c.status = 'active' AND c.last_activity_at < NOW() - " . self::ABANDONED_AFTER . '))',
            [$days]
        );
        $recoveredRevenue = (int) DB::val(
            "SELECT COALESCE(SUM(o.total_cents), 0) FROM carts c JOIN orders o ON o.id = c.recovered_order_id
             WHERE c.created_at >= NOW() - INTERVAL ? DAY AND o.payment_status = 'approved' AND o.status <> 'refunded'",
            [$days]
        );
        return $this->view('admin/marketing/carts', [
            'title' => 'Carrinhos abandonados',
            'active' => 'carrinhos',
            'carts' => $carts,
            'days' => $days,
            'stats' => $stats,
            'recoveredRevenue' => $recoveredRevenue,
            'enabled' => Settings::bool('abandoned_cart_enabled'),
            'coupon' => Settings::get('abandoned_cart_coupon'),
            'p' => $this->pagination($req, $total, $pg['page'], $pg['per']),
        ]);
    }

    public function newsletter(Request $req): Response
    {
        $filter = $req->query('filtro');
        $where = [$filter === 'sairam' ? 'unsubscribed_at IS NOT NULL' : 'unsubscribed_at IS NULL'];
        $params = [];
        $q = mb_substr($req->query('q'), 0, 100);
        if ($q !== '') {
            $where[] = '(email LIKE ? OR name LIKE ?)';
            $params[] = $this->like($q);
            $params[] = $this->like($q);
        }
        $w = implode(' AND ', $where);
        $pg = $this->paging($req, 50);
        $total = (int) DB::val("SELECT COUNT(*) FROM newsletter_subscribers WHERE {$w}", $params);
        $subscribers = DB::all(
            "SELECT * FROM newsletter_subscribers WHERE {$w} ORDER BY id DESC LIMIT ? OFFSET ?",
            [...$params, $pg['per'], $pg['offset']]
        );
        $counts = DB::one(
            'SELECT SUM(unsubscribed_at IS NULL) AS active, SUM(unsubscribed_at IS NOT NULL) AS gone,
                    SUM(unsubscribed_at IS NULL AND created_at >= NOW() - INTERVAL 30 DAY) AS last30
             FROM newsletter_subscribers'
        );
        $sources = DB::all(
            'SELECT COALESCE(source, "site") AS source, COUNT(*) AS n FROM newsletter_subscribers WHERE unsubscribed_at IS NULL GROUP BY source ORDER BY n DESC LIMIT 8'
        );
        $campaigns = DB::all(
            "SELECT subject, MIN(created_at) AS created_at, COUNT(*) AS total, SUM(status = 'sent') AS sent,
                    SUM(status = 'failed') AS failed, SUM(status = 'queued') AS queued
             FROM email_queue WHERE kind = 'campaign'
             GROUP BY subject, DATE(created_at) ORDER BY MIN(id) DESC LIMIT 10"
        );
        $batch = max(1, Settings::int('mail_batch_size', 40));
        return $this->view('admin/marketing/newsletter', [
            'title' => 'Newsletter',
            'active' => 'newsletter',
            'subscribers' => $subscribers,
            'counts' => $counts,
            'sources' => $sources,
            'campaigns' => $campaigns,
            'filter' => $filter,
            'q' => $q,
            'perHour' => $batch * 12,
            'p' => $this->pagination($req, $total, $pg['page'], $pg['per']),
        ]);
    }

    public function exportNewsletter(Request $req): Response
    {
        $this->audit('newsletter_export', 'newsletter');
        $rows = (static function (): \Generator {
            $stmt = DB::run('SELECT * FROM newsletter_subscribers WHERE unsubscribed_at IS NULL ORDER BY id');
            while ($s = $stmt->fetch()) {
                yield [$s['email'], $s['name'], $s['source'], dt($s['consent_at']), $s['consent_ip']];
            }
        })();
        return Csv::response('newsletter-' . date('Y-m-d') . '.csv', ['email', 'nome', 'origem', 'consentimento_em', 'ip_consentimento'], $rows);
    }

    public function sendCampaign(Request $req): Response
    {
        $back = '/admin/newsletter#campanha';
        $errors = [];
        $subject = trim(mb_substr($req->str('subject'), 0, 150));
        $preheader = trim(mb_substr($req->str('preheader'), 0, 150));
        $body = HtmlSanitizer::clean($req->str('body'));
        $ctaLabel = trim(mb_substr($req->str('cta_label'), 0, 60));
        $ctaUrl = trim($req->str('cta_url'));
        if (mb_strlen($subject) < 3) {
            $errors['subject'] = 'Escreva o assunto do e-mail.';
        }
        if (mb_strlen(Str::plain($body)) < 10) {
            $errors['body'] = 'Escreva o conteúdo do e-mail (pelo menos uma frase).';
        }
        if (strlen($body) > 100000) {
            $errors['body'] = 'O conteúdo está grande demais.';
        }
        if ($ctaUrl !== '') {
            if (str_starts_with($ctaUrl, '/') && !str_starts_with($ctaUrl, '//')) {
                $ctaUrl = App::url($ctaUrl);
            } elseif (!preg_match('#^https://[^\s/$.?\#].[^\s]*$#i', $ctaUrl)) {
                $errors['cta_url'] = 'Use um endereço da loja (ex.: /produtos) ou um link https://.';
            }
            if ($ctaLabel === '') {
                $ctaLabel = 'Ver na loja';
            }
        }
        if ($errors) {
            return $this->withErrors($req, $errors, $back);
        }
        $data = ['preheader' => $preheader, 'bodyHtml' => $body, 'ctaUrl' => $ctaUrl, 'ctaLabel' => $ctaLabel];

        if ($req->str('action') === 'test') {
            $me = Auth::user();
            if (!RateLimiter::hit('campaign-test:' . Auth::id(), 10, 3600)) {
                return $this->withErrors($req, ['form' => 'Muitos testes seguidos. Aguarde alguns minutos.'], $back);
            }
            $id = Mailer::template('campaign', $data + ['unsubscribeUrl' => App::url('/newsletter')], (string) $me['email'], (string) $me['name'], '[TESTE] ' . $subject, 'campaign_test');
            Mailer::processQueue(5);
            $row = DB::one('SELECT status, last_error FROM email_queue WHERE id = ?', [$id]);
            Session::flashInput($req->post);
            if ($row && $row['status'] === 'sent') {
                return $this->ok('Teste enviado para ' . $me['email'] . '. Confira a caixa de entrada (e o spam).', $back);
            }
            $this->flash('warning', 'O teste entrou na fila, mas ainda não foi enviado' . ($row && $row['last_error'] ? ': ' . $row['last_error'] : '.') . ' Verifique as configurações de e-mail.');
            return $this->redirect($back);
        }

        if (!$req->bool('confirm')) {
            return $this->withErrors($req, ['confirm' => 'Confirme o envio para a lista.'], $back);
        }
        $recent = (int) DB::val("SELECT COUNT(*) FROM email_queue WHERE kind = 'campaign' AND subject = ? AND created_at >= NOW() - INTERVAL 1 HOUR", [$subject]);
        if ($recent > 0) {
            return $this->withErrors($req, ['subject' => 'Uma campanha com este assunto foi enviada há menos de 1 hora. Altere o assunto se quiser enviar de novo.'], $back);
        }
        if (!RateLimiter::hit('campaign-send', 6, 86400)) {
            return $this->withErrors($req, ['form' => 'Limite de campanhas por dia atingido.'], $back);
        }
        @set_time_limit(600);
        $queued = 0;
        $stmt = DB::run('SELECT email, name, unsubscribe_token FROM newsletter_subscribers WHERE unsubscribed_at IS NULL ORDER BY id');
        $batch = [];
        while ($s = $stmt->fetch()) {
            $batch[] = $s;
        }
        foreach (array_chunk($batch, 200) as $chunk) {
            DB::tx(static function () use ($chunk, $data, $subject, &$queued): void {
                foreach ($chunk as $s) {
                    $html = View::render('emails/campaign', $data + [
                        'subject' => $subject,
                        'unsubscribeUrl' => App::url('/newsletter/sair/' . $s['unsubscribe_token']),
                    ]);
                    if (Mailer::queue((string) $s['email'], $s['name'] !== null ? (string) $s['name'] : null, $subject, $html, 'campaign') > 0) {
                        $queued++;
                    }
                }
            });
        }
        $this->audit('campaign_send', 'newsletter', null, ['subject' => $subject, 'recipients' => $queued]);
        if ($queued === 0) {
            return $this->withErrors($req, ['form' => 'Não há inscritos ativos na newsletter.'], $back);
        }
        $perHour = max(1, Settings::int('mail_batch_size', 40)) * 12;
        $hours = (int) ceil($queued / $perHour);
        return $this->ok(
            'Campanha na fila para ' . plural($queued, 'inscrito', 'inscritos') . '. O envio é gradual (cerca de ' . $perHour . ' por hora'
            . ($hours > 1 ? ', previsão de ' . $hours . ' horas' : '') . ') para proteger a reputação do seu domínio.',
            '/admin/newsletter'
        );
    }
}
