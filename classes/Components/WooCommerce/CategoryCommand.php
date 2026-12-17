<?php
// SPDX-License-Identifier: AGPL-3.0-only

namespace Xentral\Components\WooCommerce;

use DomainException;
use JsonException;
use LengthException;
use OutOfBoundsException;
use Throwable;
use TypeError;

/**
 * Changes ERP and shop categories together, as requested by a person or an API client. Every command runs in one
 * transaction that is repeated once after a conflict with another session.
 *
 * DomainException, InvalidArgumentException and LengthException carry a message for the user, OutOfBoundsException
 * means that the addressed record does not exist. Nothing has been changed then.
 */
final class CategoryCommand
{
    public const BOTH = 'beide';
    public const ERP = 'erp';
    public const SHOP = 'shop';

    private const MODULE = 'shopimporter_woocommerce';
    private const CHANGED = 'geaendert';
    private const UNCHANGED = 'unveraendert';
    private const RELEASED = 'freigegeben';
    private const LINKED = 'verknuepft';
    private const SHOP_PAGE = '/shop/';
    private const ERP_NAME_LENGTH = 64;
    private const SHOP_NAME_LENGTH = 200;
    private const NOTE_BLOCKED = 'Kategorie ist fuer den Shop gesperrt';
    private const LISTED_ARTICLES = 20;
    private const NOTE_WAS_BLOCKED = 'Die Kategorie war fuer den Shop gesperrt. Geaendert wurde nur das ERP.';
    private const NOTE_SETTLED = 'Zuvor offene ERP-Aenderungen wurden in den Shop uebernommen.';
    private const NOTE_ADDITIVE = 'Der Shop ergaenzt Kategorien nur (Kategoriezuordnung "Ergaenzen"). Entfernte Kategorien bleiben in WooCommerce stehen.';
    private const NOTE_EXPORT_OFF = 'Der Artikelexport des Shops ist ausgeschaltet. Die Uebertragung wartet, bis er eingeschaltet wird.';
    private const NOTE_NOT_TRANSFERRED = 'Es wurde noch nichts uebertragen. Filterwerte kommen erst mit der naechsten Uebertragung jedes Artikels oder mit aktion=uebertragen in den Shop.';
    /** Columns of artikelkategorien without a default value. */
    private const ERP_TEXT_COLUMNS = [
        'next_nummer',
        'steuer_erloese_inland_normal', 'steuer_aufwendung_inland_normal',
        'steuer_erloese_inland_ermaessigt', 'steuer_aufwendung_inland_ermaessigt',
        'steuer_erloese_inland_steuerfrei', 'steuer_aufwendung_inland_steuerfrei',
        'steuer_erloese_inland_innergemeinschaftlich', 'steuer_aufwendung_inland_innergemeinschaftlich',
        'steuer_erloese_inland_eunormal', 'steuer_aufwendung_inland_eunormal',
        'steuer_erloese_inland_nichtsteuerbar', 'steuer_aufwendung_inland_nichtsteuerbar',
        'steuer_erloese_inland_euermaessigt', 'steuer_aufwendung_inland_euermaessigt',
        'steuer_erloese_inland_export', 'steuer_aufwendung_inland_import',
    ];

    private ShopCategoryStore $store;
    private ErpCategories $erp;
    private CategoryCoupling $coupling;
    private bool $treeActive = false;
    private bool $isSetUp = false;
    private bool $coupled = false;
    private bool $replaces = false;
    private bool $exports = false;

    public function __construct(private $database, private int $shopId)
    {
        $this->store = new ShopCategoryStore($database, $shopId);
        $this->erp = new ErpCategories($database);
        $this->coupling = new CategoryCoupling($database, $shopId);
    }

    /** Shop categories and filter values with their ERP categories. Only visible products are counted. */
    public function overview(): array
    {
        $this->loadShop();
        $nodes = self::nodes($this->store->tree());
        $tree = $this->erp->tree();
        $state = $this->coupling->state();
        [$entries, $damaged] = $this->coupling->entries($this->coupling->visibleArticles());
        $products = $filtered = [];
        $uncategorized = 0;
        foreach ($entries as $entry) {
            foreach ($entry['categories'] as $id) {
                $products[$id] = ($products[$id] ?? 0) + 1;
            }
            foreach ($entry['filters'] ?? [] as $id) {
                $filtered[$id] = ($filtered[$id] ?? 0) + 1;
            }
            $uncategorized += (int) ($entry['categories'] === []);
        }

        $linked = [];
        foreach ($state['haupt'] as $id => $link) {
            if ($link['status'] === self::LINKED && isset($tree[$id])) {
                $linked[$link['node']][] = ['erp_id' => $id, 'name' => $tree[$id]['name']];
            }
        }
        $skipped = $this->store->skipReasons();
        $categories = [];
        foreach ($nodes as $id => $node) {
            $categories[] = [
                'id' => $id,
                'name' => $node['name'],
                'pfad' => $node['pfad'],
                'parent' => $node['parent'],
                'slug' => $node['slug'],
                'woocommerce_id' => $node['wcId'],
                'erp_kategorien' => $linked[$id] ?? [],
                'artikel_anzahl' => $products[$id] ?? 0,
                'fehler' => isset($skipped[$id]) ? RefundStatusService::sanitizeError($skipped[$id]) : null,
            ];
        }
        $filters = [];
        foreach ($tree as $id => $category) {
            $path = ErpCategories::path($tree, $id);
            $main = end($path['ids']);
            if (isset($filtered[$id]) || ($category['parent'] !== 0 && $path['complete'] && isset($state['haupt'][$main])
                && array_intersect($path['ids'], $state['gesperrt']) === [])) {
                $filters[] = [
                    'erp_id' => $id,
                    'name' => $category['name'],
                    'hauptkategorie' => $tree[$main]['name'] ?? '',
                    'artikel_anzahl' => $filtered[$id] ?? 0,
                ];
            }
        }

        $notes = $this->switchNotes();
        if ($this->coupled) {
            array_push($notes, ...$state['hinweise']);
        }
        $pending = $this->store->pendingDeletions();
        foreach (array_intersect_key($this->store->pendingDeletionReasons(), $pending) as $id => $reason) {
            $notes[] = 'Die Loeschung von "' . $pending[$id] . '" in WooCommerce steht noch aus: ' . RefundStatusService::sanitizeError($reason);
        }
        foreach (array_keys($damaged) as $articleId) {
            $notes[] = "Die Shop-Daten von Artikel-ID $articleId sind beschaedigt.";
        }
        return [
            'shop' => $this->shopId,
            'baum_aktiv' => $this->treeActive,
            'modus' => $this->replaces ? 'replace' : 'additive',
            'kopplung' => $this->coupled,
            'sync_offen' => $pending !== [] || $this->store->pendingTreeSync() !== null || $this->store->hasPendingExportInvalidations(),
            'artikel_ohne_shopkategorie' => $uncategorized,
            'hinweise' => $notes,
            'kategorien' => $categories,
            'filter' => $filters,
        ];
    }

