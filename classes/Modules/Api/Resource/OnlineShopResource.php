<?php

namespace Xentral\Modules\Api\Resource;

use Xentral\Components\Database\SqlQuery\SelectQuery;
use Xentral\Components\WooCommerce\ShopAssignmentChange;
use Xentral\Modules\Api\Resource\Result\CollectionResult;

/**
 * REST v1 Resource listing the configured online shops (`shopexport`).
 * The table contains credentials, therefore only fixed columns are returned.
 */
class OnlineShopResource extends AbstractResource
{
    const TABLE_NAME = 'shopexport';

    protected function configure()
    {
        $this->setTableName(self::TABLE_NAME);
    }

    /**
     * Filters, sorting, columns and includes are ignored: the generic filter accepts any
     * column name and would allow guessing credentials.
     */
    public function getList(
        array $filter = [],
        array $sorting = [],
        array $columns = [],
        array $includes = [],
        $page = 1,
        $paging = 20
    ) {
        $result = parent::getList([], [], [], [], $page, $paging);
        $shops = array_map(static fn (array $shop): array => [
            'id' => $shop['id'],
            'bezeichnung' => $shop['bezeichnung'],
            'aktiv' => $shop['aktiv'],
            'modulename' => $shop['modulename'],
            'ausblenden_aktiv' => ShopAssignmentChange::hidesUnassigned($shop) ? 1 : 0,
            'abgleich_aktiv' => ShopAssignmentChange::syncsAutomatically($shop) ? 1 : 0,
            'export_aktiv' => (int)$shop['artikelexport'] === 1 ? 1 : 0,
        ], $result->getData());

        return new CollectionResult($shops, $result->getPagination());
    }

    /**
     * @return SelectQuery
     */
    protected function selectAllQuery()
    {
        return $this->db->select()
            ->cols([
                's.id', 's.bezeichnung', 's.aktiv', 's.modulename', 's.geloescht', 's.einstellungen_json',
                's.cronjobaktiv', 's.demomodus', 's.artikelexport',
            ])
            ->from(self::TABLE_NAME . ' AS s')
            ->where('s.geloescht <> 1')
            ->orderBy(['s.id']);
    }

    protected function selectOneQuery()
    {
        return false;
    }

    protected function selectIdsQuery()
    {
        return false;
    }

    protected function insertQuery()
    {
        return false;
    }

    protected function updateQuery()
    {
        return false;
    }

    protected function deleteQuery()
    {
        return false;
    }
}
