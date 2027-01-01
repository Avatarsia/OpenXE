window.KommunikationPostfach = function (root, api) {
    'use strict';

    const states = {
        unknown: 'Unbekannt', customer: 'Kunde erkannt', assign: 'Zuordnung offen',
        archive: 'Abgelegt', open: 'Antwort offen', answered: 'Beantwortet',
        sent: 'Gesendet', readonly: 'Nur Anzeige'
    };
    const labels = {archive: 'OpenXE', open: 'OpenXE-Offen'};
    let direction = 'in', query = '', cursors = [0], next = 0, revision = 0, saving = false;

    function el(tag, cls, ...children) {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        node.append(...children);
        return node;
    }

    function button(title, action, click, cls = 'kz-button') {
        const node = el('button', cls, title);
        node.type = 'button';
        node.dataset.action = action;
        node.onclick = click;
        return node;
    }

    function link(title, action, param, id) {
        const node = el('a', '', title);
        node.dataset.action = action;
        node.href = 'index.php?module=kommunikation&action=list&' + param + '=' + id;
        return node;
    }

    function stamp(at) {
        return at ? at.slice(0, 10).split('-').reverse().join('.') + ' · ' + at.slice(11, 16) : '';
    }

    const mailbox = el('small');
    const folders = ['in', 'out'].map(value => {
        const node = button(value === 'in' ? 'Eingang' : 'Gesendet', 'folder', () => load(value), 'kz-tab');
        node.dataset.direction = value;
        return node;
    });
    const input = el('input');
    input.type = 'search';
    input.placeholder = 'Adresse oder Betreff';
    input.setAttribute('aria-label', input.placeholder);
    input.onkeydown = event => {
        if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            load(direction);
        }
    };
    const toolbar = el('div', 'kz-toolbar', el('div', 'kp-title', el('h2', '', 'Postfach'), mailbox),
        el('div', 'kp-folders', ...folders),
        el('div', 'kp-search', input, button('Suchen', 'search', () => load(direction))),
        button('Aktualisieren', 'refresh', () => load(direction)));
    const status = el('div', 'kz-status');
    status.setAttribute('role', 'status');
    const items = el('div', 'kz-items');
    const panel = el('section', 'kz-panel');
    panel.setAttribute('aria-label', 'E-Mail-Details');
    const page = el('small');
    const prev = button('Zurück', 'prev', () => load(direction, cursors.slice(0, -1), query));
    const more = button('Weiter', 'next', () => load(direction, [...cursors, next], query));
    const pager = el('div', 'kz-line kp-pager', prev, page, more);
    const list = el('div', 'kz-list', items, pager);
    root.replaceChildren(toolbar, status, el('div', 'kz-shell kp-shell', list, panel));

    async function load(folder, history = [0], search = input.value.trim()) {
        if (saving) return;
        const request = ++revision;
        direction = folder;
        query = input.value = search;
        cursors = history;
        for (const node of folders) node.setAttribute('aria-pressed', node.dataset.direction === direction);
        status.textContent = 'E-Mails werden geladen …';
        mailbox.textContent = '';
        panel.replaceChildren();
        items.replaceChildren();
        pager.hidden = true;
        try {
            const result = await api('mailPage', {direction, before: cursors[cursors.length - 1], query});
            if (request !== revision) return;
            mailbox.textContent = result.mailbox;
            next = result.next;
            items.replaceChildren(...result.rows.map(rowButton));
            items.scrollTop = 0;
            page.textContent = 'Seite ' + cursors.length;
            prev.disabled = cursors.length === 1;
            more.disabled = !next;
            pager.hidden = prev.disabled && more.disabled;
            status.textContent = '';
            if (result.rows.length) {
                panel.replaceChildren(el('div', 'kz-empty', el('h3', '', 'E-Mail auswählen'),
                    el('p', '', 'Öffne eine Nachricht für die Vorschau. Neue E-Mails bekannter Kunden übernimmt OpenXE automatisch.')));
            } else {
                items.append(el('div', 'kz-empty', query ? 'Keine Treffer für „' + query + '“.' : 'Keine E-Mails vorhanden.'));
            }
        } catch (error) {
            if (request !== revision) return;
            status.replaceChildren(el('span', 'kz-error', error.message), ' ',
                button('Erneut versuchen', 'retry', () => load(direction, cursors, query), 'kz-plain'));
        }
    }

    function badge(row) {
        const cls = row.status === 'unknown' ? 'kz-due' : 'kz-mail';
        return el('span', 'kp-badge ' + cls, states[row.status] || states.readonly);
    }

    function rowButton(row) {
        const node = button('', 'select', () => select(row, node), 'kz-item');
        node.dataset.uid = row.uid;
        node.append(el('span', 'kz-line', badge(row), el('time', '', stamp(row.at))),
            el('b', 'kp-subject', row.subject || '(Kein Betreff)'), el('span', 'kz-preview', row.peer));
        return node;
    }

    function actions(row, node) {
        const links = el('div', 'kp-links', badge(row));
        const box = el('div', 'kz-work', links);
        const task = /^mail:([1-9]\d*)$/.exec(row.task);
        if (task) links.append(link('Zur Zuordnung', 'task', 'mail', task[1]));
        if (Number.isSafeInteger(row.address) && row.address > 0) {
            links.append(link('Zur Kundenakte', 'address', 'address', row.address));
        }
        if (labels[row.label]) links.append(el('b', '', labels[row.label]));
        const customer = row.status === 'customer';
        if (!customer && (row.status !== 'unknown' || row.address || row.task || row.label)) return box;

        const choices = el('div', 'kp-choices');
        const feedback = el('div', 'kz-error');
        feedback.setAttribute('role', 'status');
        async function save(label) {
            if (saving) return;
            saving = toolbar.inert = list.inert = choices.inert = true;
            feedback.textContent = customer ? 'E-Mail wird übernommen …' : 'Label wird gespeichert …';
            try {
                const params = {direction, uid: row.uid, key: row.key};
                const updated = customer ? await api('mailTake', params) : await api('mailLabel', {...params, label});
                const replacement = rowButton(updated);
                replacement.setAttribute('aria-current', 'true');
                node.replaceWith(replacement);
                const result = actions(updated, replacement);
                box.replaceWith(result);
                status.textContent = customer ? 'E-Mail in OpenXE übernommen.'
                    : updated.label === label ? 'Label „' + labels[label] + '“ gespeichert.' : 'Status der E-Mail aktualisiert.';
                result.querySelector('a')?.focus();
            } catch (error) {
                feedback.textContent = error.message;
            } finally {
                saving = toolbar.inert = list.inert = choices.inert = false;
            }
        }
        if (customer) {
            choices.append(button('Jetzt übernehmen', 'import', () => save()));
            box.append(el('small', '', 'OpenXE übernimmt neue E-Mails bekannter Kunden automatisch. War die Adresse beim Abgleich noch unbekannt, kannst du diese E-Mail hier einzeln übernehmen.'), choices, feedback);
            return box;
        }
        for (const label of direction === 'in' ? ['archive', 'open'] : ['archive']) {
            const choice = button(labels[label], 'label', () => save(label));
            choice.dataset.label = label;
            choices.append(el('div', '', choice, el('small', '', label === 'archive' ? 'Zur Ablage' : 'Antwort erforderlich')));
        }
        box.append(choices, el('small', '', 'Labels gelten nur in OpenXE. Das Postfach auf dem Mailserver bleibt unverändert.'), feedback);
        return box;
    }

    async function select(row, node) {
        if (saving) return;
        const request = ++revision;
        status.textContent = '';
        items.querySelector('[aria-current]')?.removeAttribute('aria-current');
        node.setAttribute('aria-current', 'true');
        const preview = el('div', 'kp-preview kz-message', 'Vorschau wird geladen …');
        preview.setAttribute('role', 'status');
        panel.replaceChildren(el('div', 'kp-detail', el('div', 'kp-header',
            el('time', '', stamp(row.at)), el('h2', '', row.subject || '(Kein Betreff)'),
            el('p', '', (direction === 'in' ? 'Von ' : 'An ') + row.peer)), actions(row, node), preview));
        if (row.promotable) {
            preview.textContent = 'Vorhandene Adresse ohne Kundennummer. Die Textvorschau wird nach der E-Mail-Freigabe verfügbar.';
            return;
        }
        if (row.status === 'readonly') {
            preview.textContent = 'Für diese E-Mail ist keine Vorschau verfügbar.';
            return;
        }
        try {
            const result = await api('mailPreview', {direction, uid: row.uid, key: row.key});
            if (request === revision) preview.textContent = result.snippet || 'Keine Textvorschau vorhanden.';
        } catch (error) {
            if (request === revision) preview.replaceChildren(el('span', 'kz-error', error.message));
        }
    }

    load(direction);
};
