<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\Controller;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\ValidationException;
use Loja\Domain\Audit;
use Loja\Domain\Auth;

/** Base dos controladores do painel. */
abstract class AdminController extends Controller
{
    /** Nome exibido no histórico dos pedidos. */
    protected function actor(): string
    {
        $u = Auth::user();
        return $u ? (string) $u['name'] : 'Painel';
    }

    /** @param array<string,mixed> $data */
    protected function audit(string $action, string $entity, string|int|null $id = null, array $data = []): void
    {
        Audit::log($action, $entity, $id !== null ? (string) $id : null, $data);
    }

    /** @return array{page:int,per:int,offset:int} */
    protected function paging(Request $req, int $per = 30): array
    {
        $page = max(1, min(10000, $req->int('pagina', 1)));
        return ['page' => $page, 'per' => $per, 'offset' => ($page - 1) * $per];
    }

    /** @return array{total:int,page:int,pages:int,query:array<string,mixed>,path:string} */
    protected function pagination(Request $req, int $total, int $page, int $per): array
    {
        return [
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / max(1, $per))),
            'query' => array_filter($req->query, static fn ($v): bool => is_scalar($v) && $v !== ''),
            'path' => $req->path,
        ];
    }

    /** Escapa curingas do LIKE. */
    protected function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }

    /** Redireciona de volta com os erros de uma ValidationException. */
    protected function fail(Request $req, ValidationException $e, string $to): Response
    {
        return $this->withErrors($req, $e->errors ?: ['form' => $e->getMessage()], $to);
    }

    protected function ok(string $message, string $to): Response
    {
        $this->flash('success', $message);
        return $this->redirect($to);
    }
}
