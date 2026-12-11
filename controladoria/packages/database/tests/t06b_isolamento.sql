-- t06b: escritas dependentes de periodo exigem READ COMMITTED (CT005 em REPEATABLE READ / SERIALIZABLE)
BEGIN ISOLATION LEVEL REPEATABLE READ;
\ir _ctx.sql
SELECT plan(4);
\ir _fixture.sql
\ir _helpers.sql
SELECT is(current_setting('transaction_isolation'), 'repeatable read', 'transacao em REPEATABLE READ');
SELECT throws_ok($$SELECT pg_temp.novo_lanc('PAGAR','DESP',10,current_date)$$, 'CT005', NULL, 'INSERT de lancamento em REPEATABLE READ => CT005');
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', current_date) - interval '3 month')::date, 'x')$$, 'CT005', NULL, 'fechar_mes em REPEATABLE READ => CT005');
SELECT throws_ok($$SELECT erp.travar_periodo((SELECT id FROM fx WHERE k='EA'), false)$$, 'CT005', NULL, 'travar_periodo(compartilhado) em REPEATABLE READ => CT005');
SELECT * FROM finish();
ROLLBACK;
