<?php
declare(strict_types=1);

namespace Dalm\Ui;

final class UserPages
{
    public static function dashboard(array $ctx, array $data, array $who): void
    {
        $projects = (array) ($data['projects'] ?? []);
        $limits = (array) ($data['limits'] ?? []);
        $max = (int) ($limits['max_projects'] ?? 0);
        $count = count($projects);

        View::pageHeader(
            dalm_t('projects'),
            dalm_t('limit_projects') . ': ' . ($max < 0 ? dalm_t('unlimited') : $max) . ' — ' . $count . ' ' . dalm_t('limit_used'),
            '<a class="dalm-btn dalm-btn-primary" href="' . dalm_e(View::url('create')) . '">' . dalm_e(dalm_t('new_project')) . '</a> '
            . '<a class="dalm-btn" href="' . dalm_e(View::url('import')) . '">' . dalm_e(dalm_t('import_project')) . '</a>'
        );

        if ($projects === []) {
            echo '<div class="dalm-empty"><p>' . dalm_e(dalm_t('no_projects')) . '</p></div>';
            return;
        }

        echo '<div class="dalm-grid">';
        foreach ($projects as $project) {
            $id = dalm_e((string) $project['id']);
            $url = dalm_e(View::url('project', ['id' => (string) $project['id']]));
            echo '<article class="dalm-project-card">';
            echo '<div class="dalm-project-head"><div><h2><a href="' . $url . '">' . dalm_e((string) $project['name']) . '</a></h2><p>' . dalm_e((string) $project['domain'] . ((string) $project['subdomain'] !== '' ? '.' . (string) $project['subdomain'] : '')) . '</p></div>' . View::badge((string) $project['status']) . '</div>';
            echo '<div class="dalm-project-meta"><span>PHP ' . dalm_e((string) $project['php_version']) . '</span><span>Laravel ' . dalm_e((string) ($project['laravel_version'] ?: '-')) . '</span><span>' . dalm_e((string) $project['source']) . '</span></div>';
            if ((string) $project['last_error'] !== '') {
                echo '<div class="dalm-inline-error">' . dalm_e((string) $project['last_error']) . '</div>';
            }
            echo '<div class="dalm-project-actions"><a class="dalm-btn dalm-btn-small" href="' . $url . '">' . dalm_e(dalm_t('details')) . '</a>';
            echo '<button class="dalm-btn dalm-btn-small" data-dalm-project-repair="' . $id . '">' . dalm_e(dalm_t('repair')) . '</button></div>';
            echo '</article>';
        }
        echo '</div>';
    }

