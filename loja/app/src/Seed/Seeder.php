<?php

declare(strict_types=1);

namespace Loja\Seed;

use Loja\Core\DB;
use Loja\Core\Image;
use Loja\Domain\Catalog;

/**
 * Dados iniciais: páginas institucionais/legais e tabela de frete por região.
 * Os produtos de demonstração ficam marcados (is_demo) e nunca aparecem ao público.
 */
final class Seeder
{
    /** @return list<string> */
    public static function defaults(): array
    {
        $done = [];
        if ((int) DB::val('SELECT COUNT(*) FROM pages') === 0) {
            foreach (self::pages() as $i => [$slug, $title, $html]) {
                DB::insert('pages', ['slug' => $slug, 'title' => $title, 'content_html' => $html, 'position' => $i, 'show_in_footer' => 1]);
            }
            $done[] = 'páginas institucionais';
        }
        if ((int) DB::val('SELECT COUNT(*) FROM shipping_rules') === 0) {
            $rules = [
                ['Entrega padrão', 'SP,RJ,MG,ES', 1890, 400, 3, 7],
                ['Entrega padrão', 'PR,SC,RS', 2290, 450, 4, 8],
                ['Entrega padrão', 'DF,GO,MT,MS', 2490, 500, 5, 9],
                ['Entrega padrão', 'BA,SE,AL,PE,PB,RN,CE,PI,MA', 2990, 600, 6, 12],
                ['Entrega padrão', 'PA,AP,AM,RR,AC,RO,TO', 3490, 700, 7, 15],
                ['Entrega expressa', 'SP,RJ,MG,ES,PR,SC,RS', 3490, 700, 1, 3],
                ['Entrega expressa', 'DF,GO,MT,MS,BA,SE,AL,PE,PB,RN,CE,PI,MA', 4990, 900, 2, 5],
            ];
            foreach ($rules as $i => [$name, $ufs, $base, $perKg, $min, $max]) {
                DB::insert('shipping_rules', [
                    'name' => $name, 'ufs' => $ufs, 'base_cents' => $base, 'per_kg_cents' => $perKg,
                    'days_min' => $min, 'days_max' => $max, 'position' => $i,
                ]);
            }
            $done[] = 'tabela de frete';
        }
        return $done;
    }

