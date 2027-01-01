<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Laminas\Mail\Protocol\Imap;
use RuntimeException;
use Throwable;

final class MailReader
{
    private const PAGE_SIZE = 25;
    private const MAX_UID = 4294967295;

    private int $validity;
    private string $since;
    private string $sinceDay;

    public function __construct(private Imap $imap, array $config, private string $direction)
    {
        $folder = match ($direction) {
            'in' => $config['inbox'],
            'out' => $config['sent'],
            default => throw new DomainException('Ungueltige Mailrichtung.'),
        };
        $this->since = $config['since'];
        $this->sinceDay = DateTimeImmutable::createFromFormat('!d-M-Y', $this->since)->format('Y-m-d');
        try {
            $info = $imap->examine($folder);
        } catch (Throwable) {
            throw new RuntimeException('IMAP-Ordner nicht erreichbar.');
        }
        $this->validity = $info['uidvalidity'] ?? 0;
        if ($this->validity < 1 || $this->validity > self::MAX_UID) {
            throw new RuntimeException('IMAP-Ordner oder UIDVALIDITY fehlt.');
        }
    }

    public function validity(): int
    {
        return $this->validity;
    }

    public function page(int $before, string $query): array
    {
        if ($before < 0 || $before > self::MAX_UID || !preg_match('/^[^\x00-\x1f\x7f]{0,120}$/uD', $query)) {
            throw new DomainException('Ungueltige IMAP-Suchanfrage.');
        }
        $rows = [];
        $ids = $before === 1 ? [] : $this->search($before, trim($query));
        $offset = 0;
        // EXPUNGE and flag changes between SEARCH and FETCH can leave gaps.
        while ($offset < count($ids) && count($rows) < self::PAGE_SIZE) {
            $batch = array_slice($ids, $offset, self::PAGE_SIZE - count($rows));
            $messages = $this->messages($batch, false);
            foreach ($batch as $uid) {
                if (isset($messages[$uid])) {
                    $rows[] = $messages[$uid];
                }
            }
            $offset += count($batch);
        }
        return ['rows' => $rows, 'next' => $offset < count($ids) ? $ids[$offset - 1] : 0];
    }

    private function search(int $before, string $query): array
    {
        $tokens = ['UNDELETED', 'UNDRAFT', 'SINCE', $this->since];
        if ($before) {
            array_push($tokens, 'UID', '1:' . ($before - 1));
        }
        if ($query !== '') {
            if (preg_match('/[^\x00-\x7f]/', $query)) {
                // IMAP4rev1 quoted strings are ASCII. Send UTF-8 as synchronizing literals.
                array_unshift($tokens, 'CHARSET', 'UTF-8');
                $term = ['{' . strlen($query) . '}', $query];
            } else {
                $term = $this->imap->escapeString($query);
            }
            array_push($tokens, 'OR', $this->direction === 'in' ? 'FROM' : 'TO', $term, 'SUBJECT', $term);
        }
        $ids = [];
        foreach ($this->request('UID SEARCH', $tokens) as $line) {
            if (array_shift($line) !== 'SEARCH') {
                continue;
            }
            foreach ($line as $id) {
                if (ctype_digit((string)$id) && $id > 0 && $id <= self::MAX_UID && (!$before || $id < $before)) {
                    $ids[(int)$id] = true;
                }
            }
            krsort($ids, SORT_NUMERIC);
            return array_keys($ids);
        }
        throw new RuntimeException('IMAP-Suchergebnis fehlt.');
    }

    public function fetch(int $uid, bool $body): array
    {
        if ($uid < 1 || $uid > self::MAX_UID) {
            throw new DomainException('Ungueltige IMAP-UID.');
        }
        return $this->messages([$uid], $body)[$uid] ?? throw new DomainException('Mail nicht mehr verfuegbar.');
    }

    private function messages(array $ids, bool $body): array
    {
        $section = $body ? '[]' : '[HEADER]';
        $items = '(UID FLAGS INTERNALDATE BODY.PEEK' . $section . '<0.' . MailMessage::MAX_BYTES . '>)';
        $rows = [];
        foreach ($this->request('UID FETCH', [implode(',', $ids), $items]) as $line) {
            if (($line[1] ?? '') !== 'FETCH' || !is_array($line[2] ?? null)) {
                continue;
            }
            $fields = $line[2];
            $data = [];
            for ($i = 0; $i + 1 < count($fields); $i += 2) {
                $data[strtoupper($fields[$i])] = $fields[$i + 1];
            }
            if (!ctype_digit($data['UID'] ?? '')) {
                continue;
            }
            $uid = (int)$data['UID'];
            if (!in_array($uid, $ids, true)) {
                continue;
            }
            if (!is_array($data['FLAGS'] ?? null)) {
                throw new RuntimeException('IMAP-Flags fehlen.');
            }
            if (array_intersect(['\\deleted', '\\draft'], array_map('strtolower', $data['FLAGS']))) {
                unset($rows[$uid]);
                continue;
            }
            $raw = $data['BODY' . $section . '<0>'] ?? $data['BODY' . $section] ?? null;
            if ($raw === null && !isset($data['INTERNALDATE'])) {
                continue; // Unsolicited flag update.
            }
            $timestamp = trim($data['INTERNALDATE'] ?? '');
            $date = DateTimeImmutable::createFromFormat('!j-M-Y H:i:s O', $timestamp);
            if (!$date || (DateTimeImmutable::getLastErrors()['warning_count'] ?? 0)) {
                throw new RuntimeException('Ungueltiges IMAP-Datum.');
            }
            if ($date->format('Y-m-d') < $this->sinceDay) {
                continue;
            }
            if (!is_string($raw)) {
                throw new RuntimeException('Unvollstaendige IMAP-Antwort.');
            }
            $rows[$uid] = [
                'uid' => $uid,
                'at' => $date->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s'),
                'raw' => substr($raw, 0, MailMessage::MAX_BYTES),
            ];
        }
        return $rows;
    }

    // Unlike Imap::fetch(), check the tagged completion even after partial data.
    private function request(string $command, array $tokens): array
    {
        try {
            $lines = $this->imap->requestAndResponse($command, $tokens);
        } catch (Throwable) {
            $lines = false;
        }
        if ($lines === true) {
            return [];
        }
        if (!is_array($lines)) {
            throw new RuntimeException('IMAP-Anfrage fehlgeschlagen.');
        }
        return $lines;
    }
}
