<?php
declare(strict_types=1);

namespace Dalm\DirectAdmin;

use Dalm\Core\Config;
use Dalm\Core\DalmException;
use Dalm\Core\KeyValueFile;
use Dalm\Core\ProcessRunner;

final class PhpRuntime
{
    /** @var array<string,mixed>|null */
    private static ?array $cache = null;
    private static int $cacheMtime = 0;

    /**
     * @return array{versions:list<array<string,mixed>>,by_selector:array<int,array<string,mixed>>,by_version:array<string,array<string,mixed>>}
     */
    public static function discover(): array
    {
        $optionsFile = (string) Config::get('php.options_conf');
        $mtime = is_file($optionsFile) ? (int) filemtime($optionsFile) : 0;
        if (self::$cache !== null && self::$cacheMtime === $mtime) {
            return self::$cache;
        }

        $options = is_file($optionsFile) ? KeyValueFile::read($optionsFile) : [];
        $versions = [];
        $seen = [];

        for ($i = 1; $i <= 9; $i++) {
            $release = trim((string) ($options['php' . $i . '_release'] ?? ''));
            if ($release === '' || strtolower($release) === 'no' || !preg_match('/^\d+\.\d+$/', $release)) {
                continue;
            }

            $binary = '/usr/local/php' . str_replace('.', '', $release) . '/bin/php';
            if (!is_executable($binary)) {
                $matches = glob('/usr/local/php' . str_replace('.', '', $release) . '*/bin/php') ?: [];
                $binary = $matches[0] ?? '';
            }
            if ($binary === '' || !is_executable($binary)) {
                continue;
            }

            $info = self::inspect($binary, $i, $release, (string) ($options['php' . $i . '_mode'] ?? 'php-fpm'));
            if ($info === null) {
                continue;
            }
            $versions[] = $info;
            $seen[$binary] = true;
        }

        // Include extra binaries that are installed but not listed in options.conf.
        foreach (glob((string) Config::get('php.binary_glob', '/usr/local/php*/bin/php')) ?: [] as $binary) {
            if (isset($seen[$binary]) || !is_executable($binary)) {
                continue;
            }
            $info = self::inspect($binary, 0, '', 'unknown');
            if ($info !== null) {
                $versions[] = $info;
                $seen[$binary] = true;
            }
        }

        usort($versions, static function (array $a, array $b): int {
            return version_compare((string) $b['version'], (string) $a['version']);
        });

        $bySelector = [];
        $byVersion = [];
        foreach ($versions as $v) {
            if ((int) $v['selector'] > 0) {
                $bySelector[(int) $v['selector']] = $v;
            }
            $byVersion[(string) $v['version']] = $v;
        }

        return self::$cache = [
            'versions' => $versions,
            'by_selector' => $bySelector,
            'by_version' => $byVersion,
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function inspect(string $binary, int $selector, string $release, string $mode): ?array
    {
        $versionResult = ProcessRunner::runRoot([$binary, '-r', 'echo PHP_VERSION;'], 15);
        $version = trim($versionResult['stdout']);
        if ($versionResult['exit_code'] !== 0 || !preg_match('/^\d+\.\d+\.\d+/', $version)) {
            return null;
        }
        $version = preg_replace('/[^0-9.].*$/', '', $version) ?? $version;

        $moduleResult = ProcessRunner::runRoot([$binary, '-m'], 15);
        $extensions = [];
        if ($moduleResult['exit_code'] === 0) {
            foreach (preg_split('/\r?\n/', $moduleResult['stdout']) ?: [] as $line) {
                $line = strtolower(trim($line));
                if ($line !== '' && !str_contains($line, ' ')) {
                    $extensions[] = $line;
                }
            }
        }

        $ini = ProcessRunner::runRoot([$binary, '-r', 'echo ini_get("memory_limit");'], 15);

        return [
            'selector' => $selector,
            'release' => $release !== '' ? $release : preg_replace('/^(\d+)\.(\d+).*/', '$1.$2', $version),
            'version' => $version,
            'binary' => $binary,
            'mode' => $mode,
            'extensions' => array_values(array_unique($extensions)),
            'memory_limit' => trim($ini['stdout']),
            'label' => 'PHP ' . $version . ($selector > 0 ? ' (selector ' . $selector . ')' : ''),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public static function forSelector(int $selector): array
    {
        $all = self::discover();
        if (!isset($all['by_selector'][$selector])) {
            throw new DalmException('php_selector_missing', 'The selected PHP version is not installed.', 400);
        }
        return $all['by_selector'][$selector];
    }

    /**
     * @return array<string,mixed>
     */
    public static function forVersion(string $version): array
    {
        $all = self::discover();
        if (!isset($all['by_version'][$version])) {
            throw new DalmException('php_version_missing', 'The selected PHP version is not installed.', 400);
        }
        return $all['by_version'][$version];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function publicList(array $allowedVersions = []): array
    {
        $allowed = array_map('strval', $allowedVersions);
        $out = [];
        foreach (self::discover()['versions'] as $v) {
            if ((int) $v['selector'] < 1) {
                continue;
            }
            if ($allowed !== [] && !in_array((string) $v['version'], $allowed, true)) {
                continue;
            }
            $out[] = [
                'selector' => (int) $v['selector'],
                'release' => (string) $v['release'],
                'version' => (string) $v['version'],
                'label' => (string) $v['label'],
                'binary' => (string) $v['binary'],
                'mode' => (string) $v['mode'],
                'extensions' => $v['extensions'],
            ];
        }
        return $out;
    }

    public static function composerVersion(string $phpBinary): string
    {
        $composer = (string) Config::get('php.composer');
        if (!is_executable($composer)) {
            return 'missing';
        }
        $result = ProcessRunner::runRoot([$phpBinary, $composer, '--version', '--no-ansi'], 30);
        return trim($result['stdout'] . ' ' . $result['stderr']);
    }

    public static function requiredExtensions(): array
    {
        return [
            'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring',
            'openssl', 'pcre', 'pdo', 'session', 'tokenizer', 'xml',
        ];
    }

    public static function missingExtensions(array $runtime, ?array $required = null): array
    {
        $required ??= self::requiredExtensions();
        $have = array_map('strtolower', (array) ($runtime['extensions'] ?? []));
        $missing = [];
        foreach ($required as $ext) {
            if (!in_array(strtolower($ext), $have, true)) {
                $missing[] = $ext;
            }
        }
        return $missing;
    }

    public static function supportsLaravel(string $phpVersion, string $laravelKey): bool
    {
        $catalog = (array) Config::get('laravel.versions', []);
        if (!isset($catalog[$laravelKey])) {
            return false;
        }
        $allowed = (array) ($catalog[$laravelKey]['php'] ?? []);
        foreach ($allowed as $candidate) {
            if (version_compare($phpVersion, (string) $candidate . '.0', '>=') && version_compare($phpVersion, (string) $candidate . '.999', '<=')) {
                return true;
            }
        }
        return false;
    }

    public static function laravelCatalog(): array
    {
        return (array) Config::get('laravel.versions', []);
    }
}