    /** Suggestions until the coupling is enabled, afterwards the stored decisions. */
    public function couplingOverview(): array
    {
        $this->loadShop();
        $preview = $this->coupling->preview();
        $state = $this->coupling->state();
        $tree = $this->erp->tree();
        $nodes = self::nodes($this->store->tree());
        $links = [];
        foreach ($state['haupt'] as $id => $link) {
            if ($link['status'] === self::LINKED && isset($tree[$id], $nodes[$link['node']])) {
                $links[] = ['erp' => $id, 'name' => $tree[$id]['name'], 'pfad' => $tree[$id]['pfad'],
                    'shop' => $link['node'], 'shop_name' => $nodes[$link['node']]['name']];
            }
        }
        return [
            'kopplung' => $this->coupled,
            'verknuepfungen' => $links,
            'vorschlaege' => $preview['vorschlaege'],
            'freigegeben' => $preview['freigegeben'],
            'offen' => $preview['offen'],
            'gesperrt' => $preview['gesperrt'],
            'shop_offen' => $preview['shop_offen'],
            'abweichungen' => $preview['abweichungen'],
            'artikel_ohne_shopkategorie' => $preview['artikel_ohne_shopkategorie'],
            'hinweise' => $this->coupled ? $state['hinweise'] : $this->switchNotes(),
        ];
    }

    /** @return list<array> Same as ShopCategoryStore::redirects() with the old and the new address */
    public function redirects(): array
    {
        $this->loadShop();
        return array_map(self::withAddresses(...), $this->store->redirects());
    }

    /** @param ?int $targetNode Shop category, 0 for the shop page, null to keep the current one */
    public function updateRedirect(int $id, ?int $targetNode, ?string $status): array
    {
        return $this->transactional(function () use ($id, $targetNode, $status): array {
            $nodes = self::nodes($this->store->lockTree());
            $entry = array_column($this->store->redirects(), null, 'id')[$id]
                ?? throw new OutOfBoundsException("Die Weiterleitung $id wurde nicht gefunden.");
            $this->store->updateRedirect($id, $targetNode, $status);
            // A full list may drop the entry as soon as it is closed, so do not read it again.
            $entry['status'] = $status ?? $entry['status'];
            $entry['zielKategorie'] = $targetNode ?? $entry['zielKategorie'];
            $entry['zielSlug'] = $nodes[$entry['zielKategorie']]['slug'] ?? '';
            return self::withAddresses($entry);
        });
    }

    /** @param int $parent ERP category, or shop category with the target "shop"; 0 for the top level */
    public function create(string $name, int $parent, ?string $target): array
    {
        return $this->transactional(function () use ($name, $parent, $target): array {
            $target = $this->target($target);
            if ($target === self::SHOP) {
                $id = $this->store->create(self::name($name, self::SHOP_NAME_LENGTH), $parent);
                $this->store->markTreeSyncPending();
                return $this->categoryResult($id, $target, []);
            }
            $name = self::name($name, self::ERP_NAME_LENGTH);
            $locked = $this->lockErpTree();
            $this->requireFreeName($name, 0);
            self::requireParent($locked['tree'], $parent);
            $blocked = $target === self::BOTH && $parent !== 0 && self::isBlocked($locked, $parent);
            $id = $this->insertErp($name, $parent);
            if ($target === self::BOTH && $parent === 0) {
                $this->coupling->release($id);
            }
            return $this->categoryResult($id, $target, $blocked ? [self::NOTE_BLOCKED] : []);
        });
    }

    /** Null keeps the current name or parent. */
    public function edit(int $id, ?string $name, ?int $parent, ?string $target): array
    {
        $articles = $name === null || $target === self::SHOP ? [] : $this->articlesWithFilter($id);
        [$result, $moved] = $this->transactional(function () use ($id, $name, $parent, $target, $articles): array {
            $target = $this->target($target);
            if ($target === self::SHOP) {
                $this->editInShop($id, $name, $parent);
                return [$this->categoryResult($id, $target, []), false];
            }
            $this->lockArticles($articles);
            [$notes, $moved] = $this->editInErp($id, $name, $parent, $target);
            return [$this->categoryResult($id, $target, $notes), $moved];
        });
        if ($moved) {
            $this->follow($result['hinweise']);
        }
        return $result;
    }

    /**
     * Only empty categories can be deleted. The preview runs the same steps and rolls them back.
     *
     * @return array{loeschbar:bool,grund:?string,unterkategorien:int,artikel:int,weiterleitung:?array,ziel:string,
     *     hinweise:list<string>,kopplung:bool,geloescht:bool} grund: why it cannot be deleted, or what stays in the shop
     */
    public function delete(int $id, ?string $target, bool $preview): array
    {
        $articles = $target === self::SHOP ? [] : $this->articlesLeftInShop($id);
        return $this->transactional(function () use ($id, $target, $preview, $articles): array {
            $target = $this->target($target);
            $result = $target === self::SHOP ? $this->deleteInShop($id) : $this->deleteInErp($id, $target, $articles);
            if (!$preview && !$result['loeschbar']) {
                throw new DomainException($result['grund']);
            }
            return $result + ['ziel' => $target, 'kopplung' => $this->coupled, 'geloescht' => !$preview];
        }, !$preview);
    }

