<?php
declare(strict_types=1);

namespace Dalm\Core;

final class Redactor
{
    private const SENSITIVE = [
        'password', 'passwd', 'token', 'secret', 'authorization', 'api_key',
        'app_key', 'private_key', 'deploy_key', 'client_secret', 'access_key',
        'refresh_token', 'mail_password', 'db_password', 'redis_password',
    ];

    /**
     * @param mixed $value
     * @return mixed
     */
    public static function redact(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 8) {
            return '[depth]';
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $lower = strtolower((string) $key);
                $isSensitive = false;
                foreach (self::SENSITIVE as $needle) {
                    if (str_contains($lower, $needle)) {
                        $isSensitive = true;
                        break;
                    }
                }
                $out[$key] = $isSensitive ? '[redacted]' : self::redact($item, $depth + 1);
            }
            return $out;
        }

        if (is_string($value) && strlen($value) > 5000) {
            return substr($value, 0, 5000) . '...[truncated]';
        }

        return $value;
    }

    public static function text(string $text): string
    {
        // Best-effort removal of common credential patterns from command output.
        $text = preg_replace('/https:\/\/[^\/\s:@]+:[^\/\s@]+@/i', 'https://[redacted]@', $text) ?? $text;
        $text = preg_replace('/(Authorization:\s*Basic\s+)[A-Za-z0-9+\/=]+/i', '$1[redacted]', $text) ?? $text;
        $text = preg_replace('/((?:password|passwd|token|secret|api[_-]?key|app[_-]?key)\s*[=:]\s*)[^\s"\']+/i', '$1[redacted]', $text) ?? $text;
        return $text;
    }
}
