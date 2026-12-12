-- t14: catalogo de seguranca da revisao (S2/S3/S4/S7/S8/S9/S10/S11, limites de papel, indices M8, M6). Roda como erp_teste (erp_app + erp_admin).
BEGIN;
\ir _ctx.sql
SELECT plan(30);
SELECT pg_temp.ctx(1);

-- ---- S7: o dba nao tem SET nem INHERIT nos roles de grupo (somente ADMIN para criar logins)
SELECT is((SELECT count(*)::int FROM pg_auth_members m JOIN pg_roles r ON r.oid=m.roleid JOIN pg_roles u ON u.oid=m.member
            WHERE u.rolname='erp_dba' AND r.rolname IN ('erp_owner','erp_app','erp_leitura','erp_job','erp_admin') AND (m.set_option OR m.inherit_option)), 0, 'S7: dba sem SET/INHERIT nos 5 roles de grupo');
SELECT is((SELECT count(DISTINCT r.rolname)::int FROM pg_auth_members m JOIN pg_roles r ON r.oid=m.roleid JOIN pg_roles u ON u.oid=m.member
            WHERE u.rolname='erp_dba' AND m.admin_option AND r.rolname IN ('erp_owner','erp_app','erp_leitura','erp_job','erp_admin')), 5, 'S7: dba mantem ADMIN (cria logins)');
SELECT is((SELECT concat_ws('/', rolsuper, rolcreaterole, rolcreatedb) FROM pg_roles WHERE rolname='erp_dba'), 'f/t/f', 'S7: dba = CREATEROLE sem superusuario');
SELECT is((SELECT count(*)::int FROM pg_roles WHERE rolname IN ('erp_owner','erp_app','erp_leitura','erp_job','erp_admin') AND (rolsuper OR rolcanlogin OR rolcreaterole OR rolcreatedb)), 0, 'S7: roles de grupo sem login/superusuario/createrole/createdb');

-- ---- S8: erp_leitura fora dos default privileges; SELECT explicito por tabela
SELECT is((SELECT count(*)::int FROM pg_default_acl WHERE defaclacl::text LIKE '%erp_leitura%'), 0, 'S8: erp_leitura ausente de ALTER DEFAULT PRIVILEGES');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace='erp'::regnamespace AND c.relkind='r' AND c.relname NOT IN ('usuarios','sessoes_refresh')
                   AND NOT has_table_privilege('erp_leitura', c.oid, 'SELECT')$$, 'S8: erp_leitura tem SELECT em toda tabela (exceto usuarios por coluna e sessoes_refresh)');

-- ---- S9: INSERT por coluna sem identidade; sem USAGE em sequences
SELECT is_empty($$SELECT c.relname||'.'||a.attname FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid
                   WHERE c.relnamespace='erp'::regnamespace AND c.relkind='r' AND a.attidentity='a' AND a.attnum>0 AND NOT a.attisdropped
                     AND (has_column_privilege('erp_app', c.oid, a.attnum, 'INSERT') OR has_column_privilege('erp_admin', c.oid, a.attnum, 'INSERT'))$$,
         'S9: nenhuma coluna identidade (id) e insertavel por erp_app/erp_admin');
SELECT throws_ok($$INSERT INTO erp.parceiros(id,tipo,nome,documento) OVERRIDING SYSTEM VALUE VALUES (987654,'AMBOS','Forjado','52998224725')$$, '42501', NULL, 'S9: OVERRIDING SYSTEM VALUE impossivel');
SELECT is((SELECT count(*)::int FROM pg_class c WHERE c.relkind='S' AND c.relnamespace IN ('erp'::regnamespace,'audit'::regnamespace)
            AND (has_sequence_privilege('erp_app', c.oid, 'USAGE') OR has_sequence_privilege('erp_admin', c.oid, 'USAGE') OR has_sequence_privilege('erp_job', c.oid, 'USAGE')
                 OR has_sequence_privilege('erp_app', c.oid, 'UPDATE'))), 0, 'S9: ninguem alem do dono tem USAGE/UPDATE em sequences');
