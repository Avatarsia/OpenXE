<?php

namespace Xentral\Modules\Api\Controller\Version1;

use Xentral\Components\Http\Response;
use Xentral\Components\WooCommerce\CategoryCommand;
use Xentral\Modules\Api\Exception\InvalidArgumentException;
use Xentral\Modules\Api\Resource\Result\CollectionResult;
use Xentral\Modules\Api\Resource\Result\ItemResult;

/** Only checks the input; CategoryCommand contains the logic. */
class ShopCategoryController extends AbstractController
{
    private const COUPLING_FIELDS = ['verknuepfungen', 'freigegeben', 'gesperrt'];
    /** Lists that each action accepts. */
    private const COUPLING_ACTIONS = [
        'einschalten' => ['verknuepfungen', 'freigegeben', 'gesperrt'],
        'verknuepfen' => ['verknuepfungen'],
        'freigeben' => ['freigegeben'],
        'loesen' => ['verknuepfungen', 'freigegeben'],
        'sperren' => ['gesperrt'],
        'entsperren' => ['gesperrt'],
        'uebertragen' => [],
    ];
    private const ARTICLE_LISTS = ['hinzufuegen', 'entfernen', 'filter_hinzufuegen', 'filter_entfernen'];

    public function listAction()
    {
        return $this->read(static fn (CategoryCommand $command): array => $command->overview());
    }

    public function couplingAction()
    {
        return $this->read(static fn (CategoryCommand $command): array => $command->couplingOverview());
    }

    public function redirectsAction()
    {
        $shopId = self::id($this->query(['shop']), 'shop');

        return $this->sendResult(new CollectionResult(
            $this->getResource()->run($shopId, static fn (CategoryCommand $command): array => $command->redirects())
        ));
    }

    public function createAction()
    {
        $input = $this->body(['shop', 'name', 'parent', 'ziel']);
        $name = self::text($input, 'name');
        $parent = self::id($input, 'parent', 0);
        $target = self::target($input);

        return $this->write(
            $input,
            static fn (CategoryCommand $command): array => $command->create($name, $parent, $target),
            Response::HTTP_CREATED
        );
    }

    public function updateAction()
    {
        $id = $this->getResourceId();
        $input = $this->body(['shop', 'name', 'parent', 'ziel']);
        $name = isset($input['name']) ? self::text($input, 'name') : null;
        $parent = isset($input['parent']) ? self::id($input, 'parent', 0) : null;
        if ($name === null && $parent === null) {
            throw new InvalidArgumentException('name oder parent fehlt.');
        }
        $target = self::target($input);

        return $this->write($input, static fn (CategoryCommand $command): array => $command->edit($id, $name, $parent, $target));
    }

    public function deleteAction()
    {
        $id = $this->getResourceId();
        $input = $this->query(['shop', 'ziel', 'vorschau']);
        $target = self::target($input);
        // Anything unclear must not delete.
        $preview = match ($input['vorschau'] ?? '0') {
            '0' => false,
            '1' => true,
            default => throw new InvalidArgumentException('vorschau muss 0 oder 1 sein.'),
        };

        return $this->write($input, static fn (CategoryCommand $command): array => $command->delete($id, $target, $preview));
    }

    public function changeCouplingAction()
    {
        $input = $this->body(['shop', 'aktion', 'bestand', ...self::COUPLING_FIELDS]);
        $action = self::text($input, 'aktion');
        $accepted = self::COUPLING_ACTIONS[$action] ?? throw new InvalidArgumentException(
            'aktion muss eine von ' . implode(', ', array_keys(self::COUPLING_ACTIONS)) . ' sein.'
        );
        foreach (array_diff(self::COUPLING_FIELDS, $accepted) as $field) {
            if (isset($input[$field])) {
                throw new InvalidArgumentException("$field passt nicht zu aktion=$action.");
            }
        }
        $links = self::links($input, $action === 'loesen');
        $released = self::ids($input, 'freigegeben');
        $blocked = self::ids($input, 'gesperrt');
        if ($action !== 'einschalten' && $accepted !== [] && $links === [] && $released === [] && $blocked === []) {
            throw new InvalidArgumentException("aktion=$action braucht " . implode(' oder ', $accepted) . '.');
        }
        $existing = $input['bestand'] ?? null;
        if ($action === 'verknuepfen' ? !in_array($existing, ['uebernehmen', 'belassen'], true) : $existing !== null) {
            throw new InvalidArgumentException('bestand muss bei aktion=verknuepfen uebernehmen oder belassen sein und ist sonst nicht erlaubt.');
        }
        $adopt = $existing === null ? null : $existing === 'uebernehmen';

        return $this->write(
            $input,
            static fn (CategoryCommand $command): array => $command->changeCoupling($action, $links, $released, $blocked, $adopt)
        );
    }

