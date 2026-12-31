<link rel="stylesheet" href="./themes/new/arbeitsplatz/arbeitsplatz.css?v=1">
<script defer src="./themes/new/arbeitsplatz/arbeitsplatz.js?v=1"></script>
<script defer src="./themes/new/arbeitsplatz/grid.js?v=1"></script>
[MESSAGE]
<div id="oxe-workplace" data-user="[WP_USER]">
    <div class="commands">
        <nav id="wp-pages" aria-label="{|Startseite|}">
            <button type="button" aria-pressed="true" aria-controls="wp-home">{|Arbeitsplatz|}</button>
            <button type="button" aria-pressed="false" aria-controls="wp-starter">{|Schnellstart|}</button>
            <a href="index.php?module=welcome&amp;action=start&amp;view=classic">{|Klassisch|}</a>
        </nav>
        <button type="button" id="wp-edit" class="soft primary">
            <svg aria-hidden="true"><use href="./themes/new/arbeitsplatz/symbols.svg#tune"></use></svg>
            {|Layout anpassen|}
        </button>
    </div>
    <div id="wp-toolbar" hidden>
        <div class="controls">
            <button type="button" class="soft" id="wp-widgets">
                <svg aria-hidden="true"><use href="./themes/new/arbeitsplatz/symbols.svg#widgets-icon"></use></svg>
                {|Widgets|}
            </button>
            <button type="button" class="soft" id="wp-undo" title="{|Rückgängig|}" aria-label="{|Rückgängig|}">
                <svg aria-hidden="true"><use href="./themes/new/arbeitsplatz/symbols.svg#undo-icon"></use></svg>
                <span>{|Rückgängig|}</span>
            </button>
            <button type="button" class="soft" id="wp-reset" title="{|Standardlayout|}" aria-label="{|Standardlayout|}">
                <svg aria-hidden="true"><use href="./themes/new/arbeitsplatz/symbols.svg#restore"></use></svg>
                <span>{|Standardlayout|}</span>
            </button>
            <button type="button" class="soft" id="wp-cancel">{|Abbrechen|}</button>
            <button type="button" class="soft primary" id="wp-save">
                <svg aria-hidden="true"><use href="./themes/new/arbeitsplatz/symbols.svg#save-icon"></use></svg>
                {|Speichern|}
            </button>
        </div>
        <div id="wp-explain"><span id="wp-instruction"></span><span id="wp-dimensions" role="status"></span></div>
    </div>
    <div id="wp-home">
        <div id="wp-work">
            <div id="wp-target" hidden></div>
            <section class="panel" id="wp-favorites" data-widget="favorites">
                <div class="head">
                    <h2>{|Favoriten|}</h2>
                    <button class="link" type="button" onclick="editlinks()">{|Bearbeiten|}</button>
                </div>
                <nav aria-label="{|Favoriten|}" class="rail scroll">[WP_FAVORITES]</nav>
            </section>
            [WP_WIDGETS]
        </div>
        <div id="wp-empty" hidden>
            <p>{|Alle Widgets sind ausgeblendet.|}</p>
            <button type="button" class="soft" id="wp-addWidgets">{|Widgets auswählen|}</button>
        </div>
    </div>
    <div id="wp-starter" hidden>
        <nav aria-label="{|Schnellstart|}" id="wp-fast">[WP_FAVORITES]</nav>
        <section class="recent">
            <h2>{|Neueste Belege|}</h2>
            <div>[WP_RECENT]</div>
        </section>
    </div>
    <div role="status" id="wp-notice" hidden></div>
    <dialog id="wp-chooser" aria-labelledby="wp-choice-title">
        <form method="dialog">
            <h2 id="wp-choice-title">{|Widgets auswählen|}</h2>
            <div id="wp-options"></div>
            <div class="controls">
                <button class="soft" value="cancel">{|Abbrechen|}</button>
                <button class="soft primary" value="apply">{|Übernehmen|}</button>
            </div>
        </form>
    </dialog>
</div>
[LINKSPOPUP]
[AUFGABENPOPUP]
