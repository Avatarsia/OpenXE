<?php
// SPDX-License-Identifier: AGPL-3.0-only

namespace Xentral\Components\WooCommerce;

use DomainException;
use JsonException;
use LengthException;
use mysqli_sql_exception;
use RuntimeException;
use Throwable;
use TypeError;
use Xentral\Components\Database\Exception\DatabaseExceptionInterface;

/**
 * Mirrors ERP main categories to shop categories and ERP subcategories to filter values. Only changes since the
 * last recorded ERP-derived state are applied, so deliberate differences in the shop survive.
 *
 * Public methods join an open transaction; the caller then has to roll it back if one of them throws.
 * Own transactions are repeated once after a conflict with another session.
 */
final class CategoryCoupling
{
    private const CONFIG_LIMIT = 65000;
    private const CONFIG_JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    private const ARTICLE_LIMIT = 200;
    private const ARTICLE_CHUNK = 500;
    private const NOTE_LIMIT = 200;
    private const NOTE_DAYS = 30;
    // Record changed since the snapshot, lock wait timeout, deadlock.
    private const CONFLICT_CODES = [1020, 1205, 1213];
    private const LINKED = 'verknuepft';
    private const RELEASED = 'freigegeben';
    private const BLOCKED_BY_DEFAULT = ['Einmalartikel', 'Dienstleistungen'];
    private const NOTE_NO_DECISIONS = 'Fuer die Kategorie-Kopplung sind keine Entscheidungen gespeichert. Es wurde nichts abgeglichen. Bitte erneut einschalten.';
    private const DELETED = 'geloescht';
    private const MOVED = 'verschoben';
    private const NODE_DELETED = 'shop';
    /**
     * umgezogen: earlier shop categories of a link that articles may still have because adopting is not finished.
     * zuletzt: what each ERP category last stood for in the shop. It stays as it is while the category is undecided.
     */
    private const DEFAULTS = ['haupt' => [], 'gesperrt' => [], 'namen' => [], 'ereignisse' => [], 'umgezogen' => [], 'zuletzt' => []];
    private const EMPTY_STATE = ['main' => [], 'filter' => []];

    private string $key;
    private ShopCategoryStore $store;
    private ErpCategories $erp;
    private bool $ownTransaction = false;
    private array $queueErrors = [];

    public function __construct(private $database, private int $shopId)
    {
        $this->key = 'woocommerce_category_coupling_' . $shopId;
        $this->store = new ShopCategoryStore($database, $shopId);
        $this->erp = new ErpCategories($database);
    }

    /** @param array $shop Row of shopexport */
    public static function enabled(array $shop): bool
    {
        $fields = json_decode((string) ($shop['einstellungen_json'] ?? ''), true)['felder'] ?? [];
        return !empty($fields['shopCategoryTree']) && !empty($fields['categoryCoupling']);
    }

    /** @return array{haupt:array<int,array{status:string,node:?int}>,gesperrt:list<int>,hinweise:list<string>} */
    public function state(): array
    {
        $coupling = $this->readCoupling();
        return [
            'haupt' => $coupling['haupt'],
            'gesperrt' => $coupling['gesperrt'],
            'hinweise' => $this->notes($coupling, $this->erp->tree(), $this->nodes()),
        ];
    }

    /** Whether the coupling has been set up. The setting alone may have been ticked in the shop form. */
    public function isSetUp(): bool
    {
        return self::enabled($this->shop()) && self::hasDecisions($this->readCoupling());
    }

    /**
     * Lets a caller decide on the current state before writing in the same transaction. Lock articles first.
     *
     * @return array{haupt:array<int,array{status:string,node:?int}>,gesperrt:list<int>,tree:array} tree: ERP categories
     */
    public function lock(): array
    {
        if (!$this->database->inTransaction()) {
            throw new RuntimeException('Eine Transaktion ist fuer den Sperrzugriff erforderlich.');
        }
        [$coupling, $tree] = $this->lockForChange();
        return ['haupt' => $coupling['haupt'], 'gesperrt' => $coupling['gesperrt'], 'tree' => $tree];
    }

    /** @return array{main:list<int>,filter:list<int>} Shop category IDs and ERP category IDs */
    public function project(array $erpIds): array
    {
        return self::projection($erpIds, $this->readCoupling(), $this->erp->tree(), $this->nodes());
    }

    /**
     * Contains suggestions until the coupling is enabled, afterwards the stored decisions.
     *
     * @return array{vorschlaege:list<array>,freigegeben:list<array>,offen:list<array>,gesperrt:list<array>,
     *     shop_offen:list<array>,abweichungen:list<array>,artikel_ohne_shopkategorie:int}
     */
    public function preview(): array
    {
        $coupling = $this->readCoupling();
        $enabled = self::enabled($this->shop()) && self::hasDecisions($coupling);
        $tree = $this->erp->tree();
        $nodes = $this->nodes();
        $nodesByName = [];
        foreach ($nodes as $id => $node) {
            $nodesByName[self::comparable($node['name'])][] = $id;
        }
        $parents = array_column($tree, 'parent', 'parent');

        $result = ['vorschlaege' => [], 'freigegeben' => [], 'offen' => [], 'gesperrt' => []];
        foreach ($tree as $id => $category) {
            $entry = ['erp' => $id, 'name' => $category['name'], 'pfad' => $category['pfad']];
            $main = self::isMain($tree, $id);
            if (in_array($id, $coupling['gesperrt'], true)
                || ($main && !$enabled && in_array($category['name'], self::BLOCKED_BY_DEFAULT, true))) {
                $coupling['gesperrt'][] = $id;
                $result['gesperrt'][] = $entry;
                continue;
            }
            $status = $coupling['haupt'][$id]['status'] ?? null;
            if (!$main || ($enabled && $status === self::LINKED)) {
                continue;
            }
            $matches = $nodesByName[self::comparable($category['name'])] ?? [];
            $node = $coupling['haupt'][$id]['node'] ?? (count($matches) === 1 ? $matches[0] : 0);
            if ($status === self::RELEASED) {
                $result['freigegeben'][] = $entry;
            } elseif (isset($nodes[$node])) {
                $result['vorschlaege'][] = $entry + ['shop' => $node, 'shop_name' => $nodes[$node]['name']];
            } elseif (!$enabled && isset($parents[$id])) {
                $result['freigegeben'][] = $entry;
            } else {
                $result['offen'][] = $entry;
            }
        }

        if (!$enabled) {
            $coupling['haupt'] = [];
            foreach ($result['vorschlaege'] as $link) {
                $coupling['haupt'][$link['erp']] = ['status' => self::LINKED, 'node' => $link['shop']];
            }
        }
        $used = [...array_column($coupling['haupt'], 'node'), ...array_column($result['vorschlaege'], 'shop')];
        $result['shop_offen'] = [];
        foreach ($nodes as $id => $node) {
            if (!in_array($id, $used, true)) {
                $result['shop_offen'][] = ['shop' => $id, 'name' => $node['name']];
            }
        }
        return $result + $this->deviations($coupling, $tree, $nodes);
    }

