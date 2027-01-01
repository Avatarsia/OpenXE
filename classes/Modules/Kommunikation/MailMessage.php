<?php

declare(strict_types=1);

namespace Xentral\Modules\Kommunikation;

use DomainException;
use Laminas\Mail\Header\AbstractAddressList;
use Laminas\Mail\Storage\Message;
use Laminas\Mail\Storage\Part;
use Laminas\Mime\Exception\ExceptionInterface as MimeException;
use Laminas\Mail\Exception\ExceptionInterface as MailException;

final class MailMessage
{
    public const MAX_BYTES = 65536;

    private static function message(string $raw): Message
    {
        $raw = substr($raw, 0, self::MAX_BYTES);
        if (strlen($raw) === self::MAX_BYTES && !preg_match('/\r?\n\r?\n/', $raw)) {
            throw new DomainException('Unvollstaendige Mail-Kopfzeilen.');
        }
        return new Message(['raw' => $raw]);
    }

    /** A non-direct message is list-only. Never relax the import parser for its preview. */
    public static function overview(string $mailbox, string $direction, string $raw): array
    {
        try {
            $mail = self::parse($mailbox, $direction, $raw, true);
            return $mail + ['peers' => [$mail['peer']]];
        } catch (DomainException) {
            // Group messages, aliases and missing IDs can still have a readable envelope.
        }
        try {
            $part = self::message($raw);
            $peers = [];
            $addresses = [];
            foreach (['From', 'To', 'Cc', 'Bcc'] as $name) {
                if (!$part->getHeaders()->has($name)) {
                    continue;
                }
                $field = $part->getHeaders()->get($name);
                if (!$field instanceof AbstractAddressList) {
                    throw new DomainException('Ungueltige Adressliste.');
                }
                foreach ($field->getAddressList() as $item) {
                    $email = strtolower($item->getEmail());
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || count($peers) >= 100) {
                        throw new DomainException('Ungueltige Adressliste.');
                    }
                    $addresses[$name][] = $email;
                    if ($email !== $mailbox) {
                        $peers[] = $email;
                    }
                }
            }
            $peer = $addresses[$direction === 'in' ? 'From' : 'To'][0] ?? '';
            if ($peer === '') {
                throw new DomainException('Fehlende Gegenstelle.');
            }
            return [
                'peer' => $peer, 'peers' => array_unique($peers), 'message_id' => '',
                'reference_id' => self::id(self::header($part, 'Message-ID')),
                'reply_to' => self::id(self::header($part, 'In-Reply-To')),
                'subject' => self::plain(self::header($part, 'Subject'), 255),
            ];
        } catch (MailException | MimeException | \ValueError $e) {
            throw new DomainException('Ungueltige Kopfzeilen.', 0, $e);
        }
    }

    public static function parse(
        string $mailbox, string $direction, string $raw, bool $headerOnly = false, bool $withSignature = false
    ): array {
        if (!in_array($direction, ['in', 'out'], true) || !filter_var($mailbox, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Ungueltiges Postfach oder ungueltige Richtung.');
        }
        try {
            $mail = self::message($raw);
            $mailbox = strtolower($mailbox);
            [$from, $fromName] = self::single($mail, 'From');
            [$to, $toName] = self::single($mail, 'To');
            $peer = $direction === 'in' ? $from : $to;
            if (($direction === 'in' ? $to : $from) !== $mailbox || $peer === $mailbox
                || $mail->getHeaders()->has('Cc') || $mail->getHeaders()->has('Bcc')) {
                throw new DomainException('Keine direkte Nachricht des Postfachs.');
            }
            $id = self::id(self::header($mail, 'Message-ID'));
            if ($id === '') {
                throw new DomainException('Keine eindeutige Message-ID.');
            }
            $reply = self::id(self::header($mail, 'In-Reply-To'));
            $signature = [];
            try {
                [$text, $html] = $headerOnly ? ['', false] : self::body($mail);
                $snippet = self::snippet($text, $html);
                if ($withSignature && $direction === 'in' && $text !== '' && strlen($raw) < self::MAX_BYTES) {
                    $signature = MailSignature::extract($html ? self::htmlText($text) : $text, $peer, $mailbox);
                }
            } catch (MimeException $e) {
                // The bounded IMAP read can omit the closing multipart boundary.
                if (strlen($raw) < self::MAX_BYTES) {
                    throw $e;
                }
                $snippet = '';
            }

            return [
                'mailbox' => $mailbox, 'direction' => $direction, 'peer' => $peer,
                'peer_name' => self::plain($direction === 'in' ? $fromName : $toName, 100),
                'message_id' => $id, 'reply_to' => $reply === $id ? '' : $reply,
                'urgent' => $direction === 'in' && (
                    strcasecmp(self::header($mail, 'Importance'), 'high') === 0
                    || strcasecmp(self::header($mail, 'Priority'), 'urgent') === 0
                    || preg_match('/^[12](?:[ \t]*\([^()\r\n]*\))?$/D', self::header($mail, 'X-Priority')) === 1
                ),
                'subject' => self::plain(self::header($mail, 'Subject'), 255),
                'snippet' => $snippet,
            ] + ($withSignature ? ['signature' => $signature] : []);
        } catch (MailException | MimeException | \ValueError $e) {
            throw new DomainException('Die Mail konnte nicht dekodiert werden.', 0, $e);
        }
    }

    private static function single(Part $mail, string $field): array
    {
        $header = $mail->getHeaders()->get($field);
        if ($header instanceof AbstractAddressList && count($header->getAddressList()) === 1) {
            $address = $header->getAddressList()->current();
            $email = strtolower($address->getEmail());
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return [$email, (string)$address->getName()];
            }
        }
        throw new DomainException('Keine eindeutige Mailadresse.');
    }

    private static function header(Part $part, string $name): string
    {
        return $part->getHeaders()->has($name) ? trim($part->getHeader($name, 'string')) : '';
    }

    private static function id(string $id): string
    {
        return strlen($id) <= 255 && preg_match('/^<[^<>\s@]+@[^<>\s@]+>$/D', $id)
            && preg_match('/^[!-~]+$/D', $id) ? $id : '';
    }

    private static function plain(string $text, int $max): string
    {
        // OpenXE also runs with utf8mb3 client connections.
        $text = mb_scrub(strip_tags($text), 'UTF-8');
        $text = preg_replace('/[\p{C}\s\x{10000}-\x{10ffff}]+/u', ' ', $text);

        return mb_substr(trim($text), 0, $max, 'UTF-8');
    }

    /** @return array{string, bool} Decoded body before preview truncation, and HTML flag. */
    private static function body(Part $part, int $depth = 0): array
    {
        if ($depth > 5 || preg_match('/attachment|filename\s*=/i', self::header($part, 'Content-Disposition'))) {
            return ['', false];
        }
        $type = strtolower(self::header($part, 'Content-Type'));
        if (str_starts_with($type, 'multipart/')) {
            for ($n = 1; $n <= min(20, $part->countParts()); ++$n) {
                $body = self::body($part->getPart($n), $depth + 1);
                if ($body[0] !== '' && self::snippet(...$body) !== '') {
                    return $body;
                }
            }
            return ['', false];
        }
        if ($type !== '' && (!preg_match('~^text/(?:plain|html)(?:;|$)~', $type)
            || preg_match('/;\s*name\s*=/', $type))) {
            return ['', false];
        }
        $text = $part->getContent();
        $text = match (strtolower(self::header($part, 'Content-Transfer-Encoding'))) {
            'base64' => (string)base64_decode($text, true),
            'quoted-printable' => quoted_printable_decode($text),
            default => $text,
        };
        $charset = $type === '' ? null : $part->getHeaderField('Content-Type', 'charset');
        if ($charset) {
            $text = mb_convert_encoding($text, 'UTF-8', $charset);
        }
        return [$text, str_starts_with($type, 'text/html')];
    }

    private static function snippet(string $text, bool $html): string
    {
        if ($html) {
            $text = preg_replace('~<(script|style|blockquote)\b[^>]*>.*?</\1\s*>~is', '', $text);
            $text = html_entity_decode(strip_tags(preg_replace('~<[^>]+>~', ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $text = preg_split('/^\s*(?:>|--[ \t]*\r?$|-----Original Message-----)/m', $text, 2)[0];

        return self::plain($text, 500);
    }

    /** Keep line and table boundaries. Stop at quoted replies, including webmail wrappers. */
    private static function htmlText(string $html): string
    {
        if (!class_exists(\DOMDocument::class)) {
            return '';
        }
        $doc = new \DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return '';
        }
        $text = '';
        self::appendText($doc, $text);
        return $text;
    }

    private static function appendText(\DOMNode $node, string &$text): bool
    {
        if ($node instanceof \DOMText) {
            $text .= $node->data;
            return true;
        }
        $break = false;
        if ($node instanceof \DOMElement) {
            $tag = strtolower($node->tagName);
            $marker = $node->getAttribute('class') . ' ' . $node->getAttribute('id');
            if ($tag === 'blockquote' || preg_match(
                '/gmail_quote|yahoo_quoted|moz-cite-prefix|divRplyFwdMsg|OutlookMessageHeader|replyForward/i', $marker
            )) {
                return false;
            }
            if (in_array($tag, ['head', 'script', 'style', 'template', 'noscript', 'form', 'svg'], true)
                || $node->hasAttribute('hidden') || preg_match('/display\s*:\s*none|visibility\s*:\s*hidden/i',
                    $node->getAttribute('style'))) {
                return true;
            }
            $break = in_array($tag, ['p', 'div', 'br', 'li', 'td', 'tr', 'hr', 'section', 'footer'], true);
            if ($break) {
                $text .= "\n";
            }
        }
        foreach ($node->childNodes as $child) {
            if (!self::appendText($child, $text)) {
                return false;
            }
        }
        if ($break && !str_ends_with($text, "\n")) {
            $text .= "\n";
        }
        return true;
    }
}
