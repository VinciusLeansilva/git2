<?php

declare(strict_types=1);

use Erp\Core\App;
use Erp\Core\Csrf;
use Erp\Core\Session;
use Erp\Core\Settings;
use Erp\Core\View;
use Erp\Platform\Auth;
use Erp\Platform\Empresa;
use Erp\Support\Dec;

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}

function url(string $path = '/', array $query = []): string
{
    $path = '/' . ltrim($path, '/');
    $query = array_filter($query, static fn ($v) => $v !== null && $v !== '' && $v !== []);
    return $path . ($query ? '?' . http_build_query($query) : '');
}

function abs_url(string $path = '/'): string
{
    return App::url($path);
}

function asset(string $path): string
{
    $path = ltrim($path, '/');
    $file = App::publicPath('assets/' . $path);
    $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : '1';
    return '/assets/' . $path . '?v=' . $v;
}

/** Centavos (int) ou DECIMAL do banco (string) → "R$ 1.234,56". */
function money(int|string|null $value, bool $symbol = true): string
{
    $cents = is_int($value) ? $value : Dec::cents($value);
    $s = Dec::format($cents, 2, 2);
    if (!$symbol) {
        return $s;
    }
    return str_starts_with($s, '-') ? '-R$ ' . substr($s, 1) : 'R$ ' . $s;
}

/** Valor para campo de formulário ("1.234,56"), vazio quando nulo. */
function money_input(int|string|null $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    return Dec::format(is_int($value) ? $value : Dec::cents($value), 2, 2);
}

/** Quantidade (milésimos ou DECIMAL do banco) → "1.234,5". */
function qty(int|string|null $value, int $maxDecimals = 3): string
{
    $milli = is_int($value) ? $value : Dec::milli($value);
    return Dec::format($milli, 3, 0, $maxDecimals);
}

/** Percentual DECIMAL(…,4)/escala 4 → "12,5%". */
function pct(int|string|null $value, int $maxDecimals = 2): string
{
    $v = is_int($value) ? $value : Dec::e4($value);
    return Dec::format($v, 4, 0, $maxDecimals) . '%';
}

function csrf_token(): string
{
    return Csrf::token();
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Csrf::token()) . '">';
}

function nonce(): string
{
    return View::nonce();
}

function old(string $key, mixed $default = ''): mixed
{
    return Session::old($key, $default);
}

/** Estado de checkbox: o valor reenviado se o formulário voltou com erro; senão o valor salvo. */
function old_checked(string $key, bool $default): bool
{
    return Session::hasOld() ? !empty(Session::old($key)) : $default;
}

/** Selo "Demonstração" para registros fictícios carregados na instalação. */
function demo_badge(array|bool|int|null $row): string
{
    $is = is_array($row) ? !empty($row['demo']) : (bool) $row;
    return $is ? '<span class="badge badge-purple" title="Registro fictício dos dados de demonstração">Demonstração</span>' : '';
}

function error_for(string $key): string
{
    $errors = Session::errors();
    return isset($errors[$key])
        ? '<p class="field-error" id="err-' . e(str_replace(['[', ']'], ['-', ''], $key)) . '" role="alert">' . e($errors[$key]) . '</p>'
        : '';
}

function has_error(string $key): bool
{
    return isset(Session::errors()[$key]);
}

function setting(string $key, ?string $default = null): string
{
    return Settings::get($key, $default);
}

function app_name(): string
{
    return Settings::appName();
}

function can(string ...$perms): bool
{
    return Auth::canAny($perms);
}

/** @return array<string,mixed>|null */
function empresa_atual(): ?array
{
    return Empresa::atual();
}

function dt(?string $datetime, string $format = 'd/m/Y H:i'): string
{
    if (!$datetime) {
        return '';
    }
    $ts = strtotime($datetime);
    return $ts ? date($format, $ts) : '';
}

function d(?string $date): string
{
    return dt($date, 'd/m/Y');
}

