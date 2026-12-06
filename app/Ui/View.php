<?php
declare(strict_types=1);

namespace Dalm\Ui;

use Dalm\Core\Config;

final class View
{
    public static function url(string $page, array $query = [], bool $admin = false): string
    {
        $base = ($admin ? '/CMD_PLUGINS_ADMIN/' : '/CMD_PLUGINS/') . DALM_PLUGIN_NAME;
        $query = array_merge(['page' => $page], $query);
        return $base . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public static function apiUrl(bool $admin = false): string
    {
        return ($admin ? '/CMD_PLUGINS_ADMIN/' : '/CMD_PLUGINS/') . DALM_PLUGIN_NAME . '/api.raw';
    }

    public static function asset(string $file): string
    {
        return '/CMD_PLUGINS/' . DALM_PLUGIN_NAME . '/images/' . ltrim($file, '/');
    }

    public static function badge(string $status): string
    {
        $class = dalm_status_class($status);
        return '<span class="dalm-badge dalm-badge-' . dalm_e($class) . '">' . dalm_e($status) . '</span>';
    }

    public static function alert(string $type, string $message): string
    {
        return '<div class="dalm-alert dalm-alert-' . dalm_e($type) . '">' . dalm_e($message) . '</div>';
    }

    public static function start(string $title, array $ctx, bool $admin = false): void
    {
        $lang = dalm_ui_lang();
        $dir = $lang === 'fa' ? 'rtl' : 'ltr';
        $base = $admin ? '/CMD_PLUGINS_ADMIN/' . DALM_PLUGIN_NAME : '/CMD_PLUGINS/' . DALM_PLUGIN_NAME;
        $csrf = dalm_csrf_token((string) $ctx['token']);
        $pluginTitle = (string) Config::get('plugin.title', 'Laravel Manager');
        $msg = (string) (dalm_query('msg', '') ?: '');
        $err = (string) (dalm_query('err', '') ?: '');

        echo '<link rel="stylesheet" href="' . dalm_e(self::asset('app.css')) . '">' . "\n";
        echo '<div class="dalm-app dalm-' . $dir . '" dir="' . $dir . '" data-lang="' . dalm_e($lang) . '">' . "\n";
        echo '<div class="dalm-topbar"><div class="dalm-brand"><span class="dalm-logo">L</span><div><strong>' . dalm_e($pluginTitle) . '</strong><small>' . dalm_e($title) . '</small></div></div>';
        echo '<div class="dalm-topbar-actions"><span class="dalm-user">' . dalm_e($ctx['username']) . '</span>';
        if (!$admin) {
            echo '<a class="dalm-lang" href="' . dalm_e(self::url('dashboard', ['lang' => $lang === 'fa' ? 'en' : 'fa'])) . '">' . ($lang === 'fa' ? 'English' : 'فارسی') . '</a>';
        }
        echo '</div></div>';

        self::nav($admin);

        if ($msg !== '') {
            echo self::alert('ok', $msg);
        }
        if ($err !== '') {
            echo self::alert('bad', $err);
        }

        echo '<script>window.DALM = ' . dalm_json([
            'api' => self::apiUrl($admin),
            'csrf' => $csrf,
            'base' => $base,
            'lang' => $lang,
            'admin' => $admin,
        ]) . ';</script>' . "\n";
    }

    public static function end(): void
    {
        echo '<div id="dalm-toast" class="dalm-toast" hidden></div>';
        echo '<div id="dalm-modal" class="dalm-modal" hidden><div class="dalm-modal-box"><div id="dalm-modal-body"></div><div class="dalm-modal-actions"><button type="button" class="dalm-btn" data-dalm-modal-close>' . dalm_e(dalm_t('close')) . '</button></div></div></div>';
        echo '<script src="' . dalm_e(self::asset('app.js')) . '"></script>' . "\n";
        echo '</div>' . "\n";
    }

    private static function nav(bool $admin): void
    {
        $items = $admin
            ? [
                'overview' => dalm_t('nav_overview'),
                'limits' => dalm_t('nav_limits'),
                'users' => dalm_t('nav_users'),
                'projects' => dalm_t('nav_projects'),
                'audit' => dalm_t('nav_audit'),
                'diagnostics' => dalm_t('nav_diagnostics'),
            ]
            : [
                'dashboard' => dalm_t('nav_dashboard'),
                'create' => dalm_t('nav_new'),
                'import' => dalm_t('nav_import'),
                'help' => dalm_t('nav_help'),
            ];

        $current = (string) (dalm_query('page', 'dashboard') ?: 'dashboard');
        echo '<nav class="dalm-nav">';
        foreach ($items as $page => $label) {
            $class = $page === $current ? ' active' : '';
            echo '<a class="' . $class . '" href="' . dalm_e(self::url($page, [], $admin)) . '">' . dalm_e($label) . '</a>';
        }
        echo '</nav>';
    }

    public static function pageHeader(string $title, string $subtitle = '', string $actions = ''): void
    {
        echo '<div class="dalm-page-head"><div><h1>' . dalm_e($title) . '</h1>';
        if ($subtitle !== '') {
            echo '<p>' . dalm_e($subtitle) . '</p>';
        }
        echo '</div>';
        if ($actions !== '') {
            echo '<div class="dalm-page-actions">' . $actions . '</div>';
        }
        echo '</div>';
    }

    public static function card(string $title, string $body, string $actions = ''): void
    {
        echo '<section class="dalm-card"><div class="dalm-card-head"><h2>' . dalm_e($title) . '</h2>';
        if ($actions !== '') {
            echo '<div>' . $actions . '</div>';
        }
        echo '</div><div class="dalm-card-body">' . $body . '</div></section>';
    }

    public static function kv(array $rows): string
    {
        $html = '<dl class="dalm-kv">';
        foreach ($rows as $key => $value) {
            $html .= '<dt>' . dalm_e($key) . '</dt><dd>' . (is_string($value) ? dalm_e($value) : (string) $value) . '</dd>';
        }
        return $html . '</dl>';
    }

    public static function jsonPre(mixed $value): string
    {
        return '<pre class="dalm-pre">' . dalm_e(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '') . '</pre>';
    }
}