    /**
     * Records the current state of all articles as already taken into account. No shop category changes.
     *
     * @param array<int,int> $links ERP main category ID to shop category ID
     * @param list<int> $released
     * @param list<int> $blocked
     */
    public function enable(array $links, array $released, array $blocked): void
    {
        $this->transactional(function () use ($links, $released, $blocked): void {
            // Decoded as objects, so that {} and [] in other settings stay what they are.
            $settings = json_decode((string) $this->database->fetchValue(
                'SELECT einstellungen_json FROM shopexport WHERE id = :shop FOR UPDATE',
                ['shop' => $this->shopId]
            ));
            if (empty($settings->felder->shopCategoryTree)) {
                throw new DomainException('Die Kategorie-Kopplung erfordert den Shop-Kategorienbaum. Bitte zuerst in den Shop-Einstellungen einschalten.');
            }
            [$coupling, $tree, $nodes] = $this->lockAll();
            // The setting alone may have been ticked in the shop form.
            if (!empty($settings->felder->categoryCoupling) && self::hasDecisions($coupling)) {
                throw new DomainException('Die Kategorie-Kopplung ist bereits eingeschaltet.');
            }
            if ($nodes === []) {
                throw new DomainException('Der Shop-Kategorienbaum ist leer. Bitte zuerst die Kategorien aus WooCommerce uebernehmen.');
            }

            $coupling = self::DEFAULTS;
            foreach ($blocked as $id) {
                self::requireCategory($tree, (int) $id);
                $coupling['gesperrt'][] = (int) $id;
            }
            $coupling['gesperrt'] = self::idSet($coupling['gesperrt']);
            foreach ($links as $id => $node) {
                self::requireMain($tree, (int) $id, $coupling);
                self::requireNode($nodes, (int) $node);
                $coupling['haupt'][(int) $id] = ['status' => self::LINKED, 'node' => (int) $node];
            }
            foreach ($released as $id) {
                self::requireMain($tree, (int) $id, $coupling);
                if (($coupling['haupt'][(int) $id]['status'] ?? null) === self::LINKED) {
                    throw new DomainException('Die Hauptkategorie "' . $tree[(int) $id]['name'] . '" kann nicht zugleich verknuepft und freigegeben sein.');
                }
                $coupling['haupt'][(int) $id] = ['status' => self::RELEASED, 'node' => null];
            }
            $coupling['namen'] = array_column($tree, 'name', 'id');
            $coupling = self::remember($coupling, $tree, $nodes);

            $articles = $this->erp->ofAllArticles();
            [$entries, $damaged] = $this->entries(array_keys($articles), !$this->ownTransaction);
            if ($damaged !== []) {
                throw new DomainException('Beschaedigte Shop-Daten bei Artikel-ID ' . implode(', ', array_keys($damaged)) . '. Bitte zuerst korrigieren.');
            }
            foreach ($entries as $articleId => $entry) {
                $target = self::projection($articles[$articleId], $coupling, $tree, $nodes);
                if ($target !== self::stateOf($entry) || $target['filter'] !== ($entry['filters'] ?? [])) {
                    $this->writeState($articleId, $target);
                    $this->store->setFilters($articleId, $target['filter']);
                }
            }
            $this->writeCoupling($coupling);
            $settings->felder->categoryCoupling = '1';
            $this->database->perform('UPDATE shopexport SET einstellungen_json = :settings WHERE id = :shop', [
                'settings' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'shop' => $this->shopId,
            ]);
        });
    }

    /**
     * Links a main category, replacing its previous link.
     *
     * @param bool $adoptArticles Assign the existing ERP articles, otherwise leave them as they are in the shop
     * @return int Number of changed articles
     */
    public function link(int $erpId, int $nodeId, bool $adoptArticles): int
    {
        $this->setLink($erpId, $nodeId, $adoptArticles);
        return $adoptArticles ? $this->reconcile()['artikel'] : 0;
    }

    /** Same as link(), but existing articles follow with the next reconcile(). */
    public function setLink(int $erpId, int $nodeId, bool $adoptArticles): void
    {
        $this->transactional(function () use ($erpId, $nodeId, $adoptArticles): void {
            [$coupling, $tree, $nodes] = $this->lockForChange();
            self::requireMain($tree, $erpId, $coupling);
            self::requireNode($nodes, $nodeId);
            $next = $coupling;
            $next['haupt'][$erpId] = ['status' => self::LINKED, 'node' => $nodeId];
            unset($next['ereignisse'][$erpId], $next['umgezogen'][$erpId]);
            if ($adoptArticles) {
                $earlier = [...($coupling['umgezogen'][$erpId] ?? []), $coupling['haupt'][$erpId]['node'] ?? $nodeId];
                $earlier = self::idSet(array_diff($earlier, [$nodeId]));
                if ($earlier !== []) {
                    $next['umgezogen'][$erpId] = $earlier;
                }
                $this->rewriteStates(static function (array $state, array $erpIds, array $entry) use ($erpId, $next, $tree, $nodes): array {
                    // Forget what the shop lacks, otherwise articles left out by an earlier link would not be adopted.
                    $below = array_filter($erpIds, static fn (int $id): bool => in_array($erpId, self::mirroredPath($tree, $id, $next), true));
                    $added = self::projection($below, $next, $tree, $nodes);
                    $missing = self::difference($added, ['main' => $entry['categories'], 'filter' => $entry['filters'] ?? []]);
                    return self::difference($state, $missing);
                });
            } else {
                $this->acceptLinkChange($erpId, $coupling, $next, $tree, $nodes);
            }
            $this->writeCoupling($next);
        });
    }

    /** The shop category is created with the first visible product. */
    public function release(int $erpId): void
    {
        $this->transactional(function () use ($erpId): void {
            [$coupling, $tree] = $this->lockForChange();
            self::requireMain($tree, $erpId, $coupling);
            if (($coupling['haupt'][$erpId]['status'] ?? null) === self::LINKED) {
                throw new DomainException('Die Hauptkategorie "' . $tree[$erpId]['name'] . '" ist bereits verknuepft.');
            }
            $coupling['haupt'][$erpId] = ['status' => self::RELEASED, 'node' => null];
            unset($coupling['ereignisse'][$erpId]);
            $this->writeCoupling($coupling);
        });
    }

