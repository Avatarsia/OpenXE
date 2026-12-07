<style type="text/css">
table.verzugskosten-basiszins-table th,
table.verzugskosten-basiszins-table td {
    padding: 6px 12px;
}
table.verzugskosten-basiszins-table th.verzugskosten-num,
table.verzugskosten-basiszins-table td.verzugskosten-num {
    text-align: right;
    padding-right: 20px;
    white-space: nowrap;
}
</style>
<div id="tabs">
    <ul>
        <li><a href="#tabs-1"></a></li>
    </ul>
    <div id="tabs-1">
        [MESSAGE]
        <div class="info">
            {|Basiszinss&auml;tze nach &sect; 247 BGB (Zeitreihe Deutsche Bundesbank BBK01.SU0115). Aus Nachweisgr&uuml;nden k&ouml;nnen bestehende Eintr&auml;ge nicht ge&auml;ndert oder gel&ouml;scht werden.|}
        </div>
        <div class="row">
            <div class="row-height">
                <div class="col-xs-12 col-md-6 col-md-height">
                    <div class="inside inside-full-height">
                        <fieldset>
                            <legend>{|Bundesbank-Abruf|}</legend>
                            <p>{|Ruft die aktuellen Basiszinss&auml;tze direkt bei der Deutschen Bundesbank ab und erg&auml;nzt fehlende Stichtage.|}</p>
                            <form method="post" action="index.php?module=verzugskosten&amp;action=basiszins">
                                <input type="hidden" name="csrf_token" value="[CSRF_TOKEN]">
                                <input type="submit" class="btnBlue" name="bundesbank_abrufen" value="{|Bei Bundesbank abrufen|}">
                            </form>
                        </fieldset>
                    </div>
                </div>
                <div class="col-xs-12 col-md-6 col-md-height">
                    <div class="inside inside-full-height">
                        <fieldset>
                            <legend>{|Manueller Eintrag|}</legend>
                            <form method="post" action="index.php?module=verzugskosten&amp;action=basiszins">
                                <input type="hidden" name="csrf_token" value="[CSRF_TOKEN]">
                                <table width="100%" border="0" class="mkTableFormular">
                                    <tr>
                                        <td>
                                            <label for="gueltig_ab">{|G&uuml;ltig ab|}:</label>
                                        </td>
                                        <td>
                                            <input type="date" id="gueltig_ab" name="gueltig_ab" value="[GUELTIG_AB]" required>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td>
                                            <label for="satz">{|Satz in %|}:</label>
                                        </td>
                                        <td>
                                            <input type="text" id="satz" name="satz" value="[SATZ]" size="12" placeholder="z.B. 1,27" required>
                                            <i>{|z.B. 1,27 oder -0,88|}</i>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td></td>
                                        <td>
                                            <input type="submit" name="manuell_speichern" value="{|Eintragen|}">
                                        </td>
                                    </tr>
                                </table>
                            </form>
                        </fieldset>
                    </div>
                </div>
            </div>
        </div>
        <div class="row">
            <div class="row-height">
                <div class="col-xs-12 col-md-12 col-md-height">
                    <div class="inside inside-full-height">
                        <fieldset>
                            <legend>{|Basiszinss&auml;tze|} ([BASISZINS_COUNT])</legend>
                            <table class="mkTable verzugskosten-basiszins-table" width="100%" cellspacing="0" cellpadding="0">
                                <thead>
                                    <tr>
                                        <th>{|G&uuml;ltig ab|}</th>
                                        <th class="verzugskosten-num">{|Satz in %|}</th>
                                        <th>{|Quelle|}</th>
                                        <th>{|Abgerufen am|}</th>
                                        <th>{|Manuell|}</th>
                                        <th>{|Erfasst von|}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    [BASISZINS_ROWS]
                                </tbody>
                            </table>
                        </fieldset>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