SELECT lives_ok($$INSERT INTO erp.parceiros(tipo,nome,documento) VALUES ('AMBOS','Sem id explicito','52998224725')$$ , 'S9: INSERT sem id continua funcionando (identidade nao exige USAGE da sequence)');

-- ---- S2/S3: privilegios por coluna
SELECT ok(NOT has_column_privilege('erp_app','erp.usuarios','perfil','UPDATE') AND NOT has_column_privilege('erp_app','erp.usuarios','ativo','UPDATE')
          AND NOT has_column_privilege('erp_app','erp.usuarios','senha_hash','UPDATE') AND NOT has_column_privilege('erp_app','erp.usuarios','email','UPDATE')
          AND has_column_privilege('erp_app','erp.usuarios','tentativas_login_falhas','UPDATE') AND has_column_privilege('erp_app','erp.usuarios','nome','UPDATE'),
         'S2: erp_app: UPDATE de usuarios apenas nome/tentativas/bloqueio/ultimo login/metadata');
SELECT ok(NOT has_table_privilege('erp_app','erp.usuarios','INSERT') AND NOT has_column_privilege('erp_app','erp.usuarios','nome','INSERT'), 'S2: erp_app sem INSERT em usuarios');
SELECT ok(has_column_privilege('erp_admin','erp.usuarios','perfil','UPDATE') AND has_column_privilege('erp_admin','erp.usuarios','senha_hash','UPDATE')
          AND has_column_privilege('erp_admin','erp.usuarios','motivo_inativacao','UPDATE') AND has_column_privilege('erp_admin','erp.usuarios','nome','INSERT'), 'S2: erp_admin escreve perfil/senha/ativo/motivo e insere usuarios');
SELECT ok(NOT has_table_privilege('erp_app','erp.usuarios_unidades_acesso','INSERT') AND NOT has_table_privilege('erp_app','erp.usuarios_centros_custo_acesso','DELETE')
          AND has_table_privilege('erp_admin','erp.usuarios_unidades_acesso','DELETE'), 'S2: acessos de escopo: escrita somente erp_admin');
SELECT ok(NOT has_table_privilege('erp_app','erp.sessoes_refresh','DELETE') AND has_table_privilege('erp_job','erp.sessoes_refresh','DELETE')
          AND has_column_privilege('erp_app','erp.sessoes_refresh','revogado_em','UPDATE') AND NOT has_column_privilege('erp_app','erp.sessoes_refresh','token_hash','UPDATE'), 'S3: sessoes_refresh: DELETE so erp_job; UPDATE so de revogacao');

-- ---- S4/S10: hardening de superusuario aplicado neste banco
SELECT is((SELECT count(*)::int FROM pg_proc WHERE pronamespace='pg_catalog'::regnamespace AND proname LIKE 'pg\_%advisory\_%' AND has_function_privilege('public', oid, 'EXECUTE')), 0, 'S4: nenhuma funcao pg_advisory_* executavel por PUBLIC');
SELECT is((SELECT count(*)::int FROM pg_proc WHERE pronamespace='pg_catalog'::regnamespace AND proname IN ('lo_create','lo_creat','lo_from_bytea','lo_import','lowrite','lo_put') AND has_function_privilege('public', oid, 'EXECUTE')), 0, 'S10: funcoes de large object sem EXECUTE para PUBLIC');
SELECT is((SELECT count(*)::int FROM pg_proc p WHERE p.pronamespace='erp'::regnamespace AND p.proname IN ('travar_periodo','travar_periodo_exclusivo','travar_orcamento') AND p.prosecdef
            AND EXISTS (SELECT 1 FROM unnest(p.proconfig) c WHERE c LIKE 'search_path=%')), 3, 'S4: funcoes de lock sao SECURITY DEFINER com search_path fixado');