    /**
     * All decisions of one call are stored together. Articles follow afterwards, each in its own transaction; what
     * is left over is done by the next shop import.
     *
     * @param list<array{erp:int,shop:?int}> $links
     * @param list<int> $released
     * @param list<int> $blocked
     * @param ?bool $adopt Only for "verknuepfen": whether existing articles get the shop category
     * @return array{kopplung:bool,artikel_geaendert:int,vorgemerkt:int,hinweise:list<string>}
     */
    public function changeCoupling(string $action, array $links, array $released, array $blocked, ?bool $adopt): array
    {
        $this->loadShop();
        $nodeByErp = [];
        foreach ($links as ['erp' => $erpId, 'shop' => $nodeId]) {
            if (array_key_exists($erpId, $nodeByErp)) {
                throw new DomainException("Die ERP-Kategorie $erpId ist mehrfach angegeben.");
            }
            $nodeByErp[$erpId] = $nodeId;
        }
        if ($action === 'einschalten') {
            if ($nodeByErp === [] && $released === [] && $blocked === []) {
                throw new DomainException('aktion=einschalten braucht mindestens eine verknuepfte, freigegebene oder gesperrte Kategorie.');
            }
            $this->coupling->enable($nodeByErp, $released, $blocked);
            return ['kopplung' => true, 'artikel_geaendert' => 0, 'vorgemerkt' => 0,
                'hinweise' => [self::NOTE_NOT_TRANSFERRED, ...$this->coupling->state()['hinweise']]];
        }
        if (!$this->coupled) {
            throw new DomainException('Die Kategorie-Kopplung ist ausgeschaltet. Bitte zuerst mit aktion=einschalten einschalten.');
        }
        if ($action === 'uebertragen') {
            $queued = $this->coupling->queueAll();
            $notes = [...($this->exports ? [] : [self::NOTE_EXPORT_OFF]), ...$this->uncategorizedNotes()];
            $failed = array_keys($this->coupling->queueErrors());
            if ($failed !== []) {
                $notes[] = count($failed) . ' Artikel nicht vorgemerkt (Artikel-ID ' . implode(', ', $failed) . '). Bitte spaeter erneut versuchen.';
            }
            return ['kopplung' => true, 'artikel_geaendert' => 0, 'vorgemerkt' => $queued, 'hinweise' => $notes];
        }

        $lastTransfer = (int) $this->database->fetchValue('SELECT MAX(id) FROM shopexport_artikeluebertragen');
        $this->transactional(function () use ($action, $nodeByErp, $released, $blocked, $adopt): void {
            $links = $this->coupling->lock()['haupt'];
            match ($action) {
                'verknuepfen' => array_map(fn (int $id, int $node) => $this->coupling->setLink($id, $node, $adopt === true),
                    array_keys($nodeByErp), $nodeByErp),
                'freigeben' => array_map($this->coupling->release(...), $released),
                'loesen' => $this->unlink($nodeByErp, $released, $links),
                'sperren' => array_map(fn (int $id) => $this->coupling->setBlocked($id, true), $blocked),
                'entsperren' => array_map(fn (int $id) => $this->coupling->setBlocked($id, false), $blocked),
                default => throw new DomainException('Unbekannte Aktion.'),
            };
        });
        $notes = [];
        $changed = $action === 'loesen' ? 0 : $this->follow($notes);
        $queued = (int) $this->database->fetchValue(
            'SELECT COUNT(DISTINCT artikel) FROM shopexport_artikeluebertragen WHERE shop = :shop AND id > :last',
            ['shop' => $this->shopId, 'last' => $lastTransfer]
        );
        // Without any decision left, it has to be set up again.
        return ['kopplung' => $this->coupling->isSetUp(), 'artikel_geaendert' => $changed, 'vorgemerkt' => $queued, 'hinweise' => $notes];
    }

    /** @return list<string> */
    private function uncategorizedNotes(): array
    {
        $entries = $this->coupling->entries($this->coupling->visibleArticles())[0];
        $articles = array_keys(array_filter($entries, static fn (array $entry): bool => $entry['categories'] === []));
        if ($articles === []) {
            return [];
        }
        $note = 'Ohne Shop-Kategorie: ' . CategoryCoupling::productCount(count($articles)) . ' (Artikel-ID '
            . implode(', ', array_slice($articles, 0, self::LISTED_ARTICLES))
            . (count($articles) > self::LISTED_ARTICLES ? ' und weitere' : '') . ').';
        if ($this->replaces) {
            $note .= ' In WooCommerce ' . (count($articles) === 1 ? 'verliert es' : 'verlieren sie') . ' mit der Uebertragung alle Kategorien.';
        }
        return [$note];
    }

    /**
     * @param list<int> $add ERP categories, or shop categories with the target "shop"
     * @param list<int> $remove Same as $add
     * @param list<int> $addFilters ERP subcategories, only with the target "shop"
     * @param list<int> $removeFilters Same as $addFilters
     * @param ?int $main New ERP main category of the article (artikel.typ)
     */
    public function assignArticle(
        int $articleId,
        array $add,
        array $remove,
        array $addFilters,
        array $removeFilters,
        ?int $main,
        ?string $target
    ): array {
        if (array_intersect($main === null ? $add : [...$add, $main], $remove) !== [] || array_intersect($addFilters, $removeFilters) !== []) {
            throw new DomainException('Eine Kategorie kann nicht zugleich hinzugefuegt und entfernt werden.');
        }
        return $this->transactional(function () use ($articleId, $add, $remove, $addFilters, $removeFilters, $main, $target): array {
            $target = $this->target($target);
            $article = $this->lockMainArticle($articleId);
            $notes = $this->switchNotes();
            if ($target === self::SHOP) {
                if ($main !== null) {
                    throw new DomainException('hauptkategorie gibt es nur im ERP und nicht mit ziel=shop.');
                }
                $erpChanged = false;
                [$shopChanged, $before] = $this->assignInShop($articleId, $add, $remove, $addFilters, $removeFilters, $notes);
            } else {
                if ($addFilters !== [] || $removeFilters !== []) {
                    throw new DomainException('filter_hinzufuegen und filter_entfernen sind nur mit ziel=shop erlaubt.');
                }
                [$erpChanged, $shopChanged, $before] = $this->assignInErp($article, $add, $remove, $main, $target, $notes);
            }
            $result = $this->articleResult($articleId, $erpChanged, $shopChanged, $target, $notes);
            if (!$this->replaces && array_diff($before, array_column($result['shop_kategorien'], 'id')) !== []) {
                $result['hinweise'][] = self::NOTE_ADDITIVE;
            }
            return $result;
        });
    }

