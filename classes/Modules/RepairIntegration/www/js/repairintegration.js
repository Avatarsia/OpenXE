// RepairIntegration module JavaScript
$(document).ready(function() {
    // --- WordPress-Verbindungs-Tab -------------------------------------

    // Merkt sich das Original-Label einmalig pro Button, damit schnelle
    // Wiederholungs-Klicks nicht das Feedback-Label festschreiben.
    function repairSetTempLabel(btn, text) {
        if (btn.getAttribute('data-repair-label') === null) {
            btn.setAttribute('data-repair-label', btn.textContent);
        }
        if (btn.repairLabelTimer) {
            window.clearTimeout(btn.repairLabelTimer);
        }
        btn.textContent = text;
        btn.repairLabelTimer = window.setTimeout(function() {
            btn.textContent = btn.getAttribute('data-repair-label');
            btn.repairLabelTimer = null;
        }, 1500);
    }

    // Copy: Clipboard-API nur im Secure Context (https/localhost) verfuegbar.
    // Test-VM laeuft ueber http://192.168.0.150 -> execCommand-Fallback.
    $(document).on('click', '.repairCopyBtn', function() {
        var btn = this;
        var input = document.getElementById(btn.getAttribute('data-target'));
        if (!input) { return; }
        var value = input.value;
        if (window.isSecureContext && navigator.clipboard) {
            navigator.clipboard.writeText(value).then(function() {
                repairSetTempLabel(btn, 'Kopiert!');
            }, function() {
                repairSetTempLabel(btn, 'Fehler');
            });
            return;
        }
        var wasPassword = input.type === 'password';
        if (wasPassword) { input.type = 'text'; }
        input.select();
        input.setSelectionRange(0, value.length);
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        // Nur bei Erfolg wieder maskieren: ein type-Wechsel verwirft die
        // Selektion, sonst waere der Hinweis "Manuell kopieren" nutzlos.
        if (wasPassword && ok) { input.type = 'password'; }
        repairSetTempLabel(btn, ok ? 'Kopiert!' : 'Manuell kopieren');
    });

    $(document).on('click', '.repairToggleBtn', function() {
        var input = document.getElementById(this.getAttribute('data-target'));
        if (!input) { return; }
        var hidden = input.type === 'password';
        input.type = hidden ? 'text' : 'password';
        this.textContent = hidden ? 'Verbergen' : 'Anzeigen';
    });

    $(document).on('submit', '.repairGenForm', function(e) {
        var btn = this.querySelector('button[data-confirm="1"]');
        if (btn && !window.confirm(
            'Vorhandenen Schluessel wirklich ersetzen? Das WordPress-Plugin muss danach aktualisiert werden.'
        )) {
            e.preventDefault();
        }
    });
    // Native Reparatur-Leistungsdaten: nur Text anzeigen, kein Kunden-HTML.
    function repairUpdatePositionPreview() {
        var template = document.getElementById('repair_position_template');
        var data = document.getElementById('repair_position_values');
        if (!template || !data) return;
        var values;
        try { values = JSON.parse(data.textContent); } catch (e) { return; }
        ['public_diagnosis', 'service_work', 'final_check'].forEach(function(field) {
            var input = document.getElementById('repair_' + field);
            if (!input) return;
            var key = {public_diagnosis: 'eingangsdiagnose', service_work: 'reparaturarbeiten', final_check: 'endkontrolle'}[field];
            values[key] = input.value;
            if (field === 'service_work') values.leistungsbeschreibung = input.value;
        });
        var missing = [];
        var result = template.value.replace(/\{([^{}\r\n]*)\}/g, function(match, key) {
            if (!Object.prototype.hasOwnProperty.call(values, key) || String(values[key]).trim() === '') {
                if (missing.indexOf(key) === -1) missing.push(key);
                return '[fehlt: ' + key + ']';
            }
            return String(values[key]);
        });
        $('#repair_position_preview').text(result);
        $('#repair_position_warning').text(missing.length ? 'Vor Belegerstellung ergaenzen oder Vorlage anpassen: ' + missing.join(', ') : '');
    }
    $(document).on('input', '#repair_public_diagnosis, #repair_service_work, #repair_final_check', repairUpdatePositionPreview);
    repairUpdatePositionPreview();

    $(document).on('change', '#repair_template_type', function() {
        var key = this.value;
        $('.repair-template-editor').each(function() { this.hidden = this.getAttribute('data-repair-template') !== key; });
    });
    $(document).on('click', '.repair-variable', function() {
        var selector = document.getElementById('repair_template_type');
        if (!selector) return;
        var input = document.getElementById('repair_template_' + selector.value);
        if (!input) return;
        var start = input.selectionStart, end = input.selectionEnd;
        input.setRangeText('{' + this.getAttribute('data-variable') + '}', start, end, 'end');
        input.focus();
    });

    // --- Ticket: Beleg zuordnen -----------------------------------------
    // Das Panel liegt im Ticket-Formular: Enter im Kundennummer-Feld darf das
    // Ticket nicht speichern, sondern laedt die Seite mit repair_konto neu.
    function repairApplyKonto(input) {
        var url = new URL(window.location.href);
        var value = input.value.trim();
        if (value === '') { url.searchParams.delete('repair_konto'); } else { url.searchParams.set('repair_konto', value); }
        url.searchParams.delete('msg');
        url.hash = 'repair-details-panel';
        window.location.href = url.toString();
    }
    $(document).on('keydown', '#repair_konto', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); repairApplyKonto(this); }
    });
    $(document).on('click', '.repair-konto-apply[data-target]', function() {
        var input = document.getElementById(this.getAttribute('data-target'));
        if (input) { repairApplyKonto(input); }
    });
    $(document).on('change', '.repair-link-typfilter', function() {
        var typ = this.value;
        $(this).closest('fieldset').find('.repair-link-candidates tbody tr').each(function() {
            this.hidden = typ !== '' && this.getAttribute('data-repair-typ') !== typ;
        });
    });

    var checklist = document.getElementById('repair-checklist');
    if (checklist) repairChecklistEditor(checklist);
});

