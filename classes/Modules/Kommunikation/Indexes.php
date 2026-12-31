<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use RuntimeException;
use Xentral\Components\Database\Database;

final class Indexes
{
    // -drop_keys also affects tables absent from db_schema.json. Keep these
    // secondary indexes in sync with Calls::install, Crm::install and Mail::install.
    private const DEFINITIONS = [
        'kommunikation_call_device' => [
            'owner_id' => [false, ['user_id']],
        ],
        'kommunikation_call' => [
            'device_event' => [true, ['device', 'event_id']],
            'expiry' => [false, ['occurred_at']],
        ],
        'kommunikation_crm' => [
            'draft_user' => [true, ['user_id', 'draft']],
            'phone_event' => [true, ['call_id']],
            'document_id' => [true, ['note_id']],
            'reminder_id' => [true, ['due_id']],
        ],
        'kommunikation_mail' => [
            'message' => [true, ['user_id', 'mailbox', 'message_id']],
            'reply' => [false, ['user_id', 'mailbox', 'reply_to']],
            'history' => [false, ['user_id', 'address_id', 'occurred_at']],
            'tasks' => [false, ['user_id', 'answered_at', 'direction']],
        ],
    ];

    public static function restore(Database $db): void
    {
        // Validate every existing definition before the first implicit DDL commit.
        $changes = [];
        foreach (self::DEFINITIONS as $table => $definitions) {
            $found = [];
            foreach ($db->fetchAll("SHOW INDEX FROM `$table`") as $row) {
                $name = strtolower($row['Key_name']);
                if (!isset($definitions[$name])) {
                    continue;
                }
                [$unique, $columns] = $definitions[$name];
                $position = (int)$row['Seq_in_index'] - 1;
                if ((bool)$row['Non_unique'] === $unique || $row['Index_type'] !== 'BTREE'
                    || $row['Sub_part'] !== null || $row['Collation'] !== 'A'
                    || ($row['Ignored'] ?? 'NO') !== 'NO' || ($row['Visible'] ?? 'YES') !== 'YES'
                    || !isset($columns[$position]) || $row['Column_name'] !== $columns[$position]) {
                    throw new RuntimeException("Abweichende Indexdefinition: $table.$name");
                }
                $found[$name][$position] = true;
            }
            foreach ($definitions as $name => [$unique, $columns]) {
                if (isset($found[$name])) {
                    if (count($found[$name]) !== count($columns)) {
                        throw new RuntimeException("Unvollstaendiger Index: $table.$name");
                    }
                    continue;
                }
                $type = $unique ? 'UNIQUE INDEX' : 'INDEX';
                $changes[$table][] = "ADD $type `$name` (`" . implode('`,`', $columns) . "`)";
            }
        }

        foreach ($changes as $table => $clauses) {
            $db->exec("ALTER TABLE `$table` " . implode(', ', $clauses));
        }
    }
}
