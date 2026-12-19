#!/usr/bin/env bash
# Gera dist/erp-hostinger.zip com o CONTEUDO de public_html/ (pronto para extrair na raiz do public_html
# da Hostinger). Exclui dados de runtime (banco SQLite, sessoes, logs, config.php) e o roteador de dev.
#
# Uso: ./build.sh            (roda php -l em todos os arquivos antes de empacotar)
#      ./build.sh --test     (tambem executa a suite de testes)
set -euo pipefail

cd "$(dirname "$0")"
ROOT="$(pwd)"
SRC="$ROOT/public_html"
OUT="$ROOT/dist/erp-hostinger.zip"

echo "==> php -l"
while IFS= read -r -d '' f; do
  php -l "$f" >/dev/null || { echo "Erro de sintaxe em $f"; exit 1; }
done < <(find "$SRC" "$ROOT/tests" -name '*.php' -print0)

if [[ "${1:-}" == "--test" ]]; then
  echo "==> testes"
  php "$ROOT/tests/run.php"
fi

if [[ ! -f "$SRC/index.html" ]]; then
  echo "AVISO: public_html/index.html (frontend) nao encontrado; o zip tera apenas a API." >&2
fi

mkdir -p "$ROOT/dist"
rm -f "$OUT"

EXCLUDES=(
  "data/*.sqlite" "data/*.sqlite-*" "data/*.db" "data/config.php"
  "data/logs/*" "data/logs" "data/sessions/*" "data/sessions"
  "router-dev.php" "*.DS_Store" "*/.git/*"
)
args=()
for e in "${EXCLUDES[@]}"; do args+=(-x "$e"); done

echo "==> empacotando"
if command -v zip >/dev/null 2>&1; then
  (cd "$SRC" && zip -q -r -X "$OUT" . "${args[@]}")
else
  # Alternativa sem o utilitario zip: extensao ZipArchive do PHP
  php -r '
    [$_, $src, $out] = $argv;
    $z = new ZipArchive();
    $z->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) || exit(1);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
      $rel = substr($f->getPathname(), strlen($src) + 1);
      if (preg_match("#^data/(.+\.sqlite.*|.+\.db|config\.php|logs/.*|sessions/.*)$|^router-dev\.php$|\.DS_Store$#", $rel)) continue;
      $z->addFile($f->getPathname(), $rel);
    }
    $z->close();
  ' "$SRC" "$OUT"
fi

echo "==> conteudo de $OUT"
if command -v unzip >/dev/null 2>&1; then unzip -l "$OUT"; else ls -l "$OUT"; fi
