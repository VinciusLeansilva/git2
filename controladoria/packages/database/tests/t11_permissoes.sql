-- t11: matriz de privilegios (erp_app / erp_leitura / PUBLIC), inativacao de cadastros restantes, identidade e funcoes
BEGIN;
\ir _ctx.sql
SELECT plan(24);
\ir _fixture.sql
\ir _helpers.sql

-- erp_app: DELETE somente nos vinculos e nas sessoes
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace='erp'::regnamespace AND c.relkind='r'
   AND c.relname NOT IN ('usuarios_unidades_acesso','usuarios_centros_custo_acesso','sessoes_refresh') AND has_table_privilege('erp_app', c.oid, 'DELETE')$$, 'erp_app sem DELETE (exceto vinculos de escopo e sessoes)');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace='erp'::regnamespace AND c.relkind='r'
   AND (has_table_privilege('erp_app', c.oid, 'TRUNCATE') OR has_table_privilege('erp_app', c.oid, 'REFERENCES') OR has_table_privilege('erp_app', c.oid, 'TRIGGER'))$$, 'erp_app sem TRUNCATE/REFERENCES/TRIGGER');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace='erp'::regnamespace AND c.relname IN ('lancamentos_liquidacoes','transferencias','extratos_importacoes','fechamentos_mensais','fechamentos_saldos_competencia','fechamentos_saldos_caixa','plano_contas_tipos')
   AND has_table_privilege('erp_app', c.oid, 'UPDATE')$$, 'tabelas INSERT-ONLY/snapshots/tipos: sem UPDATE para erp_app');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace='erp'::regnamespace AND c.relname IN ('fechamentos_mensais','fechamentos_saldos_competencia','fechamentos_saldos_caixa','plano_contas_tipos')
   AND has_table_privilege('erp_app', c.oid, 'INSERT')$$, 'fechamentos_* e plano_contas_tipos: sem INSERT para erp_app');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace IN ('audit'::regnamespace) AND c.relkind IN ('r','p')
   AND (has_table_privilege('erp_app', c.oid, 'INSERT') OR has_table_privilege('erp_app', c.oid, 'UPDATE') OR has_table_privilege('erp_app', c.oid, 'DELETE') OR has_table_privilege('erp_app', c.oid, 'TRUNCATE'))$$, 'erp_app nao escreve em nenhuma tabela de audit');
SELECT ok(has_table_privilege('erp_app','audit.audit_logs','SELECT'), 'erp_app le a trilha');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace IN ('erp'::regnamespace,'audit'::regnamespace) AND c.relkind IN ('r','p','S')
   AND (has_table_privilege('public', c.oid, 'SELECT') OR has_table_privilege('public', c.oid, 'INSERT'))$$, 'PUBLIC sem acesso a tabelas');
SELECT ok(NOT has_schema_privilege('public','erp','USAGE') AND NOT has_schema_privilege('public','audit','USAGE'), 'PUBLIC sem USAGE nos schemas');
SELECT ok(has_schema_privilege('erp_app','audit','USAGE') AND NOT has_schema_privilege('erp_leitura','audit','USAGE'), 'erp_leitura sem acesso ao schema audit');
SELECT ok(NOT has_column_privilege('erp_leitura','erp.usuarios','senha_hash','SELECT') AND has_column_privilege('erp_leitura','erp.usuarios','nome','SELECT'), 'erp_leitura: usuarios sem senha_hash');
SELECT ok(NOT has_table_privilege('erp_leitura','erp.sessoes_refresh','SELECT'), 'erp_leitura sem sessoes_refresh');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace='erp'::regnamespace AND c.relkind='r' AND (has_table_privilege('erp_leitura', c.oid, 'INSERT') OR has_table_privilege('erp_leitura', c.oid, 'UPDATE') OR has_table_privilege('erp_leitura', c.oid, 'DELETE'))$$, 'erp_leitura so le');
SELECT ok(has_function_privilege('erp_app','erp.fechar_mes(bigint,date,text)','EXECUTE') AND NOT has_function_privilege('erp_leitura','erp.fechar_mes(bigint,date,text)','EXECUTE') AND NOT has_function_privilege('public','erp.fechar_mes(bigint,date,text)','EXECUTE'), 'fechar_mes: apenas erp_app');
SELECT ok(NOT has_function_privilege('erp_app','erp.anexar_padrao(regclass,text,text,text,text,boolean)','EXECUTE'), 'helper de migracao nao executavel pela aplicacao');
SELECT ok(has_function_privilege('erp_app','audit.registrar_evento(text,text,text,jsonb)','EXECUTE') AND NOT has_function_privilege('erp_app','audit.selar()','EXECUTE'), 'erp_app executa registrar_evento e NAO selar (somente erp_job)');
SELECT is((SELECT array_agg(proname::text ORDER BY proname) FROM pg_proc p WHERE p.pronamespace IN ('erp'::regnamespace,'audit'::regnamespace) AND p.prosecdef),
   ARRAY['_registrar_evento','fechar_mes','fn_registrar_alteracao','garantir_particoes','particao_default_com_linhas','registrar_evento','selar','travar_orcamento','travar_periodo','travar_periodo_exclusivo','verificar_selos']::text[], 'lista fechada de SECURITY DEFINER');

