<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\App;
use Loja\Core\DB;
use Loja\Core\HtmlSanitizer;
use Loja\Core\Mailer;
use Loja\Core\RateLimiter;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Str;
use Loja\Core\Validator;
use Loja\Domain\Analytics;
use Loja\Domain\Coupons;
use Loja\Domain\Newsletter;

final class PageController extends StoreController
{
    public function page(Request $req): Response
    {
        $page = DB::one('SELECT * FROM pages WHERE slug = ? AND active = 1', [$req->param('slug')]);
        if (!$page) {
            $this->notFound();
        }
        Analytics::track('page_view');
        return $this->view('store/page', ['page' => $page, 'html' => self::render((string) $page['content_html'])]);
    }

    /** Substitui os campos {{...}} das páginas institucionais pelos dados da loja (escapados). */
    public static function render(string $html): string
    {
        $phone = setting('whatsapp_number') ?: setting('store_phone');
        $map = [
            '{{loja}}' => store_name(),
            '{{razao_social}}' => setting('company_name') ?: store_name(),
            '{{cnpj}}' => setting('cnpj') ?: '—',
            '{{endereco}}' => setting('address') ?: '—',
            '{{email}}' => setting('store_email') ?: '—',
            '{{whatsapp}}' => $phone !== '' ? Str::formatPhone($phone) : '—',
            '{{horario}}' => setting('business_hours'),
            '{{prazo_troca}}' => (string) max(7, (int) setting('return_days')),
        ];
        $html = HtmlSanitizer::clean($html);
        return strtr($html, array_map(static fn (string $v): string => e($v), $map));
    }

    public function contact(Request $req): Response
    {
        Analytics::track('page_view');
        return $this->view('store/contact');
    }

    public function newsletter(Request $req): Response
    {
        $email = mb_strtolower(trim($req->str('email')));
        $ok = static fn (string $msg) => $req->wantsJson() ? Response::json(['ok' => true, 'message' => $msg]) : null;

        if ($req->str('website') !== '') {
            return $ok('Inscrição confirmada!') ?? $this->back($req);
        }
        if (!Validator::email($email)) {
            return $this->fail($req, 'Informe um e-mail válido.');
        }
        if (!RateLimiter::hit('newsletter:' . $req->ip(), 6, 600)) {
            return $this->fail($req, 'Muitas tentativas. Tente em alguns minutos.');
        }
        $source = preg_replace('/[^a-z0-9_-]/', '', mb_strtolower($req->str('source', 'site'))) ?: 'site';
        $r = Newsletter::subscribe($email, null, $source, $req->ip());
        $msg = $r['new']
            ? ($r['coupon'] ? 'Inscrição confirmada! Enviamos seu cupom de boas-vindas por e-mail.' : 'Inscrição confirmada! Você vai receber nossas novidades.')
            : 'Você já está na nossa lista. 💙';

        if ($r['new']) {
            $token = (string) DB::val('SELECT unsubscribe_token FROM newsletter_subscribers WHERE email = ?', [$email]);
            $c = $r['coupon'] ? Coupons::find($r['coupon']) : null;
            Mailer::template('newsletter_welcome', [
                'coupon' => $r['coupon'],
                'couponText' => $c ? Coupons::describe($c) : '',
                'unsubscribeUrl' => App::url('/newsletter/sair/' . $token),
            ], $email, null, $r['coupon'] ? 'Seu cupom de boas-vindas 🎁' : 'Inscrição confirmada — ' . store_name(), 'newsletter_welcome');
        }
        if ($req->wantsJson()) {
            return $this->json(['ok' => true, 'message' => $msg]);
        }
        $this->flash('success', $msg);
        return $this->back($req);
    }

    public function unsubscribe(Request $req): Response
    {
        $ok = Newsletter::unsubscribe($req->param('token'));
        return $ok
            ? $this->message('Inscrição cancelada', 'Você não receberá mais nossos e-mails de novidades. Os e-mails sobre seus pedidos continuam normalmente.')
            : $this->message('Link inválido', 'Não encontramos esta inscrição.', 404);
    }

    /** Registra a escolha do banner de cookies (LGPD). */
    public function cookieConsent(Request $req): Response
    {
        $choice = $req->str('choice') === 'all' ? 'all' : 'essential';
        return $this->json(['ok' => true, 'consent' => $choice])
            ->cookie('loja_consent', $choice, ['expires' => time() + 180 * 86400, 'httponly' => false]);
    }

    private function fail(Request $req, string $message): Response
    {
        if ($req->wantsJson()) {
            return $this->json(['ok' => false, 'error' => $message], 422);
        }
        $this->flash('error', $message);
        return $this->back($req);
    }
}