    /** Ends a link or a release. Articles keep their shop categories and filter values. */
    public function unlink(int $erpId): void
    {
        $this->requireEnabled();
        if (!isset($this->readCoupling()['haupt'][$erpId])) {
            throw new DomainException('Die ERP-Kategorie ' . $erpId . ' ist weder verknuepft noch freigegeben.');
        }
        // A deleted or moved main category must release its articles before the link is forgotten.
        $this->syncTree();
        $this->transactional(function () use ($erpId): void {
            [$coupling, $tree, $nodes] = $this->lockForChange();
            if (!isset($coupling['haupt'][$erpId])) {
                return;
            }
            $next = $coupling;
            unset($next['haupt'][$erpId], $next['ereignisse'][$erpId], $next['umgezogen'][$erpId]);
            $this->acceptLinkChange($erpId, $coupling, $next, $tree, $nodes);
            $this->writeCoupling($next);
        });
    }

    /** Blocks the category and everything below it. A link is kept for a later unblock(). */
    public function block(int $erpId): int
    {
        $this->setBlocked($erpId, true);
        return $this->reconcile()['artikel'];
    }

    public function unblock(int $erpId): int
    {
        $this->setBlocked($erpId, false);
        return $this->reconcile()['artikel'];
    }

    /** Same as block() and unblock(), but articles follow with the next reconcile(). */
    public function setBlocked(int $erpId, bool $blocked): void
    {
        $this->transactional(function () use ($erpId, $blocked): void {
            [$coupling, $tree] = $this->lockForChange();
            if ($blocked) {
                self::requireCategory($tree, $erpId);
                $coupling['gesperrt'][] = $erpId;
                unset($coupling['ereignisse'][$erpId]);
            } else {
                $coupling['gesperrt'] = array_diff($coupling['gesperrt'], [$erpId]);
            }
            $coupling['gesperrt'] = self::idSet($coupling['gesperrt']);
            $this->writeCoupling($coupling);
        });
    }

    /**
     * Runs an ERP tree change that the shop must not follow: the new names and the changed targets of the articles
     * count as already taken into account. Assignments that were pending before stay pending.
     */
    public function changeErpOnly(callable $change): void
    {
        $this->transactional(function () use ($change): void {
            [$coupling, $before, $nodes] = $this->lockForChange();
            $change();
            $after = $this->erp->tree(true);
            $this->rewriteStates(static function (array $state, array $erpIds) use ($coupling, $before, $after, $nodes): array {
                $old = self::projection($erpIds, $coupling, $before, $nodes);
                $new = self::projection($erpIds, $coupling, $after, $nodes);
                $ended = self::difference(
                    self::held($erpIds, $state, $coupling, $before, $nodes),
                    self::held($erpIds, $state, $coupling, $after, $nodes)
                );
                if ($old === $new && $ended === self::EMPTY_STATE) {
                    return $state;
                }
                $accepted = array_filter($erpIds, static fn (int $id): bool
                    => self::difference(self::projection([$id], $coupling, $before, $nodes), $state) === self::EMPTY_STATE);
                $state = self::difference($state, self::difference(self::union($old, $ended), $new));
                return self::union($state, self::projection($accepted, $coupling, $after, $nodes));
            });
            foreach (array_intersect_key($after, $before) as $id => $category) {
                if ($category['name'] !== $before[$id]['name']) {
                    $coupling['namen'][$id] = $category['name'];
                }
            }
            $this->writeCoupling(self::remember($coupling, $after, $nodes));
        });
    }

    /**
     * Takes a changed assignment into account without touching the shop. What undecided categories stand for is
     * still to be removed later, if the article had them before.
     *
     * @param list<int> $former ERP categories of the article before the change
     */
    public function acceptAssignment(int $articleId, array $former): void
    {
        $this->transactional(function () use ($articleId, $former): void {
            $erpIds = $this->erp->ofArticle($articleId, true);
            [$coupling, $tree, $nodes] = $this->lockForChange();
            $state = $this->store->couplingState($articleId, true);
            $last = self::lastKnown(array_intersect($former, $erpIds), $coupling, $tree, $nodes);
            $state = self::union(self::projection($erpIds, $coupling, $tree, $nodes), self::common($last, $state));
            $this->store->setCouplingState($articleId, $state['main'], $state['filter']);
        });
    }

    /**
     * Ends what removed ERP categories stood for, even if the article now only has undecided ones.
     *
     * @param list<int> $removed
     * @return array{main:list<int>,filter:list<int>} To be removed from the shop, because no other category justifies it
     */
    public function endAssignment(int $articleId, array $removed): array
    {
        return $this->transactional(function () use ($articleId, $removed): array {
            $erpIds = $this->erp->ofArticle($articleId, true);
            [$coupling, $tree, $nodes] = $this->lockForChange();
            $dropped = self::difference(
                self::projection($removed, $coupling, $tree, $nodes),
                self::justified($erpIds, $coupling, $tree, $nodes)
            );
            $state = $this->store->couplingState($articleId, true);
            $next = self::difference($state, $dropped);
            if ($next !== $state) {
                $this->store->setCouplingState($articleId, $next['main'], $next['filter']);
            }
            return $dropped;
        });
    }

    /**
     * @param list<int> $erpIds
     * @return array<int,list<int>> Shop categories by the ERP category that justifies them or did so until it became undecided
     */
    public function reasons(array $erpIds): array
    {
        $coupling = $this->readCoupling();
        $tree = $this->erp->tree();
        $nodes = $this->nodes();
        $reasons = [];
        foreach ($erpIds as $id) {
            $reasons[$id] = self::justified([$id], $coupling, $tree, $nodes)['main'];
        }
        return array_filter($reasons);
    }

    /** Follows renamed, moved and deleted ERP categories and creates released shop categories. */
    public function reconcileTree(): void
    {
        $this->requireEnabled();
        $this->syncTree();
    }

    /** @return bool Whether shop categories or filter values of the article changed */
    public function reconcileArticle(int $articleId): bool
    {
        return $this->transactional(fn (): bool => $this->applyArticle($articleId));
    }

