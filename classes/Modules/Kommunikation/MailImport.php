<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Xentral\Components\Database\Database;

final class MailImport
{
    /** Zero means a labelled peer awaiting confirmation, never an automatic CRM link. */
    public static function requireEligible(Database $db, int $user, string $peer, string $label): int
    {
        if (!in_array($label, ['', 'archive', 'open'], true) || !filter_var($peer, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Ungueltige Mailadresse oder Markierung.');
        }
        $peer = strtolower($peer);
        $contacts = self::contacts($db, [$peer])[$peer] ?? [];
        if ($label !== '' && (!$contacts || (count($contacts) === 1
            && OwnerAccess::canPromote($db, $user, $contacts[0])))) {
            OwnerAccess::requireMail($db, $user, null);
            return 0;
        }
        if (count($contacts) !== 1 || !$db->fetchValue(
            "SELECT 1 FROM adresse WHERE id = :id AND geloescht = 0 AND TRIM(kundennummer) <> ''
             AND BINARY LOWER(TRIM(email)) = :peer",
            ['id' => $contacts[0], 'peer' => $peer]
        )) {
            throw new DomainException('Kein eindeutiger Kundenkontakt.');
        }
        OwnerAccess::requireMail($db, $user, $contacts[0]);
        return $contacts[0];
    }

    /** Local labels record an explicit OpenXE choice, independent of server keywords. */
    public static function store(
        Database $db,
        int $user,
        string $mailbox,
        string $direction,
        string $raw,
        string $at,
        string $label = '',
        bool $local = false,
        ?int $expectedAddress = null
    ): bool {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at, new DateTimeZone('Europe/Berlin'));
        if ($user <= 0 || !$date || $date->format('Y-m-d H:i:s') !== $at || $date->format('Y') < 1000) {
            throw new DomainException('Ungueltiger Mailimport.');
        }
        $mail = MailMessage::parse($mailbox, $direction, $raw, withSignature: $label !== '' && $direction === 'in');
        $signature = $mail['signature'] ?? [];
        unset($mail['signature']);
        $contact = self::requireEligible($db, $user, $mail['peer'], $label);
        if ($expectedAddress !== null && $contact !== $expectedAddress) {
            throw new DomainException('Kundenkontakt hat sich geaendert.');
        }
        if ($local && ($contact !== 0 || ($direction === 'out' && $label === 'open'))) {
            throw new DomainException('Lokale Markierung fuer diese Mail nicht erlaubt.');
        }
        $localLabel = $local ? $label : '';
        $archive = (int)($contact === 0 && $label === 'archive');
        $candidate = null;
        if (!$contact) {
            $matches = self::contacts($db, [$mail['peer']])[$mail['peer']] ?? [];
            if ($matches && (count($matches) !== 1 || !OwnerAccess::canPromote($db, $user, $matches[0]))) {
                throw new DomainException('Kundenkontakt hat sich geaendert.');
            }
            $candidate = $matches[0] ?? 0;
        }
        if ($candidate !== 0) {
            $mail['peer_name'] = '';
        }
        // Retain only the proposed fields while a labelled customer decision is pending.
        $signature = $candidate !== null && $signature ? json_encode($signature, JSON_THROW_ON_ERROR) : null;
        $address = 0;
        $job = '';
        $source = 'review';
        if ($contact) {
            // INBOX may arrive before Sent. Never use a reply's subject as an
            // independent root before checking its direct parent's assignment.
            $document = $mail['reply_to'] === '' ? self::document($db, $contact, $mail['subject']) : '';
            if ($mail['reply_to'] !== '') {
                $source = 'pending';
            } elseif ($document !== null) {
                $address = $contact;
                $job = $document;
                $source = $document === '' ? 'contact' : 'document';
            }
        }
        $inserted = $db->fetchAffected(
            'INSERT INTO kommunikation_mail
                (user_id, mailbox, message_id, reply_to, peer, direction, occurred_at, subject, snippet,
                 address_id, job, link_source, urgent, archive_only, local_label, candidate_id, peer_name, signature_fields)
             VALUES (:user, :mailbox, :message_id, :reply_to, :peer, :direction, :at, :subject, :snippet,
                     :address, :job, :source, :urgent, :archive, :localLabel, :candidate, :peer_name, :signature)
             ON DUPLICATE KEY UPDATE id = id',
            $mail + compact('user', 'at', 'address', 'job', 'source', 'archive', 'localLabel', 'candidate', 'signature')
        );
        if ($source !== 'review') {
            self::threads($db, $user, $mail['mailbox'], $mail['peer'], $contact);
        }

        return $inserted === 1;
    }