    /** @return list<array{0:string,1:string,2:string}> */
    private static function pages(): array
    {
        return [
            ['sobre', 'Quem somos', <<<'HTML'
<p>A <strong>{{loja}}</strong> nasceu para facilitar a vida de quem ensina. Selecionamos materiais pedagógicos, recursos digitais e itens de organização pensados para a rotina real da sala de aula.</p>
<h2>Nosso compromisso</h2>
<ul>
<li>Produtos testados e escolhidos com cuidado;</li>
<li>Atendimento humano pelo WhatsApp e e-mail;</li>
<li>Pagamento seguro e entrega rastreada para todo o Brasil.</li>
</ul>
<h2>Fale com a gente</h2>
<p>E-mail: {{email}}<br>WhatsApp: {{whatsapp}}<br>Atendimento: {{horario}}</p>
<p>{{razao_social}} — CNPJ {{cnpj}}<br>{{endereco}}</p>
HTML],
            ['trocas-e-devolucoes', 'Trocas e devoluções', <<<'HTML'
<p>Queremos que você fique satisfeito(a) com sua compra. Veja como funcionam trocas, devoluções e reembolsos na <strong>{{loja}}</strong>.</p>
<h2>Direito de arrependimento ({{prazo_troca}} dias)</h2>
<p>Conforme o art. 49 do Código de Defesa do Consumidor, você pode desistir da compra em até <strong>{{prazo_troca}} dias corridos</strong> a partir do recebimento do produto (ou da liberação do download, no caso de produtos digitais), sem precisar justificar. Nesse caso devolvemos o valor integral pago, incluindo o frete.</p>
<h2>Produto com defeito</h2>
<p>Se o produto apresentar defeito, você tem até 30 dias (produtos não duráveis) ou 90 dias (produtos duráveis) para nos avisar. Faremos a troca, o reparo ou a devolução do valor, conforme sua escolha e a disponibilidade em estoque.</p>
<h2>Como solicitar</h2>
<ol>
<li>Entre em contato pelo e-mail {{email}} ou WhatsApp {{whatsapp}} informando o número do pedido;</li>
<li>Enviaremos as instruções e, quando for o caso, o código de postagem reversa sem custo para você;</li>
<li>Após recebermos e conferirmos o produto, o reembolso é feito pelo mesmo meio de pagamento em até 10 dias úteis.</li>
</ol>
<p>Para reembolsos de compras no cartão de crédito, o estorno pode aparecer em até duas faturas, conforme a operadora.</p>
HTML],
            ['entrega', 'Entrega e prazos', <<<'HTML'
<p>Enviamos para todo o Brasil. O valor e o prazo do frete aparecem no carrinho e no checkout assim que você informa o CEP.</p>
<h2>Prazos</h2>
<p>O prazo de entrega começa a contar após a confirmação do pagamento. Pagamentos via Pix e cartão costumam ser aprovados em minutos; boletos podem levar até 3 dias úteis para compensar.</p>
<h2>Rastreamento</h2>
<p>Assim que seu pedido for enviado, você recebe o código de rastreio por e-mail e também pode acompanhar tudo pela página do pedido.</p>
<h2>Produtos digitais</h2>
<p>Produtos digitais são liberados para download logo após a aprovação do pagamento, pela página do pedido e por e-mail.</p>
HTML],
            ['formas-de-pagamento', 'Formas de pagamento', <<<'HTML'
<h2>Pix</h2>
<p>Pagamento instantâneo, com aprovação em poucos minutos. Quando disponível, o desconto do Pix aparece no carrinho e no checkout.</p>
<h2>Cartão de crédito</h2>
<p>Parcelamento disponível no checkout, processado com segurança pelo Mercado Pago. Não armazenamos os dados do seu cartão.</p>
<h2>Boleto bancário</h2>
<p>O boleto é gerado no fim da compra e pode levar até 3 dias úteis para ser compensado.</p>
<h2>Segurança</h2>
<p>Todo o site usa conexão criptografada (HTTPS). Os pagamentos com cartão e boleto são processados diretamente pelo Mercado Pago.</p>
HTML],
            ['politica-de-privacidade', 'Política de privacidade', <<<'HTML'
<p>Esta política explica como a <strong>{{razao_social}}</strong> (CNPJ {{cnpj}}), responsável pela {{loja}}, trata seus dados pessoais, de acordo com a Lei Geral de Proteção de Dados (Lei 13.709/2018 — LGPD).</p>
<h2>Dados que coletamos</h2>
<ul>
<li><strong>Para processar sua compra:</strong> nome, e-mail, telefone, CPF e endereço de entrega;</li>
<li><strong>Navegação:</strong> páginas visitadas e itens adicionados ao carrinho, de forma agregada e sem identificação pessoal;</li>
<li><strong>Cookies de marketing</strong> (Google e Meta), somente se você aceitar no aviso de cookies.</li>
</ul>
<p>Não armazenamos dados de cartão de crédito: eles são processados diretamente pelo Mercado Pago.</p>
<h2>Para que usamos</h2>
<ul>
<li>Processar pagamentos, emitir documentos fiscais e entregar seus pedidos (execução de contrato e obrigação legal);</li>
<li>Enviar avisos sobre o pedido e lembretes de carrinho (legítimo interesse — você pode pedir para não receber);</li>
<li>Enviar novidades e ofertas, somente com o seu consentimento.</li>
</ul>
<h2>Compartilhamento</h2>
<p>Compartilhamos dados apenas com quem é necessário para concluir sua compra: processador de pagamentos (Mercado Pago), transportadoras e Correios, e provedores de hospedagem e e-mail.</p>
<h2>Seus direitos</h2>
<p>Você pode solicitar a qualquer momento: confirmação e acesso aos dados, correção, anonimização ou eliminação, portabilidade, informação sobre compartilhamento e revogação do consentimento. Basta escrever para {{email}}.</p>
<h2>Retenção</h2>
<p>Mantemos os dados de pedidos pelo prazo exigido pela legislação fiscal e de defesa do consumidor. Dados de marketing são mantidos até você cancelar a inscrição.</p>
<h2>Contato do encarregado</h2>
<p>{{email}} — {{endereco}}</p>
HTML],
            ['termos-de-uso', 'Termos de uso', <<<'HTML'
<p>Ao comprar na <strong>{{loja}}</strong>, você concorda com estes termos.</p>
<h2>Fornecedor</h2>
<p>{{razao_social}} — CNPJ {{cnpj}} — {{endereco}} — {{email}}.</p>
<h2>Preços e disponibilidade</h2>
<p>Os preços e o estoque exibidos valem no momento da compra. O estoque é reservado quando o pedido é criado e liberado se o pagamento não for concluído no prazo.</p>
<h2>Pedidos</h2>
<p>Após a compra você recebe a confirmação por e-mail. Em caso de erro evidente de preço ou de estoque, entraremos em contato e você poderá optar pelo cancelamento com reembolso integral.</p>
<h2>Produtos digitais</h2>
<p>Os arquivos digitais são para uso pessoal ou em sala de aula do comprador. Não é permitido revender ou redistribuir o material.</p>
<h2>Atendimento</h2>
<p>Dúvidas, reclamações ou cancelamentos: {{email}} ou WhatsApp {{whatsapp}}, {{horario}}.</p>
HTML],
            ['perguntas-frequentes', 'Perguntas frequentes', <<<'HTML'
<h3>Em quanto tempo meu pedido chega?</h3>
<p>O prazo aparece no checkout após informar o CEP e começa a contar a partir da aprovação do pagamento.</p>
<h3>Como acompanho meu pedido?</h3>
<p>Pelo link enviado no e-mail de confirmação ou em <a href="/meus-pedidos">Meus pedidos</a>, informando seu e-mail e o número do pedido.</p>
<h3>O pagamento é seguro?</h3>
<p>Sim. O site é protegido por HTTPS e os pagamentos com cartão são processados pelo Mercado Pago. Não temos acesso aos dados do seu cartão.</p>
<h3>Posso trocar ou devolver?</h3>
<p>Sim, em até {{prazo_troca}} dias após o recebimento. Veja os detalhes em <a href="/pagina/trocas-e-devolucoes">Trocas e devoluções</a>.</p>
<h3>Como recebo um produto digital?</h3>
<p>Logo após a aprovação do pagamento, os links de download aparecem na página do pedido e chegam no seu e-mail.</p>
HTML],
        ];
    }