    /**
     * Every article has its own transaction unless one is already open.
     *
     * @return array{artikel:int,offen:int,hinweise:list<string>,fehler:array<int,string>}
     */
    public function reconcile(): array
    {
        $this->requireEnabled();
        $created = $this->syncTree();
        $coupling = $this->readCoupling();
        if (!self::hasDecisions($coupling)) {
            return ['artikel' => 0, 'offen' => 0, 'hinweise' => [self::NOTE_NO_DECISIONS], 'fehler' => []];
        }
        $tree = $this->erp->tree();
        $nodes = $this->nodes();
        $articles = $this->erp->ofAllArticles();
        // Compare without locks: only a difference justifies creating and locking an article entry.
        [$entries, $errors] = $this->entries(array_keys($articles));
        $first = $later = [];
        foreach ($entries as $articleId => $entry) {
            $target = self::target($articles[$articleId], self::stateOf($entry), $coupling, $tree, $nodes);
            if ($target === self::stateOf($entry)) {
                continue;
            }
            // A shop category created in this run must not stay empty because of other pending articles.
            if (array_intersect($created, $target['main']) !== []) {
                $first[] = $articleId;
            } else {
                $later[] = $articleId;
            }
        }

        $pending = [...$first, ...$later];
        if (count($pending) > self::ARTICLE_LIMIT) {
            $visible = $this->visibleArticles();
            $pending = [...array_intersect($pending, $visible), ...array_diff($pending, $visible)];
        }
        $joined = $this->database->inTransaction();
        $changed = $done = 0;
        foreach ($pending as $position => $articleId) {
            if ($done >= self::ARTICLE_LIMIT) {
                break;
            }
            unset($pending[$position]);
            try {
                $changed += (int) $this->reconcileArticle($articleId);
                $done++;
            } catch (Throwable $error) {
                if ($joined) {
                    throw $error;
                }
                $errors[$articleId] = RefundStatusService::sanitizeError($error->getMessage()) ?: 'Unbekannter Fehler.';
                if (ShopCategoryExporter::isTransientFailure($error)) {
                    // Do not wait for the same lock or connection once per article; the order import comes next.
                    break;
                }
            }
        }
        if ($coupling['umgezogen'] !== [] && $pending === [] && $errors === []) {
            $this->transactional(function () use ($coupling): void {
                // Another command may have changed a link in the meantime.
                [$current, $tree, $nodes] = $this->lockForChange();
                if ($current === $coupling) {
                    $this->writeCoupling(self::remember(array_replace($coupling, ['umgezogen' => []]), $tree, $nodes));
                }
            });
        }
        return ['artikel' => $changed, 'offen' => count($pending), 'hinweise' => $this->notes($coupling, $tree, $nodes), 'fehler' => $errors];
    }

    /** @return bool Whether the article is assigned to the shop and therefore queued */
    public function queueTransfer(int $articleId): bool
    {
        return $this->transactional(fn (): bool => $this->queue($articleId));
    }

    /** @return int Number of queued products. Those that failed are left out, see queueErrors(). */
    public function queueAll(): int
    {
        $this->queueErrors = [];
        $queued = 0;
        foreach ($this->visibleArticles() as $articleId) {
            try {
                $queued += (int) $this->queueTransfer($articleId);
            } catch (Throwable $error) {
                if ($this->database->inTransaction()) {
                    throw $error;
                }
                $this->queueErrors[$articleId] = RefundStatusService::sanitizeError($error->getMessage()) ?: 'Unbekannter Fehler.';
            }
        }
        return $queued;
    }

    /** @return array<int,string> Errors of the last queueAll() by article ID */
    public function queueErrors(): array
    {
        return $this->queueErrors;
    }

    private function queue(int $articleId): bool
    {
        // Locks the article before its assignment.
        $assigned = ShopAssignment::isAssigned($this->database, $articleId, $this->shopId);
        $this->store->invalidateArticleExport($articleId);
        if ($assigned) {
            $params = ['shop' => $this->shopId, 'article' => $articleId];
            $this->database->perform('DELETE FROM shopexport_artikeluebertragen WHERE shop = :shop AND artikel = :article', $params);
            $this->database->perform('INSERT INTO shopexport_artikeluebertragen (shop, artikel) VALUES (:shop, :article)', $params);
        }
        return $assigned;
    }

    private function applyArticle(int $articleId): bool
    {
        // Lock article and assignments before the tree. A plain read in between would fix the snapshot too early.
        if (!$this->erp->isMainArticle($articleId, true)) {
            return false;
        }
        $erpIds = $this->erp->ofArticle($articleId, true);
        $this->database->fetchAll(
            'SELECT id FROM artikel_onlineshops WHERE artikel = :article AND shop = :shop FOR UPDATE',
            ['article' => $articleId, 'shop' => $this->shopId]
        );
        [$coupling, $tree, $nodes] = $this->lockForChange();
        if (!self::hasDecisions($coupling)) {
            return false;
        }
        // Without any category for the shop, no new entry is needed.
        $create = self::projection($erpIds, $coupling, $tree, $nodes) !== self::EMPTY_STATE;
        $entry = $this->store->lockArticleState($articleId, $create);
        $old = self::stateOf($entry);
        $target = self::target($erpIds, $old, $coupling, $tree, $nodes);
        if ($target === $old) {
            return false;
        }

        $categories = $entry['categories'];
        $filters = $entry['filters'] ?? [];
        $kept = self::keptNodes($erpIds, $old, $coupling, $tree, $nodes);
        $newCategories = self::change(
            $categories,
            array_diff($old['main'], $target['main'], $kept),
            array_diff($target['main'], $old['main'])
        );
        $newFilters = self::idSet(self::change(
            $filters,
            array_diff($old['filter'], $target['filter']),
            array_diff($target['filter'], $old['filter'])
        ));
        if ($newCategories !== $categories) {
            $this->store->assign($articleId, $newCategories);
        }
        $this->store->setFilters($articleId, $newFilters);
        $this->store->setCouplingState($articleId, $target['main'], $target['filter']);
        if ($newCategories === $categories && $newFilters === $filters) {
            return false;
        }
        $this->queue($articleId);
        return true;
    }

    /** @return list<int> Shop categories created in this run */
    private function syncTree(): array
    {
        $coupling = $this->readCoupling();
        if (!self::hasDecisions($coupling)) {
            // A lost entry must not be taken for the decision to remove everything.
            return [];
        }
        $tree = $this->erp->tree();
        // Includes deleted categories, whose value may still be set for a product in the shop only.
        $renamed = array_filter(
            $coupling['namen'],
            static fn (string $name, int $id): bool => ($tree[$id]['name'] ?? null) !== $name,
            ARRAY_FILTER_USE_BOTH
        );
        if ($renamed !== []) {
            // Queue before taking the tree lock. The new names are stored afterwards, so an interrupted run starts over.
            foreach ($this->entries(array_keys($this->erp->ofAllArticles()))[0] as $articleId => $entry) {
                if (array_intersect_key($renamed, array_flip($entry['filters'] ?? [])) !== []) {
                    $this->queueTransfer($articleId);
                }
            }
        }
        return $this->transactional(fn (): array => $this->syncLinks($coupling, $tree));
    }