    /** @return array{0:bool,1:bool,2:list<int>} Whether ERP and shop changed, and the previous shop categories */
    private function assignInErp(array $article, array $add, array $remove, ?int $main, string $target, array &$notes): array
    {
        $articleId = (int) $article['id'];
        $assigned = $this->erp->ofArticle($articleId, true);
        $this->lockAssignments([$articleId]);
        $locked = $this->lockDecisions();
        $tree = $locked['tree'];
        $added = $main === null ? $add : [...$add, $main];
        foreach ($added as $id) {
            self::requireErp($tree, $id);
        }
        foreach (array_diff($remove, $assigned) as $id) {
            self::requireErp($tree, $id);
        }
        if ($main === null && in_array($article['typ'], array_map(self::type(...), $remove), true)) {
            throw new DomainException('Die aktuelle Hauptkategorie kann nur zusammen mit einer neuen entfernt werden. Bitte hauptkategorie angeben.');
        }

        $former = ErpCategories::categoryOfType((string) $article['typ']);
        // The former main category may be stored in artikel.typ only, but only $remove ends an assignment.
        $write = fn (): bool => $this->writeErpAssignment($article,
            $main !== null && $former !== $main && isset($tree[$former]) && !in_array($former, $remove, true) ? [...$add, $former] : $add,
            $remove, $main);
        $before = $this->coupled ? $this->store->categoriesOf($articleId) : [];
        if ($target === self::BOTH) {
            $blocked = array_filter($added, static fn (int $id): bool => self::isBlocked($locked, $id));
            $erpChanged = $write();
            $remaining = $this->erp->ofArticle($articleId, true);
            $waiting = $this->waitingMains($remaining, $locked);
            if ($waiting !== []) {
                $this->coupling->reconcileTree();
                foreach ($this->waitingMains($waiting, $this->coupling->lock()) as $id) {
                    $notes[] = 'Die Shop-Kategorie "' . $tree[$id]['name'] . '" entsteht mit dem ersten sichtbaren Produkt.';
                }
            }
            $shopChanged = $this->coupling->reconcileArticle($articleId);
            // The named categories apply even if the ERP did not change, which ends an earlier exception.
            $named = $this->coupling->project($added);
            $dropped = $this->coupling->endAssignment($articleId, $remove);
            $enforced = $this->writeShopAssignment($articleId, $named['main'], $dropped['main'], $named['filter'], $dropped['filter']);
            if ($blocked !== []) {
                $notes[] = self::NOTE_BLOCKED . (in_array($main, $blocked, true) ? $this->stayNote($articleId, $remaining, $tree) : '');
            }
            return [$erpChanged, $shopChanged || $enforced, $before];
        }

        if (!$this->coupled) {
            return [$write(), false, $before];
        }
        $this->refuseWaiting(array_diff($added, $assigned), $locked);
        $shopChanged = $this->settle($articleId, $locked, $notes);
        $erpChanged = $write();
        if ($erpChanged) {
            $this->coupling->acceptAssignment($articleId, $assigned);
        }
        return [$erpChanged, $shopChanged, $before];
    }

    /** Why an article with a blocked main category stays in the shop. Empty if it does not. */
    private function stayNote(int $articleId, array $erpIds, array $tree): string
    {
        $actual = $this->store->categoriesOf($articleId);
        $reasons = array_filter(array_map(static fn (array $ids): array => array_intersect($ids, $actual), $this->coupling->reasons($erpIds)));
        if ($reasons === []) {
            return '';
        }
        $quoted = static fn (array $names): string => '"' . implode('", "', $names) . '"';
        $nodes = array_intersect_key(self::nodes($this->store->tree()), array_flip(array_merge(...$reasons)));
        return '. Der Artikel bleibt wegen ' . $quoted(array_column(array_intersect_key($tree, $reasons), 'pfad'))
            . ' in der Shop-Kategorie ' . $quoted(array_column($nodes, 'name')) . '.';
    }

    /** Changes made before this command still belong to the shop. Returns whether the shop changed. */
    private function settle(int $articleId, array $locked, array &$notes): bool
    {
        if ($this->waitingMains($this->erp->ofArticle($articleId, true), $locked) !== []) {
            $this->coupling->reconcileTree();
        }
        if (!$this->coupling->reconcileArticle($articleId)) {
            return false;
        }
        $notes[] = self::NOTE_SETTLED;
        return true;
    }

    private function writeErpAssignment(array $article, array $add, array $remove, ?int $main): bool
    {
        $articleId = (int) $article['id'];
        $flags = [];
        foreach ($this->database->fetchAll(
            'SELECT kategorie, haupt FROM artikelbaum_artikel WHERE artikel = :article FOR UPDATE',
            ['article' => $articleId]
        ) as $row) {
            $flags[(int) $row['kategorie']][] = (int) $row['haupt'];
        }
        $changed = false;
        foreach (array_intersect($remove, array_keys($flags)) as $id) {
            $this->database->perform('DELETE FROM artikelbaum_artikel WHERE artikel = :article AND kategorie = :category',
                ['article' => $articleId, 'category' => $id]);
            unset($flags[$id]);
            $changed = true;
        }
        $type = $main === null ? $article['typ'] : self::type($main);
        foreach (array_unique($main === null ? $add : [...$add, $main]) as $id) {
            // The article already belongs to the category of its type.
            if (isset($flags[$id]) || ($id !== $main && self::type($id) === $type)) {
                continue;
            }
            $this->database->perform('INSERT INTO artikelbaum_artikel (artikel, kategorie, haupt) VALUES (:article, :category, 0)',
                ['article' => $articleId, 'category' => $id]);
            $flags[$id] = [0];
            $changed = true;
        }
        if ($main === null) {
            return $changed;
        }
        foreach ($flags as $id => $values) {
            if (array_diff($values, [(int) ($id === $main)]) !== []) {
                $this->database->perform('UPDATE artikelbaum_artikel SET haupt = :main WHERE artikel = :article AND kategorie = :category',
                    ['main' => (int) ($id === $main), 'article' => $articleId, 'category' => $id]);
                $changed = true;
            }
        }
        if ($type !== $article['typ']) {
            $this->database->perform('UPDATE artikel SET typ = :type WHERE id = :article', ['type' => $type, 'article' => $articleId]);
            $changed = true;
        }
        return $changed;
    }

    /** @return array{0:bool,1:list<int>} Whether the shop changed, and the previous shop categories */
    private function assignInShop(
        int $articleId,
        array $add,
        array $remove,
        array $addFilters,
        array $removeFilters,
        array &$notes
    ): array
    {
        $this->lockAssignments([$articleId]);
        $locked = $this->lockDecisions();
        $before = $this->store->categoriesOf($articleId);
        $settled = $this->coupled && $this->settle($articleId, $locked, $notes);
        $nodes = self::nodes($this->store->lockTree());
        $entry = $this->store->lockArticleState($articleId, true);
        $categories = $entry['categories'];
        $filters = $entry['filters'] ?? [];
        foreach ([...$add, ...array_diff($remove, $categories)] as $id) {
            if (!isset($nodes[$id])) {
                throw new DomainException("Die Shop-Kategorie $id wurde nicht gefunden.");
            }
        }
        foreach (array_diff($removeFilters, $filters) as $id) {
            self::requireErp($locked['tree'], $id);
        }
        foreach ($addFilters as $id) {
            self::requireErp($locked['tree'], $id);
            $path = ErpCategories::path($locked['tree'], $id);
            if (count($path['ids']) < 2 || !$path['complete']) {
                throw new DomainException('"' . $locked['tree'][$id]['pfad'] . '" ist keine Unterkategorie. Nur Unterkategorien sind Filterwerte.');
            }
            if (array_intersect($path['ids'], $locked['gesperrt']) !== []) {
                throw new DomainException('Die Kategorie "' . $locked['tree'][$id]['pfad'] . '" ist fuer den Shop gesperrt.');
            }
        }
        $changed = $this->writeShopAssignment($articleId, $add, $remove, $addFilters, $removeFilters);
        return [$settled || $changed, $before];
    }

