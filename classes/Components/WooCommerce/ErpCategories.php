<?php
// SPDX-License-Identifier: AGPL-3.0-only

namespace Xentral\Components\WooCommerce;

/** Reads the ERP categories and their articles. Variants follow their main article and are never listed. */
final class ErpCategories
{
    public const PATH_SEPARATOR = ' > ';

    private const MAIN_ARTICLE_SQL = 'geloescht = 0 AND COALESCE(variante, 0) = 0 AND COALESCE(variante_von, 0) = 0';

    public function __construct(private $database)
    {
    }

    /** @return array<int,array{id:int,name:string,parent:int,pfad:string}> Without deleted categories, ordered by ID. */
    public function tree(bool $lock = false): array
    {
        $tree = [];
        foreach ($this->database->fetchAll(
            'SELECT id, bezeichnung, parent FROM artikelkategorien WHERE geloescht <> 1 ORDER BY id'
            . ($lock ? ' LOCK IN SHARE MODE' : '')
        ) as $row) {
            $id = (int) $row['id'];
            $tree[$id] = ['id' => $id, 'name' => (string) $row['bezeichnung'], 'parent' => (int) $row['parent'], 'pfad' => ''];
        }
        foreach (array_keys($tree) as $id) {
            $names = [];
            foreach (self::path($tree, $id)['ids'] as $step) {
                if (isset($tree[$step])) {
                    array_unshift($names, $tree[$step]['name']);
                }
            }
            $tree[$id]['pfad'] = implode(self::PATH_SEPARATOR, $names);
        }
        return $tree;
    }

    /**
     * Categories from the given one up to its main category. The path is incomplete if it ends at a missing
     * parent, whose ID is then the last one, or if the categories are parents of each other.
     *
     * @return array{ids:list<int>,complete:bool}
     */
    public static function path(array $tree, int $id): array
    {
        $ids = [];
        while ($id !== 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
            if (!isset($tree[$id])) {
                break;
            }
            $id = $tree[$id]['parent'];
        }
        return ['ids' => $ids, 'complete' => $id === 0 && $ids !== []];
    }

    /** Variants and deleted articles are not main articles. */
    public function isMainArticle(int $articleId, bool $forUpdate = false): bool
    {
        return (bool) $this->database->fetchValue(
            'SELECT id FROM artikel WHERE id = :article AND ' . self::MAIN_ARTICLE_SQL . ($forUpdate ? ' FOR UPDATE' : ''),
            ['article' => $articleId]
        );
    }

    /**
     * References as stored, so they may point to deleted categories. Empty for variants and deleted articles.
     *
     * @return list<int>
     */
    public function ofArticle(int $articleId, bool $forUpdate = false): array
    {
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $type = $this->database->fetchValue(
            'SELECT typ FROM artikel WHERE id = :article AND ' . self::MAIN_ARTICLE_SQL . $lock,
            ['article' => $articleId]
        );
        if ($type === false) {
            return [];
        }
        $ids = $this->database->fetchCol(
            'SELECT kategorie FROM artikelbaum_artikel WHERE artikel = :article' . $lock,
            ['article' => $articleId]
        );
        return self::idList([self::categoryOfType((string) $type), ...$ids]);
    }

    /** @return array<int,list<int>> Same as ofArticle() for every main article, including those without a category. */
    public function ofAllArticles(): array
    {
        $articles = [];
        foreach ($this->database->fetchAll('SELECT id, typ FROM artikel WHERE ' . self::MAIN_ARTICLE_SQL . ' ORDER BY id') as $row) {
            $articles[(int) $row['id']] = [self::categoryOfType((string) $row['typ'])];
        }
        foreach ($this->database->fetchAll('SELECT artikel, kategorie FROM artikelbaum_artikel') as $row) {
            if (isset($articles[(int) $row['artikel']])) {
                $articles[(int) $row['artikel']][] = $row['kategorie'];
            }
        }
        return array_map(self::idList(...), $articles);
    }

    /** @param string $type artikel.typ; 0 if it does not name a category */
    public static function categoryOfType(string $type): int
    {
        return preg_match('/^([0-9]+)_kat$/D', $type, $match) ? (int) $match[1] : 0;
    }

    private static function idList(array $ids): array
    {
        $ids = array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