    /** @return list<int> Shop categories created in this run */
    private function syncLinks(array $expected, array $tree): array
    {
        [$coupling, , $nodes] = $this->lockForChange();
        if ($coupling !== $expected) {
            // Another run or command was faster, so the given tree may be outdated. The next run continues.
            return [];
        }
        $treeChanged = false;
        $links = self::endedLinks($coupling, $tree, $nodes);
        if ($links !== []) {
            // Release the articles all at once: after this transaction the reason for keeping their category is gone.
            $this->rewriteStates(static function (array $state, array $erpIds) use ($coupling, $tree, $nodes, $links): array {
                $kept = array_intersect(self::keptNodes($erpIds, $state, $coupling, $tree, $nodes), array_merge(...array_values($links)));
                $released = array_diff($kept, self::target($erpIds, $state, $coupling, $tree, $nodes)['main']);
                // Deleted along with the category itself, so no later decision about another one may remove it.
                $deleted = array_diff_key(array_intersect_key($links, array_flip($erpIds)), $tree);
                $deleted = array_diff(array_merge(...array_values($deleted)), self::justified($erpIds, $coupling, $tree, $nodes)['main']);
                return self::difference($state, ['main' => [...$released, ...$deleted], 'filter' => []]);
            });
        }
        foreach ($coupling['haupt'] as $id => $link) {
            if (self::isMain($tree, $id)) {
                continue;
            }
            unset($coupling['haupt'][$id], $coupling['umgezogen'][$id]);
            if ($link['status'] !== self::LINKED) {
                continue;
            }
            $label = '"' . ($tree[$id]['name'] ?? $coupling['namen'][$id] ?? '') . '" (' . $id . ')';
            $nodeName = $nodes[$link['node']]['name'] ?? '';
            if (isset($tree[$id])) {
                $note = "Die verknuepfte Hauptkategorie $label ist jetzt eine Unterkategorie. Ihre Verknuepfung mit der Shop-Kategorie \"$nodeName\" wurde beendet, die Artikel bleiben dort.";
            } elseif ($this->deleteUnusedNode($link['node'], $coupling, $nodes)) {
                unset($nodes[$link['node']]);
                $treeChanged = true;
                $note = "Die verknuepfte Hauptkategorie $label wurde geloescht. Die leere Shop-Kategorie \"$nodeName\" wurde mitgeloescht.";
            } else {
                $note = "Die verknuepfte Hauptkategorie $label wurde geloescht. Die Shop-Kategorie \"$nodeName\" und ihre Artikel bleiben bestehen.";
            }
            $coupling = self::withEvent($coupling, $id, isset($tree[$id]) ? self::MOVED : self::DELETED, $note);
        }

        foreach ($coupling['haupt'] as $id => $link) {
            if ($link['status'] !== self::LINKED) {
                continue;
            }
            $name = ProductFilterExporter::plain($tree[$id]['name']);
            if (!isset($nodes[$link['node']])) {
                unset($coupling['haupt'][$id], $coupling['umgezogen'][$id]);
                $coupling = self::withEvent($coupling, $id, self::NODE_DELETED,
                    "Die Shop-Kategorie der Hauptkategorie \"$name\" ($id) wurde geloescht. Die Verknuepfung wurde beendet, bitte neu entscheiden.");
            } elseif (($coupling['namen'][$id] ?? $tree[$id]['name']) !== $tree[$id]['name'] && $nodes[$link['node']]['name'] !== $name
                && self::linkCount($coupling, $link['node']) === 1) {
                $this->store->rename($link['node'], $name);
                $this->store->markExportInvalidationPending($link['node']);
                $treeChanged = true;
            }
        }

        $created = [];
        foreach ($this->releasedWithProduct($coupling, $tree) as $id) {
            $created[] = $node = $this->store->create(ProductFilterExporter::plain($tree[$id]['name']));
            $coupling['haupt'][$id] = ['status' => self::LINKED, 'node' => $node];
            $nodes[$node] = ['name' => $tree[$id]['name'], 'parent' => 0];
            $treeChanged = true;
        }
        if ($treeChanged) {
            $this->store->markTreeSyncPending();
        }
        $coupling['namen'] = array_column($tree, 'name', 'id');
        $coupling['ereignisse'] = self::currentEvents($coupling, $tree);
        $coupling = self::remember($coupling, $tree, $nodes);
        if ($coupling !== $expected) {
            $this->writeCoupling($coupling);
        }
        return $created;
    }

    /** @return list<int> Released main categories that have a visible product */
    private function releasedWithProduct(array $coupling, array $tree): array
    {
        $released = array_filter($coupling['haupt'], static fn (array $link): bool => $link['status'] === self::RELEASED);
        if ($released === []) {
            return [];
        }
        $found = [];
        foreach (array_intersect_key($this->erp->ofAllArticles(), array_flip($this->visibleArticles())) as $erpIds) {
            foreach ($erpIds as $id) {
                $path = self::mirroredPath($tree, $id, $coupling);
                if ($path !== []) {
                    $found[end($path)] = true;
                }
            }
        }
        return array_keys(array_intersect_key($released, $found));
    }

    private function deleteUnusedNode(int $nodeId, array $coupling, array $nodes): bool
    {
        if (!isset($nodes[$nodeId]) || self::linkCount($coupling, $nodeId) > 0
            || in_array($nodeId, array_column($nodes, 'parent'), true)) {
            return false;
        }
        try {
            if ($this->store->articlesIn($nodeId) !== []) {
                return false;
            }
            $this->store->delete($nodeId);
            return true;
        } catch (JsonException | TypeError | LengthException) {
            // A damaged article entry leaves open whether the category is empty; a full redirect list must not lose it.
            return false;
        }
    }

    /** @return list<int> From the category up to its main category, or empty if it must not reach the shop */
    private static function mirroredPath(array $tree, int $id, array $coupling): array
    {
        $path = ErpCategories::path($tree, $id);
        return $path['complete'] && array_intersect($path['ids'], $coupling['gesperrt']) === [] ? $path['ids'] : [];
    }

    private static function projection(array $erpIds, array $coupling, array $tree, array $nodes): array
    {
        $main = $filter = [];
        foreach ($erpIds as $id) {
            $path = self::mirroredPath($tree, (int) $id, $coupling);
            if ($path === []) {
                continue;
            }
            $node = $coupling['haupt'][array_pop($path)]['node'] ?? 0;
            if (isset($nodes[$node])) {
                $main[] = $node;
                array_push($filter, ...$path);
            }
        }
        return ['main' => self::idSet($main), 'filter' => self::idSet($filter)];
    }

