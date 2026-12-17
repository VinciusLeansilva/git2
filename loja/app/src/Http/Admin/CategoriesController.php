<?php

declare(strict_types=1);

namespace Loja\Http\Admin;

use Loja\Core\DB;
use Loja\Core\Image;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Str;
use Loja\Core\ValidationException;
use Loja\Domain\Catalog;
use Loja\Domain\ProductAdmin;

final class CategoriesController extends AdminController
{
    public function index(Request $req): Response
    {
        $rows = DB::all(
            'SELECT c.*, (SELECT COUNT(*) FROM product_categories pc JOIN products p ON p.id = pc.product_id WHERE pc.category_id = c.id AND p.status = \'active\') AS products
             FROM categories c ORDER BY c.position, c.name'
        );
        $children = [];
        foreach ($rows as $r) {
            $children[(int) ($r['parent_id'] ?? 0)][] = $r;
        }
        $tree = [];
        $walk = static function (int $parent, int $depth) use (&$walk, &$tree, $children): void {
            foreach ($children[$parent] ?? [] as $c) {
                $c['depth'] = $depth;
                $tree[] = $c;
                if ($depth < 5) {
                    $walk((int) $c['id'], $depth + 1);
                }
            }
        };
        $walk(0, 0);
        $editId = (int) $req->query('editar');
        $edit = $editId ? DB::one('SELECT * FROM categories WHERE id = ?', [$editId]) : null;
        return $this->view('admin/categories', [
            'title' => 'Categorias',
            'active' => 'categorias',
            'tree' => $tree,
            'edit' => $edit,
            'blocked' => $edit ? Catalog::descendantIds((int) $edit['id']) : [],
        ]);
    }

    public function save(Request $req): Response
    {
        $id = $req->int('id');
        $current = $id ? DB::one('SELECT * FROM categories WHERE id = ?', [$id]) : null;
        if ($id && !$current) {
            $this->notFound();
        }
        $back = '/admin/categorias' . ($id ? '?editar=' . $id : '');
        $name = mb_substr($req->str('name'), 0, 120);
        if (mb_strlen($name) < 2) {
            return $this->withErrors($req, ['name' => 'Informe o nome da categoria.'], $back);
        }
        $parent = $req->int('parent_id') ?: null;
        if ($parent !== null) {
            $exists = DB::val('SELECT id FROM categories WHERE id = ?', [$parent]);
            if ($exists === null || ($id && in_array($parent, Catalog::descendantIds($id), true))) {
                return $this->withErrors($req, ['parent_id' => 'Escolha outra categoria-mãe (não pode ser ela mesma nem uma subcategoria dela).'], $back);
            }
        }
        $slug = ProductAdmin::uniqueSlug('categories', Str::slug($req->str('slug') !== '' ? $req->str('slug') : $name, 140), $id ?: null);
        $data = [
            'name' => $name,
            'slug' => $slug,
            'parent_id' => $parent,
            'description' => mb_substr($req->str('description'), 0, 2000) ?: null,
            'position' => max(0, min(9999, $req->int('position'))),
            'active' => $req->bool('active') ? 1 : 0,
            'seo_title' => mb_substr($req->str('seo_title'), 0, 200) ?: null,
            'seo_description' => mb_substr($req->str('seo_description'), 0, 320) ?: null,
        ];
        $up = $req->files['image'] ?? null;
        if (is_array($up) && ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $data['image'] = Image::storeUpload($up, 'categories')['file'];
            } catch (ValidationException $e) {
                return $this->withErrors($req, ['image' => $e->getMessage()], $back);
            }
        } elseif ($req->bool('remove_image')) {
            $data['image'] = null;
        }
        if ($current && array_key_exists('image', $data) && $current['image']) {
            Image::delete((string) $current['image']);
        }
        if ($id) {
            DB::update('categories', $data, 'id = ?', [$id]);
        } else {
            $id = DB::insert('categories', $data);
        }
        Catalog::resetCache();
        $this->audit($current ? 'category_update' : 'category_create', 'category', $id, ['name' => $name]);
        return $this->ok($current ? 'Categoria atualizada.' : 'Categoria criada.', '/admin/categorias');
    }

    public function destroy(Request $req): Response
    {
        $id = (int) $req->param('id');
        $c = DB::one('SELECT * FROM categories WHERE id = ?', [$id]);
        if (!$c) {
            $this->notFound();
        }
        DB::tx(static function () use ($id, $c): void {
            DB::exec('UPDATE categories SET parent_id = ? WHERE parent_id = ?', [$c['parent_id'], $id]);
            DB::exec('DELETE FROM categories WHERE id = ?', [$id]);
        });
        if ($c['image']) {
            Image::delete((string) $c['image']);
        }
        Catalog::resetCache();
        $this->audit('category_delete', 'category', $id, ['name' => $c['name']]);
        return $this->ok('Categoria excluída. Os produtos continuam cadastrados; as subcategorias subiram um nível.', '/admin/categorias');
    }
}