    /** Shop category IDs and filter values. Returns whether something changed. */
    private function writeShopAssignment(int $articleId, array $add, array $remove, array $addFilters, array $removeFilters): bool
    {
        if ([...$add, ...$remove, ...$addFilters, ...$removeFilters] === []) {
            return false;
        }
        $entry = $this->store->lockArticleState($articleId, true);
        $categories = $entry['categories'];
        $filters = $entry['filters'] ?? [];
        $newCategories = array_values(array_unique([...array_diff($categories, $remove), ...$add]));
        $newFilters = array_values(array_unique([...array_diff($filters, $removeFilters), ...$addFilters]));
        sort($newFilters, SORT_NUMERIC);
        if ($newCategories === $categories && $newFilters === $filters) {
            return false;
        }
        $this->store->assign($articleId, $newCategories);
        $this->store->setFilters($articleId, $newFilters);
        $this->coupling->queueTransfer($articleId);
        return true;
    }

    private function articleResult(int $articleId, bool $erpChanged, bool $shopChanged, string $target, array $notes): array
    {
        $categories = $filters = [];
        if ($this->treeActive) {
            $nodes = self::nodes($this->store->tree());
            foreach ($this->store->categoriesOf($articleId) as $id) {
                $categories[] = ['id' => $id, 'name' => $nodes[$id]['name'] ?? ''];
            }
            $tree = $this->erp->tree();
            foreach ($this->store->filtersOf($articleId) as $id) {
                $filters[] = ['erp_id' => $id, 'name' => $tree[$id]['name'] ?? ''];
            }
        }
        $queued = (bool) $this->database->fetchValue(
            'SELECT id FROM shopexport_artikeluebertragen WHERE shop = :shop AND artikel = :article LIMIT 1',
            ['shop' => $this->shopId, 'article' => $articleId]
        );
        if ($shopChanged && !$queued) {
            $notes[] = 'Der Artikel ist dem Shop nicht zugeordnet und wird nicht uebertragen.';
        } elseif ($shopChanged && !$this->exports) {
            $notes[] = self::NOTE_EXPORT_OFF;
        }
        return [
            'erp' => $erpChanged ? self::CHANGED : self::UNCHANGED,
            'shop' => $shopChanged ? self::CHANGED : self::UNCHANGED,
            'ziel' => $target,
            'shop_kategorien' => $categories,
            'filter' => $filters,
            'uebertragung_vorgemerkt' => $queued,
            'kopplung' => $this->coupled,
            'hinweise' => array_values(array_unique($notes)),
        ];
    }

    private function insertErp(string $name, int $parent): int
    {
        $project = $parent === 0 ? 0 : (int) $this->database->fetchValue('SELECT projekt FROM artikelkategorien WHERE id = :id', ['id' => $parent]);
        $this->database->perform(
            'INSERT INTO artikelkategorien (bezeichnung, parent, projekt, ' . implode(', ', self::ERP_TEXT_COLUMNS) . ')'
            . ' VALUES (:name, :parent, :project' . str_repeat(", ''", count(self::ERP_TEXT_COLUMNS)) . ')',
            ['name' => $name, 'parent' => $parent, 'project' => $project]
        );
        return (int) $this->database->lastInsertId();
    }

    /** @return array{0:list<string>,1:bool} Notes and whether the category was moved in the shop, too */
    private function editInErp(int $id, ?string $name, ?int $parent, string $target): array
    {
        $locked = $this->lockErpTree();
        $tree = $locked['tree'];
        if (!isset($tree[$id])) {
            throw new OutOfBoundsException("Die ERP-Kategorie $id wurde nicht gefunden.");
        }
        $name = $name === null ? $tree[$id]['name'] : self::name($name, self::ERP_NAME_LENGTH);
        $parent ??= $tree[$id]['parent'];
        $renamed = $name !== $tree[$id]['name'];
        $moved = $parent !== $tree[$id]['parent'];
        if ($renamed) {
            $this->requireFreeName($name, $id);
        }
        if ($moved) {
            self::requireParent($tree, $parent, $id);
        }
        if ($this->coupled && ($renamed || $moved)) {
            // Changes made before this command still belong to the shop.
            $this->coupling->reconcileTree();
            $locked = $this->lockDecisions();
        }
        $write = fn () => $this->database->perform('UPDATE artikelkategorien SET bezeichnung = :name, parent = :parent WHERE id = :id',
            ['name' => $name, 'parent' => $parent, 'id' => $id]);
        $notes = [];
        if ($target === self::ERP) {
            if (!$renamed && !$moved) {
                return [$notes, false];
            }
            if (!$this->coupled) {
                $write();
                return [$notes, false];
            }
            if ($moved && $parent !== 0 && $this->hasArticlesBelow($tree, $id)) {
                $this->refuseWaiting([$parent], $locked);
            }
            $this->coupling->changeErpOnly($write);
            if ($renamed && $parent !== 0) {
                $notes[] = 'Der Filterwert im Shop heisst ab der naechsten Uebertragung der Artikel ebenfalls "' . $name . '".';
            }
            return [$notes, false];
        }

        $link = $locked['haupt'][$id] ?? null;
        $blocked = self::isBlocked($locked, $id);
        if (!$moved || in_array($id, $locked['gesperrt'], true)) {
            $write();
        } elseif ($parent === 0) {
            $write();
            if ($blocked) {
                // Moving must not publish what has been kept out of the shop.
                $notes[] = self::NOTE_WAS_BLOCKED . ' Ob sie in den Shop darf, ist noch nicht festgelegt.';
                $blocked = false;
            } elseif ($link === null) {
                // Like a new main category, it is meant for the shop.
                $this->coupling->release($id);
            }
        } else {
            $path = $tree[$parent]['pfad'] . ErpCategories::PATH_SEPARATOR . $tree[$id]['name'];
            $locked['tree'][$id] = ['parent' => $parent, 'pfad' => $path] + $tree[$id];
            $wasBlocked = $blocked;
            $blocked = self::isBlocked($locked, $id);
            if ($wasBlocked && !$blocked) {
                if ($this->hasArticlesBelow($tree, $id)) {
                    $this->refuseWaiting([$parent], $locked);
                }
                $this->coupling->changeErpOnly($write);
                $notes[] = self::NOTE_WAS_BLOCKED . ' Die vorhandenen Artikel bleiben im Shop unveraendert.';
            } else {
                $write();
            }
        }
        if ($blocked) {
            $notes[] = self::NOTE_BLOCKED;
        }
        $this->coupling->reconcileTree();
        $nodeName = self::nodes($this->store->lockTree())[$link['node'] ?? 0]['name'] ?? $name;
        if ($moved && $link !== null && $link['status'] === self::LINKED) {
            $notes[] = 'Die Verknuepfung mit der Shop-Kategorie "' . $nodeName . '" wurde beendet, die Artikel bleiben dort.';
        } elseif ($renamed && $nodeName !== ProductFilterExporter::plain($name)) {
            $notes[] = 'Die Shop-Kategorie heisst weiterhin "' . $nodeName . '".';
        }
        return [$notes, $moved];
    }

