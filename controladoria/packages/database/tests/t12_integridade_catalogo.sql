-- t12: integridade estrutural do catalogo: toda FK tem indice; PKs; tipos monetarios; comentarios nas tabelas
BEGIN;
SELECT plan(10);
SELECT is_empty($$
  SELECT c.conrelid::regclass::text AS tabela, c.conname
    FROM pg_constraint c
   WHERE c.contype = 'f' AND c.connamespace = 'erp'::regnamespace
     AND c.conrelid <> 'erp.parametros_empresa'::regclass   -- 1 linha por empresa: indices nas 7 FKs de conta nao se justificam
     -- rateio: plano_conta/unidade/contraparte sem indice proprio (0 scans medidos; referenciados nunca sao excluidos nem mudam de chave):
     -- a DRE por conta/unidade e a eliminacao intercompany usam ix_rateio_dre (index-only) e os snapshots ix_fsc_dre
     AND NOT (c.conrelid = 'erp.lancamentos_rateio'::regclass AND c.conname IN
              ('lancamentos_rateio_plano_conta_id_fkey','lancamentos_rateio_unidade_id_fkey','lancamentos_rateio_contraparte_empresa_id_fkey'))
     AND NOT EXISTS (SELECT 1 FROM pg_attribute a WHERE a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
                        AND a.attname IN ('criado_por','atualizado_por','inativado_por','cancelado_por','aprovado_por','decidido_por','desfeita_por','fechado_por'))
     AND NOT EXISTS (
       SELECT 1 FROM pg_index i
        WHERE i.indrelid = c.conrelid AND i.indisvalid
          AND (SELECT array_agg(k ORDER BY k) FROM unnest((string_to_array(i.indkey::text, ' ')::int2[])[1:cardinality(c.conkey)]) k)
            = (SELECT array_agg(k ORDER BY k) FROM unnest(c.conkey) k))
$$, 'toda FK (exceto colunas de ator) tem indice com as colunas da FK a frente');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace IN ('erp'::regnamespace,'audit'::regnamespace) AND c.relkind IN ('r','p') AND c.relispartition = false
   AND NOT EXISTS (SELECT 1 FROM pg_index i WHERE i.indrelid = c.oid AND i.indisprimary)
   AND c.relname NOT IN ('fechamentos_saldos_competencia','fechamentos_saldos_caixa')$$, 'toda tabela tem chave primaria (exceto os snapshots, com UNIQUE NULLS NOT DISTINCT)');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace='erp'::regnamespace AND c.relkind='r' AND obj_description(c.oid,'pg_class') IS NULL AND c.relname IN
   ('empresas_unidades','usuarios','plano_contas','centros_custo','orcamentos','lancamentos','lancamentos_rateio','lancamentos_liquidacoes','fechamentos_mensais','conciliacoes')$$, 'tabelas principais tem COMMENT');
SELECT is_empty($$SELECT table_name FROM information_schema.columns WHERE table_schema='erp' AND column_name LIKE 'valor%' AND data_type NOT IN ('numeric')$$, 'colunas valor* sao numeric');
SELECT is((SELECT numeric_precision||','||numeric_scale FROM information_schema.columns WHERE table_schema='erp' AND table_name='lancamentos' AND column_name='valor_total'), '15,2', 'lancamentos.valor_total e numeric(15,2)');
SELECT is((SELECT numeric_precision||','||numeric_scale FROM information_schema.columns WHERE table_schema='erp' AND table_name='orcamentos' AND column_name='valor_previsto'), '15,2', 'orcamentos.valor_previsto e numeric(15,2)');
SELECT is_empty($$SELECT table_name||'.'||column_name FROM information_schema.columns WHERE table_schema='erp' AND table_name IN ('lancamentos','lancamentos_rateio','lancamentos_liquidacoes','transferencias','orcamentos','fechamentos_mensais','fechamentos_saldos_competencia','fechamentos_saldos_caixa','extratos_transacoes','conciliacoes')
   AND (column_name LIKE 'valor%' OR column_name LIKE 'total_%' OR column_name IN ('entradas','saidas','resultado')) AND NOT (numeric_precision = 15 AND numeric_scale = 2)$$, 'todos os valores monetarios das tabelas de fato sao exatamente numeric(15,2)');
SELECT is_empty($$SELECT c.relname FROM pg_class c WHERE c.relnamespace='erp'::regnamespace AND c.relkind='r' AND c.relname IN ('lancamentos','lancamentos_rateio','lancamentos_liquidacoes')
   AND NOT (coalesce(c.reloptions,'{}') @> ARRAY['autovacuum_vacuum_scale_factor=0.02','autovacuum_vacuum_insert_scale_factor=0.02'])$$, 'autovacuum agressivo nas tabelas de fato');
SELECT has_index('erp','lancamentos_rateio','ix_rateio_dre','indice coberto da DRE');
SELECT is((SELECT pg_get_indexdef(indexrelid) LIKE '%INCLUDE%valor_assinado%WHERE vigente%' FROM pg_index WHERE indexrelid='erp.ix_rateio_dre'::regclass), true, 'ix_rateio_dre: INCLUDE (... valor_assinado) WHERE vigente');
SELECT * FROM finish();
ROLLBACK;
