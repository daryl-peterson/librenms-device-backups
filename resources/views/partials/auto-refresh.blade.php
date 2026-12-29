<div data-refresh-view="{{ $refreshView }}" style="display:flex; align-items:center; justify-content:flex-end; flex-wrap:wrap; gap:8px; margin-left:auto">
    <small role="status"></small>
    <label style="margin:0; font-weight:normal">
        <i class="fa fa-refresh" aria-hidden="true"></i> Auto-refresh
        <select class="form-control input-sm" style="display:inline-block; width:auto">
            <option value="0">Off</option>
            @foreach ([5, 10, 15, 30, 60] as $seconds)
                <option value="{{ $seconds }}" @selected($seconds === 15)>{{ $seconds }}s</option>
            @endforeach
        </select>
    </label>
</div>
<script>
    (() => {
        const controls = document.currentScript.previousElementSibling;
        const interval = controls.querySelector('select');
        const message = controls.querySelector('small');
        const panel = controls.closest('.panel');
        const key = 'device-backups.refreshSeconds';
        let timer, request;

        function editing(body) {
            if (body.querySelector('[aria-expanded="true"][data-archive-toggle], details[open], input:checked')) return true;
            if (body.contains(document.activeElement) && document.activeElement.matches('input, textarea, select')) return true;
            return Array.from(body.querySelectorAll('input:not([type=hidden]), textarea, select')).some(field => {
                if (field.type === 'checkbox' || field.type === 'radio') return field.checked !== field.defaultChecked;
                if (field.tagName === 'SELECT') {
                    const selected = Array.from(field.options).findIndex(option => option.defaultSelected);
                    return field.selectedIndex !== Math.max(selected, 0);
                }
                return field.value !== field.defaultValue;
            });
        }

        function schedule() {
            clearTimeout(timer);
            message.textContent = '';
            if (document.hidden || !panel.isConnected || !Number(interval.value) || !panel.querySelector('[data-backup-pending]')) return;
            message.textContent = editing(panel.querySelector('.panel-body')) ? 'Paused while editing' : 'Waiting for updates';
            timer = setTimeout(refresh, Number(interval.value) * 1000);
        }

        async function refresh() {
            const body = panel.querySelector('.panel-body');
            if (document.hidden || !panel.isConnected || editing(body)) return schedule();
            const controller = new AbortController();
            request = controller;
            const timeout = setTimeout(() => controller.abort(), 30000);
            const url = location.href;
            let failed = false;
            try {
                const response = await fetch(url, { cache: 'no-store', signal: controller.signal });
                if (!response.ok || response.redirected) throw new Error();
                const template = document.createElement('template');
                template.innerHTML = await response.text();
                const next = template.content.querySelector('[data-refresh-view="' + controls.dataset.refreshView + '"]')
                    ?.closest('.panel')?.querySelector('.panel-body');
                if (!next) throw new Error();
                if (request !== controller || document.hidden || location.href !== url || editing(body)) return;
                // Reuse the page's delegated handlers. Never execute scripts from the response.
                next.querySelectorAll('script').forEach(script => script.remove());
                body.replaceWith(next);
                document.dispatchEvent(new Event('device-backups:refreshed'));
            } catch {
                failed = true;
            } finally {
                clearTimeout(timeout);
                if (request === controller) {
                    request = null;
                    schedule();
                    if (failed) message.textContent = 'Refresh failed · retrying';
                }
            }
        }

        function restart() {
            request?.abort();
            request = null;
            schedule();
        }

        try {
            const saved = localStorage.getItem(key);
            if (Array.from(interval.options).some(option => option.value === saved)) interval.value = saved;
        } catch { /* Storage may be unavailable in a private browser. */ }
        interval.addEventListener('change', () => {
            try { localStorage.setItem(key, interval.value); } catch { /* Keep the selection for this page. */ }
            restart();
        });
        document.addEventListener('visibilitychange', restart);
        window.addEventListener('pageshow', restart);
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', schedule);
        else schedule();
    })();
</script>
