<?php

namespace Xentral\Modules\Api\Resource;

use Throwable;
use Xentral\Components\Database\SqlQuery\DeleteQuery;
use Xentral\Components\Database\SqlQuery\InsertQuery;
use Xentral\Components\Database\SqlQuery\SelectQuery;
use Xentral\Components\Database\SqlQuery\UpdateQuery;
use Xentral\Components\WooCommerce\ShopAssignmentChange;
use Xentral\Modules\Api\Exception\BadRequestException;
use Xentral\Modules\Api\Exception\ResourceNotFoundException;
use Xentral\Modules\Api\Resource\Result\ItemResult;

/**
 * REST v1 Resource for OpenXE's article-to-onlineshop assignments
 * (`artikel_onlineshops`, Reiter "Onlineshop").
 *
 * Writes return `shop_sync`, the effect on the product in the shop:
 * hide_queued, hide_waiting, hide_manual, still_visible, transfer_queued, transfer_waiting or unchanged.
 */
class ArticleOnlineShopResource extends AbstractResource
{
    const TABLE_NAME = 'artikel_onlineshops';

    private const WRITABLE_COLUMNS = [
        'artikel', 'shop', 'aktiv', 'ausartikel', 'lagerkorrekturwert', 'pseudolager',
        'autolagerlampe', 'restmenge', 'lieferzeitmanuell', 'pseudopreis', 'autoabgeleicherlaubt',
    ];

    protected function configure()
    {
        $this->setTableName(self::TABLE_NAME);

        $this->registerFilterParams([
            'artikel' => 'ao.artikel =',
            'shop'    => 'ao.shop =',
            'aktiv'   => 'ao.aktiv =',
        ]);

        $this->registerSortingParams([
            'id'      => 'ao.id',
            'artikel' => 'ao.artikel',
            'shop'    => 'ao.shop',
            'aktiv'   => 'ao.aktiv',
        ]);

        $this->registerValidationRules([
            'id'                   => 'not_present',
            'artikel'              => 'required|numeric|db_value:artikel,id',
            'shop'                 => 'required|numeric|db_value:shopexport,id',
            'aktiv'                => 'in:0,1',
            'ausartikel'           => 'in:0,1',
            'lagerkorrekturwert'   => 'numeric',
            'autolagerlampe'       => 'in:0,1',
            'restmenge'            => 'in:0,1',
            'autoabgeleicherlaubt' => 'in:0,1',
        ]);
    }

    public function insert($inputVars, $inputMapping = null)
    {
        $this->validateData($inputVars);

        return $this->change((int)$inputVars['artikel'], [(int)$inputVars['shop']],
            fn () => parent::insert($inputVars, $inputMapping), $this->isRemoval($inputVars));
    }

    public function edit($id, $inputVars, $inputMapping = null)
    {
        $this->validateData($inputVars, $id);
        $row = $this->assignmentRow($id);
        if ((int)$inputVars['artikel'] !== $row['artikel']) {
            throw new BadRequestException('Der Artikel einer Shop-Zuordnung kann nicht geaendert werden.');
        }

        return $this->change($row['artikel'], [(int)$inputVars['shop'], $row['shop']],
            function () use ($id, $row, $inputVars, $inputMapping) {
                $this->expectUnchangedRow($id, $row);
                return parent::edit($id, $inputVars, $inputMapping);
            }, $this->isRemoval($inputVars));
    }

    public function delete($id)
    {
        $row = $this->assignmentRow($id);

        return $this->change($row['artikel'], [$row['shop']], function () use ($id, $row) {
            $this->expectUnchangedRow($id, $row);
            $this->db->perform($this->deleteQuery()->getStatement(), ['id' => $id]);
            return new ItemResult(['id' => $id]);
        }, true);
    }

    /** Writes of other fields must not touch the visibility of the product. */
    private function isRemoval(array $inputVars): bool
    {
        return isset($inputVars['aktiv']) && (int)$inputVars['aktiv'] === 0;
    }

