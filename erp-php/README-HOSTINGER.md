# ERP de Controladoria — versão PHP para hospedagem compartilhada (Hostinger)

Porta em PHP puro (8.1+) do backend FastAPI do ERP de Controladoria. Mesmo contrato REST em `/api`
(caminhos, métodos, campos JSON, códigos 401/404/409/422/429 e corpo de erro `{"detail": ...}`),
para funcionar com o mesmo frontend (`index.html`).

- **Sem Composer, sem framework, sem processos em segundo plano, sem acesso a shell.**
- Requisitos do servidor: PHP **8.1 ou superior** com as extensões `pdo_sqlite` e `dom`
  (ambas vêm ativas na Hostinger). Apache ou LiteSpeed com `.htaccess` e `mod_rewrite`.
- Banco de dados: um único arquivo SQLite (`data/erp.sqlite`), criado automaticamente no primeiro acesso.
- Valores monetários sempre em **centavos inteiros** (sem ponto flutuante para dinheiro).

## Estrutura

```
public_html/                 <- conteúdo que vai para o public_html do domínio
  .htaccess                  regras: /api/* -> api.php, bloqueio de data/ e lib/, sem listagem de diretórios
  api.php                    front controller da API
  setup.php                  página de configuração inicial (cria o administrador)
  index.html                 frontend (copiar do projeto Python: erp/static/index.html)
  lib/                       código PHP interno (acesso negado pela web)
  data/                      banco, sessões, logs e config.php (acesso negado pela web)
tests/run.php                testes end-to-end (rodar localmente: php tests/run.php)
build.sh                     gera dist/erp-hostinger.zip
```

## Passo a passo na Hostinger (plano Premium/Business/Unlimited — hospedagem compartilhada)

### 1. Gerar o pacote (no seu computador)

1. Copie o frontend: `cp ../erp/static/index.html public_html/index.html`
2. Rode `./build.sh` (ou `./build.sh --test` para rodar os testes antes).
3. O arquivo gerado é `dist/erp-hostinger.zip`. Ele contém o **conteúdo** de `public_html/`
   (sem banco, sem logs, sem sessões e sem `config.php`).

> Sem bash? Compacte em .zip o conteúdo da pasta `public_html/` (os arquivos e pastas de dentro dela,
> inclusive os arquivos ocultos `.htaccess`), exceto `router-dev.php` e qualquer arquivo em `data/`
> além de `data/.htaccess`.

### 2. Conferir a versão do PHP

1. Acesse o **hPanel** → **Sites** → escolha o domínio → **Avançado** → **Configuração do PHP**.
2. Selecione **PHP 8.1 ou superior** (recomendado 8.2/8.3) e salve.
3. Na aba **Extensões do PHP**, confirme que `pdo_sqlite`, `sqlite3` e `dom` estão marcadas
   (normalmente já estão).

### 3. Enviar os arquivos

1. hPanel → **Arquivos** → **Gerenciador de Arquivos** → abra a pasta `public_html` do domínio.
2. Se for um site novo, apague os arquivos padrão da Hostinger (ex.: `default.php`, `index.php` de boas-vindas).
3. Clique em **Upload** (ícone de seta para cima) e envie `erp-hostinger.zip`.
4. Clique com o botão direito no zip → **Extrair** → destino: `public_html` (a própria pasta, não uma subpasta).
5. Confira que ficaram em `public_html/`: `.htaccess`, `api.php`, `setup.php`, `index.html`, `lib/`, `data/`.
   (Se não vir o `.htaccess`, ative "Mostrar arquivos ocultos" nas configurações do Gerenciador.)
6. Apague o zip de dentro de `public_html`.

### 4. Ativar SSL e forçar HTTPS (faça ANTES do primeiro acesso)

