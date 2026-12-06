<?php
declare(strict_types=1);

namespace Dalm\Ui;

final class AdminPages
{
    public static function overview(array $ctx, array $data): void
    {
        View::pageHeader(dalm_t('admin_overview'), (string) ($data['webserver'] ?? ''));

        $byStatus = (array) ($data['projects_by_status'] ?? []);
        $statusHtml = '<table class="dalm-table"><thead><tr><th>Status</th><th>Count</th></tr></thead><tbody>';
        foreach ($byStatus as $row) {
            $statusHtml .= '<tr><td>' . View::badge((string) $row['status']) . '</td><td>' . (int) $row['c'] . '</td></tr>';
        }
        $statusHtml .= '</tbody></table>';

        $jobsHtml = '<table class="dalm-table"><thead><tr><th>Job status</th><th>24h</th></tr></thead><tbody>';
        foreach ((array) ($data['jobs_24h'] ?? []) as $row) {
            $jobsHtml .= '<tr><td>' . View::badge((string) $row['status']) . '</td><td>' . (int) $row['c'] . '</td></tr>';
        }
        $jobsHtml .= '</tbody></table>';

        echo '<div class="dalm-stats">';
        echo '<div class="dalm-stat"><span>' . (int) ($data['users'] ?? 0) . '</span><small>Users</small></div>';
        echo '<div class="dalm-stat"><span>' . (int) ($data['projects'] ?? 0) . '</span><small>Projects</small></div>';
        echo '<div class="dalm-stat"><span>' . count((array) ($data['php_versions'] ?? [])) . '</span><small>PHP versions</small></div>';
        echo '</div>';

        echo '<div class="dalm-two-col">';
        View::card('Projects by status', $statusHtml);
        View::card('Jobs (24h)', $jobsHtml);
        echo '</div>';

        View::card('Daemon', View::kv([
            'Version' => (string) ($data['daemon']['version'] ?? ''),
            'Socket' => (string) ($data['daemon']['socket'] ?? ''),
            'Database' => (string) ($data['daemon']['db'] ?? ''),
        ]));
    }

    public static function limits(array $ctx, array $data): void
    {
        View::pageHeader(dalm_t('admin_limits'));

        $defaults = (array) ($data['defaults'] ?? []);
        $global = (array) ($data['global'] ?? []);
        $packages = (array) ($data['packages'] ?? []);
        $users = (array) ($data['users'] ?? []);

        $rows = [];
        foreach ($defaults as $key => $value) {
            $rows[$key] = [
                'default' => is_array($value) ? implode(',', $value) : (string) $value,
                'global' => array_key_exists($key, $global) ? (is_array($global[$key]) ? implode(',', $global[$key]) : (string) $global[$key]) : '-',
            ];
        }
        $globalHtml = '<table class="dalm-table"><thead><tr><th>Key</th><th>Default</th><th>Global override</th></tr></thead><tbody>';
        foreach ($rows as $key => $row) {
            $globalHtml .= '<tr><td><code>' . dalm_e($key) . '</code></td><td>' . dalm_e($row['default']) . '</td><td>' . dalm_e($row['global']) . '</td></tr>';
        }
        $globalHtml .= '</tbody></table>';
        View::card(dalm_t('global_limits'), $globalHtml);

        $formHtml = '<form class="dalm-form" data-dalm-form="admin.limit.set">';
        $formHtml .= '<div class="dalm-row"><div class="dalm-field"><label>Scope</label><select name="scope"><option value="global">global</option><option value="package">package</option><option value="user">user</option></select></div>';
        $formHtml .= '<div class="dalm-field"><label>Scope key (package/user)</label><input name="scope_key" placeholder="Laravel Pro or username"></div></div>';
        $formHtml .= '<div class="dalm-row"><div class="dalm-field"><label>Key</label><select name="key">';
        foreach (array_keys($defaults) as $key) {
            $formHtml .= '<option value="' . dalm_e((string) $key) . '">' . dalm_e((string) $key) . '</option>';
        }
        $formHtml .= '</select></div><div class="dalm-field"><label>Value</label><input name="value" placeholder="1, 8.3,8.4,8.5, 1/0"></div></div>';
        $formHtml .= '<div class="dalm-form-actions"><button class="dalm-btn dalm-btn-primary" type="submit">' . dalm_e(dalm_t('save')) . '</button></div></form>';
        View::card('Set a limit', $formHtml);

        $pkgHtml = '<table class="dalm-table"><thead><tr><th>Package</th><th>Level</th><th>Overrides</th></tr></thead><tbody>';
        foreach ($packages as $package) {
            $limits = (array) ($package['limits'] ?? []);
            $parts = [];
            foreach ($limits as $k => $v) {
                $parts[] = $k . '=' . (is_array($v) ? implode(',', $v) : (string) $v);
            }
            $pkgHtml .= '<tr><td>' . dalm_e((string) $package['name']) . '</td><td>' . dalm_e((string) $package['level']) . '</td><td class="dalm-wrap">' . dalm_e(implode(', ', $parts) ?: '-') . '</td></tr>';
        }
        $pkgHtml .= '</tbody></table>';
        View::card(dalm_t('package_limits'), $pkgHtml);

        $userHtml = '<table class="dalm-table"><thead><tr><th>User</th><th>Overrides</th></tr></thead><tbody>';
        foreach ($users as $item) {
            $raw = (array) ($item['raw'] ?? []);
            $parts = [];
            foreach ($raw as $k => $v) {
                $parts[] = $k . '=' . (is_array($v) ? implode(',', $v) : (string) $v);
            }
            $userHtml .= '<tr><td>' . dalm_e((string) $item['username']) . '</td><td class="dalm-wrap">' . dalm_e(implode(', ', $parts)) . '</td></tr>';
        }
        $userHtml .= '</tbody></table>';
        View::card(dalm_t('user_overrides'), $userHtml);
    }

