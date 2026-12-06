<?php
declare(strict_types=1);

/*
 * DirectAdmin Laravel Manager - default configuration.
 *
 * This file is readable by the plugin UI (which runs as the hosting user),
 * therefore it must never contain secrets.
 *
 * Runtime overrides can be placed in:
 *   /etc/directadmin-laravel-manager/config.php
 * The installer copies this file there once and the daemon merges it.
 */

return [
    'plugin' => [
        'name'  => 'directadmin_laravel_manager',
        'title' => 'Laravel Manager',
        'version' => '1.0.0',
    ],

    'daemon' => [
        'socket' => '/run/directadmin-laravel-manager/dalmd.sock',
        'db' => '/var/lib/directadmin-laravel-manager/manager.sqlite',
        'log' => '/var/log/directadmin-laravel-manager/dalmd.log',
        'lock_dir' => '/run/directadmin-laravel-manager/locks',
        'runtime_dir' => '/var/lib/directadmin-laravel-manager/tmp',
        'max_request_bytes' => 1048576,
        'max_jobs' => 3,
        'job_poll_interval' => 1,
    ],

    'paths' => [
        'da_root' => '/usr/local/directadmin',
        'da_users' => '/usr/local/directadmin/data/users',
        'da_admin_packages' => '/usr/local/directadmin/data/admin/packages',
        'task_queue' => '/usr/local/directadmin/data/task.queue',
        'systemd' => '/etc/systemd/system',
        'systemd_runtime' => '/run/systemd/system',
        'user_state_dir' => '.directadmin-laravel-manager',
        'user_trash_dir' => '.directadmin-laravel-manager/trash',
        'user_backup_dir' => '.directadmin-laravel-manager/backups',
        'user_log_dir' => '.directadmin-laravel-manager/logs',
    ],

    'php' => [
        'binary_glob' => '/usr/local/php*/bin/php',
        'composer' => '/usr/local/bin/composer',
        'options_conf' => '/usr/local/directadmin/custombuild/options.conf',
        'default_cli' => '/usr/local/bin/php',
    ],

    'security' => [
        // Add "disable_symlinks if_not_owner from=$document_root;" to managed
        // Nginx server blocks. Rolled back automatically if nginx -t fails.
        'disable_symlinks' => true,
        // Keep /.well-known/acme-challenge working after changing DOCROOT.
        'acme_compat' => true,
        'max_output_bytes' => 2097152,
        'job_log_tail_bytes' => 131072,
        'max_env_bytes' => 262144,
        'csrf_ttl' => 7200,
    ],

    'limits' => [
        'default' => [
            'max_projects' => 1,
            'allowed_php' => ['8.3', '8.4', '8.5'],
            'allowed_laravel' => ['13', '12'],
            'allow_new' => true,
            'allow_git' => true,
            'allow_import' => true,
            'allow_queue' => true,
            'allow_schedule' => true,
            'allow_backup' => true,
            'max_workers_per_project' => 1,
            'max_workers_per_user' => 2,
            'max_queue_tries' => 5,
            'max_queue_timeout' => 300,
            'worker_memory_mb' => 512,
            'max_backups' => 3,
            'max_deploy_per_day' => 20,
        ],
        'min' => [
            'max_projects' => -1,
            'max_workers_per_project' => 0,
            'max_workers_per_user' => 0,
            'max_queue_tries' => 1,
            'max_queue_timeout' => 30,
            'worker_memory_mb' => 128,
            'max_backups' => 0,
            'max_deploy_per_day' => 0,
        ],
        'max' => [
            'max_projects' => 1000,
            'max_workers_per_project' => 10,
            'max_workers_per_user' => 50,
            'max_queue_tries' => 25,
            'max_queue_timeout' => 3600,
            'worker_memory_mb' => 4096,
            'max_backups' => 50,
            'max_deploy_per_day' => 500,
        ],
    ],

    'laravel' => [
        'versions' => [
            '13' => [
                'label' => 'Laravel 13',
                'constraint' => '^13.0',
                'php' => ['8.3', '8.4', '8.5'],
            ],
            '12' => [
                'label' => 'Laravel 12',
                'constraint' => '^12.0',
                'php' => ['8.2', '8.3', '8.4', '8.5'],
            ],
        ],
    ],

    'git' => [
        // Empty array means: allow any public HTTPS host, but still block
        // private/loopback IP addresses. For production, keep an allow-list.
        'allowed_hosts' => ['github.com', 'gitlab.com', 'bitbucket.org'],
        'allow_private_networks' => false,
        'allow_ssh' => false,
        'clone_depth' => 1,
    ],

    'jobs' => [
        'timeouts' => [
            'provision_new' => 900,
            'provision_git' => 900,
            'provision_import' => 300,
            'composer_install' => 900,
            'composer_update' => 900,
            'composer_require' => 600,
            'composer_dump' => 300,
            'artisan' => 600,
            'git_deploy' => 900,
            'repair_project' => 300,
            'delete_project' => 300,
            'backup_create' => 600,
        ],
    ],

    'ui' => [
        'default_lang' => 'en',
        'languages' => ['en', 'fa'],
    ],
];
