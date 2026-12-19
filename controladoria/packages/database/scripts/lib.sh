#!/usr/bin/env bash
# Funcoes comuns dos scripts. Configuracao por variaveis de ambiente (todas com padrao para o cluster local).
#   PGHOST/PGPORT              servidor (padrao 127.0.0.1:5432)
#   DB_NAME                    banco de dados alvo
#   DBA_USER / DBA_PASSWORD    role "dba": LOGIN CREATEROLE NOSUPERUSER, dono do banco (roda 0000_bootstrap.sql)
#   MIGRATOR_USER / MIGRATOR_PASSWORD  login membro de erp_owner (roda 0001+ com SET ROLE erp_owner)
#   APP_USER / APP_PASSWORD    login membro de erp_app (somente testes/perf; a API usara o seu proprio)
#   SUPER_PSQL                 comando psql de superusuario LOCAL (somente test.sh/perf.sh criam banco/roles com ele); separado em
#                              palavras (sem eval/aspas): nao use metacaracteres de shell dentro dele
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
LEITURA_USER="${LEITURA_USER:-erp_teste_leitura}"
JOB_USER="${JOB_USER:-erp_teste_job}"
ADMIN_USER="${ADMIN_USER:-erp_teste_admin}"
APPONLY_USER="${APPONLY_USER:-erp_teste_app}"
read -r -a SUPER_PSQL <<< "${SUPER_PSQL:-runuser -u postgres -- env -u PGHOST psql -X -v ON_ERROR_STOP=1 -q}"   # array: invocado como "${SUPER_PSQL[@]}"
PKG_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# psql_como <usuario> <senha> <args...>
psql_como() {
  local u="$1" p="$2"; shift 2
  PGPASSWORD="$p" psql -X -q -v ON_ERROR_STOP=1 -h "$PGHOST" -p "$PGPORT" -U "$u" -d "$DB_NAME" "$@"
}
psql_dba() { psql_como "$DBA_USER" "$DBA_PASSWORD" "$@"; }

# rejeita senhas de exemplo do .env.example (troque-*, changeme, example...) e senhas vazias/curtas em ambientes reais
rejeitar_senha_placeholder() {   # <nome-da-variavel> <valor>
  local nome="$1" v="$2"
  if [ -z "$v" ]; then echo "ERRO: $nome nao definida" >&2; exit 1; fi
  if printf '%s' "$v" | grep -Eiq '^(troque|change|changeme|example|exemplo|placeholder|senha|password|secret|admin|postgres)([-_ ]|$)' || [ "${#v}" -lt 12 ]; then
    echo "ERRO: $nome parece uma senha de exemplo/fraca (.env.example); defina uma senha real com 12+ caracteres" >&2; exit 1
  fi
}
exigir_senhas_reais() {
  rejeitar_senha_placeholder DBA_PASSWORD "$DBA_PASSWORD"
  rejeitar_senha_placeholder MIGRATOR_PASSWORD "$MIGRATOR_PASSWORD"
}

senha_aleatoria() { head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 20; }

# criar_ambiente_local: banco NOVO ($DB_NAME) com bootstrap (dba sem superusuario), migracoes (erp_owner), seeds e logins de teste.
# ATENCAO: roles sao globais ao cluster: os bancos descartaveis controladoria_teste e controladoria_perf (e $DB_NAME) sao recriados juntos;
# rode test.sh e perf.sh um de cada vez. Superusuario LOCAL e usado somente para criar o role dba, o banco e o pgTAP (extensao nao confiavel) no banco descartavel.
criar_ambiente_local() {
  local com_pgtap="${1:-sim}"
  # destrutivo: so banco descartavel. Recusa qualquer nome que nao termine em _teste ou _perf.
  case "$DB_NAME" in
    *_teste|*_perf) ;;
    *) echo "ERRO: DB_NAME='$DB_NAME' nao termina em _teste/_perf: criar_ambiente_local recusa derrubar este banco" >&2; exit 1 ;;
  esac
  DBA_PASSWORD="$(senha_aleatoria)"; MIGRATOR_PASSWORD="$(senha_aleatoria)"; APP_PASSWORD="$(senha_aleatoria)"
  LEITURA_PASSWORD="$(senha_aleatoria)"
  export DBA_PASSWORD MIGRATOR_PASSWORD APP_PASSWORD LEITURA_PASSWORD LEITURA_USER JOB_USER ADMIN_USER APPONLY_USER
  echo "== preparando banco $DB_NAME (superusuario local)"
  "${SUPER_PSQL[@]}" -d postgres <<SQL