    /** Whether nobody decided yet if the category may reach the shop, also because its main category is missing. */
    private static function isUndecided(array $tree, int $id, array $coupling, array $nodes): bool
    {
        $path = ErpCategories::path($tree, $id);
        if (!isset($tree[$id]) || array_intersect($path['ids'], $coupling['gesperrt']) !== []) {
            return false;
        }
        $link = $path['complete'] ? $coupling['haupt'][end($path['ids'])] ?? null : null;
        return $link === null || ($link['status'] === self::LINKED && !isset($nodes[$link['node']]));
    }

    private static function remember(array $coupling, array $tree, array $nodes): array
    {
        $last = [];
        foreach ($tree as $id => $category) {
            if (self::isUndecided($tree, $id, $coupling, $nodes)) {
                $known = $coupling['zuletzt'][$id] ?? self::EMPTY_STATE;
            } else {
                $known = self::projection([$id], $coupling, $tree, $nodes);
                if ($known['main'] !== []) {
                    $main = ErpCategories::path($tree, $id)['ids'];
                    $known['main'] = self::idSet([...$known['main'], ...($coupling['umgezogen'][end($main)] ?? [])]);
                }
            }
            if ($known['main'] !== []) {
                $last[$id] = $known;
            }
        }
        $coupling['zuletzt'] = $last;
        return $coupling;
    }

    /** What the undecided ones of the given categories stood for before. */
    private static function lastKnown(array $erpIds, array $coupling, array $tree, array $nodes): array
    {
        $last = self::EMPTY_STATE;
        foreach ($erpIds as $id) {
            if (isset($coupling['zuletzt'][$id]) && self::isUndecided($tree, $id, $coupling, $nodes)) {
                $last = self::union($last, $coupling['zuletzt'][$id]);
            }
        }
        return $last;
    }

    private static function justified(array $erpIds, array $coupling, array $tree, array $nodes): array
    {
        return self::union(self::projection($erpIds, $coupling, $tree, $nodes), self::lastKnown($erpIds, $coupling, $tree, $nodes));
    }

    /**
     * Part of the recorded state that stays until undecided categories are decided. An article that has no others
     * keeps everything except filter values of deleted or blocked categories.
     */
    private static function held(array $erpIds, array $state, array $coupling, array $tree, array $nodes): array
    {
        $existing = array_filter($erpIds, static fn (int $id): bool => isset($tree[$id]));
        $undecided = array_filter($existing, static fn (int $id): bool => self::isUndecided($tree, $id, $coupling, $nodes));
        if ($undecided === []) {
            return self::EMPTY_STATE;
        }
        $held = count($undecided) === count($existing) ? $state
            : self::common(self::lastKnown($undecided, $coupling, $tree, $nodes), $state);
        $held['filter'] = array_values(array_filter($held['filter'], static fn (int $id): bool => isset($tree[$id])
            && array_intersect(ErpCategories::path($tree, $id)['ids'], $coupling['gesperrt']) === []));
        return $held;
    }

    /** State that the article should have now, based on its recorded one. */
    private static function target(array $erpIds, array $state, array $coupling, array $tree, array $nodes): array
    {
        return self::union(
            self::projection($erpIds, $coupling, $tree, $nodes),
            self::held($erpIds, $state, $coupling, $tree, $nodes)
        );
    }

    /**
     * Links whose ERP category is no longer a main category or whose shop category is gone. Blocked categories
     * are left out: their articles have to leave the shop category in any case.
     *
     * @return array<int,list<int>> Current and earlier shop categories by ERP category
     */
    private static function endedLinks(array $coupling, array $tree, array $nodes): array
    {
        $ended = [];
        foreach ($coupling['haupt'] as $id => $link) {
            if ($link['status'] === self::LINKED && (!self::isMain($tree, $id) || !isset($nodes[$link['node']]))
                && !in_array($id, $coupling['gesperrt'], true)) {
                $ended[$id] = [$link['node'], ...($coupling['umgezogen'][$id] ?? [])];
            }
        }
        return $ended;
    }

    /**
     * Shop categories that an article would lose only because a category was deleted or moved, not because
     * its own assignment changed. They stay in the shop.
     */
    private static function keptNodes(array $erpIds, array $old, array $coupling, array $tree, array $nodes): array
    {
        $ended = self::endedLinks($coupling, $tree, $nodes);
        $kept = [];
        $anchored = false;
        foreach ($erpIds as $id) {
            $path = ErpCategories::path($tree, $id);
            $anchored = $anchored || $path['complete'];
            if (array_intersect($path['ids'], $coupling['gesperrt']) === []) {
                $kept += array_intersect_key($ended, array_flip($path['ids']));
            }
        }
        // Without any valid category left, the assignment may have been removed together with the category.
        foreach ($old['filter'] as $id) {
            if ((!$anchored || in_array($id, $erpIds, true)) && !isset($tree[$id]) && !in_array($id, $coupling['gesperrt'], true)) {
                return $old['main'];
            }
        }
        return array_merge(...array_values($anchored ? $kept : $ended));
    }

    /**
     * Takes a changed link into account without touching the shop, also for articles that have not followed an
     * earlier change of the link yet. Unrelated pending ERP changes stay pending.
     */
    private function acceptLinkChange(int $erpId, array $before, array $after, array $tree, array $nodes): void
    {
        $others = $after;
        unset($others['haupt'][$erpId]);
        $this->rewriteStates(static function (array $state, array $erpIds) use ($erpId, $before, $after, $others, $tree, $nodes): array {
            $old = self::projection($erpIds, $before, $tree, $nodes);
            foreach ($erpIds as $id) {
                if (in_array($erpId, self::mirroredPath($tree, $id, $before), true)) {
                    array_push($old['main'], ...($before['umgezogen'][$erpId] ?? []));
                }
            }
            $new = self::projection($erpIds, $after, $tree, $nodes);
            $state = self::difference($state, self::difference($old, $new));
            // What was only kept until this decision belongs to the shop from now on.
            $ended = self::difference(
                self::held($erpIds, $state, $before, $tree, $nodes),
                self::target($erpIds, $state, $after, $tree, $nodes)
            );
            $added = self::difference($new, self::projection($erpIds, $others, $tree, $nodes));
            return self::union(self::difference($state, $ended), $added);
        });
    }

    /** @param callable(array, list<int>, array): array $rewrite Receives state, ERP categories and stored entry */
    private function rewriteStates(callable $rewrite): void
    {
        $articles = $this->erp->ofAllArticles();
        foreach ($this->entries(array_keys($articles), !$this->ownTransaction)[0] as $articleId => $entry) {
            $state = self::stateOf($entry);
            $next = $rewrite($state, $articles[$articleId], $entry);
            if ($next !== $state) {
                $this->writeState($articleId, $next);
            }
        }
    }

