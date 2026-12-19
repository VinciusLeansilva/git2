<?php
/** @var string $title @var string|null $text @var string|null $icon @var string|null $action HTML */
?>
<div class="empty">
  <div class="empty-icon"><?= icon($icon ?? 'inbox') ?></div>
  <h3 class="empty-title"><?= e($title) ?></h3>
  <?php if (!empty($text)): ?><p class="empty-text"><?= e($text) ?></p><?php endif; ?>
  <?php if (!empty($action)): ?><div class="mt-5"><?= $action ?></div><?php endif; ?>
</div>