    private function editInShop(int $id, ?string $name, ?int $parent): void
    {
        $nodes = self::nodes($this->store->lockTree());
        $node = $nodes[$id] ?? throw new OutOfBoundsException("Die Shop-Kategorie $id wurde nicht gefunden.");
        $name = $name === null ? $node['name'] : self::name($name, self::SHOP_NAME_LENGTH);
        $parent ??= $node['parent'];
        if ($name === $node['name'] && $parent === $node['parent']) {
            return;
        }
        if ($name !== $node['name']) {
            $this->store->rename($id, $name);
        }
        if ($parent !== $node['parent']) {
            $siblings = array_filter($nodes, static fn (array $sibling): bool => $sibling['parent'] === $parent);
            $this->store->move($id, $parent, $siblings === [] ? 0 : max(array_column($siblings, 'sort')) + 1);
        }
        $this->store->markTreeSyncPending();
        $this->store->markExportInvalidationPending($id);
    }

    private function deleteInShop(int $id): array
    {
        $nodes = self::nodes($this->store->lockTree());
        $node = $nodes[$id] ?? throw new OutOfBoundsException("Die Shop-Kategorie $id wurde nicht gefunden.");
        $children = count(array_keys(array_column($nodes, 'parent'), $id, true));
        $articles = count($this->store->articlesIn($id));
        $result = self::deletion($node['name'], $children, $articles);
        if (!$result['loeschbar']) {
            return $result;
        }
        try {
            $this->store->delete($id);
        } catch (LengthException) {
            return ['loeschbar' => false, 'grund' => 'Die Liste der Weiterleitungen ist voll. Bitte zuerst Weiterleitungen erledigen oder verwerfen.'] + $result;
        }
        $this->store->markTreeSyncPending();
        return array_replace($result, ['weiterleitung' => $this->redirectOf($node['wcId'])]);
    }

    /** @param list<int> $articles Articles whose removal from the category may still be pending in the shop */
    private function deleteInErp(int $id, string $target, array $articles): array
    {
        $this->lockArticles($articles);
        [$products, $variants] = $this->lockErpArticles($id);
        $locked = $this->lockErpTree();
        $tree = $locked['tree'];
        if (!isset($tree[$id])) {
            throw new OutOfBoundsException("Die ERP-Kategorie $id wurde nicht gefunden.");
        }
        $result = self::deletion($tree[$id]['name'], count(array_keys(array_column($tree, 'parent'), $id, true)), $products, $variants);
        if (!$result['loeschbar']) {
            return $result;
        }
        $link = $locked['haupt'][$id] ?? null;
        $nodes = self::nodes($this->store->lockTree());
        // Afterwards a removed assignment could not be told from one that only ended with the category.
        if ($this->coupled && in_array(true, array_map($this->coupling->reconcileArticle(...), $articles), true) && $target === self::ERP) {
            $result['hinweise'][] = self::NOTE_SETTLED;
        }
        if ($target === self::ERP && $this->coupled) {
            if ($link !== null) {
                // Without its link the shop category stays.
                $this->coupling->unlink($id);
            }
            if ($this->articlesWithFilter($id) !== []) {
                $result['hinweise'][] = 'Der Filterwert "' . $tree[$id]['name'] . '" entfaellt mit der naechsten Uebertragung der Artikel auch im Shop.';
            }
        }
        $this->database->perform('UPDATE artikelkategorien SET geloescht = 1 WHERE id = :id', ['id' => $id]);
        if ($target !== self::BOTH) {
            return $result;
        }
        $this->coupling->reconcileTree();
        $node = $nodes[$link['node'] ?? 0] ?? null;
        if ($node === null) {
            return $result;
        }
        return array_replace($result, isset(self::nodes($this->store->lockTree())[$link['node']])
            ? ['grund' => 'Die Shop-Kategorie "' . $node['name'] . '" bleibt mit ihren Artikeln bestehen, nur die Verknuepfung endet.']
            : ['weiterleitung' => $this->redirectOf($node['wcId'])]);
    }

    private static function deletion(string $name, int $children, int $articles, int $variants = 0): array
    {
        $reasons = [];
        foreach ([[$children, 'Unterkategorie', 'Unterkategorien'], [$articles, 'Artikel', 'Artikel'], [$variants, 'Variante', 'Varianten']] as [$count, $one, $many]) {
            if ($count > 0) {
                $reasons[] = $count . ' ' . ($count === 1 ? $one : $many);
            }
        }
        return [
            'loeschbar' => $reasons === [],
            'grund' => $reasons === [] ? null : 'Die Kategorie "' . $name . '" ist nicht leer: ' . implode(', ', $reasons) . '.',
            'unterkategorien' => $children,
            'artikel' => $articles,
            'weiterleitung' => null,
            'hinweise' => [],
        ];
    }

    /** Only a category that existed in WooCommerce has an address to redirect. */
    private function redirectOf(int $wcId): ?array
    {
        $redirect = array_column($this->store->redirects(), null, 'id')[$wcId] ?? null;
        return $redirect === null ? null : ['id' => $wcId] + array_intersect_key(self::withAddresses($redirect), ['alt' => true, 'neu' => true]);
    }

    /** @param array<int,?int> $nodeByErp */
    private function unlink(array $nodeByErp, array $released, array $links): void
    {
        foreach ($nodeByErp as $id => $node) {
            if ($node !== null && $node !== ($links[$id]['node'] ?? null)) {
                throw new DomainException("Die ERP-Kategorie $id ist nicht mit der Shop-Kategorie $node verknuepft.");
            }
        }
        foreach (array_unique([...array_keys($nodeByErp), ...$released]) as $id) {
            $this->coupling->unlink($id);
        }
    }

    /** Articles follow a stored decision. A failure does not undo it, because the next shop import continues. */
    private function follow(array &$notes): int
    {
        try {
            $result = $this->coupling->reconcile();
        } catch (Throwable $error) {
            self::log($error);
            $notes[] = 'Die Aenderung ist gespeichert. Die Artikel folgen beim naechsten Shop-Abgleich.';
            return 0;
        }
        if ($result['offen'] > 0) {
            $notes[] = $result['offen'] . ' weitere Artikel folgen beim naechsten Shop-Abgleich.';
        }
        if ($result['fehler'] !== []) {
            $notes[] = 'Noch nicht abgeglichen, naechster Versuch beim naechsten Shop-Abgleich: Artikel-ID '
                . implode(', ', array_keys($result['fehler'])) . '.';
        }
        return $result['artikel'];
    }

