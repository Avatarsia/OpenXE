(function () {
    'use strict';

    function start() {
        const root = document.getElementById('kommunikation');
        if (!root) return;

        const titles = {
            call: 'Eingehender Anruf', assign: 'E-Mail zuordnen', reply: 'Antwort offen', due: 'Rückruf',
            phone: 'Telefonnotiz', note: 'Interne Notiz', wa: 'WhatsApp-Notiz',
            repair: 'Reparatur', mail: 'E-Mail', document: 'Beleg'
        };
        const filters = {all: 'Offen', due: 'Rückrufe', assign: 'Zuordnen', urgent: 'Dringend', reply: 'Antworten'};
        const drafts = new Map();
        let day, record, task, channel = '', filter = 'all', context = '', address = 0;
        let revision = 0, saving = false, pendingCall = '', phoneKey = '';

        function el(tag, cls, ...children) {
            const node = document.createElement(tag);
            if (cls) node.className = 'kz-' + cls;
            node.append(...children);
            return node;
        }

        function button(label, action, cls = 'button') {
            const node = el('button', cls, label);
            node.type = 'button';
            node.onclick = action;
            return node;
        }

        function field(label, node) {
            return el('label', 'field', label, node);
        }

        function check(label, checked) {
            const box = el('input');
            box.type = 'checkbox';
            box.checked = checked;
            return el('label', 'check', box, label);
        }

        function select(options, value, change) {
            const node = el('select');
            for (const [id, label] of options) node.add(new Option(label, id));
            node.value = value;
            if (change) node.onchange = () => change(node.value);
            return node;
        }

        function link(title, url) {
            if (!/^index\.php\?module=[a-z0-9_]+&/i.test(url)) return el('b', '', title);
            const a = el('a', '', title + ' ↗');
            a.href = url;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            return a;
        }

        function stamp(at) {
            if (!at) return '';
            const date = at.slice(0, 10);
            return (date === day.now.slice(0, 10) ? 'Heute' : date.split('-').reverse().join('.')) + ' · ' + at.slice(11, 16);
        }

        async function api(op, params = {}) {
            let result;
            try {
                const response = await fetch('index.php?module=kommunikation&action=list', {
                    method: 'POST', cache: 'no-store', redirect: 'error',
                    headers: {'Content-Type': 'application/json', 'X-CSRF-Token': root.dataset.token},
                    body: JSON.stringify({op, ...params})
                });
                result = await response.json();
            } catch {
                throw new Error('Keine gültige Antwort von OpenXE. Verbindung und Anmeldung prüfen.');
            }
            if (!result?.ok) throw new Error(result?.error || 'Anfrage fehlgeschlagen.');
            return result.data;
        }

        if (root.dataset.postfach === '1') {
            window.KommunikationPostfach(root, api);
            return;
        }

        const list = el('div', 'list');
        const panel = el('div', 'panel');
        const status = el('div', 'status');
        status.setAttribute('role', 'status');
        const modal = el('dialog', 'dialog');
        const draftButton = button('', showDrafts);
        const searchButton = button('Kunden suchen', () => search(), 'search');
        searchButton.append(el('kbd', '', 'Strg K'));
        root.replaceChildren(el('div', 'toolbar', searchButton, draftButton,
            button('Aktualisieren', () => load({id: task?.id, address, channel, phoneKey}))),
            status, el('div', 'shell', list, panel), modal);
        if (root.dataset.mailbox === '1') {
            const mailbox = el('a', '', 'Postfach');
            mailbox.href = 'index.php?module=kommunikation&action=list&postfach=1';
            mailbox.rel = 'noopener noreferrer';
            mailbox.target = '_blank';
            draftButton.before(mailbox);
        }

        function dialog(title, ...children) {
            const heading = el('h2', '', title);
            heading.id = 'kz-heading';
            modal.setAttribute('aria-labelledby', heading.id);
            modal.replaceChildren(el('div', 'line', heading, button('Schließen', () => modal.close(), 'plain')), ...children);
            modal.showModal();
        }

        function rememberAssignment(mail, customer, job) {
            drafts.set(mail.id, {
                task: mail.id, type: mail.type, address: customer.id, job,
                label: customer.name + ' · ' + titles.assign, text: mail.text
            });
            draftCount();
        }

        function search(assign = null) {
            if (!day || saving) return;
            const input = el('input');
            input.type = 'search';
            input.autocomplete = 'off';
            input.placeholder = 'Kunde, Telefon, E-Mail, Seriennummer oder Beleg';
            input.maxLength = 255;
            input.setAttribute('aria-label', 'Kunden durchsuchen');
            const results = el('div', 'results');
            results.setAttribute('aria-live', 'polite');
            dialog(assign ? 'Kunden für E-Mail wählen' : 'Kunden suchen', input, results);
            input.focus();
            let timer;
            input.oninput = () => {
                clearTimeout(timer);
                const query = input.value.trim();
                results.textContent = query.length < 2 ? 'Mindestens zwei Zeichen eingeben.' : 'Suche läuft …';
                if (query.length < 2) return;
                timer = setTimeout(async () => {
                    if (!modal.open || !input.isConnected) return;
                    try {
                        const hits = await api('search', {query});
                        if (query !== input.value.trim()) return;
                        results.replaceChildren(...hits.map(c => button(el('span', '',
                            el('b', '', c.name), el('small', '', [c.number, c.phone, c.email].filter(Boolean).join(' · '))),
                        () => {
                            if (assign && drafts.get(assign.id)?.address !== c.id) rememberAssignment(assign, c, '');
                            open(assign, c.id);
                        }, 'item')));
                        if (!hits.length) results.textContent = 'Keine passende Adresse gefunden.';
                    } catch (error) {
                        if (query === input.value.trim()) results.textContent = error.message;
                    }
                }, 250);
            };
            input.onkeydown = e => {
                if (e.key === 'Enter') results.querySelector('button')?.click();
            };
        }

        function renderList() {
            const previous = list.querySelector('.kz-items');
            const tabs = el('div', 'tabs');
            const items = el('div', 'items');
            items.dataset.filter = filter;
            const offset = previous?.dataset.filter === filter ? previous.scrollTop : 0;
            list.replaceChildren(el('h2', '', 'Arbeitsliste'), tabs, items);
            for (const [key, name] of Object.entries(filters)) {
                const entries = day.tasks.filter(t => key === 'all' || (key === 'urgent' ? t.urgent : t.type === key));
                const tab = button(name, () => {
                    filter = key;
                    renderList();
                    list.querySelector('[aria-pressed=true]').focus();
                }, 'tab');
                tab.append(el('span', 'count', entries.length));
                tab.setAttribute('aria-pressed', String(key === filter));
                tabs.append(tab);
                if (key !== filter) continue;
                if (!entries.length) items.append(el('p', 'empty', 'Keine offenen Aufgaben in dieser Ansicht.'));
                for (const t of entries) {
                    const item = button(el('span', 'line', el('span', t.type, titles[t.type]), el('time', '', stamp(t.at))),
                        () => open(t), 'item');
                    item.setAttribute('aria-current', String(t.id === task?.id && !channel));
                    if (t.urgent) item.append(el('strong', 'urgent', t.type === 'due' ? 'Überfällig' : 'Dringend'));
                    item.append(el('b', '', t.name || 'Ohne Zuordnung'), el('span', 'preview', t.text));
                    items.append(item);
                }
            }
            items.scrollTop = offset;
            const selected = items.querySelector('[aria-current=true]');
            if (selected) {
                const pos = selected.getBoundingClientRect();
                const area = items.getBoundingClientRect();
                if (pos.top < area.top) items.scrollTop += pos.top - area.top;
                else if (pos.bottom > area.bottom) items.scrollTop += pos.bottom - area.bottom;
            }
        }

        function open(next, target = next?.address || 0, manual = '', message = '', transferred = '') {
            if (saving) return;
            if (modal.open) modal.close();
            const version = ++revision;
            task = next;
            address = next?.type === 'assign' && !manual
                ? (next.address || drafts.get(next.id)?.address || 0) : target;
            channel = manual;
            phoneKey = transferred;
            record = null;
            context = next?.job || '';
            status.textContent = message;
            renderList();
            panel.replaceChildren();
            if (!address) {
                if (task?.type === 'assign') panel.append(workspace());
                else panel.append(el('p', 'empty', 'Wähle eine Aufgabe oder suche einen Kunden.'), button('Kunden suchen', () => search()));
                return;
            }
            panel.textContent = 'Kundenakte wird geladen …';
            api('record', {address}).then(data => {
                if (version !== revision) return;
                record = data;
                render();
            }).catch(error => {
                if (version === revision) panel.replaceChildren(el('p', 'error', error.message),
                    button('Erneut versuchen', () => open(next, target, manual, '', transferred)));
            });
        }

        async function load(options = {}) {
            if (saving) return;
            const version = ++revision;
            status.textContent = 'Arbeitsliste wird geladen …';
            try {
                const data = await api('day');
                if (version !== revision) return;
                day = data;
                // A saved assignment can become a reply even if the HTTP response was lost.
                for (const t of day.tasks) {
                    if (t.type === 'reply' && drafts.get(t.id)?.type === 'assign') drafts.delete(t.id);
                }
                draftCount();
                let next = day.tasks.find(t => t.id === options.id);
                if (!options.id && !options.address) next = day.tasks[0];
                if (options.id && !next && !options.message) options.message = 'Aufgabe nicht mehr offen.';
                if (next?.type === 'call') filter = 'all';
                open(next, next?.address || options.address || 0,
                    options.channel, options.message, options.phoneKey);
            } catch (error) {
                if (version === revision) status.textContent = [options.message, error.message].filter(Boolean).join(' ');
            }
        }

        function contacts() {
            const c = record.customer;
            const fields = {
                phone: check('Anrufkarte für hinterlegte Nummern', record.allowed.phone),
                mail: check('Geschäftliche E-Mail zuordnen', record.allowed.mail),
                wa: check('WhatsApp-Notizen zulassen', record.allowed.wa)
            };
            for (const [key, label] of Object.entries(fields)) {
                label.firstChild.disabled = !day.rights.consent || !(key === 'mail' ? c.email : c.phone);
            }
            dialog('Kontakt und Freigaben', el('b', '', c.name),
                el('p', '', (c.numbers || [c.phone]).join(' · ') || 'Keine Telefonnummer'), el('p', '', c.email || 'Keine E-Mail-Adresse'),
                ...Object.values(fields), el('small', '', 'Es werden keine privaten Chats eingelesen.'));
            if (day.rights.consent) modal.append(button('Freigaben speichern', () => {
                const values = {version: record.allowed.version};
                for (const [key, label] of Object.entries(fields)) values[key] = label.firstChild.checked;
                write('consent', values, 'Freigaben gespeichert.');
            }, 'primary'));
        }

        function jobs() {
            return record.jobs.map(j => [j.id, j.title]);
        }

        function timeline() {
            const area = el('div', 'record');
            const related = new Map(jobs());
            for (const e of record.history) {
                if (e.job && (!related.has(e.job) || related.get(e.job) === e.job)) {
                    related.set(e.job, e.url ? e.title : e.job);
                }
            }
            if (context && !related.has(context)) related.set(context, context);
            area.append(el('h3', '', 'Offene Vorgänge ', el('span', 'count', record.jobs.length)));
            const stream = el('div', 'stream');
            function showEvents(value) {
                context = value;
                stream.replaceChildren();
                for (const e of record.history) {
                    if (context && e.job !== context) continue;
                    const entry = el('div', 'event', el('div', 'line', el('b', e.channel, titles[e.channel] || e.channel),
                        el('time', '', stamp(e.at))), link(e.title, e.url));
                    if (e.text) entry.append(el('p', 'message', e.text));
                    entry.append(el('small', '', [e.source, related.get(e.job)].filter(Boolean).join(' · ')));
                    stream.append(entry);
                }
                if (!stream.childElementCount) stream.append(el('small', '', 'Noch keine Einträge.'));
            }
            const scope = select([['', 'Alle Vorgänge'], ...related], context, showEvents);
            scope.setAttribute('aria-label', 'Verlauf filtern');
            for (const j of record.jobs) {
                const row = el('div', 'job', el('div', 'line', link(j.title, j.url), el('small', '', j.status)));
                if (j.detail) row.append(el('p', '', j.detail));
                row.append(button('Verlauf anzeigen', () => {
                    scope.value = j.id;
                    showEvents(j.id);
                    scope.focus();
                }, 'plain'));
                area.append(row);
            }
            if (!record.jobs.length) area.append(el('small', '', 'Keine offenen Vorgänge vorhanden.'));
            area.append(el('div', 'line', el('h3', '', 'Verlauf'), scope), stream);
            showEvents(context);
            return area;
        }

        function render() {
            const c = record.customer;
            const initials = c.name.trim().split(/\s+/).slice(0, 2).map(s => s.charAt(0)).join('');
            const profile = el('div', 'profile', el('span', 'avatar', initials), el('div', 'name',
                el('h2', '', c.name), el('small', '', [c.number, c.phone, c.email].filter(Boolean).join(' · '))));
            if (day.rights.write) {
                for (const key of ['note', 'phone', 'wa']) {
                    if (key === 'wa' && !record.allowed.wa) continue;
                    const b = button(titles[key], () => {
                        phoneKey = '';
                        channel = key;
                        render();
                        panel.querySelector('textarea').focus();
                    });
                    b.setAttribute('aria-pressed', String(channel === key));
                    profile.append(b);
                }
            }
            profile.append(button('Kontakt', contacts));
            const body = el('div', 'body');
            if (task || channel) body.append(workspace());
            body.append(timeline());
            panel.replaceChildren(profile, body);
            renderList();
        }

        function draftCount() {
            draftButton.hidden = !drafts.size;
            draftButton.textContent = 'Entwürfe (' + drafts.size + ')';
        }

        function transferButton(key, draft) {
            return button('Als Telefonnotiz übernehmen', () => {
                if (!drafts.delete(key)) return;
                // Move the draft, keeping the server retry key even after a lost response.
                const transferred = 'phone/' + draft.key;
                drafts.set(transferred, {...draft, type: 'phone', task: undefined, channel: 'phone',
                    phoneKey: transferred, label: draft.label + ' · übernommen'});
                open(null, draft.address, 'phone', 'Entwurf übernommen. Bitte vor dem Speichern prüfen.', transferred);
            });
        }

        function showDrafts() {
            dialog('Ungespeicherte Entwürfe', el('small', '', 'Nur in diesem Tab verfügbar.'));
            for (const [key, draft] of drafts) {
                const current = day.tasks.find(t => t.id === draft.task && (draft.type !== 'assign' || t.type === 'assign') &&
                    (draft.type !== 'reply' || t.canLink) &&
                    (t.address === draft.address || (!t.address && t.type === 'assign')));
                const row = el('div', 'job', el('b', '', draft.label), el('p', 'message', draft.text));
                if (draft.type === 'call' && (!current || draft.expired) && day.rights.write) {
                    row.append(transferButton(key, draft));
                } else if (!draft.task || current) {
                    row.append(button('Öffnen', () => open(current, draft.address, draft.channel, '', draft.phoneKey)));
                } else {
                    row.append(el('small', '', 'Aufgabe nicht mehr verfügbar. Text bei Bedarf kopieren.'));
                }
                row.append(button('Verwerfen', () => {
                    if (!window.confirm('Diesen Entwurf verwerfen?')) return;
                    drafts.delete(key);
                    draftCount();
                    modal.close();
                    if (key === task?.id && !channel) open(task);
                    else if (record) render();
                }, 'plain'));
                modal.append(row);
            }
        }

        function editor(box, type) {
            const isDue = type === 'due';
            const key = phoneKey || [address, task?.id || '', channel].join('/');
            const draft = drafts.get(key) || {
                key: Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join(''),
                type, address, channel, task: task?.id, expected: task?.at, text: '', due: '', remind: false,
                owner: day.employee, job: task?.job || '', label: record.customer.name + ' · ' + titles[type]
            };
            function update(changes) {
                Object.assign(draft, changes);
                if (draft.text || draft.remind || draft.job !== (task?.job || '')) drafts.set(key, draft);
                else drafts.delete(key);
                draftCount();
            }
            if (!isDue) {
                const options = [['', 'Nur zur Kundenakte'], ...jobs()];
                if (draft.job && !options.some(([id]) => id === draft.job)) options.push([draft.job, draft.job]);
                box.append(field('Gehört zu', select(options, draft.job, job => update({job}))));
            }
            const memo = el('textarea');
            memo.maxLength = 850;
            memo.rows = 4;
            memo.value = draft.text;
            memo.placeholder = type === 'wa' ? 'Nur geschäftlichen Inhalt einfügen …' : 'Vereinbarung kurz festhalten …';
            memo.oninput = () => update({text: memo.value});
            box.append(field(isDue ? 'Ergebnis (optional)' : type === 'wa' ? 'Ausgewählter Text oder Zusammenfassung' : 'Notiz', memo));
            const date = el('input');
            date.type = 'datetime-local';
            date.value = draft.due;
            date.min = day.now.slice(0, 16).replace(' ', 'T');
            date.oninput = () => update({due: date.value});
            const dates = el('div', 'dates', field('Termin', date));
            const remind = check(isDue ? 'Rückruf verschieben' : 'Rückruf vormerken', draft.remind);
            if (!isDue) {
                const owners = day.owners.map(o => [o.id, o.name]);
                if (!owners.some(([id]) => id === draft.owner)) owners.unshift(['', 'Bitte wählen']);
                dates.append(field('Verantwortlich', select(owners, draft.owner, owner => update({owner: Number(owner)}))));
            }
            if (day.rights.remind) box.append(remind, dates);
            const problem = el('div', 'error');
            problem.setAttribute('role', 'alert');
            function save() {
                if (type === 'call' && draft.expired) return;
                const text = draft.text.trim();
                const due = draft.remind ? draft.due.replace('T', ' ') : '';
                if (!text && !isDue) {
                    problem.textContent = 'Bitte einen Text eingeben.';
                    return memo.focus();
                }
                if (draft.remind && (!due || due <= day.now.slice(0, 16))) {
                    problem.textContent = 'Bitte einen zukünftigen Termin wählen.';
                    return date.focus();
                }
                if (!isDue && draft.remind && !day.owners.some(o => o.id === draft.owner)) {
                    problem.textContent = 'Bitte einen Verantwortlichen wählen.';
                    return;
                }
                const id = task ? Number(task.id.split(':')[1]) : 0;
                if (isDue) {
                    write(draft.remind ? 'postpone' : 'complete', {id, expected: draft.expected, text, due},
                        draft.remind ? 'Rückruf verschoben.' : 'Rückruf erledigt.', key);
                } else {
                    write('save', {text, due, owner: draft.owner, job: draft.job, key: draft.key,
                        channel: channel || 'phone', call: channel ? 0 : id},
                    draft.remind ? 'Notiz und Rückruf gespeichert.' : 'Notiz gespeichert.', key);
                }
            }
            const submit = button('', save, 'primary');
            function toggle() {
                dates.hidden = !draft.remind;
                submit.textContent = isDue ? (draft.remind ? 'Termin speichern' : 'Rückruf erledigen') :
                    (draft.remind ? 'Notiz und Rückruf speichern' : 'Notiz speichern');
            }
            toggle();
            remind.firstChild.onchange = () => {
                update({remind: remind.firstChild.checked});
                toggle();
                if (draft.remind) date.focus();
            };
            memo.onkeydown = e => {
                if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                    e.preventDefault();
                    save();
                }
            };
            box.append(problem, type === 'call' && draft.expired ? transferButton(key, draft) : submit);
            if (type === 'call' && day.rights.remind) {
                box.append(button('Verpasst · Rückruf', () => {
                    if (!memo.value.trim()) memo.value = 'Anruf verpasst';
                    update({text: memo.value, remind: true});
                    remind.firstChild.checked = true;
                    toggle();
                    date.focus();
                }, 'plain'));
            }
        }

        function customerForm(box, id) {
            const c = task.candidate;
            const key = task.id;
            const draft = drafts.get(key);
            const previous = draft?.version === c.version ? draft : null;
            const name = el('input');
            name.type = 'text';
            name.autocomplete = 'off';
            name.maxLength = 100;
            name.placeholder = 'Name oder Firma eintragen';
            name.value = previous?.name ?? c.name;
            const choices = Object.entries(c.choices);
            if (!c.project) choices.unshift(['0', 'Projekt auswählen']);
            const project = select(choices, String(previous?.project ?? c.project));
            const warning = el('div', 'error');
            const action = c.existing ? 'Als Kunde übernehmen' : 'Kunde anlegen';
            const inputs = new Map();
            function checkbox(label) {
                const node = el('input');
                node.type = 'checkbox';
                node.setAttribute('aria-label', label);
                node.title = label;
                return node;
            }
            const all = checkbox('Alle ausgefüllten Felder übernehmen');
            function updateSelection() {
                let available = 0, selected = 0;
                for (const {input, take} of inputs.values()) {
                    take.disabled = !input.value.trim();
                    if (!take.disabled) available++;
                    if (take.checked) selected++;
                }
                all.disabled = !available;
                all.checked = available > 0 && selected === available;
                all.indeterminate = selected > 0 && selected < available;
            }
            all.onchange = () => {
                for (const {take} of inputs.values()) take.checked = !take.disabled && all.checked;
                remember();
            };
            const submit = button(action + ' und E-Mail freigeben', () => {
                if (!c.existing && !name.value.trim()) {
                    warning.textContent = 'Bitte den Namen prüfen.';
                    return name.focus();
                }
                if (!Number(project.value)) {
                    warning.textContent = 'Bitte das Projekt auswählen.';
                    return project.focus();
                }
                const signature = {}, manual = {};
                for (const [key, {input, take, suggested}] of inputs) {
                    const value = input.value.trim();
                    if (take.checked && value) (suggested ? signature : manual)[key] = value;
                }
                write('mailCustomer', {id, name: name.value.trim(), project: Number(project.value),
                    version: c.version, enableMail: true, signature, manual}, 'E-Mail zugeordnet.', key);
            }, 'primary');
            function remember() {
                warning.textContent = '';
                updateSelection();
                const fields = {};
                for (const [key, {input, take}] of inputs) {
                    fields[key] = {value: input.value, checked: take.checked};
                }
                drafts.set(key, {task: key, type: 'assign', address: 0, label: action, fields,
                    text: name.value + ' · ' + c.peer, name: name.value, version: c.version, project: Number(project.value)});
                draftCount();
            }
            name.oninput = project.onchange = remember;
            if (c.existing) {
                box.append(el('b', '', 'Vorhandene Adresse · ' + c.name),
                    el('small', '', 'Die Adresse erhält eine Kundenrolle und Kundennummer. Die Stammdaten bleiben erhalten.'));
            } else {
                box.append(el('b', '', 'Neuer Kunde'), field('Name oder Firma', name));
            }
            box.append(field('Projekt', project));
            const labels = {strasse: 'Straße und Hausnummer', plz: 'PLZ', ort: 'Ort', land: 'Land',
                telefon: 'Telefon', mobil: 'Mobil'};
            const body = el('tbody');
            for (const [key, label] of Object.entries(labels)) {
                if (!c.editable?.includes(key)) continue;
                const suggestion = c.signature?.[key];
                const suggested = typeof suggestion === 'string' && !!suggestion.trim();
                const saved = previous?.fields?.[key];
                const value = saved?.value ?? (suggested ? suggestion : '');
                const take = checkbox(label + ' übernehmen');
                let input;
                if (key === 'land') {
                    input = select([['', '–'], ['DE', 'DE'], ['AT', 'AT'], ['CH', 'CH']], value);
                } else {
                    input = el('input');
                    input.type = key === 'telefon' || key === 'mobil' ? 'tel' : 'text';
                    input.maxLength = key === 'strasse' ? 255 : 64;
                    input.value = value;
                }
                input.autocomplete = 'off';
                input.setAttribute('aria-label', label);
                take.checked = !!saved?.checked && !!input.value.trim();
                take.onchange = remember;
                const source = el('small');
                const origin = () => suggested ? (input.value === suggestion ? 'Signatur' : 'Bearbeitet') : 'Manuell';
                source.textContent = origin();
                input.oninput = () => {
                    take.checked = !!input.value.trim();
                    source.textContent = origin();
                    remember();
                };
                inputs.set(key, {input, take, suggested});
                const title = el('th', '', label, source);
                title.scope = 'row';
                const row = el('tr', '', el('td', '', take), title, el('td', '', input));
                row.dataset.key = key;
                body.append(row);
            }
            if (inputs.size) {
                updateSelection();
                const header = el('tr', '', el('th', '', all), el('th', '', 'Feld'), el('th', '', 'Wert'));
                box.append(el('table', 'signature', el('caption', '', 'Anschrift und Telefon',
                    el('small', '', 'Nur angehakte Werte werden übernommen. Eigene Eingaben setzen den Haken automatisch.')),
                    el('thead', '', header), body));
            }
            box.append(el('small', '',
                'Diese Mail wird zugeordnet. Künftige direkte E-Mails mit ' + c.peer +
                ' werden automatisch in der Kundenakte abgelegt. ' + (inputs.size ? 'Freigaben für ' : '') +
                'Telefon und WhatsApp bleiben unverändert.'), warning, submit);
        }

        function workspace() {
            const type = channel || task.type;
            const box = el('div', 'work', el('h2', type, titles[type]));
            if (!channel) {
                const message = el('p', 'message', task.text);
                if (type === 'assign' || type === 'reply') {
                    const [sender, subject, ...body] = task.text.split('\n');
                    if (subject) message.replaceChildren(el('small', '', sender), '\n', el('b', '', subject),
                        body.length ? '\n\n' + body.join('\n') : '');
                }
                box.append(el('small', '', [task.name, stamp(task.at)].filter(Boolean).join(' · ')), message);
                if (task.job) box.append(el('b', '', new Map(jobs()).get(task.job) || task.job));
            }
            const id = task ? Number(task.id.split(':')[1]) : 0;
            const rights = day.rights;
            const addJob = type === 'reply' && task.canLink && record.jobs.length;
            if ((type === 'assign' || addJob) && rights.mail) {
                if (task.archive) box.append(el('small', '', 'Nach der Zuordnung nur im Verlauf ablegen.'));
                if (task.candidate && !address) {
                    customerForm(box, id);
                } else if (!task.address) {
                    if (!address) {
                        box.append(el('small', '', 'Die E-Mail-Adresse muss beim Kontakt hinterlegt und freigegeben sein.'));
                        if (rights.createAddress) box.append(link('Neue Adresse anlegen', 'index.php?module=adresse&action=create'));
                    }
                    box.append(button(address ? 'Anderen Kunden wählen' : 'Kunden wählen', () => search(task)));
                }
                if (address && record.allowed.mail) {
                    const draft = drafts.get(task.id);
                    const options = [['', 'Nur zur Kundenakte'], ...jobs()];
                    const chosen = draft ? draft.job : task.job || '';
                    const warning = el('div', 'error');
                    if (!task.archive && !addJob) box.append(el('small', '', 'Die Zuordnung ändert den Antwortstatus nicht.'));
                    const submit = button(addJob ? 'Vorgang verknüpfen' : 'Zuordnung speichern', () =>
                        write('assign', {id, job: target.value}, 'E-Mail zugeordnet.', task.id), addJob ? 'button' : 'primary');
                    const target = select(options, chosen, job => {
                        if (addJob && !job) {
                            drafts.delete(task.id);
                            draftCount();
                        } else rememberAssignment(task, record.customer, job);
                        warning.textContent = '';
                        submit.disabled = addJob && !job;
                    });
                    submit.disabled = addJob && !chosen;
                    if ((draft && draft.address !== address) || target.selectedIndex < 0) {
                        warning.textContent = 'Zuordnung hat sich geändert. Bitte den Vorgang neu wählen.';
                        target.selectedIndex = -1;
                        submit.disabled = true;
                    }
                    box.append(field(addJob ? 'Vorgang ergänzen (optional)' : 'Gehört zu', target), warning, submit);
                } else if (address) box.append(el('p', '', 'Für diese Adresse fehlt die E-Mail-Freigabe.'));
            }
            if (type === 'reply' && rights.mail) {
                box.append(el('p', '', 'Antworte in eM Client. OpenXE sendet keine Nachricht.'),
                    button('Als beantwortet markieren', () => {
                        if (drafts.get(task.id)?.type === 'reply') {
                            status.textContent = 'Bitte zuerst den Vorgang verknüpfen oder „Nur zur Kundenakte“ wählen.';
                            return;
                        }
                        write('answer', {id, job: task.job}, 'Antwort bestätigt.');
                    }, 'primary'));
            } else if (type === 'due' && rights.remind) {
                editor(box, type);
            } else if (type === 'call' && rights.phone) {
                if (rights.write) editor(box, type);
                box.append(button('Ohne Notiz schließen', () => {
                    if (window.confirm('Anrufkarte schließen und eine eventuell eingegebene Notiz verwerfen?')) {
                        write('dismiss', {id}, 'Anrufkarte geschlossen.', [address, task.id, ''].join('/'));
                    }
                }, 'plain'));
            } else if (channel) {
                if (type === 'wa') box.append(el('p', '', 'Manuelle Übernahme. Es werden keine Chats eingelesen.'));
                if (rights.write && (type !== 'wa' || record.allowed.wa)) editor(box, type);
                else box.append(el('p', '', 'Diese Notiz ist nicht freigegeben.'));
                box.append(button(task ? 'Zurück zur Aufgabe' : 'Zurück zur Akte', () => {
                    if (task?.type === 'assign') return open(task);
                    phoneKey = '';
                    channel = '';
                    render();
                }, 'plain'));
            }
            return box;
        }

        async function write(op, payload, message, draftKey) {
            if (saving) return;
            saving = true;
            ++revision;
            if (modal.open) modal.close();
            root.inert = true;
            status.textContent = 'Speichere …';
            let success = false;
            try {
                const result = await api(op, {address, ...payload});
                if (op === 'mailCustomer') {
                    address = result.address;
                    message = 'Kunde ' + result.number + ' · ' + message + (result.warning ? ' ' + result.warning : '');
                }
                success = true;
                drafts.delete(draftKey);
                draftCount();
                panel.replaceChildren();
                record = null;
            } catch (error) {
                status.textContent = error.message;
                if (op === 'save' && payload.call && drafts.has(draftKey) &&
                    /^Diese Anrufkarte ist nicht mehr verf(?:ue|ü)gbar\.$/.test(error.message)) {
                    drafts.get(draftKey).expired = true;
                    render();
                }
                status.scrollIntoView({block: 'nearest'});
            } finally {
                saving = false;
                root.inert = false;
            }
            if (pendingCall) {
                const id = pendingCall;
                pendingCall = '';
                await load({id, message: success ? message : status.textContent});
            } else if (success) {
                const keep = op === 'consent' || op === 'assign' || op === 'mailCustomer' || op === 'postpone' || (op === 'save' && channel);
                await load({id: keep ? task?.id : null, address, message,
                    channel: op === 'consent' ? channel : '', phoneKey: op === 'consent' ? phoneKey : ''});
            }
        }

        document.addEventListener('keydown', e => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k' && !modal.open) {
                e.preventDefault();
                search();
            }
        });
        document.addEventListener('kommunikation:call', e => {
            const id = e.detail?.id;
            if (!/^call:\d+$/.test(id)) return;
            if (saving) pendingCall = id;
            else load({id});
        });
        window.addEventListener('beforeunload', e => {
            if (drafts.size || saving) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
        draftCount();
        const first = Number(root.dataset.call) ? 'call:' + Number(root.dataset.call)
            : Number(root.dataset.mail) ? 'mail:' + Number(root.dataset.mail) : '';
        load({id: first, address: Number(root.dataset.address)});
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
}());
