<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten\install;

use Xentral\Components\Database\Database;

final class Migration
{
    public static function ensure(Database $db): void
    {
        if (!$db->fetchAll("SHOW COLUMNS FROM `mahnwesen` LIKE 'verzugskosten'")) {
            $db->exec('ALTER TABLE `mahnwesen` ADD COLUMN `verzugskosten` TINYINT(1) NOT NULL DEFAULT 0');
        }
        if (!$db->fetchAll("SHOW TABLES LIKE 'mahnwesen_basiszinssatz'")) {
            $db->exec('CREATE TABLE `mahnwesen_basiszinssatz` (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                gueltig_ab DATE NOT NULL,
                satz DECIMAL(6,3) NOT NULL,
                quelle VARCHAR(255) NOT NULL,
                abgerufen_am DATETIME NOT NULL,
                manuell TINYINT(1) NOT NULL DEFAULT 0,
                erfasst_von VARCHAR(255) NOT NULL,
                UNIQUE KEY gueltig_ab (gueltig_ab)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
        if (!$db->fetchAll("SHOW TABLES LIKE 'mahnwesen_verzugskosten_log'")) {
            $db->exec('CREATE TABLE `mahnwesen_verzugskosten_log` (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                rechnung_id INT NOT NULL,
                mahnwesen_id INT NOT NULL,
                stufe_name VARCHAR(255) NOT NULL,
                kundentyp VARCHAR(3) NOT NULL,
                verzugsbeginn DATE NULL,
                stichtag DATE NOT NULL,
                offen DECIMAL(15,2) NOT NULL,
                perioden_json LONGTEXT NOT NULL,
                zinsen DECIMAL(15,2) NOT NULL,
                pauschale DECIMAL(15,2) NOT NULL,
                gesamt DECIMAL(15,2) NOT NULL,
                frist DATE NOT NULL,
                datei_id INT NOT NULL,
                erstellt_am DATETIME NOT NULL,
                erstellt_von VARCHAR(255) NOT NULL,
                KEY rechnung_stichtag (rechnung_id, stichtag)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
    }
}
