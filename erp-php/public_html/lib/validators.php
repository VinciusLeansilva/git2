<?php
/**
 * Validadores fiscais (CPF, CNPJ, NCM, CFOP, chave), aritmetica decimal exata (sem float para dinheiro)
 * e o motor de validacao de corpos JSON (equivalente aos modelos Pydantic da versao Python).
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

const MAX_CENTS = 10_000_000_000_000; // 10^13
const MAX_ID = PHP_INT_MAX;           // 2^63 - 1
const CONTROL_RE = '/[\x00-\x08\x0b\x0c\x0e-\x1f]/';

// CST/CSOSN efetivamente implementados na geracao do XML
const ICMS_CST = ['00', '40', '41', '50'];          // CRT 3
const ICMS_CSOSN = ['102', '103', '300', '400'];    // CRT 1/2
const PIS_COFINS_CST = ['01', '02', '04', '05', '06', '07', '08', '09', '49', '99'];
const PIS_COFINS_NT = ['04', '05', '06', '07', '08', '09'];

// ---------------------------------------------------------------- documentos
function only_digits(mixed $value): string
{
    return is_string($value) ? preg_replace('/[^0-9]/', '', $value) : '';
}

function _dv(string $digits, array $weights): int
{
    $s = 0;
    foreach ($weights as $i => $w) {
        $s += ((int)$digits[$i]) * $w;
    }
    $r = $s % 11;
    return $r < 2 ? 0 : 11 - $r;
}

function _repetido(string $d): bool
{
    return count(array_unique(str_split($d))) === 1;
}

function valid_cpf(mixed $value): bool
{
    $d = only_digits($value);
    if (strlen($d) !== 11 || _repetido($d)) {
        return false;
    }
    $d1 = _dv(substr($d, 0, 9), range(10, 2));
    $d2 = _dv(substr($d, 0, 9) . $d1, range(11, 2));
    return substr($d, 9) === "$d1$d2";
}

function valid_cnpj(mixed $value): bool
{
    $d = only_digits($value);
    if (strlen($d) !== 14 || _repetido($d)) {
        return false;
    }
    $w1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
    $d1 = _dv(substr($d, 0, 12), $w1);
    $d2 = _dv(substr($d, 0, 12) . $d1, array_merge([6], $w1));
    return substr($d, 12) === "$d1$d2";
}

function valid_cpf_cnpj(mixed $value): bool
{
    $d = only_digits($value);
    return strlen($d) === 11 ? valid_cpf($d) : (strlen($d) === 14 && valid_cnpj($d));
}

function valid_ncm(mixed $value): bool
{
    return is_string($value) && preg_match('/^[0-9]{8}$/D', $value) === 1;
}

function valid_cfop(mixed $value): bool
{
    return is_string($value) && preg_match('/^[1-7][0-9]{3}$/D', $value) === 1;
}

/** DV modulo 11 da chave de acesso: pesos 2..9 da direita para a esquerda. */
function chave_dv(string $chave43): int
{
    $total = 0;
    $w = 2;
    for ($i = strlen($chave43) - 1; $i >= 0; $i--) {
        $total += ((int)$chave43[$i]) * $w;
        $w = $w === 9 ? 2 : $w + 1;
    }
    $r = $total % 11;
    return $r < 2 ? 0 : 11 - $r;
}

function valid_chave(mixed $chave): bool
{
    return is_string($chave) && preg_match('/^[0-9]{44}$/D', $chave) === 1
        && chave_dv(substr($chave, 0, 43)) === (int)$chave[43];
}

function valid_iso_date(string $v): bool
{
    if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $v, $m)) {
        return false;
    }
    return (int)$m[1] >= 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

// ---------------------------------------------------------------- aritmetica decimal exata
/**
 * Representacao decimal mais curta de um numero JSON (igual ao repr() do Python para floats).
 * Retorna [mantissa (string de digitos sem sinal), expoente10] com valor = mantissa * 10^expoente.
 */
