-- l01 (como login membro de erp_leitura): somente leitura do schema erp; sem audit, sem hash de senha, sem sessoes
BEGIN;
SELECT plan(14);
SELECT lives_ok($$SELECT count(*) FROM erp.lancamentos$$, 'le lancamentos');
SELECT lives_ok($$SELECT count(*) FROM erp.lancamentos_rateio$$, 'le rateio');
SELECT lives_ok($$SELECT id, nome, email, perfil FROM erp.usuarios$$, 'le usuarios sem o hash');
SELECT throws_ok($$SELECT senha_hash FROM erp.usuarios$$, '42501', NULL, 'nao le senha_hash');
SELECT throws_ok($$SELECT * FROM erp.usuarios$$, '42501', NULL, 'SELECT * em usuarios negado (inclui senha_hash)');
SELECT throws_ok($$SELECT * FROM erp.sessoes_refresh$$, '42501', NULL, 'nao le sessoes_refresh');
SELECT throws_ok($$SELECT * FROM audit.audit_logs$$, '42501', NULL, 'nao acessa a auditoria (schema audit)');
SELECT throws_ok($$SELECT * FROM audit.selos$$, '42501', NULL, 'nao acessa selos');
SELECT throws_ok($$INSERT INTO erp.parceiros(tipo,nome) VALUES ('CLIENTE','x')$$, '42501', NULL, 'sem INSERT');
SELECT throws_ok($$UPDATE erp.lancamentos SET descricao='x'$$, '42501', NULL, 'sem UPDATE');
SELECT throws_ok($$DELETE FROM erp.lancamentos$$, '42501', NULL, 'sem DELETE');
SELECT throws_ok($$SELECT erp.fechar_mes(1, '2020-01-01', 'x')$$, '42501', NULL, 'nao executa fechar_mes');
SELECT throws_ok($$SELECT audit.registrar_evento('LOGIN_FALHA','usuarios','1','{}')$$, '42501', NULL, 'nao registra eventos de auditoria');
SELECT lives_ok($$SELECT erp.periodo_fechado(1, current_date)$$, 'executa funcoes de leitura (periodo_fechado)');
SELECT * FROM finish();
ROLLBACK;
