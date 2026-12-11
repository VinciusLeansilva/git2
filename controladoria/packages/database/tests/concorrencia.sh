#!/usr/bin/env bash
# Teste de concorrencia com DUAS sessoes psql reais (dados COMITADOS em empresa propria; o banco de teste e descartavel):
#  A) fechar_mes espera o escritor em andamento e inclui no snapshot a linha que ele COMITOU;
#  B) escritor que chega depois do fechamento recebe CT001;
#  C) escritor lento (> lock_timeout de 5s) faz fechar_mes falhar com CT006 (repetivel) e o fechamento fica possivel depois.
# Variaveis: PGHOST PGPORT DB_NAME APP_USER APP_PASSWORD (ver scripts/lib.sh).
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/../scripts/lib.sh"
export DB_NAME="${TEST_DB:-$DB_NAME}"
S() { PGPASSWORD="$APP_PASSWORD" psql -X -q -At -v ON_ERROR_STOP=1 -v VERBOSITY=verbose -h "$PGHOST" -p "$PGPORT" -U "$APP_USER" -d "$DB_NAME" "$@"; }
falhas=0
ok()   { echo "ok - $1"; }
nok()  { echo "not ok - $1"; falhas=$((falhas+1)); }
SUF="$(date +%s%N | tail -c 7)"
CTX="DO \$\$ BEGIN PERFORM set_config('app.usuario_id','1',true), set_config('app.ip','10.0.0.9',true), set_config('app.origem','api',true); END \$\$;"

# ---- dados comitados
eval "$(S <<SQL
BEGIN;
$CTX
WITH g AS (INSERT INTO erp.empresas_unidades(tipo,codigo,nome) VALUES ('GRUPO','CONC_G$SUF','Grupo concorrencia') RETURNING id),
     e AS (INSERT INTO erp.empresas_unidades(tipo,parent_id,codigo,nome,cnpj) SELECT 'EMPRESA',g.id,'CONC_E$SUF','Empresa concorrencia','00000000000191' FROM g RETURNING id),
     c AS (INSERT INTO erp.centros_custo(codigo,nome,empresa_id) SELECT 'CONC_C$SUF','CC conc',e.id FROM e RETURNING id),
     p AS (INSERT INTO erp.plano_contas(codigo_estrutural,nome,tipo,analitica) VALUES ('99$SUF','Receita conc','RECEITA_BRUTA',true) RETURNING id),
     u AS (INSERT INTO erp.usuarios(nome,email,senha_hash,perfil) VALUES ('Controller conc','conc$SUF@t.com','\$argon2id\$x','CONTROLLER') RETURNING id)
SELECT format('EMP=%s CC=%s CONTA=%s CTRL=%s', e.id, c.id, p.id, u.id) FROM e, c, p, u;
COMMIT;
SQL
)"
M2="$(date -d "$(date +%Y-%m-01) -2 month" +%Y-%m-01)"
M1="$(date -d "$(date +%Y-%m-01) -1 month" +%Y-%m-01)"
escrever() {  # escrever <data_competencia> <valor> <segundos_antes_do_commit>
  S <<SQL
BEGIN;
$CTX
WITH l AS (INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento)
           VALUES ($EMP,'RECEBER','concorrencia',$CONTA,$2,'$1','$1') RETURNING id)
INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) SELECT l.id,$CC,$EMP,'VALOR',$2 FROM l;
SELECT pg_sleep($3);
COMMIT;
SQL
}
fechar() { S -c "BEGIN; DO \$\$ BEGIN PERFORM set_config('app.usuario_id','$CTRL',true), set_config('app.ip','10.0.0.9',true), set_config('app.origem','api',true); END \$\$; SELECT erp.fechar_mes($EMP,'$1','concorrencia'); COMMIT;"; }

# ---- A) fechar_mes espera o escritor em andamento
escrever "${M2}" 777.00 3 >/dev/null 2>&1 &
W=$!
sleep 1
t0=$(date +%s)
FID="$(fechar "$M2" 2>&1 | head -1)" || true
t1=$(date +%s)
wait "$W"
if [[ "$FID" =~ ^[0-9]+$ ]]; then ok "A1 fechar_mes concluiu apos esperar o escritor ($((t1-t0))s)"; else nok "A1 fechar_mes falhou: $FID"; fi
if [ $((t1-t0)) -ge 2 ]; then ok "A2 fechar_mes aguardou o commit do escritor (>= 2s)"; else nok "A2 fechar_mes nao aguardou ($((t1-t0))s)"; fi
REC="$(S -c "SELECT total_receitas FROM erp.fechamentos_mensais WHERE empresa_id=$EMP AND competencia='$M2'")"
if [ "$REC" = "777.00" ]; then ok "A3 snapshot inclui a linha comitada pelo escritor (total_receitas=777.00)"; else nok "A3 total_receitas=$REC"; fi

# ---- B) escritor tardio recebe CT001
ERR="$(escrever "${M2}" 1.00 0 2>&1 >/dev/null || true)"
if echo "$ERR" | grep -q "CT001"; then ok "B escritor apos o fechamento recebeu CT001"; else nok "B esperado CT001, obtido: $ERR"; fi

# ---- C) escritor lento => CT006
escrever "${M1}" 5.00 8 >/dev/null 2>&1 &
W=$!
sleep 1
ERR="$(fechar "$M1" 2>&1 || true)"
if echo "$ERR" | grep -q "CT006"; then ok "C1 lock_timeout => CT006 (FECHAMENTO_OCUPADO)"; else nok "C1 esperado CT006, obtido: $ERR"; fi
wait "$W"
FID="$(fechar "$M1" 2>&1 | head -1)" || true
if [[ "$FID" =~ ^[0-9]+$ ]]; then ok "C2 apos o escritor terminar o fechamento e possivel"; else nok "C2 falhou: $FID"; fi
echo "1..6"
exit $falhas
