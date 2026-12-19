#!/usr/bin/env bash
# Aplica migracoes (forward-only) e seeds. Uso: migrate.sh [migrations|seeds|all]   (padrao: migrations)
#  - cada arquivo roda em UMA transacao (psql --single-transaction) e e registrado em public.schema_migrations
#    com checksum sha256 na mesma transacao; arquivo ja aplicado e alterado => recusa (exit 2).
#  - arquivo NOVO cujo nome ordena ANTES do ultimo ja aplicado => recusa (exit 3): migracoes so avancam.
#  - a execucao inteira segura pg_advisory_lock (uma sessao dedicada): dois migrate.sh nao rodam ao mesmo tempo.
#  - cabecalho "-- migrate:sem-transacao" (primeiras 5 linhas) roda o arquivo SEM --single-transaction (ex.: CREATE INDEX CONCURRENTLY).
#    Nesse modo o arquivo NAO e atomico: escreva-o idempotente (IF NOT EXISTS) e registre apenas o que couber em um unico comando.
#    O registro em schema_migrations ocorre depois, em transacao propria.
#  - 0000_bootstrap.sql roda como DBA_USER (CREATEROLE, sem superusuario); os demais como MIGRATOR_USER
#    com SET ROLE erp_owner (todo objeto fica com dono erp_owner). A credencial do migrador EQUIVALE a erp_owner: mantenha-a offline.
#  - contexto de auditoria nas migracoes/seeds: set_config local a transacao => usuario 1 (Sistema), origem 'migracao'.
#  - SEEDS_DEMO=0 pula os seeds de demonstracao (0002+). MIGRATIONS_DIR / SEEDS_DIR substituem os diretorios (usado por tests/migrate_checks.sh).
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
export LC_ALL=C
MODO="${1:-migrations}"
exigir_senhas_reais

# --- lock de execucao: sessao dedicada (coproc) que segura pg_advisory_lock ate o fim do script
LOCK_KEY=7302001
coproc LOCKER { PGPASSWORD="$DBA_PASSWORD" psql -X -q -At -v ON_ERROR_STOP=1 -h "$PGHOST" -p "$PGPORT" -U "$DBA_USER" -d "$DB_NAME"; }
liberar_lock() { { echo '\q' >&"${LOCKER[1]}"; } 2>/dev/null || true; kill "$LOCKER_PID" 2>/dev/null || true; }
trap liberar_lock EXIT
lock_ok=""
if echo "SELECT pg_advisory_lock($LOCK_KEY); SELECT 'LOCK_OK';" >&"${LOCKER[1]}" 2>/dev/null; then
  while IFS= read -r -t "${MIGRATE_LOCK_TIMEOUT:-300}" -u "${LOCKER[0]}" linha; do
    [ "$linha" = "LOCK_OK" ] && { lock_ok=1; break; }
  done
fi
if [ -z "$lock_ok" ]; then echo "ERRO: nao foi possivel obter o lock de migracao (outra execucao em andamento ou sem EXECUTE em pg_advisory_lock para o dba; ver scripts/hardening-superusuario.sql)" >&2; exit 4; fi

