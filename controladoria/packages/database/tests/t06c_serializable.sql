-- t06c: travar_periodo em SERIALIZABLE => CT005
BEGIN ISOLATION LEVEL SERIALIZABLE;
\ir _ctx.sql
SELECT plan(1);
\ir _fixture.sql
SELECT throws_ok($$SELECT erp.travar_periodo((SELECT id FROM fx WHERE k='EA'), true)$$, 'CT005', NULL, 'travar_periodo(exclusivo) em SERIALIZABLE => CT005');
SELECT * FROM finish();
ROLLBACK;