    /** One lookup across all projects, so a hidden duplicate cannot create a false match. */
    public static function contacts(Database $db, array $peers): array
    {
        if (!$peers) {
            return [];
        }
        $rows = $db->fetchAll(
            'SELECT id, LOWER(TRIM(email)) AS peer FROM adresse
             WHERE geloescht = 0 AND BINARY LOWER(TRIM(email)) IN (:peers)',
            ['peers' => array_unique($peers)]
        );
        $contacts = [];
        foreach ($rows as $row) {
            $contacts[$row['peer']][] = (int)$row['id'];
        }

        return $contacts;
    }

    /** Use the same candidate set for interactive access checks and automatic links. */
    public static function documents(Database $db, string $subject): array
    {
        preg_match_all('~(?<![\pL\pN_/-])[a-z0-9][a-z0-9_./-]{1,61}[a-z0-9](?![\pL\pN_/-])~iu', $subject, $matches);
        $numbers = preg_grep('/[0-9]/', $matches[0]);
        if (!$numbers) {
            return [];
        }
        $queries = [];
        foreach (['angebot', 'auftrag', 'lieferschein', 'rechnung', 'gutschrift'] as $type) {
            $queries[] = "SELECT '$type' AS kind, id, adresse FROM $type WHERE belegnr IN (:numbers)";
        }
        return $db->fetchAll(implode(' UNION ALL ', $queries) . ' LIMIT 11', ['numbers' => $numbers]);
    }

    /** null means contradictory evidence. Empty means no document reference. */
    private static function document(Database $db, int $address, string $subject): ?string
    {
        $rows = self::documents($db, $subject);
        if (!$rows) {
            return '';
        }

        return count($rows) === 1 && (int)$rows[0]['adresse'] === $address
            ? $rows[0]['kind'] . ':' . $rows[0]['id'] : null;
    }

    /** Replay direct children, including Sent messages that arrived before their parent was assigned. */
    public static function threads(Database $db, int $user, string $mailbox, string $peer, int $address): void
    {
        $params = compact('user', 'mailbox', 'peer', 'address');
        $join = 'kommunikation_mail p JOIN kommunikation_mail c
                  ON c.user_id = p.user_id AND c.mailbox = p.mailbox AND c.peer = p.peer
                  AND c.reply_to = p.message_id AND c.occurred_at >= p.occurred_at';
        $where = ' WHERE p.user_id = :user AND p.mailbox = :mailbox AND p.peer = :peer AND p.address_id = :address';
        do {
            $children = $db->fetchAll(
                "SELECT c.id, c.subject, p.job FROM $join $where AND c.address_id = 0 AND c.link_source = 'pending'",
                $params
            );
            $linked = 0;
            foreach ($children as $child) {
                $document = self::document($db, $address, $child['subject']);
                $matches = $document === '' || $document === $child['job'];
                $linked += $db->fetchAffected(
                    "UPDATE kommunikation_mail SET address_id = :address, job = :job, link_source = :source
                     WHERE id = :id AND address_id = 0 AND link_source = 'pending'",
                    [
                        'id' => $child['id'], 'address' => $matches ? $address : 0,
                        'job' => $matches ? $child['job'] : '', 'source' => $matches ? 'thread' : 'review',
                    ]
                );
            }
        } while ($linked > 0);

        $db->perform(
            "UPDATE $join SET p.answered_at = c.occurred_at, p.answer_source = 'sent'"
            . $where . " AND p.direction = 'in' AND p.answered_at IS NULL AND c.direction = 'out'
                         AND c.address_id = p.address_id AND c.job = p.job",
            $params
        );
    }
}
