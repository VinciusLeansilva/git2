#!/usr/bin/env bash
# Smoke de desempenho (brief H.10): ~200k lancamentos (+ linhas de rateio, algumas multiplas) em UMA empresa, 24 meses terminando em 2026-12,
# carregados em lotes mensais (uma transacao por mes) como erp_app, com TODOS os gatilhos ativos (vazao realista). Depois VACUUM ANALYZE,
# fechamento dos meses ate 2026-10 com erp.fechar_mes e EXPLAIN (ANALYZE, BUFFERS) de:
#   (a) DRE de 12 meses por tipo de conta x mes, lida ao vivo do indice coberto (espera Index Only Scan, Heap Fetches ~ 0);
#   (b) o mesmo, com os meses fechados lidos de fechamentos_saldos_competencia e so os abertos ao vivo (UNION ALL).
# Uso: scripts/perf.sh   (PERF_LANCAMENTOS=200000 PERF_DB=controladoria_perf; separado de test.sh)
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
export DB_NAME="${PERF_DB:-controladoria_perf}"
TOTAL="${PERF_LANCAMENTOS:-200000}"
MESES=24; ULTIMO_MES="${PERF_ULTIMO_MES:-2026-12-01}"; FECHAR_ATE="${PERF_FECHAR_ATE:-2026-10-01}"
POR_MES=$(( TOTAL / MESES ))
criar_ambiente_local nao >/dev/null
# Nota de ajuste (NAO e requisito): random_page_cost = 1.1 e apenas a calibragem usual de SSD/NVMe (o padrao 4.0 e de disco rotacional); com 4.0 o
# planejador pode preferir Seq Scan na DRE ao vivo de 12 meses (~50% da tabela). O ganho estrutural vem do snapshot (UNION ALL, consulta b), nao do parametro.
# Por padrao o smoke mede COM o ajuste de SSD; PERF_RANDOM_PAGE_COST=default mede com o padrao do servidor (4.0).
if [ "${PERF_RANDOM_PAGE_COST:-1.1}" != "default" ]; then
  psql_dba -c "ALTER DATABASE $DB_NAME SET random_page_cost = ${PERF_RANDOM_PAGE_COST:-1.1}"
  echo "tuning de SSD (opcional): random_page_cost = ${PERF_RANDOM_PAGE_COST:-1.1} (ALTER DATABASE)"
else
  echo "random_page_cost = padrao do servidor"
fi
APP() { psql_como "$APP_USER" "$APP_PASSWORD" "$@"; }
DONO() { psql_como "$MIGRATOR_USER" "$MIGRATOR_PASSWORD" "$@"; }
CTX="DO \$\$ BEGIN PERFORM set_config('app.usuario_id','1',true), set_config('app.ip','127.0.0.1',true), set_config('app.origem','api',true); END \$\$;"

EMP="$(APP -At -c "SELECT id FROM erp.empresas_unidades WHERE codigo='DEMO_MATRIZ'")"
UN="$(APP -At -c "SELECT id FROM erp.empresas_unidades WHERE codigo='DEMO_UN_SP'")"
CTRL="$(APP -At <<SQL
BEGIN; $CTX
INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Controller perf','perf@exemplo.com','\$argon2id\$x','CONTROLLER') RETURNING id;
COMMIT;
SQL
)"; CTRL="$(echo "$CTRL" | head -1)"
echo "empresa=$EMP unidade=$UN controller=$CTRL; $POR_MES lancamentos/mes x $MESES meses"

