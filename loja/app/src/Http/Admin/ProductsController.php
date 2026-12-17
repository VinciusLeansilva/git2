<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\Csv;
use Loja\Core\DB;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Session;
use Loja\Core\ValidationException;
use Loja\Domain\Auth;
use Loja\Domain\Catalog;
use Loja\Domain\Downloads;
use Loja\Domain\ProductAdmin;

final class ProductsController extends AdminController
{
    public function index(Request $req): Response
    {
        $where = ['1=1'];
        $params = [];
        $q = mb_substr($req->query('q'), 0, 100);
        if ($q !== '') {
            $where[] = '(p.name LIKE ? OR p.slug LIKE ? OR p.tags LIKE ? OR EXISTS (SELECT 1 FROM product_variants sv WHERE sv.product_id = p.id AND (sv.sku LIKE ? OR sv.gtin = ?)))';
            array_push($params, $this->like($q), $this->like($q), $this->like($q), $this->like($q), $q);
        }
        $status = $req->query('status');
        if (isset(ProductAdmin::STATUS[$status])) {
            $where[] = 'p.status = ?';
            $params[] = $status;
        } elseif ($status !== 'todos') {
            $where[] = "p.status <> 'archived'";
        }
        if (in_array($req->query('tipo'), ['physical', 'digital'], true)) {
            $where[] = 'p.type = ?';
            $params[] = $req->query('tipo');
        }
        $cat = (int) $req->query('categoria');
        if ($cat > 0) {
            $ids = Catalog::descendantIds($cat) ?: [$cat];
            $where[] = 'EXISTS (SELECT 1 FROM product_categories pc WHERE pc.product_id = p.id AND pc.category_id IN (' . DB::in($ids) . '))';
            array_push($params, ...$ids);
        }
        $stock = $req->query('estoque');
        if ($stock === 'baixo') {
            $where[] = 'EXISTS (SELECT 1 FROM product_variants lv WHERE lv.product_id = p.id AND lv.active = 1 AND lv.track_stock = 1 AND lv.stock <= lv.low_stock_threshold)';
        } elseif ($stock === 'esgotado') {
            $where[] = 'p.in_stock = 0';
        }
        $order = match ($req->query('ordem')) {
            'nome' => 'p.name ASC',
            'vendas' => 'p.sales_count DESC, p.id DESC',
            'estoque' => 'p.stock_total ASC, p.id DESC',
            'preco' => 'p.price_min_cents ASC',
            default => 'p.id DESC',
        };
        $pg = $this->paging($req, 30);
        $sqlWhere = implode(' AND ', $where);
        $total = (int) DB::val('SELECT COUNT(*) FROM products p WHERE ' . $sqlWhere, $params);
        $products = DB::all(
            'SELECT p.*, (SELECT pi.file FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.position, pi.id LIMIT 1) AS image,
                    (SELECT COUNT(*) FROM product_files pf WHERE pf.product_id = p.id) AS files_count
             FROM products p WHERE ' . $sqlWhere . ' ORDER BY ' . $order . ' LIMIT ' . $pg['per'] . ' OFFSET ' . $pg['offset'],
            $params
        );
        $variants = [];
        if ($products) {
            $ids = array_map(static fn (array $p): int => (int) $p['id'], $products);
            foreach (DB::all('SELECT id, product_id, title, sku, stock, track_stock, low_stock_threshold FROM product_variants WHERE active = 1 AND product_id IN (' . DB::in($ids) . ') ORDER BY position, id', $ids) as $v) {
                $variants[(int) $v['product_id']][] = $v;
            }
        }
        return $this->view('admin/products/index', [
            'title' => 'Produtos',
            'active' => 'produtos',
            'products' => $products,
            'variants' => $variants,
            'filters' => $req->query,
            'categories' => $this->categoryOptions(),
            'pagination' => $this->pagination($req, $total, $pg['page'], $pg['per']),
        ]);
    }

    public function create(Request $req): Response
    {
        return $this->form(null);
    }

    public function edit(Request $req): Response
    {
        $p = DB::one('SELECT * FROM products WHERE id = ?', [(int) $req->param('id')]);
        if (!$p) {
            $this->notFound();
        }
        return $this->form($p);
    }