function date_br(?string $datetime): string
{
    if (!$datetime) {
        return '';
    }
    $ts = strtotime($datetime);
    return $ts ? date('j', $ts) . ' de ' . mes_nome((int) date('n', $ts)) . ' de ' . date('Y', $ts) : '';
}

function mes_nome(int $mes, bool $curto = false): string
{
    $nomes = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    $n = $nomes[$mes] ?? '';
    return $curto ? mb_substr($n, 0, 3) : $n;
}

/** "2026-03-01" → "mar/2026". */
function competencia(?string $date): string
{
    if (!$date) {
        return '';
    }
    $ts = strtotime($date);
    return $ts ? mes_nome((int) date('n', $ts), true) . '/' . date('Y', $ts) : '';
}

function plural(int $n, string $singular, string $plural): string
{
    return number_format($n, 0, ',', '.') . ' ' . ($n === 1 ? $singular : $plural);
}

function json_attr(mixed $data): string
{
    return e((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
}

function json_script(mixed $data): string
{
    return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/** CPF/CNPJ formatado a partir de dígitos. */
function doc_fmt(?string $doc): string
{
    $d = preg_replace('/\D/', '', (string) $doc) ?? '';
    if (strlen($d) === 11) {
        return substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9, 2);
    }
    if (strlen($d) === 14) {
        return substr($d, 0, 2) . '.' . substr($d, 2, 3) . '.' . substr($d, 5, 3) . '/' . substr($d, 8, 4) . '-' . substr($d, 12, 2);
    }
    return (string) $doc;
}

function phone_fmt(?string $phone): string
{
    $d = preg_replace('/\D/', '', (string) $phone) ?? '';
    if (strlen($d) === 11) {
        return '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 5) . '-' . substr($d, 7);
    }
    if (strlen($d) === 10) {
        return '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 4) . '-' . substr($d, 6);
    }
    return (string) $phone;
}

function cep_fmt(?string $cep): string
{
    $d = preg_replace('/\D/', '', (string) $cep) ?? '';
    return strlen($d) === 8 ? substr($d, 0, 5) . '-' . substr($d, 5) : (string) $cep;
}

function whatsapp_link(string $number, string $message = ''): string
{
    $n = preg_replace('/\D+/', '', $number) ?? '';
    if ($n === '') {
        return '';
    }
    if (strlen($n) <= 11) {
        $n = '55' . $n;
    }
    return 'https://wa.me/' . $n . ($message !== '' ? '?text=' . rawurlencode($message) : '');
}

/**
 * Selo de situação. $map: status => [rótulo, cor] (cores: green, yellow, red, blue, gray, purple, indigo).
 * @param array<string,array{0:string,1:string}> $map
 */
function badge(string $status, array $map): string
{
    [$label, $color] = $map[$status] ?? [$status, 'gray'];
    return '<span class="badge badge-' . e($color) . '">' . e($label) . '</span>';
}

function icon(string $name, string $class = 'h-5 w-5'): string
{
    static $paths = [
        'adjustments' => '<path d="M12 6V4m0 2a2 2 0 1 0 0 4m0-4a2 2 0 1 1 0 4m-6 8a2 2 0 1 0 0-4m0 4a2 2 0 1 1 0-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 1 0 0-4m0 4a2 2 0 1 1 0-4m0 4v2m0-6V4"/>',
        'alert' => '<path d="M12 9v2m0 4h.01m-6.9 4h13.8c1.5 0 2.5-1.7 1.7-3L13.7 4c-.8-1.3-2.6-1.3-3.4 0L3.4 16c-.8 1.3.2 3 1.7 3z"/>',
        'archive' => '<path d="M5 8h14M5 8a2 2 0 1 1 0-4h14a2 2 0 1 1 0 4M5 8v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8m-9 4h4"/>',
        'arrow-down' => '<path d="M19 14l-7 7m0 0-7-7m7 7V3"/>',
        'arrow-left' => '<path d="M10 19l-7-7m0 0 7-7m-7 7h18"/>',
        'arrow-right' => '<path d="M14 5l7 7m0 0-7 7m7-7H3"/>',
        'arrow-up' => '<path d="M5 10l7-7m0 0 7 7m-7-7v18"/>',
        'arrows' => '<path d="M8 7h12m0 0-4-4m4 4-4 4m0 6H4m0 0 4 4m-4-4 4-4"/>',
        'ban' => '<path d="M18.4 18.4A9 9 0 0 0 5.6 5.6m12.8 12.8A9 9 0 0 1 5.6 5.6m12.8 12.8L5.6 5.6"/>',
        'bank' => '<path d="M8 14v3m4-3v3m4-3v3M3 21h18M3 10h18M3 7l9-4 9 4M4 10h16v11H4V10z"/>',
        'barcode' => '<path d="M4 5v14M7 5v14M10 5v14M14 5v14M17 5v14M20 5v14"/>',
        'bell' => '<path d="M15 17h5l-1.4-1.4A2 2 0 0 1 18 14.2V11a6 6 0 0 0-4-5.7V5a2 2 0 1 0-4 0v.3C7.7 6.2 6 8.4 6 11v3.2c0 .5-.2 1-.6 1.4L4 17h5m6 0v1a3 3 0 1 1-6 0v-1m6 0H9"/>',
        'box' => '<path d="M20 7 12 3 4 7m16 0-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>',
        'building' => '<path d="M19 21V5a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v5m-4 0h4"/>',
        'calculator' => '<path d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2z"/>',
        'calendar' => '<path d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2z"/>',
        'card' => '<path d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 0 0 3-3V8a3 3 0 0 0-3-3H6a3 3 0 0 0-3 3v8a3 3 0 0 0 3 3z"/>',
        'cart' => '<path d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13 5.4 5M7 13l-2.3 2.3c-.6.6-.2 1.7.7 1.7H17m0 0a2 2 0 1 0 0 4 2 2 0 0 0 0-4zm-8 2a2 2 0 1 1-4 0 2 2 0 0 1 4 0z"/>',
        'cash' => '<path d="M17 9V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2m2 4h10a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2zm7-5a2 2 0 1 1-4 0 2 2 0 0 1 4 0z"/>',
        'chart' => '<path d="M9 19v-6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2zm0 0V9a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v10m-6 0a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2m0 0V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-2a2 2 0 0 1-2-2z"/>',
        'check' => '<path d="m5 13 4 4L19 7"/>',
        'check-circle' => '<path d="M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0z"/>',
        'chevron-down' => '<path d="m19 9-7 7-7-7"/>',
        'chevron-left' => '<path d="m15 19-7-7 7-7"/>',
        'chevron-right' => '<path d="m9 5 7 7-7 7"/>',
        'chevron-up' => '<path d="m5 15 7-7 7 7"/>',
        'chevrons-left' => '<path d="M11 19l-7-7 7-7m8 14-7-7 7-7"/>',
        'clipboard' => '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"/>',
        'clock' => '<path d="M12 8v4l3 3m6-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0z"/>',
        'code' => '<path d="M10 20l4-16m4 4 4 4-4 4M6 16l-4-4 4-4"/>',
        'cog' => '<path d="M10.3 4.3c.4-1.8 3-1.8 3.4 0a1.7 1.7 0 0 0 2.6 1c1.5-.9 3.3.8 2.4 2.4a1.7 1.7 0 0 0 1 2.6c1.8.4 1.8 3 0 3.4a1.7 1.7 0 0 0-1 2.6c.9 1.5-.8 3.3-2.4 2.4a1.7 1.7 0 0 0-2.6 1c-.4 1.8-3 1.8-3.4 0a1.7 1.7 0 0 0-2.6-1c-1.5.9-3.3-.8-2.4-2.4a1.7 1.7 0 0 0-1-2.6c-1.8-.4-1.8-3 0-3.4a1.7 1.7 0 0 0 1-2.6c-.9-1.5.8-3.3 2.4-2.4 1 .6 2.3.1 2.6-1z"/><path d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/>',
        'command' => '<path d="M15 6v12a3 3 0 1 0 3-3H6a3 3 0 1 0 3 3V6a3 3 0 1 0-3 3h12a3 3 0 1 0-3-3"/>',
        'copy' => '<path d="M8 16H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v2m-6 12h8a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-8a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2z"/>',
        'doc' => '<path d="M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.6a1 1 0 0 1 .7.3l5.4 5.4a1 1 0 0 1 .3.7V19a2 2 0 0 1-2 2z"/>',
        'dots' => '<path d="M5 12h.01M12 12h.01M19 12h.01M6 12a1 1 0 1 1-2 0 1 1 0 0 1 2 0zm7 0a1 1 0 1 1-2 0 1 1 0 0 1 2 0zm7 0a1 1 0 1 1-2 0 1 1 0 0 1 2 0z"/>',
        'download' => '<path d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4-4 4m0 0-4-4m4 4V4"/>',
        'edit' => '<path d="M15.2 5.2l3.6 3.6m-2.1-5.1a2.5 2.5 0 1 1 3.6 3.6L6.5 21.1H3v-3.6L16.7 3.7z"/>',
        'external' => '<path d="M10 6H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4M14 4h6m0 0v6m0-6L10 14"/>',
        'eye' => '<path d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/><path d="M2.5 12C3.8 7.9 7.6 5 12 5s8.2 2.9 9.5 7c-1.3 4.1-5.1 7-9.5 7s-8.2-2.9-9.5-7z"/>',
        'filter' => '<path d="M3 4a1 1 0 0 1 1-1h16a1 1 0 0 1 1 1v2.6a1 1 0 0 1-.3.7l-6.4 6.4a1 1 0 0 0-.3.7V17l-4 4v-6.6a1 1 0 0 0-.3-.7L3.3 7.3A1 1 0 0 1 3 6.6V4z"/>',
        'flag' => '<path d="M3 21v-4m0 0V5a2 2 0 0 1 2-2h6.5l1 1H21l-3 6 3 6h-8.5l-1-1H5a2 2 0 0 0-2 2z"/>',
        'grid' => '<path d="M4 6a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6zm10 0a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2a2 2 0 0 1-2 2h-2a2 2 0 0 1-2-2V6zM4 16a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2zm10 0a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2a2 2 0 0 1-2 2h-2a2 2 0 0 1-2-2v-2z"/>',
        'help' => '<path d="M8.2 9a4 4 0 0 1 7.5 1c0 2.2-3.7 2.6-3.7 4M12 17h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z"/>',
        'home' => '<path d="m3 12 2-2m0 0 7-7 7 7M5 10v10a1 1 0 0 0 1 1h3m10-11 2 2m-2-2v10a1 1 0 0 1-1 1h-3m-6 0a1 1 0 0 0 1-1v-4a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v4a1 1 0 0 0 1 1m-6 0h6"/>',
        'image' => '<path d="m4 16 4.6-4.6a2 2 0 0 1 2.8 0L16 16m-2-2 1.6-1.6a2 2 0 0 1 2.8 0L20 14M14 8h.01M6 20h12a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2z"/>',
        'inbox' => '<path d="M8 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-2m-4-1v8m0 0 3-3m-3 3L9 8m-5 5h2.6a1 1 0 0 1 .7.3l2.4 2.4a1 1 0 0 0 .7.3h3.2a1 1 0 0 0 .7-.3l2.4-2.4a1 1 0 0 1 .7-.3H20"/>',
        'info' => '<path d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z"/>',
        'kanban' => '<path d="M9 17V7m0 10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2m0 10a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 7a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2m0 10V7m0 10a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2a2 2 0 0 0-2 2"/>',
        'key' => '<path d="M15 7a2 2 0 0 1 2 2m4 0a6 6 0 0 1-7.7 5.7L11 17H9v2H7v2H4a1 1 0 0 1-1-1v-2.6a1 1 0 0 1 .3-.7l6-6A6 6 0 1 1 21 9z"/>',
        'layers' => '<path d="M19 11H5m14 0a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-6a2 2 0 0 1 2-2m14 0V9a2 2 0 0 0-2-2M5 11V9a2 2 0 0 1 2-2m0 0V5a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v2M7 7h10"/>',
        'link' => '<path d="M13.8 10.2a4 4 0 0 0-5.6 0l-4 4a4 4 0 1 0 5.6 5.6l1.1-1.1m-.7-4.9a4 4 0 0 0 5.6 0l4-4a4 4 0 0 0-5.6-5.6l-1.1 1.1"/>',
        'list' => '<path d="M4 6h16M4 10h16M4 14h16M4 18h16"/>',
        'lock' => '<path d="M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2zm10-10V7a4 4 0 0 0-8 0v4h8z"/>',
        'logout' => '<path d="M17 16l4-4m0 0-4-4m4 4H7m6 4v1a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h4a3 3 0 0 1 3 3v1"/>',
        'mail' => '<path d="m3 8 7.9 5.3a2 2 0 0 0 2.2 0L21 8M5 19h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2z"/>',
        'map-pin' => '<path d="M17.7 16.7 13.4 21a2 2 0 0 1-2.8 0l-4.3-4.3a8 8 0 1 1 11.4 0z"/><path d="M15 11a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'minus' => '<path d="M5 12h14"/>',
        'moon' => '<path d="M20.4 15.4A9 9 0 0 1 8.6 3.6 9 9 0 1 0 20.4 15.4z"/>',
        'paperclip' => '<path d="M15.2 7l-6.6 6.6a2 2 0 1 0 2.8 2.8l6.4-6.6a4 4 0 0 0-5.6-5.6l-6.4 6.5a6 6 0 1 0 8.5 8.5L20.5 13"/>',
        'phone' => '<path d="M3 5a2 2 0 0 1 2-2h3.3a1 1 0 0 1 .9.7l1.5 4.5a1 1 0 0 1-.5 1.2l-2.3 1.1a11 11 0 0 0 5.5 5.5l1.1-2.3a1 1 0 0 1 1.2-.5l4.5 1.5a1 1 0 0 1 .7.9V19a2 2 0 0 1-2 2h-1C9.7 21 3 14.3 3 6V5z"/>',
        'pie' => '<path d="M11 3.1A9 9 0 1 0 20.9 13H11V3.1z"/><path d="M20.5 9H15V3.5A9 9 0 0 1 20.5 9z"/>',
        'pix' => '<path d="m12 3 4.5 4.5-4.5 4.5-4.5-4.5L12 3zm0 9 4.5 4.5L12 21l-4.5-4.5L12 12zM3 12l4.5-4.5L12 12l-4.5 4.5L3 12zm9 0 4.5-4.5L21 12l-4.5 4.5L12 12z"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'presentation' => '<path d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V4z"/>',
        'printer' => '<path d="M17 17h2a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h2m2 4h6a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2zm8-12V5a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v4h10z"/>',
        'qrcode' => '<path d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 0 0 1-1V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v2a1 1 0 0 0 1 1zm12 0h2a1 1 0 0 0 1-1V5a1 1 0 0 0-1-1h-2a1 1 0 0 0-1 1v2a1 1 0 0 0 1 1zM5 20h2a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v2a1 1 0 0 0 1 1z"/>',
        'receipt' => '<path d="m9 14 6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2z"/>',
        'refresh' => '<path d="M4 4v6h6M20 20v-6h-6"/><path d="M20 10A8 8 0 0 0 6.3 6.3L4 10m16 4-2.3 3.7A8 8 0 0 1 4 14"/>',
        'reply' => '<path d="M3 10h10a8 8 0 0 1 8 8v2M3 10l6 6m-6-6 6-6"/>',
        'scale' => '<path d="M3 6l3 1m0 0-3 9a5 5 0 0 0 6 0M6 7l3 9M6 7l6-2m6 2 3-1m-3 1-3 9a5 5 0 0 0 6 0M18 7l3 9m-3-9-6-2m0-2v2m0 16V5m0 16H9m3 0h3"/>',
        'search' => '<path d="m21 21-4.35-4.35M17 10.5a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0z"/>',
        'selector' => '<path d="M8 9l4-4 4 4m0 6-4 4-4-4"/>',
        'send' => '<path d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/>',
        'shield' => '<path d="M12 3 4 6v6c0 5 3.4 8.7 8 9 4.6-.3 8-4 8-9V6l-8-3z"/><path d="m9 12 2 2 4-4"/>',
        'sort' => '<path d="M7 16V4m0 0L3 8m4-4 4 4m6 0v12m0 0 4-4m-4 4-4-4"/>',
        'sparkles' => '<path d="M5 3v4M3 5h4M6 17v4m-2-2h4m5-16 2.3 6.9L22 12l-6.7 2.1L13 21l-2.3-6.9L4 12l6.7-2.1L13 3z"/>',
        'sun' => '<path d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.4 6.4-.7-.7M6.3 6.3l-.7-.7m12.8 0-.7.7M6.3 17.7l-.7.7M16 12a4 4 0 1 1-8 0 4 4 0 0 1 8 0z"/>',
        'tag' => '<path d="M7 7h.01M7 3h5c.5 0 1 .2 1.4.6l7 7a2 2 0 0 1 0 2.8l-7 7a2 2 0 0 1-2.8 0l-7-7A2 2 0 0 1 3 12V7a4 4 0 0 1 4-4z"/>',
        'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
        'trash' => '<path d="M19 7l-.9 12.1A2 2 0 0 1 16.1 21H7.9a2 2 0 0 1-2-1.9L5 7m5 4v6m4-6v6M15 7V4a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v3M4 7h16"/>',
        'trending-down' => '<path d="M13 17h8m0 0V9m0 8-8-8-4 4-6-6"/>',
        'trending-up' => '<path d="M13 7h8m0 0v8m0-8-8 8-4-4-6 6"/>',
        'truck' => '<path d="M3 7h11v9H3zM14 10h4l3 3v3h-7zM7.5 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3zm10 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z"/>',
        'unlock' => '<path d="M8 11V7a4 4 0 1 1 8 0m-4 8v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2z"/>',
        'upload' => '<path d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-8-4-4m0 0L8 8m4-4v12"/>',
        'user' => '<path d="M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0zM12 14a7 7 0 0 0-7 7h14a7 7 0 0 0-7-7z"/>',
        'users' => '<path d="M17 20h5v-2a3 3 0 0 0-5.4-1.9M17 20H7m10 0v-2c0-.7-.1-1.3-.4-1.9M7 20H2v-2a3 3 0 0 1 5.4-1.9M7 20v-2c0-.7.1-1.3.4-1.9m0 0a5 5 0 0 1 9.3 0M15 7a3 3 0 1 1-6 0 3 3 0 0 1 6 0zm6 3a2 2 0 1 1-4 0 2 2 0 0 1 4 0zM7 10a2 2 0 1 1-4 0 2 2 0 0 1 4 0z"/>',
        'whatsapp' => '<path d="M20.5 3.5A11.8 11.8 0 0 0 1.9 17.8L.6 23.4l5.8-1.3A11.8 11.8 0 0 0 20.5 3.5zM12 21.4a9.6 9.6 0 0 1-4.9-1.3l-.4-.2-3.4.8.8-3.3-.2-.4a9.6 9.6 0 1 1 8.1 4.4zm5.3-7.2c-.3-.1-1.7-.9-2-1s-.5-.1-.7.1-.8 1-1 1.2-.4.2-.6.1a7.9 7.9 0 0 1-3.9-3.4c-.3-.5.3-.5.8-1.6.1-.2 0-.4 0-.5l-.9-2.2c-.2-.6-.5-.5-.7-.5h-.6a1.1 1.1 0 0 0-.8.4 3.4 3.4 0 0 0-1.1 2.5 5.9 5.9 0 0 0 1.2 3.1 13.4 13.4 0 0 0 5.2 4.6c1.9.8 2.7.9 3.6.8a3.1 3.1 0 0 0 2-1.4 2.5 2.5 0 0 0 .2-1.4c-.1-.2-.3-.3-.6-.4z" fill="currentColor" stroke="none"/>',
        'wrench' => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.8-3.8a6 6 0 0 1-7.9 7.9l-6.9 6.9a2.1 2.1 0 0 1-3-3l6.9-6.9a6 6 0 0 1 7.9-7.9l-3.8 3.8z"/>',
        'x' => '<path d="M6 18 18 6M6 6l12 12"/>',
        'x-circle' => '<path d="M10 14l2-2m0 0 2-2m-2 2-2-2m2 2 2 2m7-2a9 9 0 1 1-18 0 9 9 0 0 1 18 0z"/>',
        'zap' => '<path d="M13 10V3L4 14h7v7l9-11h-7z"/>',
    ];
    $p = $paths[$name] ?? $paths['info'];
    return '<svg class="' . e($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p . '</svg>';
}

/** Classe de campo com estado de erro. */
function field_class(string $name, string $base = 'input'): string
{
    return $base . (has_error($name) ? ' is-invalid' : '');
}

/** Atributos de acessibilidade para campos com erro. */
function field_aria(string $name): string
{
    return has_error($name) ? ' aria-invalid="true" aria-describedby="err-' . e(str_replace(['[', ']'], ['-', ''], $name)) . '"' : '';
}

/** Opções de <select> a partir de [valor => rótulo]. */
function options(array $map, mixed $selected = null, ?string $placeholder = null): string
{
    $html = $placeholder !== null ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($map as $value => $label) {
        $sel = $selected !== null && (string) $selected === (string) $value ? ' selected' : '';
        $html .= '<option value="' . e((string) $value) . '"' . $sel . '>' . e((string) $label) . '</option>';
    }
    return $html;
}

/** Valor com sinal e cor (positivo verde, negativo vermelho). */
function money_signed(int|string|null $value): string
{
    $cents = is_string($value) ? \Erp\Support\Dec::cents($value) : (int) $value;
    $cls = $cents < 0 ? 'money-neg' : ($cents > 0 ? '' : 'text-ink-faint');
    return '<span class="tnum ' . $cls . '">' . e(money($cents)) . '</span>';
}

/** Variação percentual entre dois valores (escala livre), ou null quando a base é zero. */
function delta_pct(int $atual, int $anterior): ?float
{
    if ($anterior === 0) {
        return null;
    }
    return round(($atual - $anterior) / abs($anterior) * 100, 1);
}

/** Selo de variação: "▲ 12,3%" verde ou "▼ 4,0%" vermelho. $inverso para despesas (queda é boa). */
function delta_badge(?float $pct, bool $inverso = false): string
{
    if ($pct === null) {
        return '<span class="delta-flat">—</span>';
    }
    $up = $pct > 0;
    $good = $inverso ? !$up : $up;
    $cls = abs($pct) < 0.05 ? 'delta-flat' : ($good ? 'delta-up' : 'delta-down');
    $arrow = abs($pct) < 0.05 ? '' : ($up ? '▲ ' : '▼ ');
    return '<span class="' . $cls . '">' . $arrow . e(number_format(abs($pct), 1, ',', '.')) . '%</span>';
}

/** Querystring atual mesclada com alterações (para filtros, ordenação e paginação). */
function qs(array $changes = []): string
{
    $q = array_merge($_GET, $changes);
    $q = array_filter($q, static fn ($v) => $v !== null && $v !== '' && $v !== []);
    return $q ? '?' . http_build_query($q) : '';
}

/** Cabeçalho de coluna ordenável. */
function sort_th(string $label, string $col, string $current, string $class = ''): string
{
    $dir = 'asc';
    $arrow = '';
    if ($current === $col) {
        $dir = 'desc';
        $arrow = ' ↑';
    } elseif ($current === '-' . $col) {
        $arrow = ' ↓';
    }
    $sort = $dir === 'desc' ? '-' . $col : $col;
    return '<th class="' . e($class) . '"' . ($arrow ? ' aria-sort="' . ($arrow === ' ↑' ? 'ascending' : 'descending') . '"' : '') . '><a class="sort-link" href="' . e(qs(['sort' => $sort, 'page' => null])) . '">' . e($label) . e($arrow) . '</a></th>';
}
