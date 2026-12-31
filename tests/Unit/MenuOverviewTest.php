<?php
// Standalone: php tests/Unit/MenuOverviewTest.php
require_once __DIR__.'/../../phpwf/plugins/class.page.php';
require_once __DIR__.'/../../phpwf/plugins/class.templateparser.php';
require_once __DIR__.'/../../phpwf/plugins/class.acl.php';
require_once __DIR__.'/../../www/pages/hauptmenu.php';
require_once __DIR__.'/../../www/pages/einstellungen.php';
require_once __DIR__.'/../../www/pages/appstore.php';

final class MenuFixture extends stdClass
{
    public $calls = 0;
    public $redirect;
    public $extra = [];

    public function __construct(string $section, array $items)
    {
        $this->erp = $this->Secure = $this->User = $this->Location = $this;
        $this->Page = new Page($this);
        $this->Tpl = new TemplateParser($this);
        $this->Tpl->uebersetzungmodulvorhanden = false;
        $this->Tpl->Set('THEME', 'new');
        $www = __DIR__.'/../../www/';
        foreach (['firstnav.tpl', 'secnav.tpl', 'addfav.tpl', 'tabview.tpl', 'einstellungen.tpl'] as $name) {
            $path = in_array($name, ['tabview.tpl', 'einstellungen.tpl']) ? 'pages/content/' : 'themes/new/templates/';
            $this->Tpl->TEMPLATELIST[$name] = new ThemeTemplate($www.$path, $name);
        }
        $this->query = ['module' => 'hauptmenu', 'action' => 'bereich', 'top' => base64_encode($section)];
        $this->menu = [3 => ['first' => ['Versand & Lager', 'lager', 'main'], 'sec' => $items]];
    }

    public function Navigation() { ++$this->calls; return $this->menu; }
    public function NavigationHooks(&$menu)
    {
        foreach ($this->extra as $item) {
            $menu[3]['sec'][] = $item;
        }
    }
    public function GetGET($name) { return $this->query[$name] ?? ''; }
    public function GetID() { return 12; }
    public function execute($url) { $this->redirect = $url; }
    public function ModulVorhanden($module) { return $module !== 'emailbackup'; }
    public function Headlines($title) { $this->Tpl->Set('KURZUEBERSCHRIFT', $title); }
    public function ParseMenu() {}
    public function ActionHandlerInit($caller) { $this->caller = $caller; }
    public function ActionHandler($action, $method) { $this->handlers[$action] = $method; }
    public function ActionHandlerListen() { $this->caller->{$this->handlers[$this->query['action']]}(); }
}

$checks = 0;
function checkMenu($condition, string $name): void
{
    global $checks;
    if (!$condition) {
        throw new RuntimeException($name);
    }
    ++$checks;
}

$section = 'Versand & Lager';
$item = ['Reservierungen', 'lager', 'reservierungen&filter=heute'];
$target = 'index.php?module=lager&action=reservierungen&filter=heute&top='.base64_encode($section);
$app = new MenuFixture($section, [$item, $item]);
checkMenu((new Acl($app))->Check('user', 'hauptmenu', 'bereich'), 'Authenticated user can open overview');
$nav = $app->Page->getSidebarNavigation();
checkMenu($nav[0]['link'] === $target, 'One unique target goes directly to the action with all parameters');
new Hauptmenu($app);
checkMenu($app->redirect === $target, 'Saved link redirects after loss of permissions');
checkMenu($app->calls === 1, 'Sidebar and page share the same visible entries');
$app->Page->CreateNavigation($app->menu);
checkMenu(!str_contains($app->Tpl->Get('NAV'), 'mainmenu-expand'), 'Single target has no expand button');

$app = new MenuFixture($section, [$item]);
$app->extra = [['A & B', 'custommodule', '']];
$nav = $app->Page->getSidebarNavigation();
parse_str(parse_url($nav[0]['link'], PHP_URL_QUERY), $query);
checkMenu($query === $app->query && $nav[0]['active'], 'Hook creates an active section from a single target');
checkMenu(!array_filter(array_column($nav[0]['sec'], 'active')), 'No selected child on overview');
new Hauptmenu($app);
$html = $app->Tpl->Get('PAGE');
checkMenu(substr_count($html, '<a href="index.php') === 2, 'Exactly two visible entries');
checkMenu(str_contains($html, 'href="'.htmlspecialchars($target).'"'), 'Overview preserves sidebar URL');
checkMenu(str_contains($html, 'href="index.php?module=custommodule&amp;top='), 'Module without action');
checkMenu(str_contains($html, '#lager--reservierungen"') && str_contains($html, '#fallback"'), 'Action and fallback icons');
checkMenu(str_contains($html, 'A &amp; B') && trim($app->Tpl->Get('KURZUEBERSCHRIFT')) === 'Versand &amp; Lager', 'Escaped labels');
$app->Page->CreateNavigation($app->menu);
$mobile = $app->Tpl->Get('NAV');
checkMenu(str_contains($mobile, 'href="'.htmlspecialchars($nav[0]['link']).'"'), 'Mobile title opens overview');
checkMenu(substr_count($mobile, 'mainmenu-expand') === 1 && str_contains($mobile, 'class="submenu"'), 'Separate submenu control');
$store = new class($app, true) extends Appstore {
    public function getAppsList($withDeactivated = false): ?array { return []; }
};
$store->addFav();
checkMenu(trim($app->Tpl->Get('FAVMODULENAME')) === 'Versand &amp; Lager', 'Favorite uses the section label');
checkMenu(trim($app->Tpl->Get('FAVMENUTOP')) === '&amp;top='.rawurlencode($query['top']), 'Favorite retains section');

$app = new MenuFixture('', []);
$app->menu = [['first' => ['Reports', 'report', 'dashboard']]];
checkMenu($app->Page->getSidebarNavigation()[0]['link'] === 'index.php?module=report&action=dashboard', 'Standalone hook remains a direct link');

$app = new MenuFixture('Unknown', [$item]);
new Hauptmenu($app);
checkMenu(http_response_code() === 404 && !$app->redirect && !str_contains($app->Tpl->Get('PAGE'), 'lager'), 'Unknown section reveals no links');

$app = new MenuFixture('', []);
(new Einstellungen($app, true))->EinstellungenList();
$html = $app->Tpl->Get('PAGE');
preg_match_all('~menu-icons\.svg#([^"]+)~', $html, $matches);
checkMenu(count($matches[1]) === 35 && count(array_unique($matches[1])) === 35, 'All settings have distinct symbols');
checkMenu(!str_contains($html, 'module=emailbackup') && str_contains($html, '#emailbackup"'), 'Disabled setting has no link');
$svg = new DOMDocument();
$svg->load(__DIR__.'/../../www/themes/new/images/menu-icons.svg', LIBXML_NONET);
$ids = [];
foreach ($svg->getElementsByTagName('symbol') as $symbol) {
    $ids[] = $symbol->getAttribute('id');
}
checkMenu(count($ids) === count(array_unique($ids)), 'Sprite IDs are unique');
checkMenu(!array_diff(array_merge($matches[1], ['fallback', 'lager--reservierungen']), $ids), 'All referenced symbols exist');
echo "Menu overview: $checks passed\n";
