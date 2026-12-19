# Banco de dados do Núcleo ERP

MariaDB 10.6+ ou MySQL 8, `utf8mb4_unicode_ci`. Valores monetários em `DECIMAL(15,2)`, quantidades em `DECIMAL(15,3)`.

## Como criar o banco

O caminho oficial são as migrações (`app/migrations/*.sql`), aplicadas em ordem e registradas na tabela `migrations`:

```bash
# config/config.php (fora do repositório no servidor) aponta para o banco vazio
php bin/migrate.php        # cria/atualiza todas as tabelas e os perfis padrão
```

Depois, abra o sistema no navegador: a tela **/instalar** cria a empresa e o administrador (com o código de instalação)
e, se marcado, carrega os dados de demonstração da ferramentaria (todos marcados como "Demonstração" e removíveis em
Administração › Configurações).

## Arquivos desta pasta

- `schema.sql` — estrutura completa gerada a partir das migrações (77 tabelas), para conferência ou importação manual
  (phpMyAdmin) quando não houver linha de comando. Se usar este arquivo, importe também `migrations-aplicadas.sql`
  para que `bin/migrate.php` não tente reaplicar as migrações.
- `migrations-aplicadas.sql` — registro das migrações contidas no `schema.sql`.

Gere de novo após qualquer migração nova:
`mysqldump --no-data --skip-comments --skip-dump-date --routines <banco> | sed 's/ AUTO_INCREMENT=[0-9]*//' > database/schema.sql`.

## Módulos e faixas de migração

| Faixa | Módulo |
|---|---|
| 001–010 | Plataforma, cadastros, financeiro, controladoria, estoque, vendas, compras, fiscal, CRM/patrimônio, ferramentaria |
| 110–119 | Cadastros (produtos, dados fiscais) |
| 120–129 | Vendas (proposta técnica) |
| 140–149 | Financeiro |
| 150–159 | Controladoria |
| 160–169 | Fiscal (NF-e, eventos, inutilização, remessas) |
| 170–179 | CRM e patrimônio |
| 180–189 | Administração e relatórios |
| 190–199 | Produção (ordens, roteiros, apontamentos, requisições) |