function dec_parse(int|float $x): array
{
    if (is_int($x)) {
        return [ltrim((string)abs($x), '0') ?: '0', 0];
    }
    $prev = ini_set('serialize_precision', '-1');
    $s = var_export($x, true);
    ini_set('serialize_precision', (string)$prev);
    if (!preg_match('/^-?([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D', $s, $m)) {
        throw new RuntimeException('numero invalido');
    }
    $int = $m[1];
    $frac = rtrim($m[2] ?? '', '0');
    $exp = (int)($m[3] ?? 0) - strlen($frac);
    $mant = ltrim($int . $frac, '0');
    if ($mant === '') {
        return ['0', 0];
    }
    // normaliza zeros a direita da mantissa
    while (strlen($mant) > 1 && str_ends_with($mant, '0')) {
        $mant = substr($mant, 0, -1);
        $exp++;
    }
    return [$mant, $exp];
}

/** Multiplicacao de inteiros nao negativos em string (precisao arbitraria, sem bcmath/gmp). */
function big_mul(string $a, string $b): string
{
    $a = ltrim($a, '0');
    $b = ltrim($b, '0');
    if ($a === '' || $b === '') {
        return '0';
    }
    $base = 10_000_000; // limbs de 7 digitos: produto parcial cabe em int64
    $la = array_map('intval', str_split(str_pad($a, (int)ceil(strlen($a) / 7) * 7, '0', STR_PAD_LEFT), 7));
    $lb = array_map('intval', str_split(str_pad($b, (int)ceil(strlen($b) / 7) * 7, '0', STR_PAD_LEFT), 7));
    $la = array_reverse($la);
    $lb = array_reverse($lb);
    $res = array_fill(0, count($la) + count($lb), 0);
    foreach ($la as $i => $x) {
        $carry = 0;
        foreach ($lb as $j => $y) {
            $cur = $res[$i + $j] + $x * $y + $carry;
            $res[$i + $j] = $cur % $base;
            $carry = intdiv($cur, $base);
        }
        $k = $i + count($lb);
        while ($carry > 0) {
            $cur = $res[$k] + $carry;
            $res[$k] = $cur % $base;
            $carry = intdiv($cur, $base);
            $k++;
        }
    }
    $out = '';
    for ($i = count($res) - 1; $i >= 0; $i--) {
        $out .= str_pad((string)$res[$i], 7, '0', STR_PAD_LEFT);
    }
    return ltrim($out, '0') ?: '0';
}

/** round_half_up(n * 10^exp) para n inteiro nao negativo em string; retorna string inteira. */
function big_scale_round(string $n, int $exp): string
{
    $n = ltrim($n, '0') ?: '0';
    if ($exp >= 0) {
        return $n === '0' ? '0' : $n . str_repeat('0', $exp);
    }
    $k = -$exp;
    if (strlen($n) <= $k) {
        $n = str_pad($n, $k + 1, '0', STR_PAD_LEFT);
    }
    $int = substr($n, 0, strlen($n) - $k);
    $first = (int)$n[strlen($n) - $k];
    if ($first >= 5) {
        $int = big_add_one($int);
    }
    return ltrim($int, '0') ?: '0';
}

function big_add_one(string $n): string
{
    $i = strlen($n) - 1;
    while ($i >= 0 && $n[$i] === '9') {
        $n[$i] = '0';
        $i--;
    }
    if ($i < 0) {
        return '1' . $n;
    }
    $n[$i] = (string)((int)$n[$i] + 1);
    return $n;
}

/** Compara inteiro em string com inteiro PHP (para limites sem overflow). */
function big_gt(string $n, int $limit): bool
{
    $n = ltrim($n, '0') ?: '0';
    $l = (string)$limit;
    return strlen($n) !== strlen($l) ? strlen($n) > strlen($l) : strcmp($n, $l) > 0;
}

/** round_half_up(cents * aliq / 100) com aliq float convertido pela representacao decimal curta. */
function calc_aliquota(int $baseCents, int|float $aliq): int
{
    [$mant, $exp] = dec_parse($aliq);
    return (int)big_scale_round(big_mul((string)$baseCents, $mant), $exp - 2);
}

/** Centavos -> "123.45". */
function money(int $cents): string
{
    $neg = $cents < 0;
    $c = abs($cents);
    return ($neg ? '-' : '') . intdiv($c, 100) . '.' . str_pad((string)($c % 100), 2, '0', STR_PAD_LEFT);
}

/** Inteiro escalado por 10^4 -> "1.2345". */
function fmt4(int $scaled): string
{
    return intdiv($scaled, 10000) . '.' . str_pad((string)($scaled % 10000), 4, '0', STR_PAD_LEFT);
}

