<?php
// SPDX-License-Identifier: AGPL-3.0-only

namespace Xentral\Components\WooCommerce;

use Automattic\WooCommerce\HttpClient\HttpClientException;
use RuntimeException;

/** Writes filter values as terms of the global attribute "Produktart". Use one instance per export run. */
final class ProductFilterExporter
{
    private const NAME = 'Produktart';
    private const SLUG = 'pa_produktart';

    /** 0 if the shop does not have the attribute yet, null before the first lookup. */
    private ?int $attributeId = null;

    public function __construct(private $client)
    {
    }

    /**
     * WooCommerce replaces the whole attribute list, so all other attributes are sent back as they were read.
     *
     * @param list<string> $values Empty removes the filter from the product
     * @return bool Whether the product was written
     */
    public function assign(int $productId, array $values): bool
    {
        $values = self::normalize($values);
        $product = (array) $this->client->get('products/' . $productId);
        if (!is_array($product['attributes'] ?? null)) {
            throw new RuntimeException('Ungueltige WooCommerce-Produktantwort ohne Merkmale.');
        }
        $attributes = array_map(static fn ($attribute): array => (array) $attribute, $product['attributes']);
        if ($values === [] && array_filter(array_column($attributes, 'id')) === []) {
            return false;
        }

        $this->attributeId ??= $this->findAttribute();
        if ($values !== [] && $this->attributeId === 0) {
            $this->attributeId = $this->createAttribute();
        }
        $current = $others = [];
        foreach ($attributes as $attribute) {
            $id = (int) ($attribute['id'] ?? 0);
            if ($id !== 0 && $id === $this->attributeId) {
                $current[] = $attribute;
            } else {
                $others[] = $attribute;
            }
        }
        if ($values === [] ? $current === [] : self::matches($current, $values)) {
            return false;
        }
        if ($values !== []) {
            $others[] = ['id' => $this->attributeId, 'visible' => false, 'variation' => false, 'options' => $values];
        }
        $this->client->put('products/' . $productId, ['attributes' => $others]);
        return true;
    }

    private static function matches(array $current, array $values): bool
    {
        return count($current) === 1 && empty($current[0]['variation'])
            && self::normalize((array) ($current[0]['options'] ?? [])) === $values;
    }

    /** WooCommerce returns term names encoded, but finds an existing term by its plain name. */
    private static function normalize(array $values): array
    {
        $names = [];
        foreach ($values as $value) {
            $name = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // WordPress also collapses whitespace in term names.
            $names[] = trim(preg_replace('/[\r\n\t ]+/', ' ', $name));
        }
        $names = array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
        sort($names, SORT_STRING);
        return $names;
    }

    private function findAttribute(): int
    {
        $seen = [];
        for ($page = 1; ; $page++) {
            $rows = $this->client->get('products/attributes', ['per_page' => 100, 'page' => $page]);
            if (!is_array($rows)) {
                throw new RuntimeException('Ungueltige WooCommerce-Merkmalsliste.');
            }
            $known = count($seen);
            foreach ($rows as $row) {
                $row = (array) $row;
                $id = (int) ($row['id'] ?? 0);
                if ($id > 0 && ($row['slug'] ?? null) === self::SLUG) {
                    return $id;
                }
                $seen[$id] = true;
            }
            // Versions without paging return the same complete list for every page.
            if (count($rows) < 100 || count($seen) === $known) {
                return 0;
            }
        }
    }

    private function createAttribute(): int
    {
        try {
            $created = (array) $this->client->post('products/attributes', [
                'name' => self::NAME, 'slug' => self::SLUG, 'has_archives' => false,
            ]);
        } catch (HttpClientException $error) {
            // A parallel run may have created it, or the response to our own request was lost.
            return $this->findAttribute() ?: throw $error;
        }
        $id = (int) ($created['id'] ?? 0);
        if ($id <= 0 || ($created['slug'] ?? null) !== self::SLUG) {
            throw new RuntimeException('WooCommerce-Merkmal ' . self::NAME . ' konnte nicht angelegt werden.');
        }
        return $id;
    }
}
