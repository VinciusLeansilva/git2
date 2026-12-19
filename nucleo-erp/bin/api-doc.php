<?php

declare(strict_types=1);

/**
 * Gera docs/API.md: assinaturas públicas das classes do núcleo, plataforma e domínio, com a
 * primeira linha do comentário de cada método. Uso: php bin/api-doc.php > docs/API.md
 */

require dirname(__DIR__) . '/app/vendor/autoload.php';

$grupos = [
    'Domínio (regras de negócio — use estes serviços, não reescreva a regra no controller)' => 'Domain',
    'Plataforma (autenticação, empresa, auditoria, repositório)' => 'Platform',
    'Suporte (decimal exato, status)' => 'Support',
    'HTTP compartilhado' => 'Http',
    'Núcleo' => 'Core',
];
$base = dirname(__DIR__) . '/app/src/';

$tipo = static function (?ReflectionType $t): string {
    if ($t === null) {
        return '';
    }
    return str_replace(['Erp\\Core\\', 'Erp\\Domain\\', 'Erp\\Platform\\', 'Erp\\Support\\', 'Erp\\Http\\'], '', (string) $t);
};
$resumo = static function (string|false $doc): string {
    if ($doc === false) {
        return '';
    }
    foreach (preg_split('/\R/', $doc) ?: [] as $linha) {
        $l = trim(preg_replace(['#^\s*/?\*+/?#', '#\*/\s*$#'], '', $linha) ?? '');
        if ($l !== '' && !str_starts_with($l, '@')) {
            return $l;
        }
    }
    return '';
};

echo "# API interna do Núcleo ERP\n\n";
echo "> Gerado por `php bin/api-doc.php > docs/API.md` em " . date('d/m/Y H:i') . ". Não edite à mão.\n";
echo "> Convenções: dinheiro em **centavos (int)**, quantidades em **milésimos (int)**, custos e percentuais em **escala 4 (int; 100% = 1.000.000)**. Veja docs/CONVENCOES.md.\n\n";

foreach ($grupos as $titulo => $dir) {
    $arquivos = glob($base . $dir . '/*.php') ?: [];
    sort($arquivos);
    if (!$arquivos) {
        continue;
    }
    echo "## $titulo\n\n";
    foreach ($arquivos as $arq) {
        $classe = 'Erp\\' . $dir . '\\' . basename($arq, '.php');
        if (!class_exists($classe) && !interface_exists($classe)) {
            continue;
        }
        $rc = new ReflectionClass($classe);
        $metodos = array_filter($rc->getMethods(ReflectionMethod::IS_PUBLIC), static fn (ReflectionMethod $m): bool => $m->getDeclaringClass()->getName() === $classe && !str_starts_with($m->getName(), '__'));
        $consts = $rc->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC);
        if (!$metodos && !$consts) {
            continue;
        }
        echo '### `' . $rc->getShortName() . '`' . (($r = $resumo($rc->getDocComment())) !== '' ? ' — ' . $r : '') . "\n\n";
        foreach ($consts as $c) {
            $v = $c->getValue();
            $txt = is_array($v) ? (count($v) > 12 ? 'array(' . count($v) . ' itens)' : json_encode($v, JSON_UNESCAPED_UNICODE)) : var_export($v, true);
            echo '- `const ' . $c->getName() . '` = ' . (strlen((string) $txt) > 160 ? substr((string) $txt, 0, 157) . '…' : $txt) . "\n";
        }
        foreach ($metodos as $m) {
            $params = array_map(static function (ReflectionParameter $p) use ($tipo): string {
                $s = ($p->hasType() ? $tipo($p->getType()) . ' ' : '') . ($p->isVariadic() ? '...' : '') . '$' . $p->getName();
                if ($p->isDefaultValueAvailable()) {
                    $d = $p->getDefaultValue();
                    $s .= ' = ' . (is_array($d) ? '[]' : var_export($d, true));
                }
                return $s;
            }, $m->getParameters());
            $ret = $m->hasReturnType() ? ': ' . $tipo($m->getReturnType()) : '';
            $r = $resumo($m->getDocComment());
            echo '- `' . ($m->isStatic() ? 'static ' : '') . $m->getName() . '(' . implode(', ', $params) . ')' . $ret . '`' . ($r !== '' ? ' — ' . $r : '') . "\n";
        }
        echo "\n";
    }
}