// ---------------------------------------------------------------- motor de validacao
final class FieldError extends Exception
{
    public function __construct(string $msg, public string $type = 'value_error')
    {
        parent::__construct($msg);
    }
}

function _ulen(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int)preg_match_all('/./su', $s);
}

function _fmt_num(int|float $n): string
{
    return is_float($n) ? rtrim(rtrim(sprintf('%.6F', $n), '0'), '.') : (string)$n;
}

/**
 * Valida $data contra $schema. Especificacao de campo:
 *  type: str|int|float|bool|literal|list|date ; default ; nullable ; min/max (tamanho de str) ;
 *  ge/gt/le (numericos) ; values (literal) ; pattern ; check (callable que transforma ou lanca FieldError) ;
 *  items (schema de objetos da lista) ; min_items/max_items.
 * Schema pode ter '__model' => callable(array $out): ?string (validador de modelo).
 *
 * @return array dados validados
 * @throws ValidationFailed
 */
function validate_body(array $schema, mixed $data): array
{
    $errors = [];
    $out = validate_object($schema, $data, ['body'], $errors);
    if ($errors) {
        throw new ValidationFailed($errors);
    }
    return $out;
}

function validate_object(array $schema, mixed $data, array $loc, array &$errors): ?array
{
    if ($data === BODY_MISSING) {
        $errors[] = ['loc' => $loc, 'msg' => 'Field required', 'type' => 'missing'];
        return null;
    }
    if (!is_array($data) || ($data !== [] && array_is_list($data))) {
        $errors[] = ['loc' => $loc, 'msg' => 'Input should be a valid dictionary or object to extract fields from',
            'type' => 'model_attributes_type'];
        return null;
    }
    $out = [];
    $n0 = count($errors);
    foreach ($schema as $name => $spec) {
        if ($name === '__model') {
            continue;
        }
        $floc = array_merge($loc, [$name]);
        if (!array_key_exists($name, $data)) {
            if (array_key_exists('default', $spec)) {
                $out[$name] = $spec['default'];
            } else {
                $errors[] = ['loc' => $floc, 'msg' => 'Field required', 'type' => 'missing'];
            }
            continue;
        }
        $v = $data[$name];
        if ($v === null) {
            if (!empty($spec['nullable'])) {
                $out[$name] = null;
                continue;
            }
            if ($spec['type'] === 'str' && array_key_exists('default', $spec) && $spec['default'] === '') {
                $v = ''; // campos str opcionais: null -> ""
            }
        }
        try {
            $out[$name] = validate_value($spec, $v, $floc, $errors);
        } catch (FieldError $e) {
            $msg = $e->type === 'value_error' ? 'Value error, ' . $e->getMessage() : $e->getMessage();
            $errors[] = ['loc' => $floc, 'msg' => $msg, 'type' => $e->type];
        }
    }
    if (count($errors) === $n0 && isset($schema['__model'])) {
        $msg = ($schema['__model'])($out);
        if ($msg !== null) {
            $errors[] = ['loc' => $loc, 'msg' => 'Value error, ' . $msg, 'type' => 'value_error'];
        }
    }
    return $out;
}

