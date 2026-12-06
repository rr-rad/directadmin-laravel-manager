(function () {
    'use strict';

    const D = window.DALM || {};
    if (!D.api) return;

    const modal = document.getElementById('dalm-modal');
    const modalBody = document.getElementById('dalm-modal-body');
    const toastEl = document.getElementById('dalm-toast');

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function toast(message, type) {
        if (!toastEl) return;
        toastEl.textContent = message;
        toastEl.className = 'dalm-toast dalm-toast-' + (type || 'ok');
        toastEl.hidden = false;
        clearTimeout(toastEl._timer);
        toastEl._timer = setTimeout(function () { toastEl.hidden = true; }, 5000);
    }

    function showModal(title, html) {
        if (!modal || !modalBody) return;
        modalBody.innerHTML = '<h3>' + escapeHtml(title) + '</h3>' + html;
        modal.hidden = false;
    }

    function closeModal() {
        if (modal) modal.hidden = true;
    }

    function reload(message, type) {
        const url = new URL(window.location.href);
        if (message) {
            url.searchParams.set(type === 'bad' ? 'err' : 'msg', message);
        }
        window.location.href = url.toString();
    }

    async function api(action, payload) {
        const body = new URLSearchParams();
        body.set('csrf', D.csrf || '');
        body.set('payload', JSON.stringify(payload || {}));

        const response = await fetch(D.api + '?action=' + encodeURIComponent(action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
            body: body.toString()
        });

        let json;
        try {
            json = await response.json();
        } catch (e) {
            throw new Error('Invalid server response.');
        }
        if (!json.ok) {
            throw new Error((json.error && json.error.message) || 'Request failed.');
        }
        return json.data;
    }

    function formToObject(form) {
        const out = {};
        new FormData(form).forEach(function (value, key) {
            out[key] = value;
        });
        return out;
    }

    function splitTarget(target) {
        const parts = String(target || '').split('||');
        return {domain: parts[0] || '', subdomain: parts[1] || ''};
    }

    async function pollJob(jobId, onSuccess) {
        let attempts = 0;
        return new Promise(function (resolve, reject) {
            async function tick() {
                attempts++;
                try {
                    const data = await api('job.status', {id: jobId});
                    const log = data.log || '';
                    showModal('Job ' + (data.type || ''), '<div class="dalm-job-status">' + escapeHtml(data.status) + '</div><pre class="dalm-pre dalm-job-log">' + escapeHtml(log) + '</pre>');
                    if (data.status === 'succeeded') {
                        closeModal();
                        if (onSuccess) onSuccess(data);
                        resolve(data);
                        return;
                    }
                    if (data.status === 'failed' || data.status === 'canceled') {
                        showModal('Job failed', '<p class="dalm-error">' + escapeHtml(data.error || 'Job failed.') + '</p><pre class="dalm-pre dalm-job-log">' + escapeHtml(log) + '</pre>');
                        reject(new Error(data.error || 'Job failed.'));
                        return;
                    }
                } catch (e) {
                    if (attempts > 3) {
                        reject(e);
                        return;
                    }
                }
                setTimeout(tick, 2000);
            }
            tick();
        });
    }

    async function submitJob(projectId, action, payload, confirmMigration) {
        if (confirmMigration && !window.confirm('Run database migrations? This can change the database.')) {
            return;
        }
        const data = await api('job.submit', {
            project_id: projectId,
            action: action,
            payload: payload || {},
            confirm: !!confirmMigration
        });
        if (data.job && data.job.id) {
            return pollJob(data.job.id, function () { reload('Job finished successfully.'); });
        }
        reload('Request queued.');
    }

    async function runProjectProvision(action, payload, redirectProject) {
        const data = await api(action, payload);
        if (data.job && data.job.id) {
            showModal('Provisioning project', '<p>Composer and setup may take a few minutes.</p><pre class="dalm-pre dalm-job-log"></pre>');
            await pollJob(data.job.id, function () {
                if (redirectProject && data.project && data.project.id) {
                    window.location.href = D.base + '?page=project&id=' + encodeURIComponent(data.project.id) + '&msg=' + encodeURIComponent('Project created.');
                } else {
                    reload('Project created.');
                }
            });
        }
    }

    document.addEventListener('click', async function (event) {
        const target = event.target.closest('[data-dalm-tab],[data-dalm-modal-close],[data-dalm-project-repair],[data-dalm-command],[data-dalm-worker],[data-dalm-schedule],[data-dalm-backup],[data-dalm-backup-delete],[data-dalm-env-load],[data-dalm-env-remove],[data-dalm-log-load],[data-dalm-job-status],[data-dalm-admin-project],[data-dalm-admin-repair-user]');
        if (!target) return;

        try {
            if (target.matches('[data-dalm-modal-close]')) {
                closeModal();
                return;
            }

            if (target.matches('[data-dalm-tab]')) {
                const root = target.closest('.dalm-tabs');
                const name = target.getAttribute('data-dalm-tab');
                root.querySelectorAll('[data-dalm-tab]').forEach(function (b) { b.classList.toggle('active', b === target); });
                const app = root.parentElement;
                app.querySelectorAll('[data-dalm-panel]').forEach(function (p) { p.classList.toggle('active', p.getAttribute('data-dalm-panel') === name); });
                return;
            }

            if (target.matches('[data-dalm-project-repair]')) {
                const id = target.getAttribute('data-dalm-project-repair');
                const data = await api('project.repair', {id: id});
                if (data.job && data.job.id) {
                    showModal('Repairing project', '<pre class="dalm-pre dalm-job-log"></pre>');
                    await pollJob(data.job.id, function () { reload('Project repaired.'); });
                } else {
                    reload('Repair queued.');
                }
                return;
            }

            if (target.matches('[data-dalm-command]')) {
                const raw = target.getAttribute('data-dalm-command');
                const projectId = target.getAttribute('data-dalm-project');
                if (raw.indexOf('artisan:') === 0) {
                    const command = raw.substring('artisan:'.length);
                    await submitJob(projectId, 'artisan', {command: command}, command === 'migrate');
                } else {
                    await submitJob(projectId, raw, {});
                }
                return;
            }

            if (target.matches('[data-dalm-worker]')) {
                const action = target.getAttribute('data-dalm-worker');
                const projectId = target.getAttribute('data-dalm-project');
                const idx = parseInt(target.getAttribute('data-dalm-idx'), 10);
                if (action === 'delete' && !window.confirm('Delete this worker?')) return;
                await api('worker.action', {project_id: projectId, idx: idx, action: action});
                reload('Worker updated.');
                return;
            }

            if (target.matches('[data-dalm-schedule]')) {
                const enabled = target.getAttribute('data-dalm-schedule') === '1';
                const projectId = target.getAttribute('data-dalm-project');
                await api('schedule.set', {project_id: projectId, enabled: enabled});
                reload(enabled ? 'Scheduler enabled.' : 'Scheduler disabled.');
                return;
            }

            if (target.matches('[data-dalm-backup]')) {
                const projectId = target.getAttribute('data-dalm-backup');
                await submitJob(projectId, 'backup_create', {});
                return;
            }

            if (target.matches('[data-dalm-backup-delete]')) {
                const name = target.getAttribute('data-dalm-backup-delete');
                const projectId = target.getAttribute('data-dalm-project');
                if (!window.confirm('Delete backup ' + name + '?')) return;
                await api('backup.delete', {name: name, project_id: projectId});
                reload('Backup deleted.');
                return;
            }

            if (target.matches('[data-dalm-env-load]')) {
                const projectId = target.getAttribute('data-dalm-env-load');
                const data = await api('project.env.get', {id: projectId, reveal: false});
                const table = document.getElementById('dalm-env-table');
                if (!table) return;
                const keys = Object.keys(data || {});
                if (!keys.length) {
                    table.innerHTML = '<p class="dalm-muted">.env is empty or has only comments.</p>';
                    return;
                }
                let html = '<table class="dalm-table"><thead><tr><th>Key</th><th>Value</th><th></th></tr></thead><tbody>';
                keys.forEach(function (key) {
                    html += '<tr><td><code>' + escapeHtml(key) + '</code></td><td><code>' + escapeHtml(data[key]) + '</code></td><td><button class="dalm-btn dalm-btn-small dalm-btn-danger" data-dalm-env-remove="' + escapeHtml(key) + '" data-dalm-project="' + escapeHtml(projectId) + '">Remove</button></td></tr>';
                });
                html += '</tbody></table>';
                table.innerHTML = html;
                return;
            }

            if (target.matches('[data-dalm-env-remove]')) {
                const key = target.getAttribute('data-dalm-env-remove');
                const projectId = target.getAttribute('data-dalm-project');
                if (!window.confirm('Remove ' + key + ' from .env?')) return;
                await api('project.env.save', {id: projectId, entries: {}, remove: [key]});
                reload('.env updated.');
                return;
            }

            if (target.matches('[data-dalm-log-load]')) {
                const projectId = target.getAttribute('data-dalm-log-load');
                const select = document.getElementById('dalm-log-select');
                if (!select || !select.value) return;
                const parts = select.value.split('|');
                const data = await api('project.logs.tail', {id: projectId, area: parts[0], file: parts[1], bytes: 131072});
                const output = document.getElementById('dalm-log-output');
                if (output) output.textContent = data.content || '(empty)';
                return;
            }

            if (target.matches('[data-dalm-job-status]')) {
                const jobId = target.getAttribute('data-dalm-job-status');
                const data = await api('job.status', {id: jobId});
                showModal('Job ' + data.type, '<div class="dalm-job-status">' + escapeHtml(data.status) + '</div><pre class="dalm-pre dalm-job-log">' + escapeHtml(data.log || '') + '</pre>');
                return;
            }

            if (target.matches('[data-dalm-admin-project]')) {
                const action = target.getAttribute('data-dalm-admin-project');
                const id = target.getAttribute('data-dalm-id');
                const data = await api('admin.project.action', {id: id, action: action});
                if (data.job && data.job.id) {
                    showModal('Repairing project', '<pre class="dalm-pre dalm-job-log"></pre>');
                    await pollJob(data.job.id, function () { reload('Project repair finished.'); });
                } else {
                    reload('Project updated.');
                }
                return;
            }

            if (target.matches('[data-dalm-admin-repair-user]')) {
                const username = target.getAttribute('data-dalm-admin-repair-user');
                await api('admin.user.repair', {username: username});
                reload('Repair queued for ' + username + '.');
                return;
            }
        } catch (e) {
            toast(e.message || 'Operation failed.', 'bad');
        }
    });

    document.addEventListener('submit', async function (event) {
        const form = event.target.closest('[data-dalm-form]');
        if (!form) return;
        event.preventDefault();

        const action = form.getAttribute('data-dalm-form');
        const data = formToObject(form);

        try {
            if (action === 'project.create' || action === 'project.import') {
                const target = splitTarget(data.target);
                delete data.target;
                data.domain = target.domain;
                data.subdomain = target.subdomain;
                if (data.php_selector) data.php_selector = parseInt(data.php_selector, 10);
                if (action === 'project.import') data.source = 'import';
                await runProjectProvision(action, data, true);
                return;
            }

            if (action === 'project.delete') {
                const projectId = form.getAttribute('data-dalm-project');
                if (!window.confirm('Delete this project? Files will be quarantined.')) return;
                const result = await api('project.delete', {id: projectId, confirm: data.confirm});
                if (result.job && result.job.id) {
                    showModal('Deleting project', '<pre class="dalm-pre dalm-job-log"></pre>');
                    await pollJob(result.job.id, function () {
                        window.location.href = D.base + '?page=dashboard&msg=' + encodeURIComponent('Project deleted.');
                    });
                }
                return;
            }

            if (action === 'project.set_php') {
                const projectId = form.getAttribute('data-dalm-project');
                const selector = parseInt(data.selector || '0', 10);
                if (!selector) throw new Error('Select a PHP version.');
                if (!window.confirm('Change the PHP version for this project? Workers will be restarted.')) return;
                await api('project.set_php', {id: projectId, selector: selector});
                reload('PHP version changed.');
                return;
            }

            if (action === 'project.env.save') {
                const projectId = form.getAttribute('data-dalm-project');
                const entries = {};
                entries[data.env_key] = data.env_value || '';
                await api('project.env.save', {id: projectId, entries: entries, remove: []});
                reload('.env updated.');
                return;
            }

            if (action === 'job.composer_require') {
                const projectId = form.getAttribute('data-dalm-project');
                await submitJob(projectId, 'composer_require', {package: data.package, constraint: data.constraint || ''});
                return;
            }

            if (action === 'worker.create') {
                const projectId = form.getAttribute('data-dalm-project');
                await api('worker.create', {
                    project_id: projectId,
                    queue: data.queue || 'default',
                    connection: data.connection || 'database',
                    tries: parseInt(data.tries || '3', 10),
                    timeout: parseInt(data.timeout || '60', 10)
                });
                reload('Worker created.');
                return;
            }

            if (action === 'admin.limit.set') {
                await api('admin.limit.set', data);
                reload('Limit saved.');
                return;
            }

            throw new Error('Unknown form action.');
        } catch (e) {
            toast(e.message || 'Operation failed.', 'bad');
        }
    });

    // Slug auto-fill.
    document.querySelectorAll('form[data-dalm-form="project.create"]').forEach(function (form) {
        const name = form.querySelector('input[name="name"]');
        const slug = form.querySelector('input[name="slug"]');
        if (!name || !slug) return;
        slug.dataset.manual = '0';
        slug.addEventListener('input', function () { slug.dataset.manual = '1'; });
        name.addEventListener('input', function () {
            if (slug.dataset.manual === '1') return;
            slug.value = name.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').substring(0, 40);
        });

        form.querySelectorAll('input[name="source"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                const git = form.querySelector('.dalm-git-fields');
                const laravel = form.querySelector('.dalm-laravel-field');
                const isGit = form.querySelector('input[name="source"]:checked').value === 'git';
                if (git) git.hidden = !isGit;
                if (laravel) laravel.style.display = isGit ? 'none' : '';
            });
        });
    });

    if (modal) {
        modal.addEventListener('click', function (event) {
            if (event.target === modal) closeModal();
        });
    }
})();