carregar_mes() {   # carregar_mes AAAA-MM-01
  APP -v ON_ERROR_STOP=1 -v m="$1" -v emp="$EMP" -v un="$UN" -v n="$POR_MES" -o /dev/null <<'SQL'
BEGIN;
DO $$ BEGIN PERFORM set_config('app.usuario_id','1',true), set_config('app.ip','127.0.0.1',true), set_config('app.origem','api',true); END $$;
CREATE TEMP TABLE _contas ON COMMIT DROP AS
  SELECT p.id, t.natureza, row_number() OVER (ORDER BY p.id) AS rn FROM erp.plano_contas p JOIN erp.plano_contas_tipos t ON t.codigo = p.tipo WHERE p.analitica;
CREATE TEMP TABLE _ccs ON COMMIT DROP AS SELECT id, row_number() OVER (ORDER BY id) - 1 AS rn FROM erp.centros_custo WHERE empresa_id = :emp AND analitico;
INSERT INTO erp.lancamentos (empresa_id, tipo, descricao, documento, plano_conta_id, valor_total, data_competencia, data_vencimento)
SELECT :emp, (CASE WHEN c.natureza = 'RECEITA' THEN 'RECEBER' ELSE 'PAGAR' END)::erp.tipo_lancamento,
       'Lancamento perf ' || g, 'PERF-' || :'m', c.id,
       (10 + ((g * 7919) % 499000) / 100.0)::numeric(15,2),
       (:'m'::date + ((g * 13) % 28)), (:'m'::date + ((g * 13) % 28) + 15)
  FROM generate_series(1, :n) g
  JOIN _contas c ON c.rn = 1 + (g * 31) % (SELECT count(*) FROM _contas);
INSERT INTO erp.lancamentos_rateio (lancamento_id, centro_custo_id, unidade_id, tipo_rateio, valor)
SELECT l.id, cc.id, CASE WHEN l.id % 2 = 0 THEN :un ELSE :emp END::bigint, 'VALOR',
       CASE WHEN k.k < q.nl THEN round(l.valor_total / q.nl, 2) ELSE l.valor_total - (q.nl - 1) * round(l.valor_total / q.nl, 2) END
  FROM erp.lancamentos l
  CROSS JOIN LATERAL (SELECT CASE WHEN l.id % 10 < 7 THEN 1 WHEN l.id % 10 < 9 THEN 2 ELSE 3 END AS nl) q
  CROSS JOIN LATERAL generate_series(1, q.nl) AS k(k)
  JOIN _ccs cc ON cc.rn = (l.id + k.k) % (SELECT count(*) FROM _ccs)
 WHERE l.documento = 'PERF-' || :'m' AND l.empresa_id = :emp;
COMMIT;
SQL
}
# gera a lista de meses (24 meses terminando em ULTIMO_MES)
MESES_LISTA=(); for ((i=MESES-1; i>=0; i--)); do MESES_LISTA+=("$(date -d "$ULTIMO_MES -$i month" +%Y-%m-01)"); done
echo "== carga: ${MESES_LISTA[0]} .. ${MESES_LISTA[-1]} (uma transacao por mes, gatilhos ativos)"
T0=$(date +%s.%N)
for m in "${MESES_LISTA[@]}"; do
  a=$(date +%s.%N); carregar_mes "$m"; b=$(date +%s.%N)
  printf '  %s: %s lancamentos em %.1fs (%.0f lancamentos/s)\n' "$m" "$POR_MES" "$(echo "$b - $a" | bc -l)" "$(echo "$POR_MES / ($b - $a)" | bc -l)"
done
T1=$(date +%s.%N)
CARGA=$(echo "$T1 - $T0" | bc -l)
NL="$(APP -At -c "SELECT count(*) FROM erp.lancamentos WHERE documento LIKE 'PERF-%'")"
NR="$(APP -At -c "SELECT count(*) FROM erp.lancamentos_rateio r JOIN erp.lancamentos l ON l.id=r.lancamento_id WHERE l.documento LIKE 'PERF-%'")"
NA="$(APP -At -c "SELECT count(*) FROM audit.audit_logs")"
printf '== carga total: %s lancamentos, %s linhas de rateio, %s linhas de auditoria em %.1fs => %.0f lancamentos/s (%.0f linhas de rateio/s)\n' \
  "$NL" "$NR" "$NA" "$CARGA" "$(echo "$NL / $CARGA" | bc -l)" "$(echo "$NR / $CARGA" | bc -l)"