    public function updateRedirectAction()
    {
        $id = $this->getResourceId();
        $input = $this->body(['shop', 'ziel_kategorie', 'status']);
        $targetNode = isset($input['ziel_kategorie']) ? self::id($input, 'ziel_kategorie', 0) : null;
        $status = isset($input['status']) ? self::text($input, 'status') : null;
        if ($targetNode === null && $status === null) {
            throw new InvalidArgumentException('ziel_kategorie oder status fehlt.');
        }

        return $this->write(
            $input,
            static fn (CategoryCommand $command): array => $command->updateRedirect($id, $targetNode, $status)
        );
    }

    public function assignArticleAction()
    {
        $articleId = $this->getResourceId();
        $input = $this->body(['shop', 'hauptkategorie', 'ziel', ...self::ARTICLE_LISTS]);
        $lists = array_map(static fn (string $field): array => self::ids($input, $field), self::ARTICLE_LISTS);
        $main = isset($input['hauptkategorie']) ? self::id($input, 'hauptkategorie') : null;
        if ($main === null && array_filter($lists) === []) {
            throw new InvalidArgumentException('Keine Kategorie angegeben.');
        }
        $target = self::target($input);

        return $this->write(
            $input,
            static fn (CategoryCommand $command): array => $command->assignArticle($articleId, ...[...$lists, $main, $target])
        );
    }

    private function read(callable $call)
    {
        return $this->sendResult(new ItemResult($this->getResource()->run(self::id($this->query(['shop']), 'shop'), $call)));
    }

    private function write(array $input, callable $call, int $statusCode = Response::HTTP_OK)
    {
        $result = new ItemResult($this->getResource()->run(self::id($input, 'shop'), $call));
        $result->setSuccess(true);

        return $this->sendResult($result, $statusCode);
    }

    private function query(array $fields): array
    {
        return self::known($this->request->get->all(), $fields);
    }

    private function body(array $fields): array
    {
        if ($this->getContentType() !== 'json') {
            throw new InvalidArgumentException('Expected application/json');
        }
        $input = $this->getRequestData();
        if (!is_object(json_decode($this->request->getContent()))) {
            throw new InvalidArgumentException('Expected a JSON object');
        }

        return self::known($input, $fields);
    }

    /** A misspelled field must not silently change the meaning of a command. */
    private static function known(array $input, array $fields): array
    {
        $unknown = array_diff(array_keys($input), $fields);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unbekanntes Feld: ' . implode(', ', $unknown) . '.');
        }

        return $input;
    }

    private static function target(array $input): ?string
    {
        return isset($input['ziel']) ? self::text($input, 'ziel') : null;
    }

    private static function text(array $input, string $field): string
    {
        if (!is_string($input[$field] ?? null) || trim($input[$field]) === '') {
            throw new InvalidArgumentException("$field fehlt oder ist kein Text.");
        }

        return $input[$field];
    }

    private static function id(array $input, string $field, int $min = 1): int
    {
        return self::integer($input[$field] ?? null, $field, $min);
    }

    private static function integer(mixed $value, string $field, int $min = 1): int
    {
        $number = is_int($value) || is_string($value)
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 2147483647]]) : false;
        if ($number === false) {
            throw new InvalidArgumentException("$field fehlt oder ist keine gueltige ID.");
        }

        return $number;
    }

    /** @return list<int> */
    private static function ids(array $input, string $field): array
    {
        $values = $input[$field] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            throw new InvalidArgumentException("$field muss eine Liste von IDs sein.");
        }

        return array_values(array_unique(array_map(static fn (mixed $value): int => self::integer($value, $field), $values)));
    }

    /** @return list<array{erp:int,shop:?int}> */
    private static function links(array $input, bool $shopOptional): array
    {
        $values = $input['verknuepfungen'] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            throw new InvalidArgumentException('verknuepfungen muss eine Liste sein.');
        }

        return array_map(static function (mixed $link) use ($shopOptional): array {
            if (!is_array($link)) {
                throw new InvalidArgumentException('verknuepfungen muss aus Objekten mit erp und shop bestehen.');
            }
            self::known($link, ['erp', 'shop']);

            return [
                'erp' => self::id($link, 'erp'),
                'shop' => $shopOptional && !isset($link['shop']) ? null : self::id($link, 'shop'),
            ];
        }, $values);
    }
}
