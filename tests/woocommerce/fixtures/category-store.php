<?php
// SPDX-License-Identifier: AGPL-3.0-only

final class CategoryStoreDatabase
{
    public array $config = [];
    public array $soldOut = [];
    public array $failedSoldOutReads = [];
    public array $stockRetries = [];
    public bool $failDeletionReasonWrites = false;
    public bool $failSkipReasonWrites = false;
    /** Locking reads of absent article rows; in MariaDB they lock the index gap across shops. */
    public array $gapLocks = [];
    /** Runs once, right after the next configuration read. */
    public ?Closure $afterRead = null;
    private ?array $snapshot = null;
    private ?string $lockedTree = null;

    public function inTransaction(): bool { return $this->snapshot !== null; }
    public function beginTransaction(): void
    {
        check(!$this->inTransaction());
        $this->snapshot = $this->config;
    }
    public function commit(): void
    {
        $this->snapshot = null;
        $this->lockedTree = null;
    }
    public function rollBack(): void
    {
        $this->config = $this->snapshot;
        $this->commit();
    }

    public function fetchValue(string $sql, array $params)
    {
        if (str_contains($sql, 'SELECT ausverkauft FROM artikel')) {
            if (in_array($params['article'], $this->failedSoldOutReads, true)) {
                throw new RuntimeException('Variant availability unavailable');
            }
            return $this->soldOut[$params['article']] ?? 0;
        }
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) {
            return 1;
        }
        $name = $params['name'];
        if (str_ends_with($sql, ' FOR UPDATE')) {
            check($this->inTransaction());
            if (str_starts_with($name, 'woocommerce_category_tree_')) {
                check(isset($this->config[$name]), 'Lock must cover the first write.');
                $this->lockedTree = $name;
            } elseif (str_starts_with($name, 'woocommerce_article_') && !isset($this->config[$name])) {
                $this->gapLocks[] = $name;
            }
        }
        $value = $this->config[$name] ?? false;
        if ($this->afterRead !== null) {
            [$hook, $this->afterRead] = [$this->afterRead, null];
            $hook();
        }
        return $value;
    }

    public function fetchAll(string $sql, array $params): array
    {
        check(str_contains($sql, "LIKE :prefix ESCAPE '!'"));
        if (str_ends_with($sql, ' FOR UPDATE')) {
            check($this->lockedTree !== null);
        }
        $prefix = str_replace('!_', '_', substr($params['prefix'], 0, -1));
        $rows = [];
        foreach ($this->config as $name => $value) {
            if (str_starts_with($name, $prefix)) {
                $rows[] = ['name' => $name, 'wert' => $value];
            }
        }
        return $rows;
    }

    public function perform(string $sql, array $params): void
    {
        if (str_starts_with($sql, 'UPDATE artikel_onlineshops SET storage_cache = -999')) {
            $this->stockRetries[] = $params;
            return;
        }
        check($this->inTransaction());
        check(str_starts_with($sql, 'INSERT INTO konfiguration (name, wert, adresse, firma)'));
        $name = $params['name'];
        if (str_contains($sql, 'ON DUPLICATE KEY UPDATE name = VALUES(name)')) {
            $this->config[$name] ??= $params['wert'];
            return;
        }
        check(str_contains($sql, 'ON DUPLICATE KEY UPDATE wert = VALUES(wert)'));
        if ($this->failDeletionReasonWrites && str_starts_with($name, 'woocommerce_category_deletions_')) {
            throw new Error('Deletion reasons unavailable');
        }
        if ($this->failSkipReasonWrites && str_starts_with($name, 'woocommerce_category_skips_')) {
            throw new Error('Skip reasons unavailable');
        }
        $prefix = preg_replace('/^woocommerce_(?:article_(\d+)_\d+|category_(?:deletions|skips|redirects)_(\d+))$/D',
            'woocommerce_category_tree_$1$2', $name);
        same($prefix, $this->lockedTree);
        $this->config[$name] = $params['wert'];
    }
}