SELECT is((SELECT count(*)::int FROM pg_proc p WHERE p.pronamespace='erp'::regnamespace AND p.proname='travar_periodo_exclusivo' AND has_function_privilege('erp_app', p.oid, 'EXECUTE')), 0, 'S4: travar_periodo_exclusivo sem EXECUTE para erp_app');

-- ---- S11: fuso de negocio
SELECT is(erp.hoje(), (now() AT TIME ZONE 'America/Sao_Paulo')::date, 'S11: erp.hoje() = data em America/Sao_Paulo');
SET LOCAL TIME ZONE 'Pacific/Kiritimati';
SELECT is(erp.hoje(), (now() AT TIME ZONE 'America/Sao_Paulo')::date, 'S11: erp.hoje() independe do fuso da sessao (UTC+14)');
SET LOCAL TIME ZONE 'UTC';
SELECT is((SELECT count(*)::int FROM pg_proc WHERE pronamespace IN ('erp'::regnamespace,'audit'::regnamespace) AND prosrc ~* 'current_date|localtimestamp|current_timestamp::date'), 0, 'S11: nenhuma funcao do dominio usa current_date');

-- ---- limites de papel nos logins (statement_timeout, idle_in_transaction, lock_timeout, temp_file_limit, CONNECTION LIMIT)
SELECT is_empty($$SELECT r.rolname FROM pg_roles r WHERE r.rolname IN ('erp_teste','erp_teste_app','erp_teste_admin','erp_teste_job','erp_teste_leitura')
                   AND (r.rolconnlimit <= 0 OR NOT EXISTS (SELECT 1 FROM pg_db_role_setting s WHERE s.setrole=r.oid AND s.setdatabase=0
                          AND EXISTS (SELECT 1 FROM unnest(s.setconfig) c WHERE c LIKE 'statement_timeout=%')
                          AND EXISTS (SELECT 1 FROM unnest(s.setconfig) c WHERE c LIKE 'idle_in_transaction_session_timeout=%')
                          AND EXISTS (SELECT 1 FROM unnest(s.setconfig) c WHERE c LIKE 'lock_timeout=%')
                          AND EXISTS (SELECT 1 FROM unnest(s.setconfig) c WHERE c LIKE 'temp_file_limit=%')))$$, 'S4/S10: todo login de teste tem CONNECTION LIMIT e os 4 limites de papel');

-- ---- M8: indices
SELECT ok((SELECT pg_get_indexdef('erp.ix_lanc_aging'::regclass) LIKE '%INCLUDE (valor_total, valor_pago, movimenta_caixa)%'), 'M8: ix_lanc_aging cobre valor_total, valor_pago, movimenta_caixa');
SELECT ok((SELECT pg_get_indexdef('erp.ix_liq_conta_data'::regclass) LIKE '%INCLUDE (valor_assinado)%'), 'M8: ix_liq_conta_data cobre valor_assinado');
SELECT is((SELECT count(*)::int FROM pg_indexes WHERE schemaname='erp' AND indexname IN ('ix_rateio_conta','ix_rateio_unidade','ix_rateio_contraparte')), 0, 'M8: indices de rateio sem uso (conta, unidade, contraparte) removidos');
SELECT has_index('erp','lancamentos_rateio','ix_rateio_cc','M8: ix_rateio_cc mantido (analisar_orcamento)');

-- ---- M6
SELECT ok(pg_get_function_arguments('audit.garantir_particoes'::regproc) LIKE '%DEFAULT 12%', 'M6: garantir_particoes assume 12 meses a frente');
SELECT is((SELECT count(*)::int FROM pg_inherits i JOIN pg_class p ON p.oid=i.inhparent WHERE p.relname='audit_logs' AND p.relnamespace='audit'::regnamespace), 15, 'M6: a migracao pre-cria -1..+12 meses + DEFAULT');

-- ---- S1 (catalogo): selos
SELECT is((SELECT count(*)::int FROM pg_constraint WHERE conrelid='audit.selos'::regclass AND contype='u'), 2, 'S1: audit.selos tem 2 UNIQUE (xid_de, hash_anterior)');
SELECT * FROM finish();
ROLLBACK;
