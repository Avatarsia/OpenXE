<?php

/*
 * *** COPYRIGHT & LICENSE NOTICE *** DO NOT REMOVE ****
 * 
 * Xentral (c) Xentral ERP Sorftware GmbH, Fuggerstrasse 11, D-86150 Augsburg, * Germany 2019
 *
 * This file is licensed under the Embedded Projects General Public License *Version 3.1. 
 *
 * You should have received a copy of this license from your vendor and/or *along with this file; If not, please visit www.wawision.de/Lizenzhinweis 
 * to obtain the text of the corresponding license version.  
 *
 * *** END OF COPYRIGHT & LICENSE NOTICE *** DO NOT REMOVE ****
 */
?>
<?php

class Hauptmenu {

    var $app;

    function __construct(&$app) {
        //parent::GenHauptmenu($app);
        $this->app = &$app;

        $this->app->ActionHandlerInit($this);

        $this->app->ActionHandler("list", "HauptmenuList");

        $this->app->ActionHandler("bereich", "HauptmenuBereich");
        $this->app->Tpl->Set('UEBERSCHRIFT', "Hauptmen&uuml;");
        $this->app->ActionHandlerListen($app);
    }

    public function HauptmenuBereich(): void
    {
        foreach ($this->app->Page->getSidebarNavigation() as $section) {
            if (!$section['active'] || empty($section['sec'])) {
                continue;
            }

            // A bookmarked section may have lost entries since the last visit.
            if (count($section['sec']) === 1) {
                $this->app->Location->execute($section['sec'][0]['link']);
                return;
            }

            $title = htmlspecialchars($section['title'], ENT_QUOTES, 'UTF-8', false);
            $this->app->erp->Headlines($title);
            $this->app->Tpl->Set('UEBERSCHRIFT', $title);
            $this->app->Tpl->Set('FAVMENUTOP', '&amp;top='.rawurlencode(base64_encode($section['original_title'])));
            $icons = $this->getMenuIcons();
            $html = '<nav class="menu-overview" aria-label="'.$title.'">';
            foreach ($section['sec'] as $item) {
                $module = strtolower($item['module']);
                $action = strtolower(explode('&', $item['action'] ?? '', 2)[0]);
                $icon = $icons[$module.'--'.$action] ?? $icons[$module] ?? 'fallback';
                $html .= '<a href="'.htmlspecialchars($item['link'], ENT_QUOTES, 'UTF-8').'">'
                    .'<svg aria-hidden="true"><use href="./themes/new/images/menu-icons.svg#'.$icon.'"></use></svg>'
                    .'<span>'.htmlspecialchars($item['title'], ENT_QUOTES, 'UTF-8', false).'</span></a>';
            }
            $this->app->Tpl->Set('TAB1', $html.'</nav>');
            $this->app->Tpl->Parse('PAGE', 'tabview.tpl');
            return;
        }

        http_response_code(404);
        $this->app->Tpl->Add('PAGE', '<div class="info">{|Dieser Men&uuml;bereich ist nicht verf&uuml;gbar.|}</div>');
    }

    private function getMenuIcons(): array
    {
        $sprite = new DOMDocument();
        $sprite->load(__DIR__.'/../themes/new/images/menu-icons.svg', LIBXML_NONET);
        $icons = [];
        foreach ($sprite->getElementsByTagName('symbol') as $symbol) {
            $id = $symbol->getAttribute('id');
            $icons[$id] = $id;
        }
        return $icons;
    }

    function HauptmenuList() {

//this->WFconf[menu][mitarbeiter]
        $menu = $this->app->Conf->WFconf['menu'][$this->app->User->GetType()];
        $this->app->Tpl->Add('PAGE', "<table border=\"0\" width=\"100%\" style=\"background-color: #ffffff;\"><tr valign=\"top\">");

        $spalten_anzahl = 5;

        $i = 0;

        if (!is_null($menu)) {

            if ((!empty($menu)?count($menu):0) > 0) {
                foreach ($menu as $key => $value) {
                    $i++;
                    if ($value[first][2] != "")
//          $this->app->Tpl->Set(FIRSTNAV,' href="index.php?module='.$value[first][1].'&action='.$value[first][2].'"
                        $this->app->Tpl->Set('FIRSTNAV', '

          >' . $value['first'][0] . '</a>');
                    else
                        $this->app->Tpl->Set('FIRSTNAV', ' href="index.php?module=' . $value['first'][1] . '"
          >' . $value['first'][0] . '</a>');

                    $this->app->Tpl->Add('PAGE', "<td>");
                    $this->app->Tpl->Parse('PAGE', 'firstnav.tpl');
                    $spalten++;
                    if (count($value['sec']) > 0) {
                        $this->app->Tpl->Add('PAGE', '<ul>');
                        foreach ($value['sec'] as $secnav) {
                            if ($secnav[2] != "")
                                $this->app->Tpl->Set('SECNAV', ' href="index.php?module=' . $secnav[1] . '&action=' . $secnav[2] . '"
              >' . $secnav[0] . '</a>');
                            else
                                $this->app->Tpl->Set('SECNAV', ' href="index.php?module=' . $secnav[1] . '">' . $secnav[0] . '</a>');

                            $this->app->Tpl->Parse('PAGE', 'secnav.tpl');
                        }
                        $this->app->Tpl->Add('PAGE', "</td>");
                        if ($spalten % $spalten_anzahl == 0) {
                            $this->app->Tpl->Add('PAGE', "</tr><tr valign=\"top\">");
                        }
                    }
                }
            }
        }
        $restliche_td = $spalten % $spalten_anzahl;

        for ($i = 0; $i < $restliche_td; $i++)
            $this->app->Tpl->Add('PAGE', "<td></td>");
        $this->app->Tpl->Add('PAGE', "</tr></table>");
    }

}

?>
