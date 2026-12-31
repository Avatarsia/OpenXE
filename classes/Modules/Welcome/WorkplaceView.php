<?php

namespace Xentral\Modules\Welcome;

use Xentral\Modules\Welcome\Service\WorkplaceDocuments;
use Xentral\Modules\Welcome\Service\WorkplaceSchedule;

final class WorkplaceView
{
    private const DOCUMENTS = [
        'rechnung' => 'Rechnungen', 'auftrag' => 'Aufträge', 'angebot' => 'Angebote',
    ];
    private const SYSTEM = [
        'upgrade' => 'Updates', 'prozessstarter' => 'Prozessstarter', 'einstellungen' => 'Einstellungen',
    ];

    private $app;

    public function __construct($app)
    {
        $this->app = $app;
    }

    public static function escape($text): string
    {
        // Keep data out of later template substitution and translation passes.
        return strtr(htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), [
            '[' => '&#91;', ']' => '&#93;', '{' => '&#123;', '}' => '&#125;',
        ]);
    }

    public static function isSafeLink(string $url): bool
    {
        if (trim($url) === '' || preg_match('/[\x00-\x1f\x7f]/', $url)) {
            return false;
        }
        $scheme = parse_url(trim($url), PHP_URL_SCHEME);
        return $scheme === null || in_array(strtolower((string)$scheme), ['http', 'https', 'mailto', 'tel'], true);
    }

    public function defaultFavorites(): array
    {
        $modules = self::DOCUMENTS + [
            'repairintegration' => 'Reparaturen', 'adresse' => 'Adressen', 'artikel' => 'Artikel',
            'mahnwesen' => 'Mahnwesen', 'versandpakete' => 'Versand',
        ];
        $favorites = $this->moduleLinks($modules);
        if (!$favorites) {
            $favorites[] = ['name' => 'Eigene Einstellungen', 'link' => 'index.php?module=welcome&action=settings', 'intern' => 1];
        }
        return $favorites;
    }

    private function moduleLinks(array $modules): array
    {
        $links = [];
        foreach ($modules as $module => $name) {
            if ($module === 'repairintegration' && !is_file(dirname(__DIR__, 3) . '/www/pages/repairintegration.php')) {
                continue;
            }
            if ($this->app->erp->RechteVorhanden($module, 'list')) {
                $links[] = ['name' => $name, 'link' => "index.php?module=$module&action=list", 'intern' => 1];
            }
        }
        return $links;
    }

    private function icon(string $name): string
    {
        return '<svg aria-hidden="true"><use href="./themes/new/arbeitsplatz/symbols.svg#'.$name.'"></use></svg>';
    }

    private function shortcuts(array $links): string
    {
        $html = '';
        $icons = self::DOCUMENTS + self::SYSTEM + array_flip([
            'repairintegration', 'adresse', 'artikel', 'mahnwesen', 'versandpakete', 'ticket', 'kalender',
        ]);
        foreach ($links as $link) {
            $url = (string)$link['link'];
            if (!self::isSafeLink($url) || trim((string)$link['name']) === '') {
                continue;
            }
            $module = preg_match('/[?&]module=([a-z0-9_]+)(?:&|$)/', $url, $matches) ? $matches[1] : '';
            $icon = isset($icons[$module]) ? $module : 'welcome';
            $target = empty($link['intern']) ? ' target="_blank" rel="noopener noreferrer"' : '';
            $name = self::escape($link['name']);
            $html .= '<a class="quick" data-open="'.$icon.'" href="'.self::escape($url).'"'.$target.' title="'.$name.'">'.
                $this->icon($icon).'<span>'.$name.'</span></a>';
        }
        return $html;
    }

    private function link(string $module, string $label): string
    {
        return '<a class="link" href="index.php?module='.$module.'&amp;action=list">'.
            self::escape($label).$this->icon('arrow').'</a>';
    }

    private function panel(string $key, string $title, string $link, string $rows, array $filters = []): string
    {
        $html = '<section class="panel" id="wp-'.$key.'" data-widget="'.$key.'">'.
            '<div class="head"><h2>'.$title.'</h2>'.$link.'</div>';
        if ($filters) {
            $html .= '<div class="tabline">';
            foreach ($filters as $value => $label) {
                $active = $value === 'all' ? 'true' : 'false';
                $html .= '<button type="button" data-filter="'.$value.'" aria-pressed="'.$active.'">'.$label.'</button>';
            }
            $html .= '</div>';
        }
        return $html.'<div class="scroll">'.$rows.'</div></section>';
    }

    private function documentRows(array $documents): string
    {
        $html = '';
        $canEdit = [];
        foreach ($documents as $doc) {
            $module = $doc['module'];
            $canEdit[$module] ??= $this->app->erp->RechteVorhanden($module, 'edit');
            $action = $canEdit[$module] ? 'edit&amp;id='.$doc['id'] : 'list';
            $currency = $doc['currency'] === 'EUR' ? '€' : self::escape($doc['currency']);
            $amount = number_format((float)$doc['amount'], 2, ',', '.').'&nbsp;'.$currency;
            $status = $doc['status'];
            $color = match ($status) {
                'Bezahlt', 'Freigegeben', 'Versendet', 'Abgeschlossen' => 'green',
                'Offen', 'Beauftragt' => 'blue',
                'Storniert', 'Teilstorno' => 'red',
                default => 'gray',
            };
            if (isset($doc['days'])) {
                $status = $doc['days'].($doc['days'] === 1 ? ' Tag' : ' Tage').' überfällig';
                $color = 'red';
            }
            $html .= '<a class="cell" data-group="'.$module.'" href="index.php?module='.$module.'&amp;action='.$action.'">'.
                '<span class="ibl" data-open="'.$module.'">'.$this->icon($module).'</span>'.
                '<span class="grow"><b>'.self::escape($doc['number']).'</b><small>'.self::escape($doc['name']).'</small></span>'.
                '<span class="tag '.$color.'">'.self::escape($status).'</span><span class="money">'.$amount.'</span>'.
                $this->icon('chev').'</a>';
        }
        return $html;
    }

    private function documents(array $groups): string
    {
        $items = [];
        $filters = ['all' => 'Zuletzt'];
        $links = '';
        foreach ($groups as $module => $rows) {
            $filters[$module] = self::DOCUMENTS[$module];
            $links .= $this->link($module, self::DOCUMENTS[$module]);
            foreach ($rows as $row) {
                $items[] = ['module' => $module] + $row;
            }
        }
        usort($items, static fn($a, $b) => $b['date'] <=> $a['date']);
        $this->app->Tpl->Set('WP_RECENT', $this->documentRows(array_slice($items, 0, 6)));
        $rows = $this->documentRows($items).'<p class="empty"'.($items ? ' hidden' : '').'>Keine Belege vorhanden.</p>';
        $menu = '<details><summary class="link">Alle Belege'.$this->icon('arrow').'</summary><div>'.$links.'</div></details>';
        return $this->panel('docs', 'Belege', $menu, $rows, $filters);
    }

    private function repairs(array $tickets): string
    {
        $canEdit = $this->app->erp->RechteVorhanden('ticket', 'edit');
        $rows = '';
        foreach ($tickets as $item) {
            $url = $canEdit ? 'ticket&amp;action=edit&amp;id='.$item['id'] : 'repairintegration&amp;action=list';
            $color = $item['group'] === 'waiting' ? 'amber' : 'blue';
            $rows .= '<a class="cell" data-group="'.$item['group'].'" href="index.php?module='.$url.'">'.
                '<span class="grow"><b>'.self::escape($item['title']).'</b><small>'.
                self::escape(implode(' · ', array_filter([$item['number'], $item['name']]))).'</small></span>'.
                '<span class="tag '.$color.'">'.self::escape($item['status']).'</span></a>';
        }
        $rows .= '<p class="empty"'.($tickets ? ' hidden' : '').'>Keine offenen Reparaturen.</p>';
        return $this->panel('tickets', 'Reparaturen', $this->link('repairintegration', 'Alle Tickets'), $rows, [
            'all' => 'Alle offenen', 'active' => 'In Arbeit', 'waiting' => 'Wartend',
        ]);
    }

    private function agenda(array $appointments): string
    {
        $rows = '';
        foreach ($appointments as $item) {
            $rows .= '<a class="cell" href="index.php?module=kalender&amp;action=list">'.
                '<span class="clock">'.self::escape($item['time']).'</span><span class="grow"><b>'.
                self::escape($item['title']).'</b><small>'.self::escape($item['day']).'</small></span></a>';
        }
        return $this->panel('agenda', 'Heute &amp; morgen', $this->link('kalender', 'Kalender'),
            $rows ?: '<p class="empty">Keine Termine für heute oder morgen.</p>');
    }

    public function prepare(array $links): void
    {
        $tpl = $this->app->Tpl;
        $tpl->Set('WP_USER', (int)$this->app->User->GetID());
        $tpl->Set('WP_FAVORITES', $this->shortcuts($links) ?: '<p class="empty">Noch keine Favoriten.</p>');
        $documents = new WorkplaceDocuments($this->app);
        $schedule = new WorkplaceSchedule($this->app);
        $widgets = '';
        if ($groups = $documents->documents()) {
            $widgets .= $this->documents($groups);
        }
        $tickets = $schedule->repairs();
        if ($tickets !== null) {
            $widgets .= $this->repairs($tickets);
        }
        $overdue = $documents->overdue();
        if ($overdue !== null) {
            $link = $this->app->erp->RechteVorhanden('mahnwesen', 'list') ? $this->link('mahnwesen', 'Mahnwesen') : '';
            $rows = array_map(static fn($row) => ['module' => 'rechnung'] + $row, $overdue);
            $widgets .= $this->panel('dues', 'Zahlungen prüfen', $link,
                $this->documentRows($rows) ?: '<p class="empty">Keine überfälligen Rechnungen.</p>');
        }
        $appointments = $schedule->appointments();
        if ($appointments !== null) {
            $widgets .= $this->agenda($appointments);
        }
        $system = $this->shortcuts($this->moduleLinks(self::SYSTEM));
        if ($system !== '') {
            $widgets .= $this->panel('system', 'System', '', '<nav class="rail">'.$system.'</nav>');
        }
        $tpl->Set('WP_WIDGETS', $widgets);
    }
}
