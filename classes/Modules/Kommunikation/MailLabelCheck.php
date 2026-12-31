<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DomainException;
use Laminas\Mail\Protocol\Imap;

final class MailLabelCheck
{
    public static function run(Imap $imap, array $config): array
    {
        $counts = [];
        try {
            if (!$imap->login($config['login'], $config['password'])) {
                throw new DomainException('IMAP-Anmeldung fehlgeschlagen.');
            }
            foreach (['in' => $config['inbox'], 'out' => $config['sent']] as $direction => $folder) {
                if ($imap->examine($folder) === false) {
                    throw new DomainException('IMAP-Ordner nicht lesbar.');
                }
                foreach (['archive' => $config['label'], 'open' => $config['label_open']] as $key => $label) {
                    $counts[$direction][$key] = count(MailImap::search($imap, $config['since'], ['KEYWORD', $label]));
                }
            }
        } finally {
            $imap->logout();
        }

        return $counts;
    }
}
