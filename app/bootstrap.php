<?php
declare(strict_types=1);

/**
 * Shared bootstrap for plugin UI scripts and the privileged daemon.
 * This file deliberately has no framework dependency.
 */

define('DALM_ROOT', dirname(__DIR__));
define('DALM_APP', DALM_ROOT . '/app');
define('DALM_PLUGIN_NAME', 'directadmin_laravel_manager');

// Plugin output is embedded into the DirectAdmin skin or sent as JSON. Never
// let PHP warnings corrupt the response; log them instead.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

spl_autoload_register(static function (string $class): void {
    $prefix = 'Dalm\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = DALM_APP . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once DALM_APP . '/Core/Config.php';
require_once DALM_APP . '/Core/DalmException.php';

use Dalm\Core\Config;
use Dalm\Core\DalmException;

/**
 * Read the current DirectAdmin / OS user from the process credentials.
 * Never trust USERNAME from the environment for authorization.
 *
 * @return array{username:string,uid:int,gid:int,home:string}
 */
function dalm_os_user(): array
{
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $uid = posix_geteuid();
        $entry = posix_getpwuid($uid);
        if (is_array($entry) && !empty($entry['name'])) {
            return [
                'username' => (string) $entry['name'],
                'uid' => (int) $entry['uid'],
                'gid' => (int) $entry['gid'],
                'home' => (string) $entry['dir'],
            ];
        }
    }

    // Fallback for hardened CLI builds that disable posix_*.
    // Authorization still depends on the 0600 token file, not on this value.
    $username = (string) (getenv('USERNAME') ?: '');
    if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/', $username)) {
        $lines = @file('/etc/passwd', FILE_IGNORE_NEW_LINES) ?: [];
        foreach ($lines as $line) {
            $parts = explode(':', $line);
            if (($parts[0] ?? '') !== $username || count($parts) < 7) {
                continue;
            }
            return [
                'username' => $username,
                'uid' => (int) $parts[2],
                'gid' => (int) $parts[3],
                'home' => (string) $parts[5],
            ];
        }
    }

    throw new DalmException('os_user_unknown', 'Unable to determine the current OS user.', 500);
}

/**
 * @return array{username:string,uid:int,gid:int,home:string,token:string,who:array}
 */
function dalm_context(): array
{
    $os = dalm_os_user();
    $username = $os['username'];
    $home = rtrim($os['home'], '/');

    $userConf = '/usr/local/directadmin/data/users/' . $username . '/user.conf';
    if (!is_file($userConf)) {
        throw new DalmException(
            'not_a_da_user',
            'This plugin can only be used by a DirectAdmin account.',
            403
        );
    }

    $stateDir = $home . '/' . Config::get('paths.user_state_dir', '.directadmin-laravel-manager');
    if (is_link($stateDir)) {
        throw new DalmException('token_permissions', 'The plugin state directory must not be a symbolic link.', 500);
    }
    $tokenFile = $stateDir . '/client.token';
    $token = '';

    if (is_link($tokenFile)) {
        throw new DalmException('token_permissions', 'The plugin token file must not be a symbolic link.', 500);
    }

    if (is_file($tokenFile)) {
        $owner = @fileowner($tokenFile);
        $perms = @fileperms($tokenFile);
        if ($owner !== $os['uid'] || $perms === false || ($perms & 0077) !== 0) {
            throw new DalmException(
                'token_permissions',
                'The plugin token file has unsafe permissions. Ask the server administrator to run the repair command.',
                500
            );
        }
        $token = trim((string) file_get_contents($tokenFile));
    }

    $who = [];
    if ($token !== '') {
        $who = dalm_daemon('auth.whoami', [], $token);
    }

    return [
        'username' => $username,
        'uid' => $os['uid'],
        'gid' => $os['gid'],
        'home' => $home,
        'token' => $token,
        'who' => $who,
    ];
}

/**
 * Call the privileged daemon over its Unix socket.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function dalm_daemon(string $method, array $params = [], ?string $token = null): array
{
    $socket = (string) Config::get('daemon.socket');
    $errno = 0;
    $errstr = '';

    $fp = @stream_socket_client('unix://' . $socket, $errno, $errstr, 10);
    if (!is_resource($fp)) {
        throw new DalmException(
            'daemon_unavailable',
            'The Laravel Manager service is not running. Ask the administrator to start dalmd.',
            503
        );
    }

    $request = [
        'token' => $token ?? '',
        'method' => $method,
        'params' => $params,
        'id' => bin2hex(random_bytes(8)),
        'meta' => [
            'ip' => dalm_client_ip(),
            'ua' => dalm_user_agent(),
        ],
    ];

    $payload = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        fclose($fp);
        throw new DalmException('encode_failed', 'Unable to encode the request.', 500);
    }

    stream_set_timeout($fp, 120);
    fwrite($fp, $payload . "\n");
    $line = fgets($fp, (int) Config::get('daemon.max_request_bytes', 1048576));
    fclose($fp);

    if ($line === false || trim($line) === '') {
        throw new DalmException('daemon_empty_response', 'The Laravel Manager service returned an empty response.', 502);
    }

    $response = json_decode(trim($line), true);
    if (!is_array($response)) {
        throw new DalmException('daemon_bad_response', 'The Laravel Manager service returned an invalid response.', 502);
    }

    if (empty($response['ok'])) {
        $error = is_array($response['error'] ?? null) ? $response['error'] : [];
        throw new DalmException(
            (string) ($error['code'] ?? 'daemon_error'),
            (string) ($error['message'] ?? 'The operation failed.'),
            (int) ($error['status'] ?? 400)
        );
    }

    return is_array($response['data'] ?? null) ? $response['data'] : [];
}

/**
 * Parse a DirectAdmin plugin POST body. DirectAdmin does not populate $_POST
 * for CLI plugin scripts.
 *
 * @return array<string,mixed>
 */
