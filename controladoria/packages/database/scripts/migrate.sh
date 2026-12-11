#!/usr/bin/env bash
# Aplica migracoes (forward-only) e seeds. Uso: migrate.sh [migrations|seeds|all]   (padrao: migrations)
#  - cada arquivo roda em UMA transacao (psql --single-transaction) e e registrado em public.schema_migrations
#    com checksum sha256 na mesma transacao; arquivo ja aplicado e alterado => recusa (erro).
#  - 0000_bootstrap.sql roda como DBA_USER (CREATEROLE, sem superusuario); os demais como MIGRATOR_USER
#    com SET ROLE erp_owner (todo objeto fica com dono erp_owner).
#  - contexto de auditoria nas migracoes/seeds: set_config local a transacao => usuario 1 (Sistema), origem 'migracao'.
#  - SEEDS_DEMO=0 pula os seeds de demonstracao (0002+).
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
MODO="${1:-migrations}"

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
  local dir="$1" prefixo="$2" f nome sum gravado
  for f in $(ls "$dir"/*.sql 2>/dev/null | sort); do
    nome="${prefixo}$(basename "$f")"
    if [ "${SEEDS_DEMO:-1}" = "0" ] && [ "$prefixo" = "seeds/" ] && [ "$(basename "$f")" != "0001_sistema.sql" ]; then continue; fi
    sum="$(sha256sum "$f" | cut -d' ' -f1)"
    gravado="$(psql_dba -Atc "SELECT checksum FROM public.schema_migrations WHERE nome='$nome'")"
    if [ -n "$gravado" ]; then
      if [ "$gravado" != "$sum" ]; then echo "ERRO: $nome ja aplicado mas foi alterado (checksum difere)" >&2; exit 2; fi
      echo "= $nome (ja aplicado)"; continue
    fi
    local reg="INSERT INTO public.schema_migrations(nome, checksum) VALUES ('$nome','$sum')"
    local ctx="DO \$\$ BEGIN PERFORM set_config('app.usuario_id','1',true), set_config('app.origem','migracao',true), set_config('app.request_id','',true); END \$\$"
    if [ "$(basename "$f")" = "0000_bootstrap.sql" ]; then
      psql_dba -o /dev/null --single-transaction -f "$f" -c "$reg"
      conceder_registro
      vincular_migrador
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
  migrations|all) aplicar_dir "$PKG_DIR/migrations" "" ;;
esac
case "$MODO" in
  seeds|all) aplicar_dir "$PKG_DIR/seeds" "seeds/" ;;
esac
