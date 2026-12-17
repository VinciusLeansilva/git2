<?php $this->layout('emails/layout', ['subject' => $subject, 'preheader' => 'Teste de envio.']); ?>
<h1 style="margin:0 0 8px;font-size:22px;">Funcionou! ✅</h1>
<p style="margin:0;color:#334155;">Este é um e-mail de teste enviado pelo painel da <?= e(store_name()) ?> em <?= e(date('d/m/Y H:i')) ?>. Se você recebeu, os e-mails de pedidos também vão chegar.</p>
