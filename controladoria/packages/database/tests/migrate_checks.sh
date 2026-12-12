#!/usr/bin/env bash
# M7: verificacoes de scripts/migrate.sh contra o banco de teste ja migrado (diretorios temporarios de migracoes):
#  1) reaplicar = idempotente; 2) arquivo alterado => exit 2; 3) arquivo novo que ordena ANTES do ultimo aplicado => exit 3;
#  4) "-- migrate:sem-transacao" permite CREATE INDEX CONCURRENTLY (e sem o cabecalho o mesmo arquivo falha);
#  5) lock de execucao: segunda execucao com o lock ocupado => exit 4.
# Variaveis: as de scripts/lib.sh (DBA_PASSWORD, MIGRATOR_PASSWORD...), DB_NAME.
set -uo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/../scripts/lib.sh"
set +e
export DB_NAME="${TEST_DB:-$DB_NAME}"
falhas=0; n=0
ok()  { n=$((n+1)); echo "ok $n - $1"; }
nok() { n=$((n+1)); echo "not ok $n - $1"; falhas=$((falhas+1)); }
T="$(mktemp -d)"; trap 'rm -rf "$T"; kill $BG 2>/dev/null || true' EXIT
mkdir "$T/mig" "$T/seeds"; cp "$PKG_DIR"/migrations/*.sql "$T/mig/"; cp "$PKG_DIR"/seeds/*.sql "$T/seeds/"
M() { MIGRATIONS_DIR="$T/mig" SEEDS_DIR="$T/seeds" MIGRATE_LOCK_TIMEOUT=3 "$PKG_DIR/scripts/migrate.sh" "${1:-all}" >"$T/out" 2>&1; echo $?; }

rc="$(M)"; if [ "$rc" = 0 ] && ! grep -q '^+ ' "$T/out"; then ok "reaplicar migracoes/seeds ja aplicados e idempotente (nada novo)"; else nok "reaplicar: rc=$rc $(cat "$T/out")"; fi

echo "-- alterado" >> "$T/mig/0012_indices.sql"
rc="$(M migrations)"; if [ "$rc" = 2 ] && grep -q 'checksum difere' "$T/out"; then ok "arquivo ja aplicado e alterado => exit 2"; else nok "alterado: rc=$rc $(cat "$T/out")"; fi
cp "$PKG_DIR/migrations/0012_indices.sql" "$T/mig/0012_indices.sql"

echo "SELECT 1;" > "$T/mig/0005a_antes.sql"
rc="$(M migrations)"; if [ "$rc" = 3 ] && grep -q 'ordena ANTES' "$T/out"; then ok "arquivo novo que ordena antes do ultimo aplicado => exit 3"; else nok "ordem: rc=$rc $(cat "$T/out")"; fi
rm "$T/mig/0005a_antes.sql"

echo "CREATE INDEX CONCURRENTLY IF NOT EXISTS ix_teste_migrate ON erp.fechamentos_mensais (observacao);" > "$T/mig/0014_com_tx.sql"
rc="$(M migrations)"; if [ "$rc" != 0 ] && grep -qi 'CONCURRENTLY cannot run inside a transaction block' "$T/out"; then ok "CREATE INDEX CONCURRENTLY dentro da transacao padrao falha (sem o cabecalho)"; else nok "com_tx: rc=$rc $(cat "$T/out")"; fi
rm "$T/mig/0014_com_tx.sql"
printf -- '-- migrate:sem-transacao\nCREATE INDEX CONCURRENTLY IF NOT EXISTS ix_teste_migrate ON erp.fechamentos_mensais (observacao);\n' > "$T/mig/0014_sem_tx.sql"
rc="$(M migrations)"; v="$(psql_dba -Atc "SELECT indisvalid FROM pg_index WHERE indexrelid='erp.ix_teste_migrate'::regclass" 2>&1)"
if [ "$rc" = 0 ] && [ "$v" = "t" ]; then ok "cabecalho -- migrate:sem-transacao: CREATE INDEX CONCURRENTLY aplicado e valido"; else nok "sem_tx: rc=$rc valido=$v $(cat "$T/out")"; fi
rc="$(M migrations)"; if [ "$rc" = 0 ] && grep -q '0014_sem_tx.sql (ja aplicado)' "$T/out"; then ok "arquivo sem-transacao fica registrado (segunda execucao o ignora)"; else nok "sem_tx registro: rc=$rc $(cat "$T/out")"; fi

# lock de execucao: outra sessao segura pg_advisory_lock
PGPASSWORD="$DBA_PASSWORD" psql -X -q -At -h "$PGHOST" -p "$PGPORT" -U "$DBA_USER" -d "$DB_NAME" -c "SELECT pg_advisory_lock(7302001); SELECT pg_sleep(15)" >/dev/null 2>&1 &
BG=$!
sleep 1
rc="$(M migrations)"; if [ "$rc" = 4 ]; then ok "lock de execucao ocupado => exit 4 (duas migracoes nao rodam juntas)"; else nok "lock: rc=$rc $(cat "$T/out")"; fi
kill $BG 2>/dev/null || true; wait $BG 2>/dev/null || true
psql_dba -Atc "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE usename='$DBA_USER' AND query LIKE '%pg_advisory_lock(7302001)%' AND pid <> pg_backend_pid()" >/dev/null 2>&1; sleep 1
rc="$(M migrations)"; if [ "$rc" = 0 ]; then ok "lock liberado: migrate.sh volta a executar"; else nok "pos-lock: rc=$rc $(cat "$T/out")"; fi

psql_dba -c "DROP INDEX IF EXISTS erp.ix_teste_migrate" >/dev/null 2>&1 || true
echo "1..$n"
exit $falhas
