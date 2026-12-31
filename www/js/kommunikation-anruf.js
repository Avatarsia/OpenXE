(function () {
    'use strict';

    const token = document.currentScript?.dataset.token;
    if (!token || window.top !== window) return;

    function start() {
        if (document.getElementById('kommunikation-anruf')) return;
        const card = document.createElement('section');
        card.id = 'kommunikation-anruf';
        card.setAttribute('aria-label', 'Eingehender Anruf');
        card.setAttribute('aria-live', 'polite');
        card.hidden = true;
        document.body.append(card);

        const module = document.getElementById('kommunikation');
        const dismissed = new Set();
        if (Number(module?.dataset.call)) dismissed.add('call:' + Number(module.dataset.call));
        let current, request, timer, stopped = false;

        function clear() {
            current = null;
            card.hidden = true;
            card.replaceChildren();
        }

        function later() {
            dismissed.add(current.id);
            clear();
        }

        function open() {
            const task = current;
            later();
            if (module && module.dataset.postfach !== '1') {
                document.dispatchEvent(new CustomEvent('kommunikation:call', {detail: task}));
            } else {
                window.open('index.php?module=kommunikation&action=list&call=' + task.id.slice(5),
                    '_blank', 'noopener,noreferrer');
            }
        }

        function element(tag, text) {
            const node = document.createElement(tag);
            node.textContent = text;
            return node;
        }

        function update(tasks) {
            const task = tasks.find(t => t.type === 'call' && /^call:[1-9]\d*$/.test(t.id) && !dismissed.has(t.id));
            if (!task) return clear();
            // Repeated polls must leave focused controls and live announcements alone.
            if (current?.id === task.id && current.name === task.name && current.context === task.context) return;
            current = task;
            const edit = element('button', 'Zur Gesprächsnotiz');
            const defer = element('button', 'Später');
            edit.type = defer.type = 'button';
            edit.onclick = open;
            defer.onclick = later;
            const actions = document.createElement('div');
            actions.append(edit, defer);
            card.replaceChildren(element('small', 'Eingehender Anruf · ' + task.at.slice(11, 16)),
                element('strong', task.name), element('p', task.context || ''), actions);
            card.hidden = false;
        }

        async function poll() {
            if (stopped || request || document.hidden || !navigator.onLine) return;
            const controller = new AbortController();
            request = controller;
            const timeout = setTimeout(() => controller.abort(), 6500);
            try {
                const response = await fetch('index.php?module=kommunikation&action=phone', {
                    method: 'POST', cache: 'no-store', redirect: 'manual', signal: controller.signal,
                    headers: {'Content-Type': 'application/json', 'X-CSRF-Token': token},
                    body: JSON.stringify({op: 'poll'})
                });
                if (request !== controller) return;
                if (response.status >= 500 || response.status === 429 || response.status === 408) return clear();
                // Login redirects and revoked permissions end polling until the next page load.
                const result = response.ok ? await response.json().catch(() => null) : null;
                if (request !== controller) return;
                if (controller.signal.aborted) return clear();
                if (!result?.ok || !Array.isArray(result.data)) {
                    stopped = true;
                    clearInterval(timer);
                    return clear();
                }
                update(result.data);
            } catch {
                if (request === controller) clear();
            } finally {
                clearTimeout(timeout);
                if (request === controller) request = null;
            }
        }

        function pause() {
            clearInterval(timer);
            request?.abort();
            request = null;
            clear();
        }

        function resume() {
            if (stopped || document.hidden || !navigator.onLine) return;
            clearInterval(timer);
            poll();
            timer = setInterval(poll, 7000);
        }

        document.addEventListener('visibilitychange', () => document.hidden ? pause() : resume());
        window.addEventListener('offline', pause);
        window.addEventListener('online', resume);
        window.addEventListener('pagehide', pause);
        window.addEventListener('pageshow', event => {
            if (event.persisted) resume();
        });
        resume();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
}());
