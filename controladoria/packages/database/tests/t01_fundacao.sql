-- t01: fundacao (dominios, erros CT, contexto, validadores) e invariantes globais de seguranca do esquema
BEGIN;
SELECT plan(32);

SELECT has_schema('erp'); SELECT has_schema('audit'); SELECT has_schema('ext');
SELECT is((SELECT count(*)::int FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid JOIN pg_namespace n ON n.oid=c.relnamespace
            WHERE n.nspname IN ('erp','audit') AND c.relkind IN ('r','p') AND a.attnum>0 AND NOT a.attisdropped
              AND a.atttypid IN ('float4'::regtype,'float8'::regtype,'money'::regtype)), 0, 'nenhuma coluna float/real/money');
SELECT is((SELECT count(*)::int FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
            WHERE n.nspname IN ('erp','audit') AND c.relkind IN ('r','p','v','S','f','m') AND pg_get_userbyid(c.relowner) <> 'erp_owner'),
          0, 'todo objeto de erp/audit pertence a erp_owner');
SELECT is((SELECT count(*)::int FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname IN ('erp','audit') AND pg_get_userbyid(p.proowner) <> 'erp_owner'), 0, 'toda funcao pertence a erp_owner');
SELECT is((SELECT count(*)::int FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname IN ('erp','audit') AND (p.prosecdef OR p.prolang=(SELECT oid FROM pg_language WHERE lanname='plpgsql'))
              AND NOT EXISTS (SELECT 1 FROM unnest(coalesce(p.proconfig,'{}')) c WHERE c LIKE 'search_path=%')),
          0, 'plpgsql/SECURITY DEFINER com search_path fixado');
SELECT is((SELECT count(*)::int FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname IN ('erp','audit') AND has_function_privilege('public', p.oid, 'EXECUTE')), 0, 'nenhuma funcao executavel por PUBLIC');
SELECT is((SELECT count(*)::int FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname IN ('erp','audit') AND p.prosecdef AND NOT has_function_privilege('erp_app', p.oid, 'EXECUTE')
              AND p.proname NOT LIKE 'fn\_%'
              AND p.proname NOT IN ('selar','verificar_selos','garantir_particoes','particao_default_com_linhas','_registrar_evento','travar_periodo_exclusivo')), 0,
          'funcoes SECURITY DEFINER publicas (nao-trigger) executaveis por erp_app (exceto manutencao/erp_job e internas do dono)');
SELECT is((SELECT count(*)::int FROM pg_roles WHERE rolname IN ('erp_owner','erp_app','erp_leitura') AND (rolsuper OR rolcanlogin)), 0, 'roles de grupo sem login nem superusuario');
SELECT is((SELECT count(*)::int FROM pg_namespace n WHERE n.nspname IN ('erp','audit','ext')
            AND EXISTS (SELECT 1 FROM pg_roles r WHERE NOT pg_has_role(r.oid,'erp_owner','MEMBER') AND NOT r.rolsuper AND r.rolname NOT LIKE 'pg\_%'
                         AND has_schema_privilege(r.oid, n.oid, 'CREATE'))), 0, 'ninguem alem de erp_owner tem CREATE em erp/audit/ext');

-- dominios
SELECT throws_ok($$SELECT 0::erp.dinheiro_positivo$$, '23514', NULL, 'dinheiro_positivo rejeita 0');
SELECT throws_ok($$SELECT (-1)::erp.dinheiro_nao_negativo$$, '23514', NULL, 'dinheiro_nao_negativo rejeita negativo');
SELECT throws_ok($$SELECT 0::erp.percentual$$, '23514', NULL, 'percentual > 0');
SELECT throws_ok($$SELECT 100.000001::erp.percentual$$, '23514', NULL, 'percentual <= 100');
SELECT throws_ok($$SELECT '2026-01-15'::date::erp.competencia$$, '23514', NULL, 'competencia exige dia 1');
SELECT lives_ok($$SELECT '2026-01-01'::date::erp.competencia$$, 'competencia dia 1 ok');
SELECT is(0.105::erp.dinheiro::numeric, 0.11::numeric, 'numeric(15,2) arredonda 3a casa (API valida <=2 casas)');
SELECT is((SELECT sum(x::numeric) FROM (SELECT 0.10::erp.dinheiro x FROM generate_series(1,10)) s), 1.00::numeric, 'soma de 10 x 0,10 = 1,00 exato');

-- validadores
SELECT ok(erp.cnpj_valido('11222333000181'), 'CNPJ valido');
SELECT ok(NOT erp.cnpj_valido('11222333000182'), 'CNPJ digito errado');
SELECT ok(NOT erp.cnpj_valido('11111111111111'), 'CNPJ repetido');
SELECT ok(erp.cpf_valido('52998224725'), 'CPF valido');
SELECT ok(NOT erp.cpf_valido('11111111111'), 'CPF repetido');
SELECT throws_ok($$SELECT '11222333000182'::erp.cnpj$$, '23514', NULL, 'dominio cnpj valida digitos');

-- erros e contexto
SELECT throws_ok($$SELECT erp.levantar('CT002','mensagem de teste','{"a":1}')$$, 'CT002', 'mensagem de teste', 'levantar usa SQLSTATE CT');
SELECT is(erp.contexto_usuario_id(), NULL::bigint, 'sem contexto => NULL');
SELECT throws_ok($$SELECT erp.contexto_exigir()$$, 'CT009', NULL, 'contexto ausente => CT009');
SELECT set_config('app.usuario_id','1',true);
SELECT is(erp.contexto_exigir(), 1::bigint, 'contexto presente');
SELECT set_config('app.usuario_id','abc',true);
SELECT throws_ok($$SELECT erp.contexto_exigir()$$, 'CT009', NULL, 'usuario_id invalido => CT009');
SELECT set_config('app.usuario_id','',true);
SELECT throws_ok($$SELECT erp.contexto_exigir()$$, 'CT009', NULL, 'usuario_id vazio => CT009');
SELECT ok(erp.motivo_valido('1234567890') AND NOT erp.motivo_valido('   123456789   ') AND NOT erp.motivo_valido(NULL), 'motivo_valido: >=10 apos trim');

SELECT * FROM finish();
ROLLBACK;