function dalm_post(): array
{
    $raw = (string) (getenv('POST') ?: '');

    if ($raw === '') {
        return [];
    }

    $trimmed = ltrim($raw);
    if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
        $json = json_decode($trimmed, true);
        return is_array($json) ? $json : [];
    }

    $data = [];
    parse_str(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $data);
    return is_array($data) ? $data : [];
}

/**
 * Read a query string parameter without relying on $_GET.
 */
function dalm_query(string $key, mixed $default = null): mixed
{
    $qs = (string) (getenv('QUERY_STRING') ?: '');
    $data = [];
    if ($qs !== '') {
        parse_str(html_entity_decode($qs, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $data);
    }

    return $data[$key] ?? $default;
}

function dalm_request_method(): string
{
    $method = strtoupper((string) (getenv('REQUEST_METHOD') ?: 'GET'));
    return in_array($method, ['GET', 'POST'], true) ? $method : 'GET';
}

function dalm_client_ip(): string
{
    return (string) (getenv('REMOTE_ADDR') ?: '');
}

function dalm_user_agent(): string
{
    return substr((string) (getenv('HTTP_USER_AGENT') ?: ''), 0, 255);
}

/**
 * A stateless, user-bound CSRF token. The signing key is the per-user client
 * token which is never exposed to the browser. A cross-site attacker can see
 * the token in the page only if it can read the page, which SOP prevents.
 */
function dalm_csrf_token(string $clientToken): string
{
    $ttl = (int) Config::get('security.csrf_ttl', 7200);
    $exp = time() + $ttl;
    $nonce = bin2hex(random_bytes(12));
    $sig = hash_hmac('sha256', 'api|' . $exp . '|' . $nonce, $clientToken);

    return rtrim(strtr(base64_encode($exp . '.' . $nonce . '.' . $sig), '+/', '-_'), '=');
}

function dalm_csrf_verify(?string $value, string $clientToken): bool
{
    if (!is_string($value) || $value === '') {
        return false;
    }

    $normalized = strtr($value, '-_', '+/');
    $normalized .= str_repeat('=', (4 - (strlen($normalized) % 4)) % 4);
    $decoded = base64_decode($normalized, true);
    if ($decoded === false) {
        return false;
    }

    $parts = explode('.', $decoded);
    if (count($parts) !== 3) {
        return false;
    }

    [$exp, $nonce, $sig] = $parts;
    if (!ctype_digit($exp) || (int) $exp < time()) {
        return false;
    }

    $expected = hash_hmac('sha256', 'api|' . $exp . '|' . $nonce, $clientToken);
    return hash_equals($expected, $sig);
}

function dalm_ui_lang(): string
{
    $lang = (string) (dalm_query('lang', '') ?: '');
    $allowed = (array) Config::get('ui.languages', ['en']);
    if ($lang !== '' && in_array($lang, $allowed, true)) {
        return $lang;
    }

    return (string) Config::get('ui.default_lang', 'en');
}

/**
 * @return array<string,string>
 */
function dalm_lang(): array
{
    static $cache = [];
    $lang = dalm_ui_lang();
    if (!isset($cache[$lang])) {
        $file = DALM_ROOT . '/lang/' . $lang . '.php';
        $cache[$lang] = is_file($file) ? (array) require $file : [];
    }

    return $cache[$lang];
}

function dalm_t(string $key, array $replace = []): string
{
    $lang = dalm_lang();
    $text = $lang[$key] ?? $key;
    foreach ($replace as $k => $v) {
        $text = str_replace(':' . $k, (string) $v, $text);
    }

    return $text;
}

function dalm_e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dalm_json(mixed $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return $json === false ? 'null' : $json;
}

function dalm_redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function dalm_format_bytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $value = (float) $bytes;
    while ($value >= 1024 && $i < count($units) - 1) {
        $value /= 1024;
        $i++;
    }
    return number_format($value, $i === 0 ? 0 : 1) . ' ' . $units[$i];
}

function dalm_status_class(string $status): string
{
    return match ($status) {
        'active' => 'ok',
        'provisioning', 'repairing', 'queued', 'running' => 'warn',
        'failed', 'deleted', 'orphaned' => 'bad',
        'disabled' => 'muted',
        default => 'muted',
    };
}
