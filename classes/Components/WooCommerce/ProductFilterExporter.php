<?php
// SPDX-License-Identifier: AGPL-3.0-only

namespace Xentral\Components\WooCommerce;

use Automattic\WooCommerce\HttpClient\HttpClientException;
use Normalizer;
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

    /** Recognizes the filter in a product response without another request. Older versions send no slug. */
    public static function isFilter(array $attribute): bool
    {
        return (int) ($attribute['id'] ?? 0) > 0
            && (isset($attribute['slug']) ? $attribute['slug'] === self::SLUG : ($attribute['name'] ?? null) === self::NAME);
    }

    /**
     * WooCommerce replaces the whole attribute list, so all other attributes are sent back as they were read.
     * It also keeps using a term that differs only in case or accents, which is then renamed.
     *
     * @param list<string> $values Empty removes the filter from the product
     * @param list<string> $knownNames Names of all ERP subcategories. A term spelled like one of them is never renamed,
     *     otherwise two categories with equal names would rename it back and forth.
     * @return bool Whether the product or a term was written
     */
    public function assign(int $productId, array $values, array $knownNames = []): bool
    {
        $values = self::normalize($values);
        $attributes = self::attributes($this->client->get('products/' . $productId));
        if ($values === [] && array_filter(array_column($attributes, 'id')) === []) {
            return false;
        }

        $this->attributeId ??= $this->findAttribute();
        if ($values !== [] && $this->attributeId === 0) {
            $this->attributeId = $this->createAttribute();
        }
        [$current, $others] = $this->split($attributes);
        $wanted = self::byTerm($values);
        $write = $values === [] ? $current !== [] : !self::matches($current, $wanted);
        if ($write) {
            if ($values !== []) {
                $others[] = ['id' => $this->attributeId, 'visible' => false, 'variation' => false, 'options' => array_values($wanted)];
            }
            $response = $this->client->put('products/' . $productId, ['attributes' => $others]);
            [$current] = $values === [] ? [[]] : $this->split(self::attributes($response));
        }
        $renamed = $values !== [] && $this->correctSpelling(self::options($current), $wanted, self::normalize([...$values, ...$knownNames]));
        return $write || $renamed;
    }

    private static function attributes($product): array
    {
        $attributes = ((array) $product)['attributes'] ?? null;
        if (!is_array($attributes)) {
            throw new RuntimeException('Ungueltige WooCommerce-Produktantwort ohne Merkmale.');
        }
        return array_map(static fn ($attribute): array => (array) $attribute, $attributes);
    }

    /** @return array{0:list<array>,1:list<array>} Entries of the filter and all others */
    private function split(array $attributes): array
    {
        $current = $others = [];
        foreach ($attributes as $attribute) {
            $id = (int) ($attribute['id'] ?? 0);
            if ($id !== 0 && $id === $this->attributeId) {
                $current[] = $attribute;
            } else {
                $others[] = $attribute;
            }
        }
        return [$current, $others];
    }

    private static function options(array $current): array
    {
        return self::normalize((array) ($current[0]['options'] ?? []));
    }

    /** @param array<string,string> $wanted */
    private static function matches(array $current, array $wanted): bool
    {
        $options = self::options($current);
        $terms = self::byTerm($options);
        return count($current) === 1 && empty($current[0]['variation']) && count($options) === count($terms)
            && array_diff_key($terms, $wanted) === [] && array_diff_key($wanted, $terms) === [];
    }

    /**
     * @param array<string,string> $wanted
     * @param list<string> $valid Spellings that stay as they are
     * @return bool Whether a term was renamed
     */
    private function correctSpelling(array $options, array $wanted, array $valid): bool
    {
        $renames = $unknown = [];
        foreach ($options as $option) {
            $term = self::term($option);
            if (!isset($wanted[$term])) {
                $unknown[] = $option;
                continue;
            }
            if (!in_array($option, $valid, true)) {
                $renames[] = [$option, $wanted[$term]];
            }
            unset($wanted[$term]);
        }
        // WooCommerce considers more names equal than term() does. With a single one left it is clear which is meant.
        if (count($wanted) === 1 && count($unknown) === 1) {
            if (!in_array($unknown[0], $valid, true)) {
                $renames[] = [$unknown[0], reset($wanted)];
            }
            $wanted = [];
        }
        $problems = array_map(static fn (string $name): string => 'WooCommerce hat den Wert "' . $name . '" nicht uebernommen.', array_values($wanted));
        $terms = $renames === [] ? [] : $this->terms();
        $renamed = false;
        foreach ($renames as [$old, $new]) {
            $matches = array_keys(array_filter($terms, static fn (string $name): bool => self::term($name) === self::term($old)));
            if (count($matches) !== 1) {
                $problems[] = 'Der Wert "' . $new . '" heisst im Shop "' . $old . '" und ist dort nicht eindeutig. Bitte in WooCommerce umbenennen.';
                continue;
            }
            $this->client->put('products/attributes/' . $this->attributeId . '/terms/' . $matches[0], ['name' => $new]);
            $renamed = true;
        }
        if ($problems !== []) {
            throw new RuntimeException(implode(' ', $problems));
        }
        return $renamed;
    }

    /** WooCommerce returns term names encoded, but finds an existing term by its plain name. */
    private static function normalize(array $values): array
    {
        $names = array_map(self::plain(...), $values);
        $names = array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
        sort($names, SORT_STRING);
        return $names;
    }

    /** ERP names may contain HTML entities. */
    public static function plain($value): string
    {
        $name = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // WordPress also collapses whitespace in term names.
        return trim(preg_replace('/[\r\n\t ]+/', ' ', $name));
    }

    /** Equal for names that WooCommerce finds as the same term, as its database ignores case and accents. */
    private static function term(string $name): string
    {
        $name = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
        if (class_exists(Normalizer::class)) {
            $name = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($name, Normalizer::FORM_D) ?: $name) ?? $name;
        }
        return $name;
    }

    /** @return array<string,string> First name of each term */
    private static function byTerm(array $names): array
    {
        $terms = [];
        foreach ($names as $name) {
            $terms[self::term($name)] ??= $name;
        }
        return $terms;
    }

    private function findAttribute(): int
    {
        foreach ($this->rows('products/attributes') as $id => $row) {
            if (($row['slug'] ?? null) === self::SLUG) {
                return $id;
            }
        }
        return 0;
    }

    /** @return array<int,string> */
    private function terms(): array
    {
        $terms = [];
        foreach ($this->rows('products/attributes/' . $this->attributeId . '/terms') as $id => $row) {
            $terms[$id] = self::plain($row['name'] ?? '');
        }
        return $terms;
    }

    /** @return iterable<int,array> Rows of all pages by ID */
    private function rows(string $endpoint): iterable
    {
        $seen = [];
        for ($page = 1; ; $page++) {
            $rows = $this->client->get($endpoint, ['per_page' => 100, 'page' => $page]);
            if (!is_array($rows)) {
                throw new RuntimeException('Ungueltige WooCommerce-Merkmalsliste.');
            }
            $known = count($seen);
            foreach ($rows as $row) {
                $row = (array) $row;
                $id = (int) ($row['id'] ?? 0);
                if ($id > 0 && !isset($seen[$id])) {
                    $seen[$id] = true;
                    yield $id => $row;
                }
            }
            // Versions without paging return the same complete list for every page.
            if (count($rows) < 100 || count($seen) === $known) {
                return;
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
