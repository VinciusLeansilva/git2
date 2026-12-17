<?php /** @var list<array> $products */ ?>
<div class="grid grid-cols-2 gap-3 sm:gap-5 md:grid-cols-3 lg:grid-cols-4">
  <?php foreach ($products as $p): ?><?= $this->partial('partials/product-card', ['p' => $p]) ?><?php endforeach; ?>
</div>
