#!/usr/bin/env bash
# Banco novo + bootstrap (dba, sem superusuario) + migracoes (erp_owner) + seeds + testes pgTAP.
# Superusuario LOCAL e usado somente para: criar o role dba, o banco de teste e o pgTAP (nao confiavel) no banco de TESTE.
# Variaveis: ver scripts/lib.sh. TEST_DB (padrao controladoria_teste). SEEDS_DEMO=0 omite demo.
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
export DB_NAME="${TEST_DB:-controladoria_teste}"
criar_ambiente_local sim

export PGHOST PGPORT TESTE_LEITURA_USER=$LEITURA_USER
cd "$PKG_DIR/tests"
rc=0
echo "== testes como $APP_USER (membro de erp_app apenas)"
PGPASSWORD="$APP_PASSWORD" pg_prove ${PROVE_ARGS:-} -h "$PGHOST" -p "$PGPORT" -U "$APP_USER" -d "$DB_NAME" t*.sql || rc=1
if ls owner/*.sql >/dev/null 2>&1; then
  echo "== testes de adulteracao como $MIGRATOR_USER (membro de erp_owner)"
  PGPASSWORD="$MIGRATOR_PASSWORD" pg_prove ${PROVE_ARGS:-} -h "$PGHOST" -p "$PGPORT" -U "$MIGRATOR_USER" -d "$DB_NAME" owner/*.sql || rc=1
fi
echo "== testes como $LEITURA_USER (membro de erp_leitura)"
PGPASSWORD="$LEITURA_PASSWORD" pg_prove ${PROVE_ARGS:-} -h "$PGHOST" -p "$PGPORT" -U "$LEITURA_USER" -d "$DB_NAME" leitura/*.sql || rc=1
if [ -x "$PKG_DIR/tests/concorrencia.sh" ] && [ "${SKIP_CONCORRENCIA:-0}" != "1" ]; then
  echo "== teste de concorrencia (duas sessoes psql)"
  APP_PASSWORD="$APP_PASSWORD" "$PKG_DIR/tests/concorrencia.sh" || rc=1
fi
if [ "$rc" = 0 ]; then echo "== RESULTADO: TODOS OS TESTES PASSARAM"; else echo "== RESULTADO: HA FALHAS"; fi
exit $rc