    /**
     * @param int      $articleId
     * @param int[]    $shopIds The first shop is the one reported in `shop_sync`.
     * @param callable $write   Writes the assignment and returns an ItemResult.
     * @param bool     $remove  Hide the product in the first shop even if it was not assigned before.
     *
     * @return ItemResult
     */
    private function change(int $articleId, array $shopIds, callable $write, bool $remove): ItemResult
    {
        // No plain read before the locks: it would fix the snapshot of the transaction too early.
        $this->rejectVariant($articleId);
        $this->db->beginTransaction();
        try {
            $change = (new ShopAssignmentChange($this->db))->run($articleId, $shopIds, $write, $remove ? [$shopIds[0]] : []);
            foreach ($change['shops'] as $shopId => $outcome) {
                $this->updateTransfer($articleId, $shopId, $outcome);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            if ($error instanceof \InvalidArgumentException || $error instanceof \LengthException) {
                // Raised when the product cannot be queued for hiding; the assignment stays as it was.
                throw new BadRequestException('Shop-Zuordnung nicht geaendert: ' . $error->getMessage());
            }
            throw $error;
        }
        $sync = $change['shops'][$shopIds[0]];
        if ($sync === ShopAssignmentChange::ASSIGNED) {
            $exports = $this->db->fetchValue('SELECT artikelexport FROM shopexport WHERE id = :shop', ['shop' => $shopIds[0]]);
            $sync = (int)$exports === 1 ? 'transfer_queued' : 'transfer_waiting';
        }
        $result = new ItemResult($change['result']->getData() + ['shop_sync' => $sync]);
        $result->setSuccess(true);

        return $result;
    }

    /** The next article export publishes an assigned product; an outdated transfer must not assign it again. */
    private function updateTransfer(int $articleId, int $shopId, string $outcome): void
    {
        if ($outcome === ShopAssignmentChange::UNCHANGED) {
            return;
        }
        $params = ['shop' => $shopId, 'article' => $articleId];
        $this->db->perform('DELETE FROM shopexport_artikeluebertragen WHERE shop = :shop AND artikel = :article', $params);
        if ($outcome === ShopAssignmentChange::ASSIGNED) {
            $this->db->perform('INSERT INTO shopexport_artikeluebertragen (shop, artikel) VALUES (:shop, :article)', $params);
        }
    }

    private function assignmentRow($id, bool $lock = false): array
    {
        $row = $this->db->fetchRow(
            'SELECT artikel, shop FROM artikel_onlineshops WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''),
            ['id' => (int)$id]
        );
        if (empty($row)) {
            throw new ResourceNotFoundException('Resource not found');
        }

        return array_map('intval', $row);
    }

    private function expectUnchangedRow($id, array $row): void
    {
        if ($this->assignmentRow($id, true) !== $row) {
            throw new BadRequestException('Die Shop-Zuordnung hat sich geaendert. Bitte neu laden.');
        }
    }

    /** Variants are exported by their main article and follow its assignment. */
    private function rejectVariant(int $articleId): void
    {
        $article = $this->db->fetchRow(
            'SELECT a.variante, a.variante_von, main.nummer FROM artikel AS a
            LEFT JOIN artikel AS main ON main.id = a.variante_von WHERE a.id = :id',
            ['id' => $articleId]
        );
        if (!empty($article['variante']) || (int)($article['variante_von'] ?? 0) > 0) {
            throw new BadRequestException(
                trim('Die Shop-Zuordnung der Variante folgt dem Hauptartikel ' . ($article['nummer'] ?? '')) . '.'
            );
        }
    }

    /**
     * @return SelectQuery
     */
    protected function selectAllQuery()
    {
        return $this->db->select()
            ->cols([
                'ao.id',
                'ao.artikel',
                'ao.shop',
                'ao.aktiv',
                'ao.ausartikel',
                'ao.lagerkorrekturwert',
                'ao.pseudolager',
                'ao.autolagerlampe',
                'ao.restmenge',
                'ao.lieferzeitmanuell',
                'ao.pseudopreis',
                'ao.autoabgeleicherlaubt',
            ])
            ->from(self::TABLE_NAME . ' AS ao');
    }

    /**
     * @return SelectQuery
     */
    protected function selectOneQuery()
    {
        return $this->selectAllQuery()->where('ao.id = :id');
    }

    /**
     * @return SelectQuery
     */
    protected function selectIdsQuery()
    {
        return $this->selectAllQuery()->where('ao.id IN (:ids)');
    }

    /**
     * @return InsertQuery
     */
    protected function insertQuery()
    {
        return $this->db->insert()
            ->into(self::TABLE_NAME)
            ->set('pseudolager', "''")
            ->set('lieferzeitmanuell', "''")
            ->set('last_article_hash', "''");
    }

    protected function mapInputData($inputVars, $inputMapping = null)
    {
        // Keep the ID added by AbstractResource::edit() for the WHERE binding.
        $routeId = array_intersect_key($inputVars, ['id' => true]);
        $mappedInput = parent::mapInputData($inputVars, $inputMapping);

        return $routeId + array_intersect_key($mappedInput, array_flip(self::WRITABLE_COLUMNS));
    }

    /**
     * @return UpdateQuery
     */
    protected function updateQuery()
    {
        return $this->db->update()
            ->table(self::TABLE_NAME)
            ->where('id = :id');
    }

    /**
     * @return DeleteQuery
     */
    protected function deleteQuery()
    {
        return $this->db->delete()
            ->from(self::TABLE_NAME)
            ->where('id = :id');
    }
}
