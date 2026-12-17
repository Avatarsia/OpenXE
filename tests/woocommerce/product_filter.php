<?php
// SPDX-License-Identifier: AGPL-3.0-only
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/fixtures/category-store.php';
require __DIR__ . '/fixtures/product-filter.php';

use Automattic\WooCommerce\HttpClient\HttpClientException;
use Xentral\Components\WooCommerce\ProductFilterExporter;

const FILTER_ATTRIBUTE = ['id' => 5, 'name' => 'Produktart', 'slug' => 'pa_produktart'];
const CREATE_FILTER = ['POST', 'products/attributes', ['name' => 'Produktart', 'slug' => 'pa_produktart', 'has_archives' => false]];

function filterEntry(array $options, int $id = 5): array
{
    return ['id' => $id, 'visible' => false, 'variation' => false, 'options' => $options];
}

function filterShop(array $attributes = [], array $definitions = [FILTER_ATTRIBUTE]): ProductFilterClient
{
    $client = new ProductFilterClient();
    $client->attributes = $definitions;
    foreach ([40, 41] as $id) {
        $client->products[$id] = ['id' => $id, 'parent_id' => 0, 'sku' => 'SKU-' . $id, 'attributes' => $attributes];
    }
    return $client;
}

function remoteFilter(array $options, array $changes = []): array
{
    return $changes + ['id' => 5, 'name' => 'Produktart', 'position' => 0, 'visible' => false, 'variation' => false, 'options' => $options];
}