    public static function create(array $ctx, array $who): void
    {
        $limits = (array) ($who['limits'] ?? []);
        $php = (array) ($who['php_versions'] ?? []);
        $laravel = (array) ($who['laravel_versions'] ?? []);

        View::pageHeader(dalm_t('new_project'), '', '<a class="dalm-btn" href="' . dalm_e(View::url('dashboard')) . '">' . dalm_e(dalm_t('back')) . '</a>');

        $newPhp = array_values(array_filter($php, static fn (array $item): bool => version_compare((string) $item['version'], '8.2.0', '>=')));
        if ($newPhp === []) {
            echo View::alert('bad', 'No allowed PHP 8.2+ versions were found. Ask the administrator to check PHP discovery and package limits.');
            return;
        }

        echo '<form class="dalm-form" data-dalm-form="project.create" data-dalm-job="1">';
        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('source')) . '</label><div class="dalm-radio-row">';
        echo '<label><input type="radio" name="source" value="new" checked> ' . dalm_e(dalm_t('source_new')) . '</label>';
        echo '<label><input type="radio" name="source" value="git"' . (empty($limits['allow_git']) ? ' disabled' : '') . '> ' . dalm_e(dalm_t('source_git')) . '</label>';
        echo '</div></div>';

        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('domain')) . '</label><select name="target" required>' . self::targetOptions((array) ($who['domains'] ?? [])) . '</select></div>';
        echo '<div class="dalm-row"><div class="dalm-field"><label>' . dalm_e(dalm_t('name')) . '</label><input name="name" required minlength="2" maxlength="60" placeholder="My Laravel App"></div>';
        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('slug')) . '</label><input name="slug" required minlength="3" maxlength="40" placeholder="my-app" pattern="[a-z0-9][a-z0-9-]{1,38}[a-z0-9]"></div></div>';

        echo '<div class="dalm-row"><div class="dalm-field"><label>' . dalm_e(dalm_t('php')) . '</label><select name="php_selector" required>';
        foreach ($newPhp as $item) {
            echo '<option value="' . (int) $item['selector'] . '">' . dalm_e((string) $item['label']) . '</option>';
        }
        echo '</select></div>';

        echo '<div class="dalm-field dalm-laravel-field"><label>' . dalm_e(dalm_t('laravel')) . '</label><select name="laravel">';
        foreach ($laravel as $key => $item) {
            if (!in_array((string) $key, array_map('strval', (array) ($limits['allowed_laravel'] ?? [])), true)) {
                continue;
            }
            echo '<option value="' . dalm_e((string) $key) . '">' . dalm_e((string) ($item['label'] ?? $key)) . '</option>';
        }
        echo '</select></div></div>';

        echo '<div class="dalm-git-fields" hidden>';
        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('git_url')) . '</label><input name="git_url" type="url" placeholder="https://github.com/owner/repo.git"></div>';
        echo '<div class="dalm-row"><div class="dalm-field"><label>' . dalm_e(dalm_t('git_branch')) . '</label><input name="git_branch" value="main"></div>';
        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('git_token')) . '</label><input name="git_token" type="password" autocomplete="new-password"></div></div>';
        echo '</div>';

        echo '<div class="dalm-form-actions"><button class="dalm-btn dalm-btn-primary" type="submit">' . dalm_e(dalm_t('create')) . '</button>';
        echo '<a class="dalm-btn" href="' . dalm_e(View::url('dashboard')) . '">' . dalm_e(dalm_t('cancel')) . '</a></div>';
        echo '</form>';
    }

    public static function import(array $ctx, array $who): void
    {
        $php = (array) ($who['php_versions'] ?? []);
        View::pageHeader(dalm_t('import_project'), '', '<a class="dalm-btn" href="' . dalm_e(View::url('dashboard')) . '">' . dalm_e(dalm_t('back')) . '</a>');

        echo '<form class="dalm-form" data-dalm-form="project.import" data-dalm-job="1">';
        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('domain')) . '</label><select name="target" required>' . self::targetOptions((array) ($who['domains'] ?? [])) . '</select></div>';
        echo '<div class="dalm-row"><div class="dalm-field"><label>' . dalm_e(dalm_t('name')) . '</label><input name="name" required></div>';
        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('slug')) . '</label><input name="slug" required pattern="[a-z0-9][a-z0-9-]{1,38}[a-z0-9]"></div></div>';
        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('path')) . '</label><input name="path" required placeholder="/home/user/domains/example.com/my-app"><small>Must be inside the selected domain directory.</small></div>';
        echo '<div class="dalm-field"><label>' . dalm_e(dalm_t('php')) . '</label><select name="php_selector">';
        foreach ($php as $item) {
            echo '<option value="' . (int) $item['selector'] . '">' . dalm_e((string) $item['label']) . '</option>';
        }
        echo '</select></div>';
        echo '<div class="dalm-form-actions"><button class="dalm-btn dalm-btn-primary" type="submit">' . dalm_e(dalm_t('import_project')) . '</button>';
        echo '<a class="dalm-btn" href="' . dalm_e(View::url('dashboard')) . '">' . dalm_e(dalm_t('cancel')) . '</a></div>';
        echo '</form>';
    }

    public static function project(array $ctx, array $detail): void
    {
        $project = (array) ($detail['project'] ?? []);
        $id = (string) ($project['id'] ?? '');
        $workers = (array) ($detail['workers'] ?? []);
        $schedule = (array) ($detail['schedule'] ?? []);
        $jobs = (array) ($detail['jobs'] ?? []);
        $backups = array_values(array_filter(
            (array) ($detail['backups'] ?? []),
            static fn (array $backup): bool => str_starts_with((string) ($backup['name'] ?? ''), (string) ($project['slug'] ?? '') . '-')
        ));
        $logs = (array) ($detail['logs'] ?? []);
        $envKeys = (array) ($detail['env_keys'] ?? []);
        $phpVersions = (array) ($detail['php_versions'] ?? []);

        View::pageHeader(
            (string) $project['name'],
            (string) $project['domain'] . ((string) $project['subdomain'] !== '' ? '.' . (string) $project['subdomain'] : ''),
            '<a class="dalm-btn" href="' . dalm_e(View::url('dashboard')) . '">' . dalm_e(dalm_t('back')) . '</a> '
            . '<button class="dalm-btn" data-dalm-project-repair="' . dalm_e($id) . '">' . dalm_e(dalm_t('repair')) . '</button>'
        );

        echo '<div class="dalm-project-status">' . View::badge((string) $project['status']);
        if ((string) $project['last_error'] !== '') {
            echo '<span class="dalm-inline-error">' . dalm_e((string) $project['last_error']) . '</span>';
        }
        echo '</div>';

        echo '<div class="dalm-tabs" data-project="' . dalm_e($id) . '">';
        $tabs = [
            'overview' => dalm_t('overview'),
            'env' => dalm_t('env'),
            'commands' => dalm_t('commands'),
            'logs' => dalm_t('logs'),
            'queue' => dalm_t('queue'),
            'scheduler' => dalm_t('scheduler'),
            'backups' => dalm_t('backups'),
            'danger' => dalm_t('danger'),
        ];
        foreach ($tabs as $key => $label) {
            echo '<button type="button" class="dalm-tab' . ($key === 'overview' ? ' active' : '') . '" data-dalm-tab="' . $key . '">' . dalm_e($label) . '</button>';
        }
        echo '</div>';

        // Overview
        echo '<section class="dalm-tab-panel active" data-dalm-panel="overview">';
        View::card(dalm_t('overview'), View::kv([
            'Status' => (string) $project['status'],
            'Domain' => (string) $project['domain'] . ((string) $project['subdomain'] !== '' ? '.' . (string) $project['subdomain'] : ''),
            'PHP' => (string) $project['php_version'] . ' (' . (string) $project['php_binary'] . ')',
            'Laravel' => (string) ($project['laravel_version'] ?: '-'),
            'Source' => (string) $project['source'],
            'Application' => (string) $project['app_path'],
            'Public' => (string) $project['public_path'],
            'Git' => (string) ($project['git_url'] ?: '-'),
            'Last error' => (string) ($project['last_error'] ?: '-'),
        ]));
        $jobsHtml = '<table class="dalm-table"><thead><tr><th>Type</th><th>Status</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($jobs as $job) {
            $jobsHtml .= '<tr><td>' . dalm_e((string) $job['type']) . '</td><td>' . View::badge((string) $job['status']) . '</td><td>' . dalm_e(date('Y-m-d H:i', (int) $job['created_at'])) . '</td><td><button class="dalm-btn dalm-btn-small" data-dalm-job-status="' . dalm_e((string) $job['id']) . '">' . dalm_e(dalm_t('details')) . '</button></td></tr>';
        }
        $jobsHtml .= '</tbody></table>';
        View::card('Recent jobs', $jobsHtml);

        $phpForm = '<form class="dalm-inline-form" data-dalm-form="project.set_php" data-dalm-project="' . dalm_e($id) . '"><select name="selector">';
        foreach ($phpVersions as $item) {
            $selected = (int) $item['selector'] === (int) $project['php_selector'] ? ' selected' : '';
            $phpForm .= '<option value="' . (int) $item['selector'] . '"' . $selected . '>' . dalm_e((string) $item['label']) . '</option>';
        }
        $phpForm .= '</select><button class="dalm-btn dalm-btn-small" type="submit">' . dalm_e(dalm_t('change_php')) . '</button></form>';
        View::card('PHP version', $phpForm);
        echo '</section>';

        // Env
        echo '<section class="dalm-tab-panel" data-dalm-panel="env">';
        $envHtml = '<p class="dalm-muted">' . dalm_e(dalm_t('env_masked')) . '</p><div id="dalm-env-table"><p class="dalm-muted">' . dalm_e(dalm_t('loading')) . '</p></div>';
        $envHtml .= '<form class="dalm-inline-form" data-dalm-form="project.env.save" data-dalm-project="' . dalm_e($id) . '">';
        $envHtml .= '<input name="env_key" placeholder="APP_NAME" pattern="[A-Z][A-Z0-9_]*" required><input name="env_value" placeholder="value"><button class="dalm-btn dalm-btn-small" type="submit">' . dalm_e(dalm_t('env_add')) . '</button></form>';
        View::card(dalm_t('env'), $envHtml, '<button class="dalm-btn dalm-btn-small" data-dalm-env-load="' . dalm_e($id) . '">' . dalm_e(dalm_t('refresh')) . '</button>');
        echo '</section>';

        // Commands
        echo '<section class="dalm-tab-panel" data-dalm-panel="commands">';
        $buttons = [
            'composer_install' => dalm_t('composer_install'),
            'composer_update' => dalm_t('composer_update'),
            'composer_dump' => dalm_t('composer_dump'),
            'artisan:migrate' => dalm_t('artisan_migrate'),
            'artisan:migrate_status' => dalm_t('artisan_status'),
            'artisan:cache_clear' => dalm_t('cache_clear'),
            'artisan:config_clear' => dalm_t('config_clear'),
            'artisan:config_cache' => dalm_t('config_cache'),
            'artisan:route_clear' => dalm_t('route_clear'),
            'artisan:route_cache' => dalm_t('route_cache'),
            'artisan:view_clear' => dalm_t('view_clear'),
            'artisan:optimize' => dalm_t('optimize'),
            'artisan:optimize_clear' => dalm_t('optimize_clear'),
            'artisan:storage_link' => dalm_t('storage_link'),
            'artisan:queue_restart' => dalm_t('queue_restart'),
        ];
        $cmdHtml = '<div class="dalm-button-grid">';
        foreach ($buttons as $action => $label) {
            $cmdHtml .= '<button class="dalm-btn" data-dalm-command="' . dalm_e($action) . '" data-dalm-project="' . dalm_e($id) . '">' . dalm_e($label) . '</button>';
        }
        $cmdHtml .= '</div>';
        $cmdHtml .= '<form class="dalm-inline-form" data-dalm-form="job.composer_require" data-dalm-project="' . dalm_e($id) . '"><input name="package" placeholder="vendor/package" required><input name="constraint" placeholder="^1.0"><button class="dalm-btn dalm-btn-small" type="submit">Composer require</button></form>';
        View::card(dalm_t('commands'), $cmdHtml);
        echo '</section>';

        // Logs
        echo '<section class="dalm-tab-panel" data-dalm-panel="logs">';
        $logHtml = '<div class="dalm-inline-form"><select id="dalm-log-select" data-dalm-project="' . dalm_e($id) . '">';
        foreach ($logs as $log) {
            $logHtml .= '<option value="' . dalm_e((string) $log['area'] . '|' . (string) $log['file']) . '">' . dalm_e((string) $log['area'] . ' / ' . (string) $log['file']) . ' (' . dalm_e(dalm_format_bytes((int) $log['size'])) . ')</option>';
        }
        $logHtml .= '</select><button class="dalm-btn dalm-btn-small" data-dalm-log-load="' . dalm_e($id) . '">' . dalm_e(dalm_t('logs_tail')) . '</button></div>';
        $logHtml .= '<pre class="dalm-pre dalm-log-output" id="dalm-log-output">' . dalm_e(dalm_t('logs_tail')) . '</pre>';
        View::card(dalm_t('logs'), $logHtml);
        echo '</section>';

        // Queue
        echo '<section class="dalm-tab-panel" data-dalm-panel="queue">';
        $workerHtml = '<table class="dalm-table"><thead><tr><th>#</th><th>Queue</th><th>Connection</th><th>State</th><th>PID</th><th></th></tr></thead><tbody>';
        foreach ($workers as $worker) {
            $idx = (int) $worker['idx'];
            $workerHtml .= '<tr><td>' . $idx . '</td><td>' . dalm_e((string) $worker['queue']) . '</td><td>' . dalm_e((string) $worker['connection']) . '</td><td>' . dalm_e((string) ($worker['active_state'] ?: $worker['status'])) . '</td><td>' . dalm_e((string) ($worker['main_pid'] ?? '')) . '</td><td class="dalm-actions">';
            foreach (['start', 'stop', 'restart', 'delete'] as $act) {
                $workerHtml .= '<button class="dalm-btn dalm-btn-small" data-dalm-worker="' . $act . '" data-dalm-project="' . dalm_e($id) . '" data-dalm-idx="' . $idx . '">' . dalm_e(dalm_t('worker_' . $act)) . '</button>';
            }
            $workerHtml .= '</td></tr>';
        }
        $workerHtml .= '</tbody></table>';
        $workerHtml .= '<form class="dalm-inline-form" data-dalm-form="worker.create" data-dalm-project="' . dalm_e($id) . '">';
        $workerHtml .= '<input name="queue" value="default" placeholder="default"><select name="connection"><option value="database">database</option><option value="redis">redis</option></select>';
        $workerHtml .= '<input name="tries" type="number" value="3" min="1" max="10" title="tries"><input name="timeout" type="number" value="60" min="10" max="600" title="timeout">';
        $workerHtml .= '<button class="dalm-btn dalm-btn-small" type="submit">' . dalm_e(dalm_t('worker_add')) . '</button></form>';
        View::card(dalm_t('queue'), $workerHtml);
        echo '</section>';

        // Scheduler
        echo '<section class="dalm-tab-panel" data-dalm-panel="scheduler">';
        $enabled = (int) ($schedule['enabled'] ?? 0) === 1;
        $schedHtml = '<p>' . dalm_e(dalm_t('status')) . ': ' . View::badge($enabled ? 'active' : 'disabled') . '</p>';
        $schedHtml .= '<button class="dalm-btn ' . ($enabled ? 'dalm-btn-danger' : 'dalm-btn-primary') . '" data-dalm-schedule="' . ($enabled ? '0' : '1') . '" data-dalm-project="' . dalm_e($id) . '">' . dalm_e($enabled ? dalm_t('schedule_disable') : dalm_t('schedule_enable')) . '</button>';
        View::card(dalm_t('scheduler'), $schedHtml);
        echo '</section>';

        // Backups
        echo '<section class="dalm-tab-panel" data-dalm-panel="backups">';
        $backupHtml = '<table class="dalm-table"><thead><tr><th>File</th><th>Size</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($backups as $backup) {
            $backupHtml .= '<tr><td>' . dalm_e((string) $backup['name']) . '</td><td>' . dalm_e(dalm_format_bytes((int) $backup['size'])) . '</td><td>' . dalm_e(date('Y-m-d H:i', (int) $backup['created_at'])) . '</td><td><button class="dalm-btn dalm-btn-small dalm-btn-danger" data-dalm-backup-delete="' . dalm_e((string) $backup['name']) . '" data-dalm-project="' . dalm_e($id) . '">' . dalm_e(dalm_t('delete')) . '</button></td></tr>';
        }
        $backupHtml .= '</tbody></table>';
        $backupHtml .= '<button class="dalm-btn dalm-btn-primary" data-dalm-backup="' . dalm_e($id) . '">' . dalm_e(dalm_t('backup_create')) . '</button>';
        View::card(dalm_t('backups'), $backupHtml);
        echo '</section>';

        // Danger
        echo '<section class="dalm-tab-panel" data-dalm-panel="danger">';
        $dangerHtml = '<p class="dalm-muted">' . dalm_e(dalm_t('delete_hint')) . '</p><form class="dalm-inline-form" data-dalm-form="project.delete" data-dalm-project="' . dalm_e($id) . '"><input name="confirm" placeholder="' . dalm_e((string) $project['name']) . '" required><button class="dalm-btn dalm-btn-danger" type="submit">' . dalm_e(dalm_t('delete_project')) . '</button></form>';
        View::card(dalm_t('danger'), $dangerHtml);
        echo '</section>';
    }

    public static function help(): void
    {
        View::pageHeader(dalm_t('help_title'));
        echo '<div class="dalm-card"><div class="dalm-card-body"><p>' . dalm_e(dalm_t('help_body')) . '</p>';
        echo '<ol class="dalm-help-list"><li>Create a project and choose an existing domain or subdomain.</li><li>Wait for provisioning to finish. Composer may take a few minutes.</li><li>Set database credentials in .env if your app needs MySQL.</li><li>Run migrations from the Commands tab.</li><li>Enable a queue worker and scheduler if your app uses them.</li></ol>';
        echo '<p class="dalm-muted">Never put .env or secrets inside public/. The panel never logs APP_KEY or passwords.</p></div></div>';
    }

    private static function targetOptions(array $domains): string
    {
        $html = '';
        foreach ($domains as $item) {
            $domain = (string) $item['domain'];
            $html .= '<option value="' . dalm_e($domain . '||') . '">' . dalm_e($domain . ' (' . dalm_t('apex') . ')') . '</option>';
            foreach ((array) ($item['subdomains'] ?? []) as $sub) {
                $name = (string) $sub['name'];
                $html .= '<option value="' . dalm_e($domain . '||' . $name) . '">' . dalm_e($name . '.' . $domain) . '</option>';
            }
        }
        return $html;
    }
}
