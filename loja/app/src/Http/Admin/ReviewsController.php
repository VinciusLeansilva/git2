<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\DB;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Domain\Reviews;

final class ReviewsController extends AdminController
{
    public const TABS = [
        'pending' => 'Aguardando moderação',
        'approved' => 'Publicadas',
        'rejected' => 'Recusadas',
        '' => 'Todas',
    ];

    public function index(Request $req): Response
    {
        $raw = $req->query('status', 'pending');
        $status = $raw === 'todas' ? '' : (array_key_exists($raw, self::TABS) ? $raw : 'pending');
        $where = ['1=1'];
        $params = [];
        if ($status !== '') {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        $rating = $req->int('nota');
        if ($rating >= 1 && $rating <= 5) {
            $where[] = 'r.rating = ?';
            $params[] = $rating;
        }
        $w = implode(' AND ', $where);
        $pg = $this->paging($req, 20);
        $total = (int) DB::val("SELECT COUNT(*) FROM reviews r WHERE {$w}", $params);
        $reviews = DB::all(
            "SELECT r.*, p.name AS product_name, p.slug AS product_slug, o.number AS order_number
             FROM reviews r
             JOIN products p ON p.id = r.product_id
             LEFT JOIN orders o ON o.id = r.order_id
             WHERE {$w} ORDER BY r.created_at DESC, r.id DESC LIMIT ? OFFSET ?",
            [...$params, $pg['per'], $pg['offset']]
        );
        $counts = ['' => 0];
        foreach (DB::all('SELECT status, COUNT(*) AS n FROM reviews GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
            $counts[''] += (int) $row['n'];
        }
        $summary = DB::one("SELECT COUNT(*) AS n, COALESCE(AVG(rating), 0) AS avg FROM reviews WHERE status = 'approved'");
        return $this->view('admin/reviews', [
            'title' => 'Avaliações',
            'active' => 'avaliacoes',
            'reviews' => $reviews,
            'status' => $status,
            'rating' => $rating,
            'counts' => $counts,
            'summary' => $summary,
            'p' => $this->pagination($req, $total, $pg['page'], $pg['per']),
        ]);
    }

    public function moderate(Request $req): Response
    {
        $id = (int) $req->param('id');
        $review = DB::one('SELECT * FROM reviews WHERE id = ?', [$id]);
        if (!$review) {
            $this->notFound();
        }
        $status = $req->str('status');
        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $status = (string) $review['status'];
        }
        $reply = array_key_exists('reply', $req->post) ? mb_substr($req->str('reply'), 0, 2000) : (string) ($review['reply'] ?? '');
        Reviews::setStatus($id, $status, $reply);
        $this->audit('review_' . $status, 'review', $id, ['reply' => $reply !== '']);
        $messages = ['approved' => 'Avaliação publicada.', 'rejected' => 'Avaliação recusada.', 'pending' => 'Avaliação salva.'];
        $back = $req->str('back');
        return $this->ok($messages[$status], str_starts_with($back, '/admin/avaliacoes') ? $back : '/admin/avaliacoes');
    }
}
