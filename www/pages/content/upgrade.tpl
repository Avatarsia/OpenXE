<link rel="stylesheet" type="text/css" href="./css/upgrade.css?v=2">

<div id="tabs">
    <ul>
        <li><a href="#tabs-1">{|Upgrader|}</a></li>
    </ul>
    <div id="tabs-1">
        [MESSAGE]
        <form id="upgrade-form" action="" method="post">
            <input type="hidden" name="csrf_token" value="[CSRF_TOKEN]">

            <div class="cockpit-main">
                <section class="card cockpit-card cockpit-[STATUS_LEVEL]" aria-labelledby="status-title">
                    <div class="cockpit-top">
                        <div class="cockpit-status" role="status">
                            <h2 id="status-title">[STATUS_HEADLINE]</h2>
                            <span class="pill [STEP_FILES_PILL_CLASS]"><span>{|Code|}</span> [STEP_FILES_PILL_TEXT]</span>
                            <span class="pill [STEP_DB_PILL_CLASS]"><span>{|Datenbank|}</span> [STEP_DB_PILL_TEXT]</span>
                        </div>
                        <button type="button" id="refresh-btn" title="{|Anzeige neu laden|}" aria-label="{|Anzeige neu laden|}">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 5v6h-6M20 11a8 8 0 1 0-2 6.4"/></svg>
                        </button>
                    </div>
                    <p class="cockpit-sub">[STATUS_MESSAGE]</p>
                    <div class="cockpit-actions">
                        <button name="submit" value="[UPGRADE_BUTTON_ACTION]" class="step-btn btn-upgrade-primary">[UPGRADE_BUTTON_LABEL]</button>
                        <button name="submit" value="[UPGRADE_DB_BUTTON_ACTION]" class="step-btn">[UPGRADE_DB_BUTTON_LABEL]</button>
                        <label class="force-wrap [FORCE_HIGHLIGHT_CLASS]" [UPGRADE_FORCE_VISIBLE]>[FORCE_CHECKBOX] {|Erzwingen (-f)|}</label>
                        <label title="{|Ausführliche Ausgabe im Protokoll aktivieren|}">
                            <input type="checkbox" name="details_anzeigen" value="1" [DETAILS_ANZEIGEN]> {|Ausführliches Protokoll|}
                        </label>
                    </div>
                </section>

                <section class="card diagnostics-card" [DIAGNOSTICS_VISIBLE] aria-label="{|Diagnose|}">
                    [DIAGNOSTICS_HTML]
                </section>

                <section class="card log-card" aria-labelledby="log-title">
                    <div class="log-head-row">
                        <div class="log-head-left">
                            <h3 id="log-title">{|Protokoll|}</h3>
                            <span class="log-meta" [LOG_VISIBLE]>[LAST_ACTION] <span>[LAST_RUN]</span></span>
                        </div>
                        <div class="log-head-actions" [LOG_VISIBLE]>
                            <button type="button" id="log-copy-btn" title="{|Vollständiges Protokoll kopieren|}">{|Kopieren|}</button>
                            <button type="button" id="log-expand-btn" aria-controls="log-box" aria-expanded="false">{|Erweitern|}</button>
                            <a href="?module=upgrade&action=list&ajax=download_log" class="log-download" download>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/></svg>
                                {|Download|}
                            </a>
                        </div>
                    </div>
                    <div class="log-toolbar" [LOG_VISIBLE]>
                        <div class="log-filters" role="group" aria-label="{|Protokollfilter|}">
                            <button type="button" class="log-filter-btn is-active" data-log-filter="all" aria-pressed="true">{|Alle|}</button>
                            <button type="button" class="log-filter-btn" data-log-filter="errors" aria-pressed="false">{|Fehler &amp; Warnungen|}</button>
                            <button type="button" class="log-filter-btn" data-log-filter="diffs" aria-pressed="false">{|DB-Vergleich|}</button>
                        </div>
                        <input type="text" id="log-search" placeholder="{|Protokoll durchsuchen|}" aria-label="{|Protokoll durchsuchen|}">
                    </div>
                    <div class="log-box" id="log-box" tabindex="0" aria-labelledby="log-title" [LOG_VISIBLE]>[OUTPUT_FROM_CLI]</div>
                    <p class="side-note" [LOG_EMPTY]>{|Noch kein Protokoll vorhanden.|}</p>
                </section>
            </div>

            <aside class="cockpit-side">
                <section class="card source-card" aria-labelledby="source-title">
                    <h3 id="source-title">{|Upgrade-Quelle|}</h3>
                    <dl class="kv-grid">
                        <dt>{|Version|}</dt><dd>OpenXE [APP_VERSION]</dd>
                        <dt>{|Repository|}</dt><dd title="[REMOTE_HOST]">[REMOTE_HOST_SHORT]</dd>
                        <dt [SOURCE_NAME_VISIBLE]>{|Quelle|}</dt><dd [SOURCE_NAME_VISIBLE]>[CURRENTBRANCH]</dd>
                        <dt>{|Zweig|}</dt><dd><code>[REMOTE_BRANCH]</code></dd>
                        <dt [LOCAL_BRANCH_VISIBLE]>{|Lokaler Zweig|}</dt><dd [LOCAL_BRANCH_VISIBLE] class="branch-warning"><code>[LOCAL_BRANCH]</code></dd>
                        <dt>{|Lokaler Commit|}</dt><dd><code>[LOCAL_HASH_SHORT]</code> [LOCAL_COMMIT]</dd>
                        <dt [REMOTE_HASH_VISIBLE]>{|Remote-Commit|}</dt><dd [REMOTE_HASH_VISIBLE]><code>[REMOTE_HASH_SHORT]</code></dd>
                    </dl>
                    <div class="branch-switch-wrap" [BRANCH_SWITCH_VISIBLE]>
                        <p class="branch-warning">{|Vor dem Zweigwechsel ein Backup erstellen.|}</p>
                        <div class="branch-list">[BRANCHES]</div>
                    </div>
                </section>

                <section class="card rollback-card" [ROLLBACK_VISIBLE] aria-labelledby="rollback-title">
                    <h3 id="rollback-title">{|Rollback|}</h3>
                    <p class="side-note">{|Setzt nur den Code zurück. Die Datenbank bleibt unverändert.|}</p>
                    <div class="tag-select-wrap">
                        [ROLLBACK_TAGS_SELECT]
                        <p id="rollback-subject"></p>
                    </div>
                    <button name="submit" value="rollback_to_tag" class="btn-rollback">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 4-5 5 5 5M3 9h11a6 6 0 0 1 0 12h-2"/></svg>
                        <span>{|Rollback durchführen|}</span>
                    </button>
                </section>

                <details class="help-card">
                    <summary>{|Hilfe &amp; CLI-Befehle|}</summary>
                    <div class="help-body">
                        <p>{|Im Ordner|} <code>upgrade</code> {|ausführen|}</p>
                        <p>{|Dateien und Datenbank aktualisieren|}<br><code>./upgrade.sh -do</code></p>
                        <p>{|Nur die Datenbank aktualisieren|}<br><code>./upgrade.sh -db -do</code></p>
                    </div>
                </details>
            </aside>
        </form>
    </div>
</div>