    public static function log(Throwable $error): void
    {
        error_log('WooCommerce-Kategorien: ' . RefundStatusService::sanitizeError($error->getMessage()));
    }

    private function categoryResult(int $id, string $target, array $notes): array
    {
        $links = $this->coupled ? $this->coupling->state() : ['haupt' => [], 'gesperrt' => []];
        $result = ['erp_id' => null, 'shop_id' => null, 'status' => 'nur_erp', 'ziel' => $target, 'kopplung' => $this->coupled, 'hinweise' => $notes];
        if ($target === self::SHOP) {
            $linked = in_array($id, array_column($links['haupt'], 'node'), true);
            return array_replace($result, ['shop_id' => $id, 'status' => $linked ? self::LINKED : 'nur_shop']);
        }
        $result['erp_id'] = $id;
        if (!$this->coupled) {
            $result['hinweise'] = [...$notes, ...$this->switchNotes()];
            return $result;
        }
        $path = ErpCategories::path($this->erp->tree(), $id);
        $link = $path['complete'] ? $links['haupt'][end($path['ids'])] ?? null : null;
        if (array_intersect($path['ids'], $links['gesperrt']) !== []) {
            $result['status'] = 'gesperrt';
        } elseif ($link === null) {
            $result['status'] = 'unentschieden';
        } elseif (count($path['ids']) > 1) {
            $result['status'] = 'filter';
        } else {
            $result['status'] = $link['status'];
            $result['shop_id'] = $link['node'];
        }
        return $result;
    }

    /** @return list<string> */
    private function switchNotes(): array
    {
        if (!$this->treeActive) {
            return ['Der Shop-Kategorienbaum ist ausgeschaltet.'];
        }
        return $this->coupled ? [] : ['Die Kategorie-Kopplung ist ausgeschaltet oder noch nicht mit aktion=einschalten eingerichtet.'];
    }

    private function target(?string $target): string
    {
        $target ??= $this->coupled ? self::BOTH : self::ERP;
        if (!in_array($target, [self::BOTH, self::ERP, self::SHOP], true)) {
            throw new DomainException('ziel muss beide, erp oder shop sein.');
        }
        if ($target === self::SHOP && !$this->treeActive) {
            throw new DomainException('ziel=shop erfordert den Shop-Kategorienbaum. Bitte zuerst in den Shop-Einstellungen einschalten.');
        }
        if ($target === self::BOTH && !$this->coupled) {
            throw new DomainException('ziel=beide erfordert die Kategorie-Kopplung. Bitte mit aktion=einschalten einschalten oder ziel=erp angeben.');
        }
        return $target;
    }

    private function lockMainArticle(int $articleId): array
    {
        $article = $this->database->fetchRow(
            'SELECT id, typ, variante, variante_von FROM artikel WHERE id = :article AND geloescht = 0 FOR UPDATE',
            ['article' => $articleId]
        );
        if (!$article) {
            throw new OutOfBoundsException("Der Artikel $articleId wurde nicht gefunden.");
        }
        if (ArticleFieldCatalog::isVariant($article)) {
            $number = (string) $this->database->fetchValue('SELECT nummer FROM artikel WHERE id = :article', ['article' => (int) $article['variante_von']]);
            throw new DomainException(trim("Die Kategorien der Variante folgen dem Hauptartikel $number") . '.');
        }
        return $article;
    }

    /** Locks in the order of the article reconciliation: article, then its shop assignment. */
    private function lockArticles(array $articleIds): void
    {
        foreach ($articleIds as $id) {
            $this->database->fetchValue('SELECT id FROM artikel WHERE id = :article FOR UPDATE', ['article' => $id]);
        }
        $this->lockAssignments($articleIds);
    }

    private function lockAssignments(array $articleIds): void
    {
        foreach ($articleIds as $id) {
            $this->database->fetchAll(
                'SELECT id FROM artikel_onlineshops WHERE artikel = :article AND shop = :shop FOR UPDATE',
                ['article' => $id, 'shop' => $this->shopId]
            );
        }
    }

    /**
     * Keeps all other sessions from assigning articles until the category is deleted.
     *
     * @return array{0:int,1:int} Number of main articles and of variants in the category
     */
    private function lockErpArticles(int $id): array
    {
        $rows = [
            ...$this->database->fetchAll(
                'SELECT id, variante, variante_von FROM artikel WHERE typ = :type AND geloescht = 0 LOCK IN SHARE MODE',
                ['type' => self::type($id)]
            ),
            ...$this->database->fetchAll(
                'SELECT a.id, a.variante, a.variante_von FROM artikelbaum_artikel AS b'
                . ' INNER JOIN artikel AS a ON a.id = b.artikel AND a.geloescht = 0 WHERE b.kategorie = :id LOCK IN SHARE MODE',
                ['id' => $id]
            ),
        ];
        $isVariant = [];
        foreach ($rows as $row) {
            $isVariant[(int) $row['id']] = ArticleFieldCatalog::isVariant($row);
        }
        $variants = count(array_filter($isVariant));
        return [count($isVariant) - $variants, $variants];
    }

    /** Also keeps names unique, because nobody else can add a category. */
    private function lockErpTree(): array
    {
        $this->database->fetchAll('SELECT id, bezeichnung, parent FROM artikelkategorien ORDER BY id FOR UPDATE');
        return $this->lockDecisions();
    }

    /** @return array{haupt:array,gesperrt:list<int>,tree:array} Without decisions if the coupling is switched off */
    private function lockDecisions(): array
    {
        return $this->coupled ? $this->coupling->lock() : ['haupt' => [], 'gesperrt' => [], 'tree' => $this->erp->tree(true)];
    }

    /** Read before the transaction to lock them in the right order. An article missing here is only locked later. */
    private function articlesWithFilter(int $erpId): array
    {
        try {
            return $this->store->articlesWithFilter($erpId);
        } catch (JsonException | TypeError) {
            return [];
        }
    }

    /** Articles with the filter value or in the shop category of its main category. Read before, too. */
    private function articlesLeftInShop(int $erpId): array
    {
        $articles = $this->articlesWithFilter($erpId);
        try {
            $path = ErpCategories::path($this->erp->tree(), $erpId)['ids'];
            $node = $this->coupling->state()['haupt'][end($path)]['node'] ?? null;
            if ($node !== null) {
                $articles = array_unique([...$articles, ...$this->store->articlesIn($node)]);
                sort($articles, SORT_NUMERIC);
            }
        } catch (JsonException | TypeError) {
            // Only damaged entries are left out.
        }
        return $articles;
    }