echo "== VACUUM (ANALYZE) como dono"
DONO <<'SQL'
SET ROLE erp_owner;
VACUUM (ANALYZE) erp.lancamentos;
VACUUM (ANALYZE) erp.lancamentos_rateio;
VACUUM (ANALYZE) erp.plano_contas;
VACUUM (ANALYZE) erp.plano_contas_tipos;
SQL
DONO -At -c "SET ROLE erp_owner; SELECT format('%s: tabela %s, indices %s', c.relname, pg_size_pretty(pg_table_size(c.oid)), pg_size_pretty(pg_indexes_size(c.oid))) FROM pg_class c WHERE c.relname IN ('lancamentos','lancamentos_rateio') AND c.relnamespace='erp'::regnamespace" | sed 's/^/  /'

echo "== fechar_mes (meses ate $FECHAR_ATE), como CONTROLLER"
for m in "${MESES_LISTA[@]}"; do
  [[ "$m" > "$FECHAR_ATE" ]] && break
  a=$(date +%s.%N)
  APP -At -o /dev/null -c "BEGIN; DO \$\$ BEGIN PERFORM set_config('app.usuario_id','$CTRL',true), set_config('app.ip','127.0.0.1',true), set_config('app.origem','api',true); END \$\$; SELECT erp.fechar_mes($EMP,'$m','perf'); COMMIT;"
  b=$(date +%s.%N); printf '  fechar_mes %s: %.2fs\n' "$m" "$(echo "$b - $a" | bc -l)"
done
DONO <<'SQL'
SET ROLE erp_owner;
VACUUM (ANALYZE) erp.fechamentos_saldos_competencia;
VACUUM (ANALYZE) erp.fechamentos_saldos_caixa;
VACUUM (ANALYZE) erp.fechamentos_mensais;
VACUUM (ANALYZE) erp.lancamentos_rateio;
SQL

JAN="$(date -d "$ULTIMO_MES -11 month" +%Y-%m-01)"
echo "== (a) DRE de 12 meses ($JAN..$ULTIMO_MES) por tipo x mes, AO VIVO do indice coberto"
QA="SELECT t.codigo AS tipo, r.competencia, sum(r.valor_assinado) AS valor
      FROM erp.lancamentos_rateio r JOIN erp.plano_contas p ON p.id = r.plano_conta_id JOIN erp.plano_contas_tipos t ON t.codigo = p.tipo
     WHERE r.empresa_id = $EMP AND r.vigente AND r.competencia BETWEEN '$JAN' AND '$ULTIMO_MES' GROUP BY 1, 2"
for i in 1 2; do APP -At -o /dev/null -c "$QA"; done    # aquece o cache
APP -c "EXPLAIN (ANALYZE, BUFFERS, COSTS OFF) $QA ORDER BY 2, 1"
echo "== (b) mesmos 12 meses: fechados ($JAN..$FECHAR_ATE) do snapshot + abertos ao vivo (UNION ALL)"
QB="SELECT t.codigo AS tipo, u.competencia, sum(u.valor) AS valor
      FROM (SELECT s.plano_conta_id, s.competencia, s.valor FROM erp.fechamentos_saldos_competencia s
             WHERE s.empresa_id = $EMP AND s.competencia BETWEEN '$JAN' AND '$FECHAR_ATE'
            UNION ALL
            SELECT r.plano_conta_id, r.competencia, r.valor_assinado FROM erp.lancamentos_rateio r
             WHERE r.empresa_id = $EMP AND r.vigente AND r.competencia > '$FECHAR_ATE' AND r.competencia <= '$ULTIMO_MES') u
      JOIN erp.plano_contas p ON p.id = u.plano_conta_id JOIN erp.plano_contas_tipos t ON t.codigo = p.tipo GROUP BY 1, 2"
for i in 1 2; do APP -At -o /dev/null -c "$QB"; done
APP -c "EXPLAIN (ANALYZE, BUFFERS, COSTS OFF) $QB ORDER BY 2, 1"
IGUAIS="$(APP -At -c "SELECT NOT EXISTS (SELECT 1 FROM ($QA) a FULL JOIN ($QB) b USING (tipo, competencia) WHERE a.valor IS DISTINCT FROM b.valor)")"
echo "== (a) e (b) retornam os mesmos valores? $IGUAIS"
