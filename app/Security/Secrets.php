<?php
declare(strict_types=1);

namespace Dalm\Security;

use Dalm\Core\DalmException;
use Dalm\Core\Database;

final class Secrets
{
    private const KEY_FILE = '/etc/directadmin-laravel-manager/master.key';
    private const KEY_BYTES = 32;
    private const SODIUM_NONCE_BYTES = 24;
    private const GCM_NONCE_BYTES = 12;

    public static function put(string $projectId, string $kind, string $plaintext): void
    {
        $key = self::key();

        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(self::SODIUM_NONCE_BYTES);
            $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
            $encoded = 'sodium:' . base64_encode($cipher);
        } elseif (function_exists('openssl_encrypt')) {
            $nonce = random_bytes(self::GCM_NONCE_BYTES);
            $tag = '';
            $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
            if ($cipher === false || $tag === '') {
                throw new DalmException('encrypt_failed', 'Unable to encrypt the secret.', 500);
            }
            $encoded = 'openssl:' . base64_encode($tag) . ':' . base64_encode($cipher);
        } else {
            throw new DalmException(
                'crypto_missing',
                'The PHP CLI needs either the sodium or openssl extension to store secrets.',
                500
            );
        }

        $stmt = Database::pdo()->prepare(
            'INSERT INTO secrets(project_id, kind, ciphertext, nonce, created_at)
             VALUES(?, ?, ?, ?, ?)
             ON CONFLICT(project_id, kind) DO UPDATE SET
               ciphertext = excluded.ciphertext, nonce = excluded.nonce, created_at = excluded.created_at'
        );
        $stmt->execute([
            $projectId,
            $kind,
            $encoded,
            base64_encode($nonce),
            time(),
        ]);
    }

    public static function get(string $projectId, string $kind): ?string
    {
        $stmt = Database::pdo()->prepare('SELECT ciphertext, nonce FROM secrets WHERE project_id = ? AND kind = ?');
        $stmt->execute([$projectId, $kind]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        $key = self::key();
        $stored = (string) $row['ciphertext'];
        $nonce = base64_decode((string) $row['nonce'], true);
        if ($nonce === false) {
            return null;
        }

        if (str_starts_with($stored, 'sodium:')) {
            if (!function_exists('sodium_crypto_secretbox_open')) {
                return null;
            }
            $cipher = base64_decode(substr($stored, 7), true);
            if ($cipher === false) {
                return null;
            }
            $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
            return $plain === false ? null : $plain;
        }

        if (str_starts_with($stored, 'openssl:')) {
            if (!function_exists('openssl_decrypt')) {
                return null;
            }
            $parts = explode(':', substr($stored, 8), 2);
            if (count($parts) !== 2) {
                return null;
            }
            $tag = base64_decode($parts[0], true);
            $cipher = base64_decode($parts[1], true);
            if ($tag === false || $cipher === false) {
                return null;
            }
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
            return $plain === false ? null : $plain;
        }

        // Legacy rows written before the prefix was introduced.
        if (function_exists('sodium_crypto_secretbox_open')) {
            $cipher = base64_decode($stored, true);
            if ($cipher === false) {
                return null;
            }
            $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
            return $plain === false ? null : $plain;
        }

        return null;
    }

    public static function delete(string $projectId, string $kind): void
    {
        Database::pdo()->prepare('DELETE FROM secrets WHERE project_id = ? AND kind = ?')->execute([$projectId, $kind]);
    }

    private static function key(): string
    {
        if (is_file(self::KEY_FILE)) {
            @chmod(self::KEY_FILE, 0600);
            $key = base64_decode(trim((string) file_get_contents(self::KEY_FILE)), true);
            if (is_string($key) && strlen($key) === self::KEY_BYTES) {
                return $key;
            }
            throw new DalmException('secret_key_invalid', 'The encryption key file is invalid.', 500);
        }

        $dir = dirname(self::KEY_FILE);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new DalmException('secret_key_dir', 'Unable to create the secrets directory.', 500);
        }

        $key = random_bytes(self::KEY_BYTES);
        if (@file_put_contents(self::KEY_FILE, base64_encode($key) . "\n", LOCK_EX) === false) {
            throw new DalmException('secret_key_write', 'Unable to write the encryption key.', 500);
        }
        @chmod(self::KEY_FILE, 0600);
        return $key;
    }
}
