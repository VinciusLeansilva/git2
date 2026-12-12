-- hardening-superusuario.sql  --  OPCIONAL, executado por SUPERUSUARIO / provedor (psql -d <banco> -v dba_role=erp_dba -f ...), uma vez por banco,
-- DEPOIS das migracoes. O dba (CREATEROLE, sem superusuario) nao e dono das funcoes de pg_catalog e nao consegue revoga-las.
-- Efeitos (por banco; pg_proc e por banco):
--   S4  pg_advisory_* / pg_try_advisory_* : REVOKE FROM PUBLIC. A aplicacao nao toma locks consultivos diretamente (nem a chave de
--       fechamento do periodo); as funcoes SECURITY DEFINER do dono (erp.travar_periodo*, erp.travar_orcamento, audit.selar) mantem EXECUTE.
--       O dba recebe EXECUTE apenas das variantes de chave unica bigint (usadas por migrate.sh para serializar duas migracoes).
--   S10 large objects (lo_create, lo_creat, lo_from_bytea, lo_import, lowrite, lo_put): REVOKE FROM PUBLIC.
--   S10 temp_file_limit e um parametro de superusuario: o script concede ao dba GRANT SET ON PARAMETER temp_file_limit (cluster inteiro) para que
--       ele aplique "ALTER ROLE <login> SET temp_file_limit" nos logins. Em provedores sem superusuario peca ao provedor o equivalente por papel.
-- Sem este script o banco continua correto, mas erp_app/erp_admin/erp_job poderiam tomar locks consultivos arbitrarios (DoS) e
-- criar large objects fora do controle de privilegios por tabela. test.sh/perf.sh aplicam este script (superusuario local).
\set ON_ERROR_STOP on
\if :{?dba_role}
\else
  \set dba_role erp_dba
\endif
SELECT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_owner') AS tem_owner \gset
\if :tem_owner
\else
  \echo 'erp_owner nao existe: rode as migracoes antes do hardening'
  \quit
\endif

DO $$
DECLARE r record;
BEGIN
  FOR r IN SELECT p.oid::regprocedure AS f FROM pg_proc p
            WHERE p.pronamespace = 'pg_catalog'::regnamespace AND (p.proname LIKE 'pg\_%advisory\_%') LOOP
    EXECUTE format('REVOKE ALL ON FUNCTION %s FROM PUBLIC', r.f);
    EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO erp_owner', r.f);
  END LOOP;
  FOR r IN SELECT p.oid::regprocedure AS f FROM pg_proc p
            WHERE p.pronamespace = 'pg_catalog'::regnamespace
              AND p.proname IN ('lo_create','lo_creat','lo_from_bytea','lo_import','lowrite','lo_put') LOOP
    EXECUTE format('REVOKE ALL ON FUNCTION %s FROM PUBLIC', r.f);
    EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO erp_owner', r.f);
  END LOOP;
END $$;
-- migrate.sh: lock de execucao (chave unica bigint) pelo dba
SELECT format('GRANT EXECUTE ON FUNCTION pg_catalog.pg_advisory_lock(bigint), pg_catalog.pg_advisory_unlock(bigint), pg_catalog.pg_try_advisory_lock(bigint) TO %I', :'dba_role') AS g \gset
:g;

GRANT SET ON PARAMETER temp_file_limit TO :"dba_role";
