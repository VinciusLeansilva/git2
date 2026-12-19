#!/usr/bin/env bash
# Teste de concorrencia com DUAS sessoes psql reais (dados COMITADOS em empresa propria; o banco de teste e descartavel):
#  A) fechar_mes espera o escritor em andamento e inclui no snapshot a linha que ele COMITOU;
#  B) escritor que chega depois do fechamento recebe CT001;
#  C) escritor lento (> lock_timeout de 5s) faz fechar_mes falhar com CT006 (repetivel) e o fechamento fica possivel depois.
#  D) conciliacao (H3): desfazer (UPDATE) e conciliar (INSERT) a mesma transacao de extrato se serializam pelo lock da LINHA da transacao,
#     tomado ANTES das validacoes e do recalculo de status; o status final e coerente com as conciliacoes ativas.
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
# ---- D) H3: lock da transacao do extrato antes de validar/recalcular (INSERT x UPDATE concorrentes)
CUR="$(date +%Y-%m-01)"
eval "$(S <<SQL
BEGIN;
$CTX
INSERT INTO erp.contas_bancarias(empresa_id,descricao,tipo,data_saldo_inicial) VALUES ($EMP,'Caixa conc H3','CAIXA','2020-01-01') RETURNING id \gset b_
INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento) VALUES ($EMP,'RECEBER','h3 um',$CONTA,100,'$CUR','$CUR') RETURNING id \gset l1_
INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento) VALUES ($EMP,'RECEBER','h3 dois',$CONTA,100,'$CUR','$CUR') RETURNING id \gset l2_
INSERT INTO erp.lancamentos(empresa_id,tipo,descricao,plano_conta_id,valor_total,data_competencia,data_vencimento) VALUES ($EMP,'RECEBER','h3 tres',$CONTA,100,'$CUR','$CUR') RETURNING id \gset l3_
INSERT INTO erp.lancamentos_rateio(lancamento_id,centro_custo_id,unidade_id,tipo_rateio,valor) VALUES (:l1_id,$CC,$EMP,'VALOR',100),(:l2_id,$CC,$EMP,'VALOR',100),(:l3_id,$CC,$EMP,'VALOR',100);
INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor) VALUES (:l1_id,'BANCARIA',:b_id,'$CUR',100) RETURNING id \gset q1_
INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor) VALUES (:l2_id,'BANCARIA',:b_id,'$CUR',100) RETURNING id \gset q2_
INSERT INTO erp.lancamentos_liquidacoes(lancamento_id,forma,conta_bancaria_id,data_pagamento,valor) VALUES (:l3_id,'BANCARIA',:b_id,'$CUR',100) RETURNING id \gset q3_
INSERT INTO erp.extratos_importacoes(conta_bancaria_id,formato,arquivo_nome,arquivo_sha256,data_inicio,data_fim,qtd_transacoes) VALUES (:b_id,'CSV','h3.csv',decode(md5('h3$SUF')||md5('x$SUF'),'hex'),'$CUR','$CUR',2) RETURNING id \gset i_
INSERT INTO erp.extratos_transacoes(importacao_id,conta_bancaria_id,fitid,data_movimento,valor,descricao) VALUES (:i_id,:b_id,'F1','$CUR',100,'h3 t1') RETURNING id \gset t1_
INSERT INTO erp.extratos_transacoes(importacao_id,conta_bancaria_id,fitid,data_movimento,valor,descricao) VALUES (:i_id,:b_id,'F2','$CUR',100,'h3 t2') RETURNING id \gset t2_
INSERT INTO erp.conciliacoes(extrato_transacao_id,liquidacao_id,valor) VALUES (:t1_id,:q1_id,100) RETURNING id \gset c1_
INSERT INTO erp.conciliacoes(extrato_transacao_id,liquidacao_id,valor) VALUES (:t2_id,:q3_id,100) RETURNING id \gset c2_
COMMIT;
\echo T1=:t1_id Q2=:q2_id C1=:c1_id C2=:c2_id
SQL
)"
ST0="$(S -c "SELECT status FROM erp.extratos_transacoes WHERE id=$T1")"
# A: desfaz duas conciliacoes em UM UPDATE (a 2a linha demora 3s: as AFTER triggers so rodam no fim do comando)
( S <<SQL >/dev/null 2>&1
BEGIN;
$CTX
UPDATE erp.conciliacoes SET ativo=false, desfeita_motivo='desfeita para teste de concorrencia'
 || (CASE WHEN id=$C2 AND pg_sleep(3) IS NOT NULL THEN '' ELSE '' END) WHERE id IN ($C1, $C2);
COMMIT;
SQL
) &
WA=$!
sleep 1
# B: concilia outra liquidacao com a MESMA transacao T1 e segura a transacao aberta por mais 3s
OUT="$(S <<SQL 2>&1
BEGIN;
$CTX
SELECT clock_timestamp() AS t0 \gset
INSERT INTO erp.conciliacoes(extrato_transacao_id,liquidacao_id,valor) VALUES ($T1,$Q2,100);
SELECT extract(epoch FROM clock_timestamp() - :'t0'::timestamptz) AS esperou \gset
SELECT pg_sleep(3);
COMMIT;
\echo ESPEROU=:esperou
SQL
)"
wait "$WA"
ESP="$(echo "$OUT" | sed -n 's/^ESPEROU=//p')"
if [ -n "$ESP" ] && awk "BEGIN{exit !($ESP >= 1.5)}"; then ok "D1 INSERT de conciliacao aguardou o UPDATE concorrente (lock da transacao do extrato antes das validacoes; esperou ${ESP}s)"; else nok "D1 o INSERT nao aguardou (esperou=${ESP:-?}s): $OUT"; fi
FIN="$(S -c "SELECT status::text || '/' || erp.status_derivado_transacao(id)::text FROM erp.extratos_transacoes WHERE id=$T1")"
if [ "$FIN" = "CONCILIADO/CONCILIADO" ]; then ok "D2 status armazenado = status derivado das conciliacoes ativas ($FIN)"; else nok "D2 status inconsistente: $FIN (inicial $ST0)"; fi
echo "1..8"
exit $falhas
