<?php

declare(strict_types=1);

use Loja\Core\Router;
use Loja\Http\Admin;
use Loja\Http\Store;

return static function (Router $r): void {
    // ---------- Vitrine ----------
    $r->get('/', [Store\HomeController::class, 'index']);
    $r->get('/produtos', [Store\CatalogController::class, 'all']);
    $r->get('/ofertas', [Store\CatalogController::class, 'sale']);
    $r->get('/categoria/{slug}', [Store\CatalogController::class, 'category']);
    $r->get('/busca', [Store\CatalogController::class, 'search']);
    $r->get('/produto/{slug}', [Store\ProductController::class, 'show']);

    $r->get('/carrinho', [Store\CartController::class, 'show'], ['private' => true]);
    $r->post('/carrinho/adicionar', [Store\CartController::class, 'add'], ['private' => true]);
    $r->post('/carrinho/atualizar', [Store\CartController::class, 'update'], ['private' => true]);
    $r->post('/carrinho/remover', [Store\CartController::class, 'remove'], ['private' => true]);
    $r->post('/carrinho/cupom', [Store\CartController::class, 'coupon'], ['private' => true]);
    $r->post('/carrinho/cupom/remover', [Store\CartController::class, 'removeCoupon'], ['private' => true]);
    $r->get('/carrinho/recuperar/{token:[a-f0-9]{40}}', [Store\CartController::class, 'recover'], ['private' => true]);
    $r->get('/carrinho/parar-lembretes/{token:[a-f0-9]{40}}', [Store\CartController::class, 'optOut'], ['private' => true, 'always' => true]);

    $r->get('/checkout', [Store\CheckoutController::class, 'show'], ['private' => true]);
    $r->post('/checkout', [Store\CheckoutController::class, 'place'], ['private' => true]);

    $r->get('/pedido/{token:[a-f0-9]{40}}', [Store\OrderController::class, 'show'], ['private' => true, 'always' => true]);
    $r->get('/pedido/{token:[a-f0-9]{40}}/retorno', [Store\OrderController::class, 'mpReturn'], ['private' => true, 'always' => true]);
    $r->post('/pedido/{token:[a-f0-9]{40}}/ja-paguei', [Store\OrderController::class, 'saysPaid'], ['private' => true, 'always' => true]);
    $r->post('/pedido/{token:[a-f0-9]{40}}/pagar', [Store\OrderController::class, 'retryPayment'], ['private' => true, 'always' => true]);
    $r->get('/meus-pedidos', [Store\OrderController::class, 'lookupForm'], ['private' => true]);
    $r->post('/meus-pedidos', [Store\OrderController::class, 'lookup'], ['private' => true]);
    $r->get('/download/{token:[a-f0-9]{40}}', [Store\OrderController::class, 'download'], ['private' => true, 'always' => true]);
    $r->get('/avaliar/{token:[a-f0-9]{40}}', [Store\ReviewController::class, 'form'], ['private' => true, 'always' => true]);
    $r->post('/avaliar/{token:[a-f0-9]{40}}', [Store\ReviewController::class, 'submit'], ['private' => true, 'always' => true]);

    $r->post('/newsletter', [Store\PageController::class, 'newsletter'], ['always' => true]);
    $r->get('/newsletter/sair/{token:[a-f0-9]{40}}', [Store\PageController::class, 'unsubscribe'], ['always' => true]);
    $r->get('/pagina/{slug}', [Store\PageController::class, 'page'], ['always' => true]);
    $r->get('/contato', [Store\PageController::class, 'contact'], ['always' => true]);

    // ---------- API (AJAX) ----------
    $r->get('/api/carrinho', [Store\CartController::class, 'summary'], ['private' => true]);
    $r->get('/api/frete', [Store\CheckoutController::class, 'shippingQuote'], ['private' => true]);
    $r->post('/api/checkout/contato', [Store\CheckoutController::class, 'saveContact'], ['private' => true]);
    $r->get('/api/busca', [Store\CatalogController::class, 'suggest']);
    $r->get('/api/pedido/{token:[a-f0-9]{40}}/status', [Store\OrderController::class, 'status'], ['private' => true, 'always' => true]);
    $r->post('/api/cookies', [Store\PageController::class, 'cookieConsent'], ['always' => true]);

    // ---------- SEO / canais ----------
    $r->get('/robots.txt', [Store\FeedController::class, 'robots'], ['always' => true, 'stateless' => true]);
    $r->get('/sitemap.xml', [Store\FeedController::class, 'sitemap'], ['always' => true, 'stateless' => true]);
    $r->get('/feeds/google.xml', [Store\FeedController::class, 'google'], ['always' => true, 'stateless' => true]);
    $r->get('/feeds/meta.csv', [Store\FeedController::class, 'meta'], ['always' => true, 'stateless' => true]);
    $r->get('/site.webmanifest', [Store\FeedController::class, 'manifest'], ['always' => true, 'stateless' => true]);

    // ---------- Webhooks ----------
    $r->post('/webhooks/mercadopago', [Store\WebhookController::class, 'mercadopago'], ['always' => true, 'stateless' => true, 'csrf_exempt' => true]);
    $r->get('/webhooks/mercadopago', [Store\WebhookController::class, 'ping'], ['always' => true, 'stateless' => true]);

    // ---------- Painel ----------
    $r->get('/admin/setup', [Admin\AuthController::class, 'setupForm'], ['always' => true, 'private' => true]);
    $r->post('/admin/setup', [Admin\AuthController::class, 'setup'], ['always' => true, 'private' => true]);
    $r->get('/admin/login', [Admin\AuthController::class, 'loginForm'], ['always' => true, 'private' => true]);
    $r->post('/admin/login', [Admin\AuthController::class, 'login'], ['always' => true, 'private' => true]);
    $r->get('/admin/login/2fa', [Admin\AuthController::class, 'twoFactorForm'], ['always' => true, 'private' => true]);
    $r->post('/admin/login/2fa', [Admin\AuthController::class, 'twoFactor'], ['always' => true, 'private' => true]);
    $r->post('/admin/sair', [Admin\AuthController::class, 'logout'], ['admin' => true]);

    $a = ['admin' => true];
    $mgr = ['admin' => true, 'role' => 'manager'];
    $own = ['admin' => true, 'role' => 'owner'];

    $r->get('/admin', [Admin\DashboardController::class, 'index'], $a);
    $r->post('/admin/lancar', [Admin\DashboardController::class, 'launch'], $own);
    $r->post('/admin/demo/remover', [Admin\DashboardController::class, 'removeDemo'], $mgr);
    $r->post('/admin/demo/criar', [Admin\DashboardController::class, 'createDemo'], $mgr);

    $r->get('/admin/pedidos', [Admin\OrdersController::class, 'index'], $a);
    $r->get('/admin/pedidos/exportar', [Admin\OrdersController::class, 'export'], $mgr);
    $r->get('/admin/pedidos/{id:\d+}', [Admin\OrdersController::class, 'show'], $a);
    $r->get('/admin/pedidos/{id:\d+}/imprimir', [Admin\OrdersController::class, 'printSlip'], $a);
    $r->post('/admin/pedidos/{id:\d+}/pago', [Admin\OrdersController::class, 'markPaid'], $mgr);
    $r->post('/admin/pedidos/{id:\d+}/status', [Admin\OrdersController::class, 'fulfillment'], $a);
    $r->post('/admin/pedidos/{id:\d+}/cancelar', [Admin\OrdersController::class, 'cancel'], $mgr);
    $r->post('/admin/pedidos/{id:\d+}/reembolsar', [Admin\OrdersController::class, 'refund'], $mgr);
    $r->post('/admin/pedidos/{id:\d+}/nota', [Admin\OrdersController::class, 'note'], $a);
    $r->post('/admin/pedidos/{id:\d+}/sincronizar', [Admin\OrdersController::class, 'sync'], $a);
    $r->post('/admin/pedidos/{id:\d+}/reenviar', [Admin\OrdersController::class, 'resendEmail'], $a);

    $r->get('/admin/produtos', [Admin\ProductsController::class, 'index'], $a);
    $r->get('/admin/produtos/novo', [Admin\ProductsController::class, 'create'], $mgr);
    $r->post('/admin/produtos/novo', [Admin\ProductsController::class, 'store'], $mgr);
    $r->get('/admin/produtos/importar', [Admin\ProductsController::class, 'importForm'], $mgr);
    $r->post('/admin/produtos/importar', [Admin\ProductsController::class, 'import'], $mgr);
    $r->get('/admin/produtos/exportar', [Admin\ProductsController::class, 'export'], $mgr);
    $r->get('/admin/produtos/modelo.csv', [Admin\ProductsController::class, 'template'], $mgr);
    $r->post('/admin/produtos/estoque', [Admin\ProductsController::class, 'quickStock'], $a);
    $r->get('/admin/produtos/{id:\d+}', [Admin\ProductsController::class, 'edit'], $a);
    $r->post('/admin/produtos/{id:\d+}', [Admin\ProductsController::class, 'update'], $mgr);
    $r->post('/admin/produtos/{id:\d+}/duplicar', [Admin\ProductsController::class, 'duplicate'], $mgr);
    $r->post('/admin/produtos/{id:\d+}/excluir', [Admin\ProductsController::class, 'destroy'], $mgr);
    $r->post('/admin/produtos/{id:\d+}/imagens', [Admin\ProductsController::class, 'uploadImages'], $mgr);
    $r->post('/admin/produtos/{id:\d+}/imagens/{img:\d+}/excluir', [Admin\ProductsController::class, 'deleteImage'], $mgr);
    $r->post('/admin/produtos/{id:\d+}/imagens/ordem', [Admin\ProductsController::class, 'reorderImages'], $mgr);
    $r->post('/admin/produtos/{id:\d+}/arquivos', [Admin\ProductsController::class, 'uploadFile'], $mgr);
    $r->post('/admin/produtos/{id:\d+}/arquivos/{file:\d+}/excluir', [Admin\ProductsController::class, 'deleteFile'], $mgr);

    $r->get('/admin/categorias', [Admin\CategoriesController::class, 'index'], $a);
    $r->post('/admin/categorias', [Admin\CategoriesController::class, 'save'], $mgr);
    $r->post('/admin/categorias/{id:\d+}/excluir', [Admin\CategoriesController::class, 'destroy'], $mgr);

    $r->get('/admin/cupons', [Admin\CouponsController::class, 'index'], $a);
    $r->post('/admin/cupons', [Admin\CouponsController::class, 'save'], $mgr);
    $r->post('/admin/cupons/{id:\d+}/excluir', [Admin\CouponsController::class, 'destroy'], $mgr);

    $r->get('/admin/frete', [Admin\ShippingController::class, 'index'], $a);
    $r->post('/admin/frete', [Admin\ShippingController::class, 'save'], $mgr);
    $r->post('/admin/frete/{id:\d+}/excluir', [Admin\ShippingController::class, 'destroy'], $mgr);
    $r->post('/admin/frete/config', [Admin\ShippingController::class, 'settings'], $mgr);

    $r->get('/admin/clientes', [Admin\CustomersController::class, 'index'], $a);
    $r->get('/admin/clientes/exportar', [Admin\CustomersController::class, 'export'], $mgr);
    $r->get('/admin/clientes/{id:\d+}', [Admin\CustomersController::class, 'show'], $a);
    $r->post('/admin/clientes/{id:\d+}/anonimizar', [Admin\CustomersController::class, 'anonymize'], $own);

    $r->get('/admin/avaliacoes', [Admin\ReviewsController::class, 'index'], $a);
    $r->post('/admin/avaliacoes/{id:\d+}', [Admin\ReviewsController::class, 'moderate'], $mgr);

    $r->get('/admin/carrinhos', [Admin\MarketingController::class, 'carts'], $a);
    $r->get('/admin/newsletter', [Admin\MarketingController::class, 'newsletter'], $a);
    $r->get('/admin/newsletter/exportar', [Admin\MarketingController::class, 'exportNewsletter'], $mgr);
    $r->post('/admin/newsletter/enviar', [Admin\MarketingController::class, 'sendCampaign'], $mgr);

    $r->get('/admin/paginas', [Admin\ContentController::class, 'pages'], $a);
    $r->get('/admin/paginas/{id:\d+}', [Admin\ContentController::class, 'editPage'], $a);
    $r->get('/admin/paginas/nova', [Admin\ContentController::class, 'editPage'], $mgr);
    $r->post('/admin/paginas', [Admin\ContentController::class, 'savePage'], $mgr);
    $r->post('/admin/paginas/{id:\d+}/excluir', [Admin\ContentController::class, 'deletePage'], $mgr);
    $r->get('/admin/banners', [Admin\ContentController::class, 'banners'], $a);
    $r->post('/admin/banners', [Admin\ContentController::class, 'saveBanner'], $mgr);
    $r->post('/admin/banners/{id:\d+}/excluir', [Admin\ContentController::class, 'deleteBanner'], $mgr);

    $r->get('/admin/configuracoes', [Admin\SettingsController::class, 'index'], $mgr);
    $r->post('/admin/configuracoes', [Admin\SettingsController::class, 'save'], $own);
    $r->post('/admin/configuracoes/logo', [Admin\SettingsController::class, 'logo'], $own);
    $r->post('/admin/configuracoes/email-teste', [Admin\SettingsController::class, 'testEmail'], $own);
    $r->post('/admin/configuracoes/mercadopago-teste', [Admin\SettingsController::class, 'testMercadoPago'], $own);

    $r->get('/admin/usuarios', [Admin\UsersController::class, 'index'], $own);
    $r->post('/admin/usuarios', [Admin\UsersController::class, 'save'], $own);
    $r->post('/admin/usuarios/{id:\d+}/desativar', [Admin\UsersController::class, 'toggle'], $own);
    $r->get('/admin/conta', [Admin\UsersController::class, 'account'], $a);
    $r->post('/admin/conta/senha', [Admin\UsersController::class, 'password'], $a);
    $r->post('/admin/conta/2fa', [Admin\UsersController::class, 'twoFactor'], $a);
    $r->get('/admin/auditoria', [Admin\UsersController::class, 'audit'], $own);
};
