#!/usr/bin/env bash
# Funcoes comuns dos scripts. Configuracao por variaveis de ambiente (todas com padrao para o cluster local).
#   PGHOST/PGPORT              servidor (padrao 127.0.0.1:5432)
#   DB_NAME                    banco de dados alvo
#   DBA_USER / DBA_PASSWORD    role "dba": LOGIN CREATEROLE NOSUPERUSER, dono do banco (roda 0000_bootstrap.sql)
#   MIGRATOR_USER / MIGRATOR_PASSWORD  login membro de erp_owner (roda 0001+ com SET ROLE erp_owner)
#   APP_USER / APP_PASSWORD    login membro de erp_app (somente testes/perf; a API usara o seu proprio)
#   SUPER_PSQL                 comando psql de superusuario LOCAL (somente test.sh/perf.sh criam banco/roles com ele)
set -euo pipefail
export PGHOST="${PGHOST:-127.0.0.1}"
export PGPORT="${PGPORT:-5432}"
DB_NAME="${DB_NAME:-controladoria}"
DBA_USER="${DBA_USER:-erp_dba}"
DBA_PASSWORD="${DBA_PASSWORD:-}"
MIGRATOR_USER="${MIGRATOR_USER:-erp_migrador}"
MIGRATOR_PASSWORD="${MIGRATOR_PASSWORD:-}"
APP_USER="${APP_USER:-erp_teste}"
APP_PASSWORD="${APP_PASSWORD:-}"
SUPER_PSQL="${SUPER_PSQL:-runuser -u postgres -- env -u PGHOST psql -X -v ON_ERROR_STOP=1 -q}"
PKG_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# psql_como <usuario> <senha> <args...>
psql_como() {
  local u="$1" p="$2"; shift 2
  PGPASSWORD="$p" psql -X -q -v ON_ERROR_STOP=1 -h "$PGHOST" -p "$PGPORT" -U "$u" -d "$DB_NAME" "$@"
}
psql_dba() { psql_como "$DBA_USER" "$DBA_PASSWORD" "$@"; }

senha_aleatoria() { head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 20; }

# criar_ambiente_local: banco NOVO ($DB_NAME) com bootstrap (dba sem superusuario), migracoes (erp_owner), seeds e logins de teste.
# ATENCAO: roles sao globais ao cluster: os bancos descartaveis controladoria_teste e controladoria_perf (e $DB_NAME) sao recriados juntos;
# rode test.sh e perf.sh um de cada vez. Superusuario LOCAL e usado somente para criar o role dba, o banco e o pgTAP (extensao nao confiavel) no banco descartavel.
criar_ambiente_local() {
  local com_pgtap="${1:-sim}"
  DBA_PASSWORD="$(senha_aleatoria)"; MIGRATOR_PASSWORD="$(senha_aleatoria)"; APP_PASSWORD="$(senha_aleatoria)"
  LEITURA_USER="${LEITURA_USER:-erp_teste_leitura}"; LEITURA_PASSWORD="$(senha_aleatoria)"
  export DBA_PASSWORD MIGRATOR_PASSWORD APP_PASSWORD LEITURA_PASSWORD LEITURA_USER
  echo "== preparando banco $DB_NAME (superusuario local)"
  $SUPER_PSQL -d postgres <<SQL
DROP DATABASE IF EXISTS controladoria_teste WITH (FORCE);
DROP DATABASE IF EXISTS controladoria_perf WITH (FORCE);
DROP DATABASE IF EXISTS $DB_NAME WITH (FORCE);
DROP ROLE IF EXISTS $APP_USER, $LEITURA_USER, $MIGRATOR_USER, $DBA_USER, erp_app, erp_leitura, erp_owner;
CREATE ROLE $DBA_USER LOGIN CREATEROLE NOSUPERUSER NOCREATEDB PASSWORD '$DBA_PASSWORD';
CREATE ROLE $MIGRATOR_USER LOGIN NOSUPERUSER PASSWORD '$MIGRATOR_PASSWORD';
CREATE DATABASE $DB_NAME OWNER $DBA_USER;
SQL
  if [ "$com_pgtap" = "sim" ]; then
    $SUPER_PSQL -d "$DB_NAME" <<SQL
CREATE SCHEMA tap; CREATE EXTENSION pgtap SCHEMA tap;
GRANT USAGE ON SCHEMA tap TO PUBLIC;
SQL
  fi
  echo "== bootstrap + migracoes + seeds"
  "$PKG_DIR/scripts/migrate.sh" all
  echo "== logins de teste (criados pelo dba)"
  psql_dba <<SQL
SET createrole_self_grant = 'set, inherit';
CREATE ROLE $APP_USER LOGIN NOSUPERUSER PASSWORD '$APP_PASSWORD' IN ROLE erp_app;
CREATE ROLE $LEITURA_USER LOGIN NOSUPERUSER PASSWORD '$LEITURA_PASSWORD' IN ROLE erp_leitura;
ALTER ROLE $APP_USER SET search_path = tap, erp, ext;
ALTER ROLE $LEITURA_USER SET search_path = tap, erp, ext;
SQL
}