    private function writeState(int $articleId, array $state): void
    {
        // Materializes the row first; writing an empty state to an absent row would lock the index gap for all shops.
        $this->store->couplingState($articleId, true);
        $this->store->setCouplingState($articleId, $state['main'], $state['filter']);
    }

    /**
     * Stored entries by article ID. A damaged entry must not affect the others.
     *
     * @param bool $lock Needed for writing within a joined transaction, whose snapshot may be outdated
     * @return array{0:array<int,array>,1:array<int,string>} Entries and errors
     */
    public function entries(array $articleIds, bool $lock = false): array
    {
        $entries = $errors = [];
        foreach (array_chunk($articleIds, self::ARTICLE_CHUNK) as $chunk) {
            try {
                $entries += $this->store->articleStates($chunk, $lock);
                continue;
            } catch (JsonException | TypeError) {
                // Find the damaged ones below.
            }
            foreach ($chunk as $articleId) {
                try {
                    $entries += $this->store->articleStates([$articleId], $lock);
                } catch (JsonException | TypeError $error) {
                    $errors[$articleId] = 'Beschaedigter Shop-Eintrag: ' . $error->getMessage();
                }
            }
        }
        return [$entries, $errors];
    }

    private function deviations(array $coupling, array $tree, array $nodes): array
    {
        $articles = $this->erp->ofAllArticles();
        $visible = array_flip($this->visibleArticles());
        $labels = $this->database->fetchAssoc('SELECT id, nummer, name_de FROM artikel WHERE geloescht = 0');
        $deviations = [];
        $uncategorized = 0;
        foreach ($this->entries(array_keys($articles))[0] as $articleId => $entry) {
            $target = self::projection($articles[$articleId], $coupling, $tree, $nodes)['main'];
            $actual = self::idSet($entry['categories']);
            if (isset($visible[$articleId]) && $actual === []) {
                $uncategorized++;
            }
            if ($actual !== $target) {
                $deviations[] = [
                    'artikel' => $articleId,
                    'nummer' => (string) ($labels[$articleId]['nummer'] ?? ''),
                    'name' => (string) ($labels[$articleId]['name_de'] ?? ''),
                    'sichtbar' => isset($visible[$articleId]),
                    'ist' => $actual,
                    'soll' => $target,
                ];
            }
        }
        return ['abweichungen' => $deviations, 'artikel_ohne_shopkategorie' => $uncategorized];
    }

    /** @return list<int> Main articles assigned to the shop and not inactive */
    public function visibleArticles(): array
    {
        return array_map('intval', $this->database->fetchCol(
            'SELECT a.id FROM artikel AS a WHERE a.geloescht = 0 AND COALESCE(a.variante, 0) = 0'
            . " AND COALESCE(a.variante_von, 0) = 0 AND a.inaktiv IN ('', '0') AND "
            . ShopAssignment::assignedSql('a', (string) $this->shopId) . ' ORDER BY a.id'
        ));
    }

    /** @return array<int,array{name:string,parent:int}> */
    private function nodes(?array $shopTree = null): array
    {
        $nodes = [];
        $collect = static function (array $children) use (&$nodes, &$collect): void {
            foreach ($children as $node) {
                $nodes[$node['id']] = ['name' => $node['name'], 'parent' => $node['parent']];
                $collect($node['children']);
            }
        };
        $collect($shopTree ?? $this->store->tree());
        return $nodes;
    }

    /** @return list<string> Recorded events, then everything that currently needs attention */
    private function notes(array $coupling, array $tree, array $nodes): array
    {
        $affected = $this->undecidedProducts($coupling, $tree, $nodes);
        $notes = array_map(static fn (array $event): string => $event['text'], self::currentEvents($coupling, $tree));
        $cycles = $orphans = [];
        foreach ($tree as $id => $category) {
            if (self::isMain($tree, $id)) {
                if (!isset($coupling['haupt'][$id]) && !in_array($id, $coupling['gesperrt'], true)) {
                    $notes[$id] ??= 'Fuer die Hauptkategorie ' . self::labels($tree, [$id]) . ' ist noch nicht festgelegt, ob sie in den Shop darf. Betroffen: '
                        . self::productCount($affected[$id] ?? 0) . '.';
                }
                continue;
            }
            $path = ErpCategories::path($tree, $id);
            if ($path['complete']) {
                continue;
            }
            $last = end($path['ids']);
            if (!isset($tree[$last])) {
                $orphans[] = $id;
            } elseif ($tree[$last]['parent'] === $id) {
                // Only members of a cycle lead back to themselves; the smallest ID stands for the cycle.
                $cycles[min($path['ids'])] ??= $path['ids'];
            }
        }
        foreach ($cycles as $ids) {
            $notes[] = 'Diese ERP-Kategorien sind sich gegenseitig untergeordnet und werden nicht gespiegelt: ' . self::labels($tree, $ids) . '.';
        }
        if ($orphans !== []) {
            $notes[] = 'Diese ERP-Kategorien liegen unter einer geloeschten Kategorie und werden nicht gespiegelt: ' . self::labels($tree, $orphans) . '.';
        }
        return array_slice(array_values($notes), 0, self::NOTE_LIMIT);
    }

    /** @return array<int,int> Number of visible products by undecided main category */
    private function undecidedProducts(array $coupling, array $tree, array $nodes): array
    {
        $undecided = array_filter(array_keys($tree), static fn (int $id): bool
            => self::isMain($tree, $id) && self::isUndecided($tree, $id, $coupling, $nodes));
        if ($undecided === []) {
            return [];
        }
        $affected = [];
        foreach (array_intersect_key($this->erp->ofAllArticles(), array_flip($this->visibleArticles())) as $erpIds) {
            $mains = [];
            foreach ($erpIds as $id) {
                $path = self::mirroredPath($tree, $id, $coupling);
                $mains[] = end($path);
            }
            foreach (array_intersect($undecided, $mains) as $id) {
                $affected[$id] = ($affected[$id] ?? 0) + 1;
            }
        }
        return $affected;
    }

    public static function productCount(int $count): string
    {
        return $count . ($count === 1 ? ' sichtbares Produkt' : ' sichtbare Produkte');
    }

    private static function labels(array $tree, array $ids): string
    {
        return implode(', ', array_map(static fn (int $id): string => '"' . $tree[$id]['name'] . '" (' . $id . ')', $ids));
    }