-- inativacao de cadastros restantes (contas bancarias, politicas) e reativacao
SELECT throws_ok($$UPDATE erp.contas_bancarias SET ativo=false WHERE id=(SELECT id FROM fx WHERE k='BA')$$, 'CT005', NULL, 'conta bancaria: inativar exige motivo');
UPDATE erp.contas_bancarias SET ativo=false, motivo_inativacao='conta encerrada pelo banco' WHERE id=pg_temp.id('BA');
SELECT is((SELECT concat_ws('/', ativo, inativado_por, erp.motivo_valido(motivo_inativacao)) FROM erp.contas_bancarias WHERE id=pg_temp.id('BA')), 'f/1/t', 'conta inativada com ator e motivo');
UPDATE erp.contas_bancarias SET ativo=true WHERE id=pg_temp.id('BA');
SELECT is((SELECT concat_ws('/', ativo, motivo_inativacao, inativado_por) FROM erp.contas_bancarias WHERE id=pg_temp.id('BA')), 't', 'reativacao limpa campos');
SELECT is((SELECT count(*)::int FROM audit.audit_logs WHERE tabela='contas_bancarias' AND registro_id=pg_temp.id('BA')::text AND acao IN ('INATIVACAO','REATIVACAO')), 2, 'inativacao e reativacao auditadas');
INSERT INTO erp.orcamento_politicas(empresa_id,modo) VALUES (pg_temp.id('EA'),'ALERTA');
SELECT throws_ok($$UPDATE erp.orcamento_politicas SET ativo=false, motivo_inativacao='abc'$$, 'CT005', NULL, 'politica: motivo curto');
SELECT lives_ok($$UPDATE erp.orcamento_politicas SET ativo=false, motivo_inativacao='politica substituida por outra'$$, 'politica inativada com motivo');
-- CHECK de inativacao (defesa final, independente do gatilho): contas inativas precisam de ator e motivo
SELECT is((SELECT count(*)::int FROM pg_constraint WHERE connamespace='erp'::regnamespace AND conname IN ('ck_cb_inativacao','ck_eu_inativacao','ck_usuarios_inativacao','ck_pc_inativacao','ck_cc_inativacao','ck_parceiros_inativacao','ck_op_inativacao')), 7, 'CHECK ativo <=> (motivo, inativado_em, inativado_por) nas 7 tabelas de cadastro com ativo');
-- regra unica de justificativa (>= 10 apos trim) nas colunas de motivo
SELECT is((SELECT count(*)::int FROM pg_constraint WHERE connamespace='erp'::regnamespace AND contype='c' AND pg_get_constraintdef(oid) LIKE '%motivo_valido%'), 18, 'CHECKs que usam erp.motivo_valido (todos os motivos de cancelamento/inativacao/ignorar/desfazer)');

SELECT * FROM finish();
ROLLBACK;
