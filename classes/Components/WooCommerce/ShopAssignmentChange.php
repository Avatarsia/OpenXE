<?php
// SPDX-License-Identifier: AGPL-3.0-only

namespace Xentral\Components\WooCommerce;

use Throwable;

/** Applies a change of article-to-shop assignments and hides products that are no longer assigned. */
final class ShopAssignmentChange
{
    public const HIDE_QUEUED = 'hide_queued';
    public const STILL_VISIBLE = 'still_visible';
    public const ASSIGNED = 'assigned';
    public const UNCHANGED = 'unchanged';

    public function __construct(private $database)
    {
    }

    /** Whether the shop hides products after their assignment has been removed. */
    public static function hidesUnassigned(array $shop): bool
    {
        if (($shop['modulename'] ?? '') !== 'shopimporter_woocommerce' || !empty($shop['geloescht'])) {
            return false;
        }
        $settings = json_decode((string) ($shop['einstellungen_json'] ?? ''), true);
        return !empty($settings['felder']['visibilitySync']);
    }

    /**
     * Joins an open transaction, otherwise uses its own.
     *
     * @param list<int> $shopIds All shops whose assignment $mutate may change.
     * @param callable $mutate Receives the database and writes the assignment.
     * @return array{result: mixed, shops: array<int, string>}
     */
    public function run(int $articleId, array $shopIds, callable $mutate): array
    {
        $shopIds = array_values(array_unique(array_map('intval', $shopIds)));
        sort($shopIds, SORT_NUMERIC);
        $ownTransaction = !$this->database->inTransaction();
        if ($ownTransaction) {
            $this->database->beginTransaction();
        }
        try {
            // Lock article and assignments before the visibility queue, in the same order as its drain.
            $before = [];
            foreach ($shopIds as $shopId) {
                $before[$shopId] = ShopAssignment::isAssigned($this->database, $articleId, $shopId);
            }
            $result = $mutate($this->database);
            $after = [];
            foreach ($shopIds as $shopId) {
                $this->clearLegacyReference($articleId, $shopId);
                $after[$shopId] = ShopAssignment::isAssigned($this->database, $articleId, $shopId);
            }
            $shops = [];
            foreach ($shopIds as $shopId) {
                $shops[$shopId] = $this->applyVisibility($articleId, $shopId, $before[$shopId], $after[$shopId]);
            }
            if ($ownTransaction) {
                $this->database->commit();
            }
            return ['result' => $result, 'shops' => $shops];
        } catch (Throwable $error) {
            if ($ownTransaction && $this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $error;
        }
    }

    /** A legacy reference would keep the article assigned without an active assignment row. */
    private function clearLegacyReference(int $articleId, int $shopId): void
    {
        $params = ['article' => $articleId, 'shop' => $shopId];
        if ($this->database->fetchValue(
            'SELECT id FROM artikel_onlineshops WHERE artikel = :article AND shop = :shop AND aktiv = 1 LIMIT 1 FOR UPDATE',
            $params
        )) {
            return;
        }
        $this->database->perform(
            'UPDATE artikel SET shop = IF(shop = :shop, 0, shop), shop2 = IF(shop2 = :shop2, 0, shop2),'
            . ' shop3 = IF(shop3 = :shop3, 0, shop3) WHERE id = :article',
            $params + ['shop2' => $shopId, 'shop3' => $shopId]
        );
    }

    private function applyVisibility(int $articleId, int $shopId, bool $before, bool $after): string
    {
        if ($before === $after) {
            return self::UNCHANGED;
        }
        $queue = new VisibilityQueue($this->database, $shopId);
        if ($after) {
            (new ShopCategoryStore($this->database, $shopId))->invalidateArticleExport($articleId);
            if (isset($queue->pending()[$articleId])) {
                $queue->cancel($articleId);
            }
            return self::ASSIGNED;
        }
        $shop = $this->database->fetchRow(
            'SELECT modulename, geloescht, einstellungen_json FROM shopexport WHERE id = :shop',
            ['shop' => $shopId]
        );
        if (!$shop || !self::hidesUnassigned($shop)) {
            return self::STILL_VISIBLE;
        }
        $sku = $this->database->fetchValue(
            'SELECT ' . ArticleDataRepository::SHOP_SKU_SQL . ' FROM artikel AS a WHERE a.id = :article',
            ['article' => $articleId, 'shop' => $shopId]
        );
        $queue->enqueue($articleId, (string) $sku);
        return self::HIDE_QUEUED;
    }
}