function validate_value(array $spec, mixed $v, array $loc, array &$errors): mixed
{
    switch ($spec['type']) {
        case 'str':
        case 'date':
            if (!is_string($v)) {
                throw new FieldError('Input should be a valid string', 'string_type');
            }
            if (preg_match(CONTROL_RE, $v)) {
                throw new FieldError('caracteres de controle nao sao permitidos');
            }
            $len = _ulen($v);
            if (isset($spec['min']) && $len < $spec['min']) {
                $s = $spec['min'] === 1 ? 'character' : 'characters';
                throw new FieldError("String should have at least {$spec['min']} $s", 'string_too_short');
            }
            if (isset($spec['max']) && $len > $spec['max']) {
                throw new FieldError("String should have at most {$spec['max']} characters", 'string_too_long');
            }
            if (isset($spec['pattern']) && !preg_match($spec['pattern'], $v)) {
                throw new FieldError("String should match pattern '" . trim($spec['pattern'], '/D') . "'",
                    'string_pattern_mismatch');
            }
            if ($spec['type'] === 'date' && !valid_iso_date($v)) {
                throw new FieldError('data deve estar no formato AAAA-MM-DD');
            }
            break;
        case 'int':
            if (!is_int($v)) {
                throw new FieldError('Input should be a valid integer', 'int_type');
            }
            _check_bounds($spec, $v);
            break;
        case 'float':
            if (!is_int($v) && !is_float($v)) {
                throw new FieldError('Input should be a valid number', 'float_type');
            }
            if (is_float($v) && !is_finite($v)) {
                throw new FieldError('Input should be a finite number', 'finite_number');
            }
            _check_bounds($spec, $v);
            break;
        case 'bool':
            $v = _to_bool($v);
            break;
        case 'literal':
            if (!in_array($v, $spec['values'], true)) {
                $opts = array_map(fn($x) => is_string($x) ? "'$x'" : (string)$x, $spec['values']);
                $last = array_pop($opts);
                throw new FieldError('Input should be ' . ($opts ? implode(', ', $opts) . ' or ' : '') . $last,
                    'literal_error');
            }
            break;
        case 'list':
            if (!is_array($v) || !array_is_list($v)) {
                throw new FieldError('Input should be a valid list', 'list_type');
            }
            $n = count($v);
            if (isset($spec['min_items']) && $n < $spec['min_items']) {
                throw new FieldError("List should have at least {$spec['min_items']} item"
                    . ($spec['min_items'] === 1 ? '' : 's') . " after validation, not $n", 'too_short');
            }
            if (isset($spec['max_items']) && $n > $spec['max_items']) {
                throw new FieldError("List should have at most {$spec['max_items']} items after validation, not $n",
                    'too_long');
            }
            $res = [];
            foreach ($v as $i => $item) {
                $res[] = validate_object($spec['items'], $item, array_merge($loc, [$i]), $errors);
            }
            $v = $res;
            break;
        default:
            throw new LogicException('tipo desconhecido');
    }
    if (isset($spec['check'])) {
        $v = ($spec['check'])($v);
    }
    return $v;
}

function _check_bounds(array $spec, int|float $v): void
{
    if (isset($spec['gt']) && !($v > $spec['gt'])) {
        throw new FieldError('Input should be greater than ' . _fmt_num($spec['gt']), 'greater_than');
    }
    if (isset($spec['ge']) && !($v >= $spec['ge'])) {
        throw new FieldError('Input should be greater than or equal to ' . _fmt_num($spec['ge']), 'greater_than_equal');
    }
    if (isset($spec['le']) && !($v <= $spec['le'])) {
        throw new FieldError('Input should be less than or equal to ' . _fmt_num($spec['le']), 'less_than_equal');
    }
}

function _to_bool(mixed $v): bool
{
    if (is_bool($v)) {
        return $v;
    }
    if ($v === 0 || $v === 1) {
        return $v === 1;
    }
    if (is_string($v)) {
        $s = strtolower($v);
        if (in_array($s, ['1', 'true', 't', 'yes', 'y', 'on'], true)) {
            return true;
        }
        if (in_array($s, ['0', 'false', 'f', 'no', 'n', 'off'], true)) {
            return false;
        }
    }
    throw new FieldError('Input should be a valid boolean', 'bool_type');
}

// ---------------------------------------------------------------- checks reutilizaveis
function check_ie(string $value): string
{
    $x = trim($value);
    if ($x === '') {
        return '';
    }
    if (strtoupper($x) === 'ISENTO') {
        return 'ISENTO';
    }
    $d = only_digits($x);
    if (strlen($d) < 2 || strlen($d) > 14 || preg_replace('/[0-9.\-\/ ]/', '', $x) !== '') {
        throw new FieldError('IE invalida: use 2 a 14 digitos ou ISENTO');
    }
    return $d;
}

function digits_field(string $value, int $n, string $nome): string
{
    $d = only_digits($value);
    if ($d === '') {
        return '';
    }
    if (strlen($d) !== $n) {
        throw new FieldError("$nome deve ter $n digitos");
    }
    return $d;
}

function check_uf(string $x): string
{
    $x = strtoupper(trim($x));
    if ($x !== '' && !preg_match('/^[A-Z]{2}$/D', $x)) {
        throw new FieldError('uf invalida');
    }
    return $x;
}