    /** Events that are recent and not outdated by a restored main category. */
    private static function currentEvents(array $coupling, array $tree): array
    {
        $oldest = date('Y-m-d', strtotime('-' . self::NOTE_DAYS . ' days'));
        return array_filter($coupling['ereignisse'], static fn (array $event, int $id): bool => $event['datum'] >= $oldest
            && !($event['grund'] === self::DELETED && isset($tree[$id]))
            && !($event['grund'] === self::MOVED && self::isMain($tree, $id)), ARRAY_FILTER_USE_BOTH);
    }

    private static function hasDecisions(array $coupling): bool
    {
        return $coupling['haupt'] !== [] || $coupling['gesperrt'] !== [];
    }

    private static function withEvent(array $coupling, int $erpId, string $reason, string $text): array
    {
        unset($coupling['ereignisse'][$erpId]);
        $coupling['ereignisse'][$erpId] = ['grund' => $reason, 'datum' => date('Y-m-d'), 'text' => $text];
        $coupling['ereignisse'] = array_slice($coupling['ereignisse'], -self::NOTE_LIMIT, null, true);
        return $coupling;
    }

    private static function linkCount(array $coupling, int $nodeId): int
    {
        return count(array_keys(array_column($coupling['haupt'], 'node'), $nodeId, true));
    }

    private static function isMain(array $tree, int $id): bool
    {
        return isset($tree[$id]) && $tree[$id]['parent'] === 0;
    }

    private static function requireCategory(array $tree, int $id): void
    {
        if (!isset($tree[$id])) {
            throw new DomainException('Die ERP-Kategorie ' . $id . ' wurde nicht gefunden.');
        }
    }

    private static function requireMain(array $tree, int $id, array $coupling): void
    {
        self::requireCategory($tree, $id);
        if (!self::isMain($tree, $id)) {
            throw new DomainException('"' . $tree[$id]['pfad'] . '" ist keine Hauptkategorie. Nur Hauptkategorien werden verknuepft oder freigegeben.');
        }
        if (in_array($id, $coupling['gesperrt'], true)) {
            throw new DomainException('Die Hauptkategorie "' . $tree[$id]['name'] . '" ist fuer den Shop gesperrt.');
        }
    }

    private static function requireNode(array $nodes, int $id): void
    {
        if (!isset($nodes[$id])) {
            throw new DomainException('Die Shop-Kategorie ' . $id . ' wurde nicht gefunden.');
        }
    }

    private static function comparable(string $name): string
    {
        return mb_strtolower(ProductFilterExporter::plain($name), 'UTF-8');
    }

    private static function stateOf(array $entry): array
    {
        return $entry['coupling'] ?? self::EMPTY_STATE;
    }

    private static function difference(array $state, array $remove): array
    {
        return [
            'main' => array_values(array_diff($state['main'], $remove['main'])),
            'filter' => array_values(array_diff($state['filter'], $remove['filter'])),
        ];
    }

    private static function union(array $state, array $add): array
    {
        return [
            'main' => self::idSet([...$state['main'], ...$add['main']]),
            'filter' => self::idSet([...$state['filter'], ...$add['filter']]),
        ];
    }

    private static function common(array $state, array $other): array
    {
        return [
            'main' => array_values(array_intersect($state['main'], $other['main'])),
            'filter' => array_values(array_intersect($state['filter'], $other['filter'])),
        ];
    }

    private static function change(array $current, array $remove, array $add): array
    {
        return array_values(array_unique([...array_diff($current, $remove), ...$add]));
    }

    private static function idSet(array $ids): array
    {
        $ids = array_unique($ids);
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function shop(): array
    {
        return $this->database->fetchRow('SELECT einstellungen_json FROM shopexport WHERE id = :shop', ['shop' => $this->shopId]);
    }

    private function requireEnabled(): void
    {
        if (!self::enabled($this->shop())) {
            throw new DomainException('Die Kategorie-Kopplung ist fuer diesen Shop nicht eingeschaltet.');
        }
    }

    /** @return array{0:array,1:array,2:array} Coupling, ERP tree and shop categories, read after taking the locks */
    private function lockForChange(): array
    {
        $current = $this->lockAll();
        $this->requireEnabled();
        return $current;
    }

    /** Always locks the coupling before the tree. */
    private function lockAll(): array
    {
        // Within a joined transaction a plain read may return an outdated snapshot. An own one starts after the locks.
        $tree = $this->ownTransaction ? null : $this->erp->tree(true);
        // Materialize an absent row before the locking read to avoid locking its index gap.
        $this->database->perform(
            'INSERT INTO konfiguration (name, wert, adresse, firma) VALUES (:name, :wert, 0, 0)'
            . ' ON DUPLICATE KEY UPDATE name = VALUES(name)',
            ['name' => $this->key, 'wert' => '{}']
        );
        $coupling = $this->readCoupling(true);
        $nodes = $this->nodes($this->store->lockTree());
        return [$coupling, $tree ?? $this->erp->tree(), $nodes];
    }

    private function readCoupling(bool $forUpdate = false): array
    {
        $json = $this->database->fetchValue(
            'SELECT wert FROM konfiguration WHERE name = :name' . ($forUpdate ? ' FOR UPDATE' : ''),
            ['name' => $this->key]
        );
        return array_replace(self::DEFAULTS, json_decode($json ?: '{}', true, 512, JSON_THROW_ON_ERROR));
    }

    /** Called after lockAll(), so the row exists. */
    private function writeCoupling(array $coupling): void
    {
        ksort($coupling['haupt'], SORT_NUMERIC);
        $json = json_encode($coupling, self::CONFIG_JSON_FLAGS);
        if (strlen($json) >= self::CONFIG_LIMIT) {
            throw new LengthException('WooCommerce-Konfiguration ' . $this->key . ' ist zu gross (muss unter 65000 Bytes bleiben).');
        }
        $this->database->perform('UPDATE konfiguration SET wert = :wert WHERE name = :name', ['wert' => $json, 'name' => $this->key]);
    }

    private function transactional(callable $write): mixed
    {
        if ($this->database->inTransaction()) {
            return $write();
        }
        for ($attempt = 1; ; $attempt++) {
            $this->database->beginTransaction();
            $this->ownTransaction = true;
            try {
                $result = $write();
                $this->database->commit();
                return $result;
            } catch (Throwable $error) {
                if ($this->database->inTransaction()) {
                    $this->database->rollBack();
                }
                if ($attempt > 1 || !self::isConflict($error)) {
                    throw $error;
                }
            } finally {
                $this->ownTransaction = false;
            }
        }
    }

    /** Whether repeating the whole transaction once can help. */
    public static function isConflict(Throwable $error): bool
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if (($cause instanceof mysqli_sql_exception || $cause instanceof DatabaseExceptionInterface)
                && in_array((int) $cause->getCode(), self::CONFLICT_CODES, true)) {
                return true;
            }
        }
        return false;
    }
}
