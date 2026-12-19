-- t06c: travar_periodo em SERIALIZABLE => CT005
BEGIN ISOLATION LEVEL SERIALIZABLE;
\ir _ctx.sql
SELECT plan(1);
\ir _fixture.sql
SELECT pg_temp.ctx(pg_temp.id('CTRL'));
SELECT throws_ok($$SELECT erp.fechar_mes((SELECT id FROM fx WHERE k='EA'), (date_trunc('month', erp.hoje()) - interval '3 month')::date, 'x')$$, 'CT005', NULL, 'fechar_mes (lock exclusivo) em SERIALIZABLE => CT005');
SELECT * FROM finish();
ROLLBACK;
