#!/usr/bin/env bash
# Concatena as migracoes em packages/database/ddl-completo.sql (somente leitura/revisao; a fonte da verdade sao os arquivos de migrations/).
set -euo pipefail
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="${1:-$DIR/ddl-completo.sql}"
{
  echo "-- ============================================================================================================"
  echo "-- Controladoria v2 -- DDL COMPLETO (PostgreSQL 16)"
  echo "-- Gerado em: $(date -u +%Y-%m-%dT%H:%M:%SZ) por scripts/gerar-ddl-completo.sh (nao edite: edite migrations/ e regenere)."
  echo "-- Para APLICAR use scripts/migrate.sh (registra checksum, uma transacao por arquivo, role correto por arquivo)."
  echo "-- Quem executa cada parte:"
  echo "--   0000_bootstrap.sql ........ role DBA (LOGIN CREATEROLE, NAO superusuario, dono do banco)"
  echo "--   0001..NNNN ................ login membro de erp_owner, apos SET ROLE erp_owner (todo objeto fica com dono erp_owner)"
  echo "--   seeds/*.sql ............... idem erp_owner; contexto de auditoria: app.usuario_id=1, app.origem='migracao'"
  echo "--   Aplicacao em runtime ...... login membro de erp_app (e erp_admin p/ gestao de usuarios; erp_job p/ selar/particoes); leitura: erp_leitura; scripts/hardening-superusuario.sql e opcional (superusuario)"
  echo "-- ============================================================================================================"
  echo
  for f in $(ls "$DIR"/migrations/*.sql | sort); do
    n="$(basename "$f")"
    if [ "$n" = "0000_bootstrap.sql" ]; then quem="role DBA (CREATEROLE, sem superusuario)"; else quem="erp_owner (SET ROLE erp_owner)"; fi
    echo "-- ############################################################################################################"
    echo "-- ## $n   [executa como: $quem]"
    echo "-- ############################################################################################################"
    cat "$f"
    echo
  done
} > "$OUT"
echo "gerado: $OUT ($(wc -l < "$OUT") linhas)"