1. hPanel → **Segurança** → **SSL** → instale o certificado gratuito (Let's Encrypt) para o domínio.
2. Ative **Forçar HTTPS** no hPanel **ou** edite o `public_html/.htaccess` e descomente as duas linhas
   da seção "Forcar HTTPS":
   ```
   RewriteCond %{HTTPS} !=on
   RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
   ```
3. Opcional: descomente também a linha `Strict-Transport-Security` (HSTS) no mesmo arquivo.

Com HTTPS, o cookie de sessão recebe automaticamente o atributo `Secure`.

### 5. Primeiro acesso: criar o administrador

1. Acesse **`https://seudominio.com.br/setup.php`** (faça isso logo após o upload: até o setup ser concluído,
   qualquer visitante poderia criar o administrador).
2. Informe o usuário (letras, números, `. _ @ -`) e a senha (mínimo 8 caracteres) e confirme.
3. O sistema grava `data/config.php` com o **hash** da senha (`password_hash`) e abre a aplicação já autenticada.
4. Depois de configurado, `setup.php` apenas redireciona para o sistema e `POST /api/setup` responde 404.

**Trocar a senha / esqueci a senha:** no Gerenciador de Arquivos apague `public_html/data/config.php` e acesse
`/setup.php` novamente (os dados do ERP no `erp.sqlite` não são afetados).

### 6. Usar

Acesse `https://seudominio.com.br/` e entre com o usuário e a senha. A sessão dura 12 horas.
Após 5 senhas erradas em 1 minuto, o mesmo IP fica bloqueado por 1 minuto (HTTP 429).

## Backups

Todos os dados ficam em **um arquivo**: `public_html/data/erp.sqlite`.

- **Manual:** Gerenciador de Arquivos → `public_html/data/` → clique com o botão direito em `erp.sqlite` →
  **Download**. Faça isso fora do horário de uso (ou logo após confirmar que ninguém está emitindo notas).
  Guarde também `data/config.php` se quiser preservar o login.
- **Automático:** o hPanel → **Arquivos** → **Backups** mantém cópias diárias/semanais do site inteiro
  (inclui a pasta `data/`). Use "Restaurar arquivos" para recuperar o `erp.sqlite`.
- **Restaurar:** envie o `erp.sqlite` salvo para `public_html/data/`, substituindo o atual.

Os logs de erro interno ficam em `data/logs/erp.log` (nunca são mostrados ao usuário; a API responde apenas
`{"detail": "Erro interno"}`).

### Endurecimento opcional: dados fora da raiz web

Se preferir que o banco fique fora de `public_html`, crie (no Gerenciador de Arquivos) a pasta
`erp-data` **ao lado** de `public_html` (ex.: `/home/uXXXX/domains/seudominio.com.br/erp-data`).
Se ela existir e tiver permissão de escrita, o sistema passa a usá-la no lugar de `public_html/data`
(mova o `erp.sqlite` e o `config.php` para lá, se já existirem).

## Segurança implementada

- Todas as rotas `/api` (exceto `login`, `logout`, `me` e `setup`) exigem sessão → 401.
- Sessão PHP com cookie `erp_session` `HttpOnly`, `SameSite=Strict`, `Secure` sob HTTPS;
  `session_regenerate_id` no login; arquivos de sessão em `data/sessions` (fora do alcance da web).
- Senha com `password_hash`/`password_verify`; usuário comparado com `hash_equals`.
- Limite de tentativas de login guardado no SQLite (5 falhas/min por IP → 429 com `Retry-After: 60`).
- SQL sempre com *prepared statements*; nomes de tabela apenas de uma lista fixa.
- A API aceita apenas corpo JSON (bloqueia formulários cross-site).
- Cabeçalhos: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: same-origin`,
  `Content-Security-Policy` igual à versão Python (também aplicados ao `index.html` via `.htaccess`).
- `data/` e `lib/` negados por `.htaccess` (regra de rewrite + `Require all denied` em cada pasta);
  listagem de diretórios desativada.

## Limitações

- **Sem transmissão à SEFAZ e sem assinatura digital (XMLDSig):** o XML da NF-e (layout 4.00, `tpAmb=2`,
  homologação) serve para conferência de layout e **não tem valor fiscal**. O destinatário sai como
  "NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL".
- Fora de escopo (como na versão Python): NFC-e, cancelamento/inutilização na SEFAZ, ST, DIFAL, IPI.
- Códigos fiscais aceitos: ICMS CST 00/40/41/50 (CRT 3) e CSOSN 102/103/300/400 (CRT 1/2);
  PIS/COFINS CST 01/02/04-09/49/99 (04-09 sem valor).
- SQLite atende bem um escritório pequeno (poucos usuários simultâneos). Escritas são serializadas.
- Um único usuário administrador.

## Desenvolvimento local

```bash
php -S 127.0.0.1:8090 -t public_html public_html/router-dev.php   # http://127.0.0.1:8090
php tests/run.php                                                  # testes end-to-end (precisa da extensão curl)
php tests/run.php nfe                                              # apenas testes cujo nome contém "nfe"
```

`router-dev.php` emula as regras do `.htaccess` no servidor embutido do PHP e não vai para o zip.
A variável `ERP_DATA_DIR` permite apontar a pasta de dados para outro lugar (usada pelos testes).