async function repairChecklistEditor(root) {
    const pending = new Set();
    const rows = new Map();
    const uploads = [];
    let uploading = false, reading = false, initialized = false, revision = -1;
    let panel, info, dialog;
    const errors = {
        403: 'Zugriff abgelaufen oder deaktiviert. Seite neu laden.',
        404: 'Keine Zuordnung in WordPress.',
        409: 'Andernorts geaendert. Serverstand wird geladen.',
        413: 'Foto zu gross.',
        422: 'Vorgang oder Eingabe nicht unterstuetzt.'
    };
    async function request(fields = {}, blob = null) {
        const headers = {'X-Repair-Checklist': '1'};
        const payload = {ticket: Number(root.dataset.ticket), csrf: root.dataset.csrf, ...fields};
        let body;
        if (blob) {
            body = new FormData();
            for (const [key, value] of Object.entries(payload)) body.append(key, value);
            body.append('photo', blob, 'checklist.jpg');
        } else {
            headers['Content-Type'] = 'application/json';
            body = JSON.stringify(payload);
        }
        const response = await fetch('index.php?module=repairintegration&action=list', {
            method: 'POST', credentials: 'same-origin', redirect: 'error', headers, body
        });
        if (!response.ok) throw response.status;
        const data = await response.json();
        if (!data.success) throw 502;
        return data;
    }
    function add(parent, type, text) {
        const element = document.createElement(type);
        element.textContent = text || '';
        parent.appendChild(element);
        return element;
    }
    function button(parent, text, handler) {
        const control = add(parent, 'button', text);
        control.type = 'button';
        control.onclick = handler;
        return control;
    }
    // getRandomValues funktioniert auch auf internen HTTP-Installationen.
    function uuid() {
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        return Array.from(bytes, (b, i) => ([4, 6, 8, 10].includes(i) ? '-' : '') + b.toString(16).padStart(2, '0')).join('');
    }
    async function jpeg(file) {
        const source = await createImageBitmap(file);
        const canvas = document.createElement('canvas');
        try {
            const scale = Math.min(1, 2000 / Math.max(source.width, source.height));
            canvas.width = Math.max(1, Math.round(source.width * scale));
            canvas.height = Math.max(1, Math.round(source.height * scale));
            canvas.getContext('2d').drawImage(source, 0, 0, canvas.width, canvas.height);
        } finally { source.close(); }
        for (const quality of [0.87, 0.72, 0.55]) {
            const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
            if (blob && blob.size <= 3145728 && blob.type === 'image/jpeg') return blob;
        }
        throw 413;
    }
    function showPhoto(photo) {
        const row = rows.get(photo.key);
        if (!row?.photos || row.photos.querySelector('[data-photo="' + photo.id + '"]')) return;
        const control = button(row.photos, 'Foto ' + (row.photos.childElementCount + 1), async () => {
            control.disabled = true;
            try {
                const data = await request({photo_id: photo.id});
                const image = add(dialog, 'img');
                image.alt = row.label;
                image.src = 'data:image/jpeg;base64,' + data.jpeg_base64;
                dialog.onclose = () => image.remove();
                dialog.showModal();
            } catch (_) {
                info.textContent = ' Foto konnte nicht geladen werden.';
            } finally { control.disabled = false; }
        });
        control.dataset.photo = photo.id;
        if (row.finish) row.finish.disabled = uploads.some(job => job.row === row);
    }
    async function runUploads() {
        if (uploading) return;
        uploading = true;
        while (uploads.length) {
            const job = uploads[0], row = job.row;
            row.message.textContent = 'Foto wird gespeichert ...';
            try {
                job.blob ??= await jpeg(job.file);
                const data = await request({key: row.key, client_request_id: job.uuid}, job.blob);
                if (!data.photo?.id || data.photo.key !== row.key) throw 502;
                uploads.shift();
                pending.delete(job);
                showPhoto(data.photo);
                row.message.textContent = 'Foto gespeichert';
                if (row.key === 'eingang_seriennummer' && row.version === job.version) row.complete();
            } catch (code) {
                row.message.textContent = 'Foto nicht gespeichert. ' + (code === 409 ? 'Upload-ID bereits vergeben.' : errors[code] || 'Bild und Verbindung pruefen.');
                button(row.message, 'Upload wiederholen', runUploads);
                button(row.message, 'Datei ueberspringen', () => {
                    if (uploads[0] !== job) return;
                    uploads.shift();
                    pending.delete(job);
                    row.message.textContent = 'Datei uebersprungen.';
                    if (row.finish) row.finish.disabled = !row.photos.childElementCount || uploads.some(other => other.row === row);
                    runUploads();
                });
                break;
            }
        }
        uploading = false;
    }
    function photoTools(row) {
        const bar = add(row.line, 'div');
        bar.className = 'repair-check-photos';
        for (const camera of [true, false]) {
            const input = add(bar, 'input');
            input.type = 'file';
            input.hidden = true;
            input.accept = 'image/*';
            if (camera) input.setAttribute('capture', 'environment');
            else input.multiple = true;
            button(bar, camera ? 'Kamera' : 'Dateien', () => input.click());
            input.onchange = () => {
                const start = uploads.length === 0;
                for (const file of input.files) {
                    const job = {row, file, uuid: uuid(), version: row.version};
                    uploads.push(job);
                    pending.add(job);
                }
                input.value = '';
                if (row.finish && uploads.some(job => job.row === row)) row.finish.disabled = true;
                if (start) runUploads();
            };
        }
        if (row.key === 'eingang_fotos') {
            row.finish = button(bar, 'Fertig', row.complete);
            row.finish.disabled = true;
        }
        row.photos = add(bar, 'span');
        row.message = add(bar, 'span');
        row.message.setAttribute('aria-live', 'polite');
    }
    function row(parent, item, progress) {
        const line = add(parent, 'div');
        line.className = 'repair-check-row';
        add(line, 'span', item.label);
        const state = add(line, 'select');
        state.setAttribute('aria-label', item.label + ' - Status');
        for (const [value, label] of Object.entries({'': 'Offen', ok: 'OK', issue: 'Mangel', na: 'Entfaellt'})) {
            add(state, 'option', label).value = value;
        }
        state.value = item.state || '';
        const note = add(line, 'textarea');
        note.setAttribute('aria-label', item.label + ' - interne Notiz');
        note.placeholder = 'Interne Notiz';
        note.maxLength = 500;
        note.rows = 1;
        note.value = item.note;
        const status = add(line, 'span');
        status.setAttribute('role', 'status');
        let timer, saving = false, dirty = false, blocked = false, conflict = false;
        const rowData = {key: item.key, label: item.label, line, version: 0,
            reconnect() {
                if (pending.has(line) && !saving && !blocked && !conflict) schedule(0);
            },
            complete() {
                if (blocked || conflict) return;
                state.value = 'ok';
                schedule(0);
            },
            sync(remote) {
                if (saving) return;
                if (conflict) {
                    status.textContent = 'Andernorts geaendert. Serverstand: ' +
                        Array.from(state.options).find(option => option.value === (remote.state || '')).textContent +
                        ' / ' + (remote.note || 'ohne Notiz');
                    button(status, 'Serverstand verwenden', () => {
                        conflict = false;
                        pending.delete(line);
                        status.textContent = '';
                        line.classList.remove('repair-check-error');
                        apply(remote);
                    });
                    button(status, 'Eigenen Stand verwenden', () => {
                        conflict = false;
                        item = remote;
                        schedule(0);
                    });
                } else if (!pending.has(line) && remote.stamp !== item.stamp) {
                    apply(remote);
                    status.textContent = 'Aktualisiert';
                }
            }
        };
        rows.set(item.key, rowData);
        function apply(remote) {
            item = remote;
            rowData.version++;
            if (note.value !== remote.note) note.value = remote.note;
            state.value = remote.state || '';
            progress();
        }
        async function save() {
            if (!dirty || saving || blocked) return;
            saving = true;
            dirty = false;
            status.textContent = 'Speichert ...';
            try {
                const {checklist: list} = await request({item: {key: item.key, state: state.value || null, note: note.value, if_match: item.stamp}});
                revision = Math.max(revision, list.revision);
                list.private_photos?.forEach(showPhoto);
                // Andere Zeilen behalten ihren Versionsstand, auch bei parallelen Eingaben.
                const saved = list.sections.flatMap(section => section.items).find(point => point.key === item.key);
                if (!saved || !saved.stamp) throw 502;
                item = saved;
                if (!dirty) {
                    if (note.value !== saved.note) note.value = saved.note;
                    state.value = saved.state || '';
                    progress();
                    pending.delete(line);
                    status.textContent = 'Gespeichert';
                    line.classList.remove('repair-check-error');
                }
            } catch (code) {
                line.classList.add('repair-check-error');
                conflict = code === 409;
                blocked = code === 403 || code === 404;
                status.textContent = 'Nicht gespeichert. ' + (errors[code] || 'Verbindung pruefen.');
                if (!blocked && !conflict) {
                    const retry = add(status, 'button', 'Erneut versuchen');
                    retry.type = 'button';
                    retry.onclick = () => schedule(0);
                }
                dirty = false;
            } finally {
                saving = false;
                if (conflict) refresh();
                if (dirty) save();
            }
        }
        function schedule(delay) {
            progress();
            rowData.version++;
            if (blocked || conflict) return;
            pending.add(line);
            dirty = true;
            status.textContent = 'Ausstehend';
            clearTimeout(timer);
            timer = setTimeout(save, delay);
        }
        state.onchange = () => schedule(0);
        note.oninput = () => {
            if (item.key === 'eingang_zubehoer' && note.value.trim() && !state.value) state.value = 'ok';
            schedule(600);
        };
        note.onblur = save;
    }
    function initialize(list) {
        panel = document.createElement('fieldset');
        add(panel, 'legend', 'Werkstatt-Checkliste (intern)');
        add(panel, 'small', 'Status und Notizen werden automatisch gespeichert.');
        info = add(panel, 'small');
        info.setAttribute('aria-live', 'polite');
        dialog = add(panel, 'dialog');
        button(dialog, 'Schliessen', () => dialog.close());
        // Beim Wechsel vom lokalen Spiegel zum Editor bereits geoeffnete Bereiche erhalten.
        const opened = new Set(Array.from(root.querySelectorAll('details[data-section][open]'), el => el.dataset.section));
        for (const section of list.sections) {
            const details = add(panel, 'details');
            details.className = 'repair-check-section';
            details.dataset.section = section.key;
            details.open = opened.has(section.key);
            const summary = add(details, 'summary', section.label);
            const count = add(summary, 'small');
            count.setAttribute('aria-live', 'polite');
            function progress() {
                const done = Array.from(details.querySelectorAll('select')).filter(el => el.value !== '').length;
                const text = done + ' von ' + section.items.length + ' erledigt';
                if (count.textContent !== text) count.textContent = text;
            }
            section.items.forEach(item => row(details, item, progress));
            progress();
        }
        if (Array.isArray(list.private_photos)) {
            for (const key of ['eingang_fotos', 'eingang_seriennummer']) {
                if (rows.has(key)) photoTools(rows.get(key));
            }
        }
        root.replaceChildren(panel);
        initialized = true;
        window.addEventListener('beforeunload', event => {
            if (pending.size) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
    }
    async function refresh() {
        if (reading || document.hidden || !root.isConnected) return;
        reading = true;
        try {
            const {checklist: list} = await request();
            if (!list?.sections?.length) throw 502;
            if (!initialized) initialize(list);
            if (list.revision >= revision) {
                revision = list.revision;
                for (const item of list.sections.flatMap(section => section.items)) rows.get(item.key)?.sync(item);
            }
            list.private_photos?.forEach(showPhoto);
            info.textContent = '';
        } catch (code) {
            const message = errors[code] || 'Aktueller Stand nicht abrufbar.';
            if (initialized) info.textContent = ' ' + message;
            else root.querySelector('[role=status]').textContent = 'Interne Werkstatt-Checkliste schreibgeschuetzt. ' + message;
        } finally { reading = false; }
    }
    function reconnect() {
        refresh();
        rows.forEach(row => row.reconnect());
        if (uploads.length) runUploads();
    }
    const timer = setInterval(() => {
        if (root.isConnected && root.getClientRects().length) refresh();
        if (!root.isConnected) {
            clearInterval(timer);
            window.removeEventListener('focus', refresh);
            window.removeEventListener('online', reconnect);
            document.removeEventListener('visibilitychange', refresh);
        }
    }, 5000);
    window.addEventListener('focus', refresh);
    window.addEventListener('online', reconnect);
    document.addEventListener('visibilitychange', refresh);
    await refresh();
}
