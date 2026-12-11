-- helper de contexto de auditoria (funcao TEMPORARIA: some no ROLLBACK). Uso: SELECT pg_temp.ctx(<usuario_id>);
CREATE FUNCTION pg_temp.ctx(p_uid bigint, p_ip text DEFAULT '10.1.2.3', p_origem text DEFAULT 'api') RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
  PERFORM set_config('app.usuario_id', coalesce(p_uid::text,''), true);
  PERFORM set_config('app.ip', coalesce(p_ip,''), true);
  PERFORM set_config('app.user_agent', 'pgtap/1.0', true);
  PERFORM set_config('app.request_id', 'aaaaaaaa-0000-4000-8000-000000000001', true);
  PERFORM set_config('app.origem', p_origem, true);
END $$;
