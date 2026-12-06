<?php
declare(strict_types=1);

namespace Dalm\DirectAdmin;

use Dalm\Core\DalmException;
use Dalm\Core\Logger;
use Dalm\Core\ProcessRunner;

final class DaApi
{
    /** @var array<string,array{url:string,expires:int}> */
    private static array $cache = [];

    /**
     * Get a temporary local API URL for a DirectAdmin user using `da api-url`.
     * The URL contains a short-lived login key and is never written to disk.
     *
     * @return array{scheme:string,host:string,port:int,user:string,pass:string}
     */
    public static function credentialsForUser(string $username): array
    {
        $now = time();
        if (isset(self::$cache[$username]) && self::$cache[$username]['expires'] > $now) {
            $parsed = parse_url(self::$cache[$username]['url']);
            if (is_array($parsed)) {
                return self::normalizeParsed($parsed);
            }
        }

        $result = ProcessRunner::runRoot(['da', 'api-url', '--user=' . $username], 30);
        if ($result['exit_code'] !== 0) {
            throw new DalmException(
                'da_api_url_failed',
                'Unable to create a temporary DirectAdmin API login key.',
                500
            );
        }

        $url = trim($result['stdout']);
        $line = strtok($url, "\r\n");
        $url = is_string($line) ? trim($line) : '';
        if ($url === '') {
            throw new DalmException('da_api_url_empty', 'DirectAdmin returned an empty API URL.', 500);
        }

        if (!str_contains($url, '://')) {
            $url = 'https://' . $url;
        }

        $parsed = parse_url($url);
        if (!is_array($parsed) || empty($parsed['host']) || empty($parsed['user']) || !isset($parsed['pass'])) {
            throw new DalmException('da_api_url_invalid', 'DirectAdmin returned an invalid API URL.', 500);
        }

        self::$cache[$username] = ['url' => $url, 'expires' => $now + 43200];
        return self::normalizeParsed($parsed);
    }

    /**
     * @param array<string,mixed> $parsed
     * @return array{scheme:string,host:string,port:int,user:string,pass:string}
     */
    private static function normalizeParsed(array $parsed): array
    {
        $scheme = (string) ($parsed['scheme'] ?? 'https');
        return [
            'scheme' => $scheme,
            'host' => (string) $parsed['host'],
            'port' => (int) ($parsed['port'] ?? ($scheme === 'https' ? 2222 : 2222)),
            'user' => rawurldecode((string) $parsed['user']),
            'pass' => rawurldecode((string) $parsed['pass']),
        ];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function post(string $username, string $endpoint, array $params): array
    {
        $cred = self::credentialsForUser($username);
        $url = $cred['scheme'] . '://' . $cred['host'] . ':' . $cred['port'] . '/' . ltrim($endpoint, '/');

        if (!function_exists('curl_init')) {
            throw new DalmException('curl_missing', 'The PHP curl extension is required for DirectAdmin API calls.', 500);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new DalmException('curl_init', 'Unable to initialize the HTTP client.', 500);
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($params, '', '&'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERPWD => $cred['user'] . ':' . $cred['pass'],
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_SSL_VERIFYPEER => !in_array($cred['host'], ['127.0.0.1', 'localhost', '::1'], true),
            CURLOPT_SSL_VERIFYHOST => in_array($cred['host'], ['127.0.0.1', 'localhost', '::1'], true) ? 0 : 2,
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $status >= 500) {
            Logger::system('error', 'DirectAdmin API request failed', [
                'endpoint' => $endpoint,
                'status' => $status,
                'error' => $error,
                'user' => $username,
            ]);
            throw new DalmException('da_api_failed', 'The DirectAdmin API request failed.', 502);
        }

        $decoded = json_decode((string) $body, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $data = [];
        parse_str((string) $body, $data);
        return is_array($data) ? $data : [];
    }

    public static function setDomainPhp(string $username, string $domain, int $selector): void
    {
        $response = self::post($username, 'CMD_API_DOMAIN', [
            'action' => 'modify',
            'domain' => $domain,
            'php1_select' => (string) $selector,
            'only_affect' => 'php',
        ]);

        if (isset($response['error']) && (string) $response['error'] === '1') {
            $text = (string) ($response['text'] ?? 'DirectAdmin rejected the PHP selector change.');
            throw new DalmException('da_php_selector_failed', $text, 400);
        }
    }
}