    /** Catálogo de demonstração (somente administradores enxergam). */
    public static function demo(): int
    {
        if ((int) DB::val('SELECT COUNT(*) FROM products WHERE is_demo = 1') > 0) {
            return 0;
        }
        $cats = [
            'materiais-pedagogicos' => ['Materiais pedagógicos', null],
            'matematica' => ['Matemática', 'materiais-pedagogicos'],
            'alfabetizacao' => ['Alfabetização', 'materiais-pedagogicos'],
            'atividades-digitais' => ['Atividades digitais', null],
            'organizacao' => ['Organização do professor', null],
        ];
        $catIds = [];
        $pos = 0;
        foreach ($cats as $slug => [$name, $parent]) {
            $catIds[$slug] = DB::insert('categories', [
                'name' => $name,
                'slug' => $slug,
                'parent_id' => $parent ? $catIds[$parent] : null,
                'position' => $pos++,
                'is_demo' => 1,
            ]);
        }
        $products = [
            ['Kit Material Dourado 111 peças', 'physical', 'matematica', 8990, 10990, 25, 900, '#0f766e', '#14b8a6', 'Material Dourado montessoriano em madeira para trabalhar sistema de numeração decimal e as quatro operações.', null],
            ['Ábaco Aberto 5 Hastes', 'physical', 'matematica', 3990, null, 40, 450, '#1d4ed8', '#60a5fa', 'Ábaco de madeira com 5 hastes e 50 contas coloridas para valor posicional.', null],
            ['Alfabeto Móvel em EVA 130 letras', 'physical', 'alfabetizacao', 4590, 5490, 3, 300, '#be185d', '#f472b6', 'Letras grandes e laváveis para atividades de consciência fonológica e formação de palavras.', null],
            ['Caderno de Atividades de Frações (PDF)', 'digital', 'atividades-digitais', 2490, null, 0, 0, '#7c3aed', '#a78bfa', '40 páginas de atividades de frações com gabarito, prontas para imprimir.', null],
            ['Planner do Professor 2027', 'physical', 'organizacao', 6990, null, 60, 600, '#b45309', '#f59e0b', 'Planejamento anual, mensal e semanal, diário de classe e controle de notas.', 'Capa'],
            ['Jogo da Tabuada Divertida', 'physical', 'matematica', 5490, 6490, 12, 500, '#047857', '#34d399', 'Jogo de tabuleiro para praticar a tabuada de forma lúdica, de 2 a 6 jogadores.', null],
            ['Pacote Alfabetização Completa (PDF)', 'digital', 'alfabetizacao', 3990, 5990, 0, 0, '#c2410c', '#fb923c', '120 atividades de alfabetização organizadas por nível de escrita.', null],
            ['Kit Sólidos Geométricos em Acrílico', 'physical', 'matematica', 12990, null, 8, 1200, '#334155', '#94a3b8', '12 sólidos geométricos transparentes e desmontáveis para medir volume.', null],
        ];
        $n = 0;
        foreach ($products as $i => [$name, $type, $cat, $price, $compare, $stock, $weight, $c1, $c2, $short, $option]) {
            $slug = \Loja\Core\Str::slug($name);
            $pid = DB::insert('products', [
                'type' => $type,
                'name' => $name,
                'slug' => $slug,
                'brand' => 'Demonstração',
                'short_description' => $short,
                'description_html' => '<p>' . htmlspecialchars($short, ENT_QUOTES) . '</p><p><strong>Produto de demonstração</strong>: substitua por seus produtos reais no painel.</p>',
                'tags' => 'demonstração, professor, escola',
                'status' => 'active',
                'featured' => $i < 4 ? 1 : 0,
                'is_demo' => 1,
                'option_names' => $option,
                'published_at' => DB::now(),
            ]);
            if ($option) {
                foreach (['Azul marinho', 'Rosa', 'Verde'] as $k => $variantName) {
                    DB::insert('product_variants', [
                        'product_id' => $pid, 'title' => $variantName, 'option1' => $variantName, 'sku' => 'DEMO-' . $pid . '-' . ($k + 1),
                        'price_cents' => $price, 'compare_at_cents' => $compare, 'stock' => (int) ($stock / 3), 'track_stock' => 1,
                        'weight_g' => $weight, 'position' => $k,
                    ]);
                }
            } else {
                DB::insert('product_variants', [
                    'product_id' => $pid, 'title' => 'Padrão', 'sku' => 'DEMO-' . $pid,
                    'price_cents' => $price, 'compare_at_cents' => $compare, 'stock' => $stock,
                    'track_stock' => $type === 'physical' ? 1 : 0, 'weight_g' => $weight,
                ]);
            }
            DB::insert('product_categories', ['product_id' => $pid, 'category_id' => $catIds[$cat]]);
            if ($cats[$cat][1]) {
                DB::insert('product_categories', ['product_id' => $pid, 'category_id' => $catIds[$cats[$cat][1]]]);
            }
            try {
                $img = Image::placeholder($name, $c1, $c2, 'DEMONSTRAÇÃO');
                DB::insert('product_images', ['product_id' => $pid, 'file' => $img['file'], 'alt' => $name, 'width' => $img['width'], 'height' => $img['height']]);
            } catch (\Throwable) {
                // Sem GD/fontes: segue sem imagem.
            }
            Catalog::refreshAggregates($pid);
            $n++;
        }
        return $n;
    }

    public static function removeDemo(): int
    {
        $ids = array_map('intval', DB::col('SELECT id FROM products WHERE is_demo = 1'));
        foreach ($ids as $id) {
            foreach (DB::col('SELECT file FROM product_images WHERE product_id = ?', [$id]) as $file) {
                Image::delete((string) $file);
            }
            $hasOrders = (int) DB::val('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$id]);
            if ($hasOrders) {
                DB::exec("UPDATE products SET status = 'archived' WHERE id = ?", [$id]);
                DB::exec('DELETE FROM product_images WHERE product_id = ?', [$id]);
            } else {
                DB::exec('DELETE FROM products WHERE id = ?', [$id]);
            }
        }
        DB::exec('DELETE FROM categories WHERE is_demo = 1 AND id NOT IN (SELECT category_id FROM product_categories)');
        return count($ids);
    }
}
