<?php

namespace Xentral\Modules\Api\Resource;

use Xentral\Components\Database\SqlQuery\SelectQuery;

class SalesPriceResource extends AbstractResource
{
    const TABLE_NAME = 'verkaufspreise';

    /**
     * Change only the validity end of one existing, non-deleted price.
     *
     * @param int   $id
     * @param array $input
     * @return \Xentral\Modules\Api\Resource\Result\ItemResult
     */
    public function editValidity($id, array $input)
    {
        if (array_keys($input) !== ['gueltig_bis']) {
            throw new \Xentral\Modules\Api\Exception\InvalidArgumentException('Expected only gueltig_bis');
        }
        $date = $input['gueltig_bis'];
        if ($date !== null && (!is_string($date)
            || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $date)
            || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4)))) {
            throw new \Xentral\Modules\Api\Exception\InvalidArgumentException('Invalid gueltig_bis date');
        }
        $date = $date === null ? '0000-00-00' : $date;
        $this->db->beginTransaction();
        try {
            $row = $this->db->fetchRow(
                'SELECT id FROM verkaufspreise WHERE id = :id AND geloescht <> 1 FOR UPDATE',
                ['id' => $id]
            );
            if (empty($row)) {
                throw new \Xentral\Modules\Api\Exception\ResourceNotFoundException();
            }
            $this->db->perform(
                'UPDATE verkaufspreise SET gueltig_bis = :gueltig_bis WHERE id = :id AND geloescht <> 1',
                ['id' => $id, 'gueltig_bis' => $date]
            );
            $this->db->commit();
        } catch (\Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }

        return new \Xentral\Modules\Api\Resource\Result\ItemResult([
            'id' => (int)$id, 'gueltig_bis' => $date,
        ]);
    }

    protected function configure()
    {
        $this->setTableName(self::TABLE_NAME);

        $this->registerFilterParams([
            'waehrung' => 'vp.waehrung',
            'artikel' => 'vp.artikel =',
            'projekt' => 'vp.projekt =',
            'adresse' => 'vp.adresse =',
            'gruppe' => 'vp.gruppe =',
            'firma' => 'vp.firma =',
        ]);

        $this->registerSortingParams([
            'preis' => 'vp.preis',
            'menge' => 'vp.ab_menge',
            'vpe_menge' => 'vp.vpe_menge',
            'projekt' => 'k.projekt',
        ]);

        /*$this->registerValidationRules([
            'id' => 'not_present',
            'bezeichnung' => 'required|unique:artikelkategorien,bezeichnung',
            'next_number' => 'numeric',
            'projekt' => 'numeric',
            'parent' => 'numeric',
            'externenummer' => 'numeric',
            'geloescht' => 'in:0,1',
        ]);*/

        /*$this->registerIncludes([
            'projekte' => [
                'key'      => 'projekt',
                'resource' => ProjectResource::class,
                'columns'  => [
                    'p.id',
                    'p.name',
                    'p.abkuerzung',
                    'p.beschreibung',
                    'p.farbe',
                ],
            ],
        ]);*/
    }

    /**
     * @return SelectQuery
     */
    protected function selectAllQuery()
    {
        return $this->db
            ->select()
            ->cols([
                'vp.id',
                'vp.artikel',
                'vp.objekt',
                'vp.projekt',
                'vp.adresse',
                'vp.preis',
                'vp.waehrung',
                'vp.ab_menge',
                'vp.vpe',
                'vp.vpe_menge',
                'vp.angelegt_am',
                'vp.gueltig_ab',
                'vp.gueltig_bis',
                'vp.bemerkung',
                'vp.firma',
                'vp.kundenartikelnummer',
                'vp.nichtberechnet',
            ])
            ->from(self::TABLE_NAME . ' AS vp')
            ->where('vp.geloescht <> 1');
    }

    /**
     * @return SelectQuery
     */
    protected function selectOneQuery()
    {
        return $this->selectAllQuery()->where('vp.id = :id');
    }

    /**
     * @return SelectQuery
     */
    protected function selectIdsQuery()
    {
        return $this->selectAllQuery()->where('vp.id IN (:ids)');
    }

    /**
     * @return false
     */
    protected function insertQuery()
    {
        return false;
    }

    /**
     * @return false
     */
    protected function updateQuery()
    {
        return false;
    }

    /**
     * @return false
     */
    protected function deleteQuery()
    {
        return false;
    }
}