    /** @param array<string,mixed>|null $p */
    private function form(?array $p): Response
    {
        $id = $p ? (int) $p['id'] : 0;
        $variants = $p
            ? array_map([ProductAdmin::class, 'variantToInput'], DB::all('SELECT * FROM product_variants WHERE product_id = ? AND active = 1 ORDER BY position, id', [$id]))
            : [['id' => 0, 'title' => 'Padrão', 'track_stock' => '1', 'active' => '1', 'stock' => '0', 'stock_orig' => '0', 'low_stock_threshold' => '3']];
        return $this->view('admin/products/form', [
            'title' => $p ? $p['name'] : 'Novo produto',
            'active' => 'produtos',
            'p' => $p,
            'variants' => $variants,
            'images' => $p ? DB::all('SELECT * FROM product_images WHERE product_id = ? ORDER BY position, id', [$id]) : [],
            'files' => $p ? DB::all('SELECT * FROM product_files WHERE product_id = ? ORDER BY id', [$id]) : [],
            'categoryTree' => $this->categoryOptions(),
            'selectedCategories' => $p ? array_map('intval', DB::col('SELECT category_id FROM product_categories WHERE product_id = ?', [$id])) : [],
            'related' => $p ? array_map('intval', DB::col("SELECT related_id FROM product_relations WHERE product_id = ? AND kind = 'related' ORDER BY position", [$id])) : [],
            'crossSell' => $p ? array_map('intval', DB::col("SELECT related_id FROM product_relations WHERE product_id = ? AND kind = 'cross_sell' ORDER BY position", [$id])) : [],
            'allProducts' => DB::all("SELECT id, name FROM products WHERE status <> 'archived' AND id <> ? ORDER BY name LIMIT 2000", [$id]),
            'soldCount' => $p ? (int) DB::val('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$id]) : 0,
            'canEdit' => Auth::can('manager'),
        ]);
    }

    public function store(Request $req): Response
    {
        try {
            $id = ProductAdmin::save($req->post);
        } catch (ValidationException $e) {
            return $this->fail($req, $e, '/admin/produtos/novo');
        }
        $this->audit('product_create', 'product', $id, ['name' => $req->str('name')]);
        $msg = 'Produto criado.' . $this->handleUploads($req, $id);
        return $this->ok($msg, '/admin/produtos/' . $id);
    }

    public function update(Request $req): Response
    {
        $id = (int) $req->param('id');
        if (!DB::val('SELECT id FROM products WHERE id = ?', [$id])) {
            $this->notFound();
        }
        try {
            ProductAdmin::save($req->post, $id);
        } catch (ValidationException $e) {
            return $this->fail($req, $e, '/admin/produtos/' . $id);
        }
        $this->audit('product_update', 'product', $id);
        $msg = 'Alterações salvas.' . $this->handleUploads($req, $id);
        return $this->ok($msg, '/admin/produtos/' . $id);
    }

    /** Fotos e arquivos enviados junto com o formulário do produto. */
    private function handleUploads(Request $req, int $id): string
    {
        $msg = '';
        $images = $this->uploads($req, 'images');
        if ($images) {
            $name = (string) DB::val('SELECT name FROM products WHERE id = ?', [$id]);
            $r = ProductAdmin::addImages($id, $images, $name);
            if ($r['added'] > 0) {
                $msg .= ' ' . plural($r['added'], 'foto adicionada', 'fotos adicionadas') . '.';
            }
            if ($r['errors']) {
                $msg .= "\nFotos não aceitas: " . implode(' ', $r['errors']);
            }
        }
        foreach ($this->uploads($req, 'digital_files') as $up) {
            try {
                Downloads::storeUpload($id, $up);
                $msg .= ' Arquivo "' . basename((string) ($up['name'] ?? '')) . '" enviado.';
            } catch (ValidationException $e) {
                $msg .= "\n" . basename((string) ($up['name'] ?? 'arquivo')) . ': ' . $e->getMessage();
            }
        }
        return $msg;
    }

    /** @return list<array<string,mixed>> arquivos enviados num campo múltiplo */
    private function uploads(Request $req, string $field): array
    {
        $f = $req->files[$field] ?? null;
        if (!is_array($f) || !isset($f['name'])) {
            return [];
        }
        if (!is_array($f['name'])) {
            return ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? [] : [$f];
        }
        $out = [];
        foreach (array_keys($f['name']) as $i) {
            if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = ['name' => $f['name'][$i], 'type' => $f['type'][$i] ?? '', 'tmp_name' => $f['tmp_name'][$i] ?? '', 'error' => $f['error'][$i], 'size' => $f['size'][$i] ?? 0];
        }
        return array_slice($out, 0, 20);
    }

    public function duplicate(Request $req): Response
    {
        try {
            $newId = ProductAdmin::duplicate((int) $req->param('id'));
        } catch (ValidationException) {
            $this->notFound();
        }
        $this->audit('product_duplicate', 'product', $newId, ['from' => (int) $req->param('id')]);
        return $this->ok('Cópia criada como rascunho. Revise os dados, o estoque e os SKUs antes de publicar.', '/admin/produtos/' . $newId);
    }

    public function destroy(Request $req): Response
    {
        $id = (int) $req->param('id');
        $name = DB::val('SELECT name FROM products WHERE id = ?', [$id]);
        if ($name === null) {
            $this->notFound();
        }
        $result = ProductAdmin::delete($id);
        $this->audit('product_' . $result, 'product', $id, ['name' => $name]);
        return $this->ok($result === 'archived' ? 'O produto já teve vendas, então foi arquivado (sai da loja, mas o histórico dos pedidos fica preservado).' : 'Produto excluído.', '/admin/produtos');
    }

    public function uploadImages(Request $req): Response
    {
        $id = (int) $req->param('id');
        $name = DB::val('SELECT name FROM products WHERE id = ?', [$id]);
        if ($name === null) {
            $this->notFound();
        }
        $r = ProductAdmin::addImages($id, $this->uploads($req, 'images'), (string) $name);
        if ($req->wantsJson()) {
            return $this->json(['ok' => $r['added'] > 0, 'added' => $r['added'], 'errors' => $r['errors']]);
        }
        $this->flash($r['errors'] ? 'error' : 'success', $r['added'] > 0 ? plural($r['added'], 'foto adicionada', 'fotos adicionadas') . '.' . ($r['errors'] ? "\n" . implode("\n", $r['errors']) : '') : ($r['errors'] ? implode("\n", $r['errors']) : 'Nenhuma foto enviada.'));
        return $this->redirect('/admin/produtos/' . $id . '#fotos');
    }

    public function deleteImage(Request $req): Response
    {
        $id = (int) $req->param('id');
        $ok = ProductAdmin::deleteImage($id, (int) $req->param('img'));
        if ($req->wantsJson()) {
            return $this->json(['ok' => $ok]);
        }
        $this->flash($ok ? 'success' : 'error', $ok ? 'Foto removida.' : 'Foto não encontrada.');
        return $this->redirect('/admin/produtos/' . $id . '#fotos');
    }

    public function reorderImages(Request $req): Response
    {
        $id = (int) $req->param('id');
        $ids = $req->arr('ids') ?: (array) ($req->json()['ids'] ?? []);
        ProductAdmin::reorderImages($id, array_slice($ids, 0, 50));
        if ($req->wantsJson()) {
            return $this->json(['ok' => true]);
        }
        return $this->redirect('/admin/produtos/' . $id . '#fotos');
    }

    public function uploadFile(Request $req): Response
    {
        $id = (int) $req->param('id');
        if (DB::val('SELECT id FROM products WHERE id = ?', [$id]) === null) {
            $this->notFound();
        }
        $files = $this->uploads($req, 'digital_files') ?: $this->uploads($req, 'file');
        $messages = [];
        foreach ($files as $up) {
            try {
                Downloads::storeUpload($id, $up);
                $messages[] = 'Arquivo "' . basename((string) $up['name']) . '" enviado.';
            } catch (ValidationException $e) {
                $messages[] = basename((string) ($up['name'] ?? 'arquivo')) . ': ' . $e->getMessage();
            }
        }
        $this->flash('success', $messages ? implode("\n", $messages) : 'Nenhum arquivo enviado.');
        return $this->redirect('/admin/produtos/' . $id . '#arquivos');
    }

    public function deleteFile(Request $req): Response
    {
        $id = (int) $req->param('id');
        $fileId = (int) $req->param('file');
        $owned = DB::val('SELECT id FROM product_files WHERE id = ? AND product_id = ?', [$fileId, $id]);
        if ($owned !== null) {
            Downloads::deleteFile($fileId);
            $this->audit('product_file_delete', 'product', $id, ['file' => $fileId]);
        }
        if ($req->wantsJson()) {
            return $this->json(['ok' => $owned !== null]);
        }
        $this->flash($owned !== null ? 'success' : 'error', $owned !== null ? 'Arquivo removido.' : 'Arquivo não encontrado.');
        return $this->redirect('/admin/produtos/' . $id . '#arquivos');
    }

    public function quickStock(Request $req): Response
    {
        $data = $req->json() ?: $req->post;
        $variantId = (int) ($data['variant_id'] ?? 0);
        $stock = $data['stock'] ?? null;
        if ($variantId <= 0 || !is_numeric($stock)) {
            return $this->json(['ok' => false, 'error' => 'Informe um número.'], 422);
        }
        $seen = isset($data['seen']) && is_numeric($data['seen']) ? (int) $data['seen'] : null;
        try {
            $new = ProductAdmin::quickStock($variantId, (int) $stock, $seen);
        } catch (ValidationException $e) {
            return $this->json(['ok' => false, 'error' => $e->getMessage()], 404);
        }
        $this->audit('stock_adjust', 'variant', $variantId, ['stock' => $new]);
        return $this->json(['ok' => true, 'stock' => $new]);
    }

    public function importForm(Request $req): Response
    {
        return $this->view('admin/products/import', [
            'title' => 'Importar produtos',
            'active' => 'produtos',
            'report' => Session::getFlash('import_report'),
            'columns' => ProductAdmin::CSV_COLUMNS,
        ]);
    }

    public function import(Request $req): Response
    {
        $up = $req->files['file'] ?? null;
        if (!is_array($up) || ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $up['tmp_name'])) {
            $this->flash('error', 'Selecione a planilha (.csv) para importar.');
            return $this->redirect('/admin/produtos/importar');
        }
        if ((int) $up['size'] > 5 * 1024 * 1024) {
            $this->flash('error', 'Planilha muito grande (máximo 5 MB).');
            return $this->redirect('/admin/produtos/importar');
        }
        try {
            $rows = Csv::read((string) $up['tmp_name'], 5000);
        } catch (ValidationException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect('/admin/produtos/importar');
        }
        if (!$rows || !array_key_exists('nome', $rows[0]) && !array_key_exists('slug', $rows[0])) {
            $this->flash('error', 'Não encontramos as colunas "slug" e "nome". Use o modelo de planilha.');
            return $this->redirect('/admin/produtos/importar');
        }
        $report = ProductAdmin::import($rows);
        $this->audit('products_import', 'product', null, ['created' => $report['created'], 'updated' => $report['updated'], 'errors' => count($report['errors'])]);
        Session::flash('import_report', $report);
        $this->flash($report['errors'] ? 'warning' : 'success', 'Importação concluída: ' . $report['created'] . ' criados, ' . $report['updated'] . ' atualizados' . ($report['errors'] ? ', ' . count($report['errors']) . ' com erro.' : '.'));
        return $this->redirect('/admin/produtos/importar');
    }

    public function export(Request $req): Response
    {
        $this->audit('products_export', 'product');
        return Csv::response('produtos-' . date('Y-m-d') . '.csv', ProductAdmin::CSV_COLUMNS, ProductAdmin::exportRows());
    }

    public function template(Request $req): Response
    {
        return Csv::response('modelo-produtos.csv', ProductAdmin::CSV_COLUMNS, ProductAdmin::templateRows());
    }

    /** @return list<array{id:int,name:string,depth:int}> categorias em ordem de árvore */
    private function categoryOptions(): array
    {
        $rows = DB::all('SELECT id, parent_id, name FROM categories ORDER BY position, name');
        $children = [];
        foreach ($rows as $r) {
            $children[(int) ($r['parent_id'] ?? 0)][] = $r;
        }
        $out = [];
        $walk = static function (int $parent, int $depth) use (&$walk, &$out, $children): void {
            foreach ($children[$parent] ?? [] as $c) {
                $out[] = ['id' => (int) $c['id'], 'name' => (string) $c['name'], 'depth' => $depth];
                if ($depth < 5) {
                    $walk((int) $c['id'], $depth + 1);
                }
            }
        };
        $walk(0, 0);
        return $out;
    }
}