    public static function users(array $ctx, array $data): void
    {
        View::pageHeader(dalm_t('admin_users'));
        $html = '<table class="dalm-table"><thead><tr><th>User</th><th>Type</th><th>Package</th><th>Status</th><th>Projects</th><th>Limit</th><th>Plugin</th><th></th></tr></thead><tbody>';
        foreach ($data as $user) {
            $name = (string) $user['username'];
            $html .= '<tr><td><strong>' . dalm_e($name) . '</strong></td><td>' . dalm_e((string) $user['usertype']) . '</td><td>' . dalm_e((string) $user['package']) . '</td><td>' . View::badge((string) $user['status']) . '</td><td>' . (int) $user['project_count'] . '</td><td>' . ((int) $user['max_projects'] < 0 ? dalm_t('unlimited') : (int) $user['max_projects']) . '</td><td>' . (!empty($user['plugin_enabled']) ? View::badge('active') : View::badge('disabled')) . '</td><td><button class="dalm-btn dalm-btn-small" data-dalm-admin-repair-user="' . dalm_e($name) . '">' . dalm_e(dalm_t('repair')) . '</button></td></tr>';
        }
        $html .= '</tbody></table>';
        View::card(dalm_t('admin_users'), $html);
    }

    public static function projects(array $ctx, array $data): void
    {
        View::pageHeader(dalm_t('admin_projects'));
        $html = '<table class="dalm-table"><thead><tr><th>Project</th><th>User</th><th>Domain</th><th>PHP</th><th>Status</th><th>Error</th><th></th></tr></thead><tbody>';
        foreach ($data as $project) {
            $id = dalm_e((string) $project['id']);
            $domain = (string) $project['domain'] . ((string) $project['subdomain'] !== '' ? '.' . (string) $project['subdomain'] : '');
            $html .= '<tr><td>' . dalm_e((string) $project['name']) . '</td><td>' . dalm_e((string) $project['user_name']) . '</td><td>' . dalm_e($domain) . '</td><td>' . dalm_e((string) $project['php_version']) . '</td><td>' . View::badge((string) $project['status']) . '</td><td class="dalm-wrap">' . dalm_e((string) $project['last_error']) . '</td><td class="dalm-actions">';
            $html .= '<button class="dalm-btn dalm-btn-small" data-dalm-admin-project="disable" data-dalm-id="' . $id . '">Disable</button>';
            $html .= '<button class="dalm-btn dalm-btn-small" data-dalm-admin-project="enable" data-dalm-id="' . $id . '">Enable</button>';
            $html .= '<button class="dalm-btn dalm-btn-small" data-dalm-admin-project="repair" data-dalm-id="' . $id . '">' . dalm_e(dalm_t('repair')) . '</button>';
            $html .= '</td></tr>';
        }
        $html .= '</tbody></table>';
        View::card(dalm_t('admin_projects'), $html);
    }

    public static function audit(array $ctx, array $data): void
    {
        View::pageHeader(dalm_t('admin_audit'), 'Total: ' . (int) ($data['total'] ?? 0));
        $html = '<table class="dalm-table"><thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Target</th><th>Result</th><th>IP</th><th>Details</th></tr></thead><tbody>';
        foreach ((array) ($data['items'] ?? []) as $row) {
            $html .= '<tr><td>' . dalm_e(date('Y-m-d H:i:s', (int) $row['ts'])) . '</td><td>' . dalm_e((string) ($row['actor_user_id'] ?? '')) . '</td><td><code>' . dalm_e((string) $row['action']) . '</code></td><td>' . dalm_e((string) $row['target_type'] . ':' . (string) $row['target_id']) . '</td><td>' . View::badge((string) $row['result']) . '</td><td>' . dalm_e((string) $row['ip']) . '</td><td class="dalm-wrap"><code>' . dalm_e((string) $row['details']) . '</code></td></tr>';
        }
        $html .= '</tbody></table>';
        View::card(dalm_t('admin_audit'), $html);
    }

    public static function diagnostics(array $ctx, array $data): void
    {
        View::pageHeader(dalm_t('admin_diagnostics'), 'Read-only system checks');
        foreach ($data as $key => $value) {
            $body = is_array($value) ? View::jsonPre($value) : '<pre class="dalm-pre">' . dalm_e((string) $value) . '</pre>';
            View::card((string) $key, $body);
        }
    }
}
