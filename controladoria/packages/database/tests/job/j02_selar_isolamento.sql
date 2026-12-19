-- j02: audit.selar exige READ COMMITTED (o limite do selo e calculado apos o lock)
BEGIN ISOLATION LEVEL REPEATABLE READ;
\ir ../_ctx.sql
SELECT plan(2);
SELECT pg_temp.ctx(1, NULL, 'job');
SELECT is(current_setting('transaction_isolation'), 'repeatable read', 'transacao em REPEATABLE READ');
SELECT throws_ok($$SELECT audit.selar()$$, 'CT005', NULL, 'S1: selar em REPEATABLE READ => CT005');
SELECT * FROM finish();
ROLLBACK;
