<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$u = \Erp\Platform\Auth::user();
$hora = (int) date('G');
$saud = $hora < 12 ? 'Bom dia' : ($hora < 18 ? 'Boa tarde' : 'Boa noite');
?>
<?php $this->insert('components/page-header', ['title' => $saud . ', ' . strtok((string) $u['nome'], ' '), 'desc' => 'Resumo da operação em ' . date_br(date('Y-m-d H:i:s')) . '.']) ?>
<?php if (!$d): ?>
  <div class="card"><?php $this->insert('components/empty', ['title' => 'Seu painel aparecerá aqui', 'text' => 'Assim que houver vendas, títulos e estoque, os indicadores do dia são exibidos nesta tela.', 'icon' => 'chart']) ?></div>
<?php else: ?>
  <?php $this->insert('painel/kpis', ['d' => $d]) ?>
<?php endif; ?>