    /** @return list<int> Released main categories of the given categories that do not have a shop category yet */
    private function waitingMains(array $erpIds, array $locked): array
    {
        $waiting = [];
        foreach ($erpIds as $id) {
            $path = ErpCategories::path($locked['tree'], $id);
            $main = end($path['ids']);
            if ($path['complete'] && array_intersect($path['ids'], $locked['gesperrt']) === []
                && ($locked['haupt'][$main]['status'] ?? null) === self::RELEASED) {
                $waiting[$main] = $main;
            }
        }
        return array_values($waiting);
    }

    /** Without a shop category there is nothing the exception could be recorded for, so the next run would undo it. */
    private function refuseWaiting(array $erpIds, array $locked): void
    {
        foreach ($this->waitingMains($erpIds, $locked) as $id) {
            throw new DomainException('Die Hauptkategorie "' . $locked['tree'][$id]['name'] . '" ist fuer den Shop freigegeben,'
                . ' hat dort aber noch keine Kategorie. Nur im ERP geht erst, wenn die Freigabe geloest oder die Kategorie gesperrt ist.');
        }
    }

    private function hasArticlesBelow(array $tree, int $id): bool
    {
        foreach ($this->erp->ofAllArticles() as $erpIds) {
            foreach ($erpIds as $erpId) {
                if (in_array($id, ErpCategories::path($tree, $erpId)['ids'], true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return bool Whether the category is blocked. Fails if nobody decided yet whether it may reach the shop. */
    private static function isBlocked(array $locked, int $id): bool
    {
        $path = ErpCategories::path($locked['tree'], $id);
        if (array_intersect($path['ids'], $locked['gesperrt']) !== []) {
            return true;
        }
        $label = '"' . $locked['tree'][$id]['pfad'] . '"';
        if (!$path['complete']) {
            throw new DomainException("$label liegt unter einer geloeschten Kategorie. Bitte ziel=erp angeben oder sie zuerst mit ziel=erp verschieben.");
        }
        if (!isset($locked['haupt'][end($path['ids'])])) {
            throw new DomainException("Fuer $label ist noch nicht festgelegt, ob sie in den Shop darf."
                . ' Verknuepfen, freigeben oder sperren, oder ziel=erp angeben.');
        }
        return false;
    }

    private static function requireErp(array $tree, int $id): void
    {
        if (!isset($tree[$id])) {
            throw new DomainException("Die ERP-Kategorie $id wurde nicht gefunden.");
        }
    }

    private static function requireParent(array $tree, int $parent, int $id = 0): void
    {
        if ($parent === 0) {
            return;
        }
        self::requireErp($tree, $parent);
        $path = ErpCategories::path($tree, $parent);
        if ($id !== 0 && in_array($id, $path['ids'], true)) {
            throw new DomainException('Die Kategorie kann nicht unter sich selbst verschoben werden.');
        }
        if (!$path['complete']) {
            throw new DomainException('"' . $tree[$parent]['pfad'] . '" liegt selbst unter einer geloeschten Kategorie.');
        }
    }

    private function requireFreeName(string $name, int $exceptId): void
    {
        $existing = $this->database->fetchValue(
            'SELECT id FROM artikelkategorien WHERE bezeichnung = :name AND geloescht <> 1 AND id <> :id ORDER BY id LIMIT 1',
            ['name' => $name, 'id' => $exceptId]
        );
        if ($existing !== false) {
            throw new DomainException('Die ERP-Kategorie "' . $name . '" gibt es bereits (ID ' . $existing . ').');
        }
    }

    private static function name(string $name, int $length): string
    {
        $name = trim($name);
        // The ERP column cannot store characters beyond the basic multilingual plane.
        if (!preg_match('/^[^\x00-\x1f\x7f\x{10000}-\x{10ffff}]{1,' . $length . '}$/uD', $name)) {
            throw new DomainException("Der Name muss 1 bis $length Zeichen lang sein und darf keine Emojis oder Steuerzeichen enthalten.");
        }
        return $name;
    }

    private static function type(int $categoryId): string
    {
        return $categoryId . '_kat';
    }

    private static function withAddresses(array $redirect): array
    {
        return $redirect + [
            'alt' => '/' . $redirect['slug'] . '/',
            'neu' => $redirect['zielSlug'] === '' ? self::SHOP_PAGE : '/' . $redirect['zielSlug'] . '/',
        ];
    }

    /** @return array<int,array> Shop categories by ID in display order, with their path */
    private static function nodes(array $shopTree, string $prefix = ''): array
    {
        $nodes = [];
        foreach ($shopTree as $node) {
            $path = $prefix . $node['name'];
            $nodes[$node['id']] = array_diff_key($node, ['children' => true]) + ['pfad' => $path];
            $nodes += self::nodes($node['children'], $path . ErpCategories::PATH_SEPARATOR);
        }
        return $nodes;
    }

    private function loadShop(bool $lock = false): void
    {
        $shop = $this->database->fetchRow(
            'SELECT modulename, geloescht, artikelexport, einstellungen_json FROM shopexport WHERE id = :shop' . ($lock ? ' LOCK IN SHARE MODE' : ''),
            ['shop' => $this->shopId]
        );
        if (!$shop || $shop['modulename'] !== self::MODULE || (int) $shop['geloescht'] === 1) {
            throw new DomainException("Shop $this->shopId ist kein WooCommerce-Shop oder wurde geloescht.");
        }
        $fields = json_decode((string) $shop['einstellungen_json'], true)['felder'] ?? [];
        $this->treeActive = !empty($fields['shopCategoryTree']);
        if (!$lock) {
            $this->isSetUp = $this->coupling->isSetUp();
        }
        $this->coupled = $this->isSetUp && CategoryCoupling::enabled($shop);
        $this->replaces = ($fields['categorySyncMode'] ?? '') === 'replace';
        $this->exports = (int) $shop['artikelexport'] === 1;
    }

    /** Commands must not read without a lock before they hold all locks, because that fixes the snapshot. */
    private function transactional(callable $write, bool $commit = true): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            // Reads the decisions, which must not happen in the transaction before all locks are held.
            $this->loadShop();
            $this->database->beginTransaction();
            try {
                // Locked like in CategoryCoupling::enable(), so that the switches stay as they are.
                $this->loadShop(true);
                $result = $write();
                if ($commit) {
                    $this->database->commit();
                } else {
                    $this->database->rollBack();
                }
                return $result;
            } catch (Throwable $error) {
                if ($this->database->inTransaction()) {
                    $this->database->rollBack();
                }
                if ($attempt > 1 || !CategoryCoupling::isConflict($error)) {
                    throw $error;
                }
            }
        }
    }
}