runTests([
    'creates_attribute_once' => static function () {
        $client = filterShop([], []);
        $exporter = new ProductFilterExporter($client);
        same(true, $exporter->assign(40, ['Heatbreaks']));
        same(true, $exporter->assign(41, ['Extruder', 'Heatbreaks']));
        same([
            CREATE_FILTER,
            ['PUT', 'products/40', ['attributes' => [filterEntry(['Heatbreaks'], 901)]]],
            ['PUT', 'products/41', ['attributes' => [filterEntry(['Extruder', 'Heatbreaks'], 901)]]],
        ], $client->writes);
    },
    'existing_attribute_is_looked_up_once' => static function () {
        $client = filterShop();
        $exporter = new ProductFilterExporter($client);
        $exporter->assign(40, ['Heatbreaks']);
        $exporter->assign(41, ['Heatbreaks']);
        same(1, $client->requestsTo('products/attributes'));
    },
    'attribute_is_found_behind_the_first_hundred' => static function () {
        $others = array_map(static fn (int $id): array => ['id' => $id, 'name' => 'A' . $id, 'slug' => 'pa_a' . $id], range(101, 220));
        foreach ([true, false] as $paged) {
            $client = filterShop([], [...$others, FILTER_ATTRIBUTE]);
            $client->paged = $paged;
            (new ProductFilterExporter($client))->assign(40, ['Heatbreaks']);
            same([filterEntry(['Heatbreaks'])], $client->filterWrites(40)[0]);

            // Without paging every page repeats the whole list.
            $client = filterShop([], $others);
            $client->paged = $paged;
            (new ProductFilterExporter($client))->assign(40, ['Heatbreaks']);
            same(CREATE_FILTER, $client->writes[0]);
        }
    },
    'attribute_created_by_a_parallel_run_is_used' => static function () {
        $client = filterShop([], []);
        $client->beforeAttributePost = static fn () => $client->attributes = [FILTER_ATTRIBUTE];
        same(true, (new ProductFilterExporter($client))->assign(40, ['Heatbreaks']));
        same([[filterEntry(['Heatbreaks'])]], $client->filterWrites(40));
    },
    'failed_attribute_creation_keeps_the_original_error' => static function () {
        $client = filterShop([], []);
        $client->failures = ['POST products/attributes' => 403];
        try {
            (new ProductFilterExporter($client))->assign(40, ['Heatbreaks']);
        } catch (HttpClientException $error) {
            same(403, $error->getCode());
        }
        check(isset($error), 'The error must reach the caller.');
        same([], $client->filterWrites(40));
    },
    'other_attributes_survive' => static function () {
        $others = [
            ['id' => 0, 'name' => 'Material', 'position' => 1, 'visible' => true, 'variation' => false, 'options' => ['Messing']],
            ['id' => 0, 'name' => 'Farbe', 'position' => 2, 'visible' => true, 'variation' => true, 'options' => ['Rot', 'Blau']],
            ['id' => 8, 'name' => 'Marke', 'position' => 3, 'visible' => true, 'variation' => true, 'options' => ['E3D &amp; Co']],
            // A local attribute of the same name is not the filter.
            ['id' => 0, 'name' => 'Produktart', 'position' => 4, 'visible' => true, 'variation' => false, 'options' => ['Teil']],
        ];
        $definitions = [['id' => 8, 'name' => 'Marke', 'slug' => 'pa_marke'], FILTER_ATTRIBUTE];
        $client = filterShop($others, $definitions);
        $exporter = new ProductFilterExporter($client);
        $exporter->assign(40, ['Heatbreaks']);
        $exporter->assign(40, ['Extruder']);
        $exporter->assign(40, []);
        same([
            [...$others, filterEntry(['Heatbreaks'])],
            [...$others, filterEntry(['Extruder'])],
            $others,
        ], $client->filterWrites(40));
        same($others, $client->products[40]['attributes']);
    },
    'entities_do_not_duplicate' => static function () {
        $client = filterShop([remoteFilter(['Riemen &amp; Riemenspanner', 'Laufrollen'])]);
        foreach (['Riemen & Riemenspanner', 'Riemen &amp; Riemenspanner'] as $name) {
            same(false, (new ProductFilterExporter($client))->assign(40, [$name, 'Laufrollen']));
        }
        same([], $client->writes);

        $client = filterShop();
        same(true, (new ProductFilterExporter($client))->assign(40, ['Riemen &amp; Riemenspanner', 'Riemen & Riemenspanner']));
        same(false, (new ProductFilterExporter($client))->assign(40, ['Riemen & Riemenspanner']));
        same([[filterEntry(['Riemen & Riemenspanner'])]], $client->filterWrites(40));
    },
    'changed_values_replace_only_filter' => static function () {
        $client = filterShop([remoteFilter(['Heatbreaks', 'Extruder'])]);
        same(true, (new ProductFilterExporter($client))->assign(40, ['Reiniger', ' Extruder ', '']));
        same([['PUT', 'products/40', ['attributes' => [filterEntry(['Extruder', 'Reiniger'])]]]], $client->writes);
    },
    'filter_never_stays_a_variation_attribute' => static function () {
        $client = filterShop([remoteFilter(['Heatbreaks'], ['variation' => true])]);
        same(true, (new ProductFilterExporter($client))->assign(40, ['Heatbreaks']));
        same([[filterEntry(['Heatbreaks'])]], $client->filterWrites(40));
    },
    'empty_values_remove_filter' => static function () {
        $client = filterShop([remoteFilter(['Heatbreaks'])]);
        $exporter = new ProductFilterExporter($client);
        same(true, $exporter->assign(40, []));
        same(false, $exporter->assign(40, []));
        same([['PUT', 'products/40', ['attributes' => []]]], $client->writes);

        $brand = ['id' => 8, 'name' => 'Marke', 'position' => 0, 'visible' => true, 'variation' => false, 'options' => ['E3D']];
        foreach ([[], [$brand]] as $attributes) {
            $client = filterShop($attributes, [['id' => 8, 'name' => 'Marke', 'slug' => 'pa_marke']]);
            same(false, (new ProductFilterExporter($client))->assign(40, []));
            same([], $client->writes);
        }
    },
    'unreadable_attributes_are_not_overwritten' => static function () {
        $client = filterShop();
        unset($client->products[40]['attributes']);
        try {
            (new ProductFilterExporter($client))->assign(40, ['Heatbreaks']);
        } catch (RuntimeException $error) {
        }
        check(isset($error), 'A product without an attribute list must be refused.');
        same([], $client->writes);
    },
    'export_sends_names_of_existing_categories' => static function () {
        $connector = filterConnector([filterArticle(9)], [15 => 'Heatbreaks', 37 => 'Riemen &amp; Riemenspanner'], [9 => [15, 37, 99]]);
        $result = $connector->ImportSendList()[0];
        same([true, false, null], [$result->success, $result->categoryAssignmentDeferred, $result->message]);
        $id = array_key_first($connector->client->products);
        $attribute = $connector->client->attributes[0]['id'];
        same([[filterEntry(['Heatbreaks', 'Riemen & Riemenspanner'], $attribute)]], $connector->client->filterWrites($id));

        $connector->ImportSendList();
        same(1, count($connector->client->filterWrites($id)), 'Second export');
    },
    'export_without_filters_writes_nothing' => static function () {
        $connector = filterConnector([filterArticle(9)], [15 => 'Heatbreaks'], []);
        same(true, $connector->ImportSendList()[0]->success);
        same(0, $connector->client->requestsTo('products/attributes'));
        same([], $connector->client->filterWrites(array_key_first($connector->client->products)));
    },
    'variable_product_keeps_its_variation_attributes' => static function () {
        $article = filterArticle(9, [
            'eigenschaften' => [['name' => 'Material', 'values' => 'Messing']],
            'matrix_varianten' => [
                'gruppen' => ['Farbe' => ['Rot' => true]],
                'artikel' => [10 => [['artikel' => 10, 'nummer' => 'RED', 'preis' => 12, 'name' => 'Farbe', 'values' => 'Rot']]],
            ],
        ]);
        $connector = filterConnector([$article], [15 => 'Heatbreaks'], [9 => [15]]);
        $client = $connector->client;
        foreach (['first', 'second'] as $run) {
            same(true, $connector->ImportSendList()[0]->success, $run);
            $id = array_key_first($client->products);
            same([
                ['Material', false, ['Messing']], ['Farbe', true, ['Rot']], ['Produktart', false, ['Heatbreaks']],
            ], array_map(static fn (array $row): array => [$row['name'], $row['variation'], $row['options']],
                $client->products[$id]['attributes']), $run);
            same([[['name' => 'Farbe', 'option' => 'Rot']]], array_column($client->variations, 'attributes'), $run);
        }
        same('variable', $client->products[$id]['type']);
    },
    'export_after_a_failed_filter_step_restores_the_filter' => static function () {
        $article = filterArticle(9, ['eigenschaften' => [['name' => 'Material', 'values' => 'Messing']]]);
        $connector = filterConnector([$article], [15 => 'Heatbreaks'], [9 => [15]]);
        $client = $connector->client;
        $names = static fn (): array => array_column($client->products[array_key_first($client->products)]['attributes'], 'name');
        $connector->ImportSendList();
        same(['Material', 'Produktart'], $names());

        $client->failures = ['GET products/attributes' => 503];
        $result = $connector->ImportSendList()[0];
        same([true, true, ['Material']], [$result->success, $result->categoryAssignmentDeferred, $names()]);

        $client->failures = [];
        $result = $connector->ImportSendList()[0];
        same([true, false, ['Material', 'Produktart']], [$result->success, $result->categoryAssignmentDeferred, $names()]);
    },
    'variant_exported_on_its_own_gets_no_filter' => static function () {
        $connector = filterConnector([filterArticle(10)], [15 => 'Heatbreaks'], [10 => [15]]);
        $connector->client->variations[60] = ['id' => 60, 'parent_id' => 40, 'sku' => 'SKU-10'];
        same(true, $connector->ImportSendList()[0]->success);
        same(['products/40/variations/60'], array_column($connector->client->writes, 1));
        same(0, $connector->client->requestsTo('products/attributes'));
    },
    'coupling_off_sends_nothing' => static function () {
        $connector = filterConnector([filterArticle(9)], [15 => 'Heatbreaks'], [9 => [15]], false);
        same(true, $connector->ImportSendList()[0]->success);
        same(0, $connector->client->requestsTo('products/attributes'));
        same([], $connector->client->filterWrites(array_key_first($connector->client->products)));
    },
    'filter_failure_keeps_product_success' => static function () {
        foreach ([503 => true, 403 => false] as $status => $deferred) {
            $connector = filterConnector([filterArticle(9), filterArticle(11)], [15 => 'Heatbreaks'], [9 => [15]]);
            $connector->client->failures = ['GET products/attributes' => $status];
            [$result, $next] = $connector->ImportSendList();
            same([true, $deferred, false], [$result->success, $result->categoryAssignmentDeferred, $result->retryExport], "HTTP $status");
            check(str_contains((string) $result->message, 'Produktart'), 'Message');
            same(1, count($connector->logger->warnings), 'Warnings');
            same([true, false, null], [$next->success, $next->categoryAssignmentDeferred, $next->message], 'Next article');
        }
    },
]);