garantir_tabela() {
  psql_dba -c "DO \$\$ BEGIN IF to_regclass('public.schema_migrations') IS NULL THEN
    CREATE TABLE public.schema_migrations (nome text PRIMARY KEY, checksum text NOT NULL,
      aplicado_em timestamptz NOT NULL DEFAULT now(), aplicado_por text NOT NULL DEFAULT current_user);
  END IF; END \$\$;"
}
conceder_registro() {
  if [ "$(psql_dba -Atc "SELECT 1 FROM pg_roles WHERE rolname='erp_owner'")" = "1" ]; then
    psql_dba -c "GRANT SELECT, INSERT ON public.schema_migrations TO erp_owner"
  fi
}
vincular_migrador() {
  # o login do migrador (criado pelo operador) vira membro de erp_owner assim que o role existir
  if [ "$(psql_dba -Atc "SELECT 1 FROM pg_roles WHERE rolname='erp_owner'")" = "1" ] && \
     [ "$(psql_dba -Atc "SELECT 1 FROM pg_roles WHERE rolname='$MIGRATOR_USER'")" = "1" ]; then
    psql_dba -c "GRANT erp_owner TO \"$MIGRATOR_USER\" WITH INHERIT TRUE, SET TRUE"
  fi
}
aplicar_dir() {
  local dir="$1" prefixo="$2" f nome sum gravado ultimo
  for f in $(ls "$dir"/*.sql 2>/dev/null | sort); do
    nome="${prefixo}$(basename "$f")"
    if [ "${SEEDS_DEMO:-1}" = "0" ] && [ "$prefixo" = "seeds/" ] && [ "$(basename "$f")" != "0001_sistema.sql" ]; then continue; fi
    sum="$(sha256sum "$f" | cut -d' ' -f1)"
    gravado="$(psql_dba -Atc "SELECT checksum FROM public.schema_migrations WHERE nome='$nome'")"
    if [ -n "$gravado" ]; then
      if [ "$gravado" != "$sum" ]; then echo "ERRO: $nome ja aplicado mas foi alterado (checksum difere)" >&2; exit 2; fi
      echo "= $nome (ja aplicado)"; continue
    fi
    # ordenacao: um arquivo novo nao pode ficar antes do ultimo ja aplicado do mesmo conjunto (migracoes x seeds)
    if [ "$prefixo" = "seeds/" ]; then
      ultimo="$(psql_dba -Atc "SELECT max(nome COLLATE \"C\") FROM public.schema_migrations WHERE nome LIKE 'seeds/%'")"
    else
      ultimo="$(psql_dba -Atc "SELECT max(nome COLLATE \"C\") FROM public.schema_migrations WHERE nome NOT LIKE 'seeds/%'")"
    fi
    if [ -n "$ultimo" ] && [[ "$nome" < "$ultimo" ]]; then
      echo "ERRO: $nome nao foi aplicado e ordena ANTES do ultimo aplicado ($ultimo): migracoes so avancam; renomeie com numero maior" >&2; exit 3
    fi
    local reg="INSERT INTO public.schema_migrations(nome, checksum) VALUES ('$nome','$sum')"
    local ctx="DO \$\$ BEGIN PERFORM set_config('app.usuario_id','1',true), set_config('app.origem','migracao',true), set_config('app.request_id','',true); END \$\$"
    local sem_tx=0
    if head -n 5 "$f" | grep -q -- '-- migrate:sem-transacao'; then sem_tx=1; fi
    if [ "$(basename "$f")" = "0000_bootstrap.sql" ]; then
      psql_dba -o /dev/null --single-transaction -f "$f" -c "$reg"
      conceder_registro
      vincular_migrador
    elif [ "$sem_tx" = "1" ]; then
      # sem transacao: o contexto e o SET ROLE valem para a sessao inteira (set_config local=false)
      local ctx_sessao="DO \$\$ BEGIN PERFORM set_config('app.usuario_id','1',false), set_config('app.origem','migracao',false), set_config('app.request_id','',false); END \$\$"
      psql_como "$MIGRATOR_USER" "$MIGRATOR_PASSWORD" -o /dev/null -c "SET ROLE erp_owner" -c "$ctx_sessao" -f "$f"
      psql_como "$MIGRATOR_USER" "$MIGRATOR_PASSWORD" -o /dev/null -c "SET ROLE erp_owner" -c "$reg"
    else
      psql_como "$MIGRATOR_USER" "$MIGRATOR_PASSWORD" -o /dev/null --single-transaction \
        -c "SET ROLE erp_owner" -c "$ctx" -f "$f" -c "$reg"
    fi
    echo "+ $nome"
  done
}
garantir_tabela
conceder_registro
case "$MODO" in
  migrations|all) aplicar_dir "${MIGRATIONS_DIR:-$PKG_DIR/migrations}" "" ;;
esac
case "$MODO" in
  seeds|all) aplicar_dir "${SEEDS_DIR:-$PKG_DIR/seeds}" "seeds/" ;;
esac
