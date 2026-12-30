<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Run from the OpenXE root with PHP CLI. No argument = read-only preview.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

final class PaymentMigration114
{
    // Only the confirmed global payment methods. Other types need individual review.
    private const CODES = [
        'rechnung' => '58', 'vorkasse' => '58', 'paypal' => '68', 'paypal_1' => '68',
        'bar' => '10', 'kreditkarte' => '54', 'eckarte' => '48',
    ];
    private const FALLBACKS = [
        'vorkasse' => 'Vorkasse', 'bar' => 'Bar', 'kreditkarte' => 'Kreditkarte', 'eckarte' => 'EC-Karte',
    ];
    private const ACCOUNT_NAME = 'E-Rechnung Empfangskonto';

    public function __construct(private PDO $db) {}

    private function rows(string $sql): array
    {
        return $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function receiver(): string
    {
        $fields = $this->rows("SELECT name, wert FROM firmendaten_werte
            WHERE name REGEXP '^footer_[0-9]+_[0-9]+$' OR name='footersichtbar'");
        $visible = false;
        $matches = [];
        foreach ($fields as $field) {
            if ($field['name'] === 'footersichtbar') {
                $visible = $field['wert'] === '1';
                continue;
            }
            $value = preg_replace('/\s+/u', '', strtoupper((string)$field['wert']));
            if (preg_match('/IBAN|[A-Z]{2}[0-9]{2}[0-9A-Z]{11,30}/', $value)) {
                $matches[] = $value;
            }
        }
        if (!$visible || count($matches) !== 1 || !preg_match('/^(?:IBAN:?)?(DE[0-9]{20})$/D', $matches[0], $m)) {
            throw new DomainException('Keine eindeutige deutsche IBAN in der sichtbaren Firmenfusszeile.');
        }
        $iban = $m[1];
        $remainder = 0;
        foreach (str_split(substr($iban, 4) . '1314' . substr($iban, 2, 2)) as $digit) {
            $remainder = (10 * $remainder + (int)$digit) % 97;
        }
        if ($remainder !== 1) {
            throw new DomainException('Ungueltige IBAN-Pruefsumme.');
        }
        return $iban;
    }

    private function accountId(string $iban): int
    {
        $id = 0;
        foreach ($this->rows('SELECT id, type, projekt, aktiv, geloescht, iban, bezeichnung FROM konten') as $row) {
            if (strtoupper(preg_replace('/\s+/u', '', (string)$row['iban'])) !== $iban) {
                if ($row['bezeichnung'] === self::ACCOUNT_NAME) {
                    throw new DomainException('Das vorhandene Empfangskonto weicht von der Fusszeile ab.');
                }
                continue;
            }
            if ($id || (int)$row['projekt'] || (int)$row['aktiv'] !== 1 || (int)$row['geloescht']
                || $row['type'] !== 'konto' || $row['iban'] !== $iban) {
                throw new DomainException('Empfangskonto nicht eindeutig, inaktiv oder abweichend formatiert.');
            }
            $id = (int)$row['id'];
        }
        return $id;
    }

    private function createAccount(string $iban): int
    {
        // No banking connection, import, entries or scheduled jobs.
        $stmt = $this->db->prepare("INSERT INTO konten
            (bezeichnung, kurzbezeichnung, type, erstezeile, datevkonto, blz, konto, swift, iban, lastschrift,
             hbci, hbcikennung, inhaber, aktiv, keineemail, firma, schreibbar, importnullbytes, geloescht,
             projekt, importfeldhabensollkennung, importfeldkennunghaben, importfeldkennungsoll,
             importfeldhaben, importfeldsoll, cronjobaktiv, cronjobverbuchen, liveimport, liveimport_online)
            VALUES (?, 'E-Rechnung', 'konto', '', 0, '', '', '', ?, 0,
                    0, '', '', 1, 1, 1, 0, 0, 0, 0, '', '', '', '', '', 0, 0, '', 0)");
        $stmt->execute([self::ACCOUNT_NAME, $iban]);
        $id = (int)$this->db->lastInsertId();
        if (!$id || $this->accountId($iban) !== $id) {
            throw new DomainException('Empfangskonto konnte nicht verifiziert werden.');
        }
        return $id;
    }

    private function checkFallbacks(): void
    {
        // Only reconstruct legacy German defaults when no overrides exist.
        $custom = $this->rows("SELECT id FROM firmendaten WHERE CONCAT_WS('', zahlung_vorkasse_de,
            zahlung_bar_de, zahlung_kreditkarte_de, zahlung_eckarte_de) <> '' LIMIT 1");
        $values = $this->rows("SELECT id FROM firmendaten_werte WHERE wert <> '' AND
            (name LIKE 'zahlungsweise_freitext_%' OR name='dokument_zahlung_per'
            OR name IN ('zahlung_vorkasse_de','zahlung_bar_de','zahlung_kreditkarte_de','zahlung_eckarte_de')) LIMIT 1");
        $labels = $this->rows("SELECT id FROM uebersetzung WHERE label LIKE 'zahlungsweise_freitext_%'
            OR label='dokument_zahlung_per'
            OR label IN ('zahlung_vorkasse_de','zahlung_bar_de','zahlung_kreditkarte_de','zahlung_eckarte_de') LIMIT 1");
        if ($custom || $values || $labels) {
            throw new DomainException('Individuelle Zahlungstexte vorhanden. Ohne --texte erneut pruefen.');
        }
    }

    public function run(bool $texts, ?string $apply): array
    {
        $write = $apply !== null;
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->exec($write ? 'START TRANSACTION READ WRITE' : 'START TRANSACTION READ ONLY');
        try {
            $tables = ['zahlungsweisen', 'konten', 'firmendaten_werte'];
            foreach ($tables as $table) {
                $definition = $this->db->query("SHOW CREATE TABLE $table")->fetchColumn(1);
                if (!preg_match('/\) ENGINE=InnoDB\b/i', (string)$definition)) {
                    throw new DomainException('Die benoetigten InnoDB-Tabellen fehlen.');
                }
            }
            $columns = array_column($this->rows('SHOW COLUMNS FROM zahlungsweisen'), 'Field');
            $ready = count(array_intersect(['UNTDID4461', 'konto'], $columns));
            if ($ready === 1 || (!$ready && $write)) {
                throw new DomainException('Erst das Datenbank-Upgrade auf 1.14 abschliessen.');
            }
            if ($write) {
                // Lock the small configuration sets, including gaps, before recomputing the preview.
                foreach ($tables as $table) {
                    $this->rows("SELECT id FROM $table FOR UPDATE");
                }
            }
            $iban = $this->receiver();
            $account = $this->accountId($iban);
            if ($texts) {
                $this->checkFallbacks();
            }
            $fields = $ready ? 'UNTDID4461, konto' : "'' AS UNTDID4461, 0 AS konto";
            $rows = $this->rows("SELECT id, type, bezeichnung, projekt, aktiv, geloescht, modul, freitext,
                einstellungen_json, $fields, COUNT(*) OVER (PARTITION BY type, projekt) AS copies
                FROM zahlungsweisen ORDER BY id");
            $changes = $open = $found = [];
            foreach ($rows as $row) {
                if (!(int)$row['aktiv'] || (int)$row['geloescht']) {
                    continue;
                }
                $id = (int)$row['id'];
                $type = $row['type'];
                $code = self::CODES[$type] ?? null;
                if (!$code || (int)$row['projekt'] !== 0) {
                    if ($row['UNTDID4461'] === '') {
                        $open[] = $id;
                    }
                    continue;
                }
                if ((int)$row['copies'] !== 1 || ($row['UNTDID4461'] !== '' && $row['UNTDID4461'] !== $code)
                    || ((int)$row['konto'] !== 0 && ($code !== '58' || (int)$row['konto'] !== $account))) {
                    throw new DomainException("Zahlungsweise #$id ist doppelt oder abweichend konfiguriert.");
                }
                $found[] = $type;
                $text = null;
                if ($texts && isset(self::FALLBACKS[$type]) && $row['freitext'] === '' && $row['modul'] === '') {
                    $text = 'Bezahlung per ' . self::FALLBACKS[$type];
                }
                if ($row['UNTDID4461'] === '' || ($code === '58' && !(int)$row['konto']) || $text !== null) {
                    $changes[$id] = ['type' => $type, 'code' => $code, 'text' => $text];
                }
            }
            if (array_diff(['rechnung', 'vorkasse'], $found)) {
                throw new DomainException('Globale Rechnung oder Vorkasse fehlt.');
            }
            $identity = $this->rows('SELECT DATABASE() AS dbname, @@hostname AS server');
            $token = substr(hash('sha256', serialize([$identity, $iban, $account, $texts, $rows, $changes])), 0, 24);
            if ($write) {
                if (!hash_equals($token, $apply)) {
                    throw new DomainException('Vorschau fehlt oder ist veraltet. Erneut pruefen.');
                }
                $account = $account ?: $this->createAccount($iban);
                $statement = $this->db->prepare('UPDATE zahlungsweisen SET UNTDID4461=?, konto=?,
                    freitext=COALESCE(?, freitext) WHERE id=? AND aktiv=1 AND geloescht=0 AND projekt=0');
                foreach ($changes as $id => $change) {
                    $statement->execute([$change['code'], $change['code'] === '58' ? $account : 0, $change['text'], $id]);
                    if ($statement->rowCount() !== 1) {
                        throw new DomainException("Zahlungsweise #$id konnte nicht aktualisiert werden.");
                    }
                }
                $this->db->commit();
            } else {
                $this->db->rollBack();
            }
            return [
                'modus' => $write ? 'gespeichert' : 'Vorschau',
                'schema' => $ready ? '1.14' : 'vor Upgrade',
                'empfangskonto' => $account ?: 'aus Firmenfusszeile neu anlegen',
                'aenderungen' => $changes, 'offen_ids' => $open,
                'pruefwert' => !$write && $ready && $changes ? $token : null,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}

if (defined('OPENXE_PAYMENT_MIGRATION_TEST')) {
    return;
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
try {
    $texts = false;
    $apply = null;
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--texte' && !$texts) {
            $texts = true;
        } elseif (preg_match('/^--apply=([a-f0-9]{24})$/D', $arg, $match) && $apply === null) {
            $apply = $match[1];
        } else {
            throw new DomainException('Aufruf aus OpenXE: php tools/zahlungsweisen-114.php [--texte] [--apply=PRUEFWERT]');
        }
    }
    require getcwd() . '/conf/main.conf.php';
    $c = new Config();
    $db = new PDO("mysql:host=$c->WFdbhost;port=$c->WFdbport;dbname=$c->WFdbname;charset=utf8mb4",
        $c->WFdbuser, $c->WFdbpass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $result = (new PaymentMigration114($db))->run($texts, $apply);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    echo 'Abbruch: ', $e instanceof DomainException ? $e->getMessage() : 'OpenXE-Pfad, Datenbank und Schema pruefen.', PHP_EOL;
    exit(1);
}
