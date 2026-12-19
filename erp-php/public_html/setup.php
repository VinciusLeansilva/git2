<?php
/**
 * Pagina de configuracao inicial: cria o usuario administrador (data/config.php) no primeiro acesso.
 * Depois de configurado, apenas redireciona para a aplicacao.
 */
declare(strict_types=1);

const ERP_APP = true;
ini_set('display_errors', '0');
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/db.php';

foreach (SECURITY_HEADERS as $k => $v) {
    header("$k: $v");
}
header('Cache-Control: no-store');

if (is_file(erp_data_dir() . '/config.php')) {
    header('Location: ./', true, 302);
    exit;
}
header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ERP de Controladoria - Configuração inicial</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f4f6f8;color:#1d2733;margin:0}
main{max-width:380px;margin:10vh auto;padding:0 16px}
form{background:#fff;border:1px solid #d9dee4;border-radius:8px;padding:20px}
h1{font-size:1.25rem}label{display:block;margin-bottom:12px}input{width:100%;padding:8px;box-sizing:border-box}
button{padding:9px 16px;border:0;border-radius:6px;background:#1f6feb;color:#fff;cursor:pointer}
#msg{margin-top:12px;color:#b42318;white-space:pre-wrap}small{color:#5b6673}
</style>
</head>
<body>
<main>
  <h1>Configuração inicial</h1>
  <p><small>Crie o usuário administrador. Esta página só funciona enquanto o sistema não estiver configurado.</small></p>
  <form id="f" autocomplete="off">
    <label>Código de instalação<br><input name="codigo" required maxlength="200" autocomplete="off"></label>
    <label>Usuário<br><input name="usuario" required maxlength="100" pattern="[A-Za-z0-9._@\-]+" value="admin"></label>
    <label>Senha (mín. 8 caracteres)<br><input name="senha" type="password" required minlength="8" maxlength="200"></label>
    <label>Confirme a senha<br><input name="senha2" type="password" required minlength="8" maxlength="200"></label>
    <button type="submit">Criar administrador</button>
    <div id="msg" role="alert"></div>
  </form>
</main>
<script>
document.getElementById('f').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const f = ev.target, msg = document.getElementById('msg');
  msg.textContent = '';
  if (f.senha.value !== f.senha2.value) { msg.textContent = 'As senhas não conferem.'; return; }
  try {
    const r = await fetch('api/setup', {method: 'POST', headers: {'Content-Type': 'application/json'},
      credentials: 'same-origin', body: JSON.stringify({usuario: f.usuario.value.trim(), senha: f.senha.value, codigo: f.codigo.value.trim()})});
    if (r.status === 201) { location.href = './'; return; }
    const j = await r.json().catch(() => ({}));
    msg.textContent = Array.isArray(j.detail) ? j.detail.map(d => d.msg).join('\n')
      : (r.status === 404 ? 'O sistema já foi configurado.' : (j.detail || ('Erro ' + r.status)));
  } catch (e) { msg.textContent = 'Falha de comunicação com o servidor.'; }
});
</script>
</body>
</html>