DROP DATABASE IF EXISTS controladoria_teste WITH (FORCE);
DROP DATABASE IF EXISTS controladoria_perf WITH (FORCE);
DROP DATABASE IF EXISTS $DB_NAME WITH (FORCE);
DO \$\$ BEGIN IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '$DBA_USER') THEN EXECUTE 'REVOKE SET ON PARAMETER temp_file_limit FROM $DBA_USER'; END IF; END \$\$;
DROP ROLE IF EXISTS $APP_USER, $LEITURA_USER, $JOB_USER, $ADMIN_USER, $APPONLY_USER, $MIGRATOR_USER, $DBA_USER, erp_app, erp_leitura, erp_job, erp_admin, erp_owner;
CREATE ROLE $DBA_USER LOGIN CREATEROLE NOSUPERUSER NOCREATEDB PASSWORD '$DBA_PASSWORD';
CREATE ROLE $MIGRATOR_USER LOGIN NOSUPERUSER PASSWORD '$MIGRATOR_PASSWORD';
CREATE DATABASE $DB_NAME OWNER $DBA_USER;
SQL
  if [ "$com_pgtap" = "sim" ]; then
    "${SUPER_PSQL[@]}" -d "$DB_NAME" <<SQL
CREATE SCHEMA tap; CREATE EXTENSION pgtap SCHEMA tap;
GRANT USAGE ON SCHEMA tap TO PUBLIC;
SQL
  fi
  echo "== bootstrap + migracoes + seeds"
  "$PKG_DIR/scripts/migrate.sh" all
  echo "== hardening de superusuario (advisory locks, large objects)"
  "${SUPER_PSQL[@]}" -d "$DB_NAME" -v "dba_role=$DBA_USER" < "$PKG_DIR/scripts/hardening-superusuario.sql"
  echo "== logins de teste (criados pelo dba) com timeouts de papel"
  psql_dba <<SQL
SET createrole_self_grant = 'set, inherit';
-- erp_teste = uniao erp_app + erp_admin (as fixtures criam usuarios); os testes de privilegio usam SET LOCAL ROLE ou os logins abaixo
CREATE ROLE $APP_USER LOGIN NOSUPERUSER PASSWORD '$APP_PASSWORD' IN ROLE erp_app, erp_admin CONNECTION LIMIT 20;
CREATE ROLE $APPONLY_USER LOGIN NOSUPERUSER PASSWORD '$APP_PASSWORD' IN ROLE erp_app CONNECTION LIMIT 10;
CREATE ROLE $ADMIN_USER LOGIN NOSUPERUSER PASSWORD '$APP_PASSWORD' IN ROLE erp_admin CONNECTION LIMIT 10;
CREATE ROLE $JOB_USER LOGIN NOSUPERUSER PASSWORD '$APP_PASSWORD' IN ROLE erp_job CONNECTION LIMIT 5;
CREATE ROLE $LEITURA_USER LOGIN NOSUPERUSER PASSWORD '$LEITURA_PASSWORD' IN ROLE erp_leitura CONNECTION LIMIT 10;
DO \$\$ DECLARE u text; BEGIN
  FOREACH u IN ARRAY ARRAY['$APP_USER','$APPONLY_USER','$ADMIN_USER','$JOB_USER','$LEITURA_USER'] LOOP
    -- limites de papel (ver docs/modelo-dados.md, "Logins"): nenhum login fica sem teto de tempo/disco
    EXECUTE format('ALTER ROLE %I SET statement_timeout = %L', u, '60s');
    EXECUTE format('ALTER ROLE %I SET idle_in_transaction_session_timeout = %L', u, '30s');
    EXECUTE format('ALTER ROLE %I SET lock_timeout = %L', u, '10s');
    EXECUTE format('ALTER ROLE %I SET temp_file_limit = %L', u, '1GB');
    EXECUTE format('ALTER ROLE %I SET search_path = tap, erp, ext', u);
  END LOOP;
END \$\$;
SQL
}
