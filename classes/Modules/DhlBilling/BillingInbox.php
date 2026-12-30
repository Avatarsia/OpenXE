<?php

declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use RuntimeException;
use Throwable;

final class BillingInbox
{
    public function __construct(private BillingService $billing, private SftpInbox $sftp)
    {
    }

    /** @return string[] Safe messages for the scheduler log. */
    public function run(string $directory, bool $autoSend): array
    {
        if ($directory === '') {
            return [];
        }
        $absolute = DIRECTORY_SEPARATOR === '/'
            ? str_starts_with($directory, '/')
            : preg_match('~^[a-z]:[/\\\\]~i', $directory);
        $path = $absolute ? realpath($directory) : false;
        // The Docker DocumentRoot includes the entire application directory.
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
        if (!$path || !is_dir($path) || !is_readable($path) || dirname($path) === $path
            || strncasecmp($path . DIRECTORY_SEPARATOR, $root, strlen($root)) === 0
            || (DIRECTORY_SEPARATOR === '/' && (fileperms($path) & 0002))) {
            return ['DHL-Eingangsordner unzulaessig oder nicht lesbar.'];
        }

        $errors = [];
        try {
            $this->sftp->pull($path);
        } catch (Throwable) {
            $errors[] = 'DHL-SFTP-Abruf fehlgeschlagen.';
        }
        $files = @scandir($path);
        if ($files === false) {
            $errors[] = 'DHL-Eingangsordner nicht lesbar.';
            return $errors;
        }

        // Process details before PDFs so the optional upload sees available shipment data.
        $failed = $unsent = 0;
        $cutoff = time() - 30;
        foreach ([false, true] as $pdf) {
            foreach ($files as $name) {
                if (!preg_match('/\A[^.].*\.(pdf|xlsx|txt|csv)\z/i', $name, $match)
                    || (strtolower($match[1]) === 'pdf') !== $pdf) {
                    continue;
                }
                $file = $path . DIRECTORY_SEPARATOR . $name;
                if (is_link($file) || !is_file($file)) {
                    continue;
                }
                try {
                    $hash = $this->stableHash($file, $cutoff);
                    if ($hash === null || $this->billing->known($hash)) {
                        continue;
                    }
                    preg_match('/\A(?:RE-|DHL-)?([0-9]{6,32})\.[^.]+\z/i', $name, $number);
                    $id = $this->billing->import(
                        $pdf ? $file : null,
                        $pdf ? null : $file,
                        $pdf ? '' : $name,
                        $number[1] ?? ''
                    );
                } catch (Throwable) {
                    ++$failed;
                    continue;
                }
                if ($pdf && $autoSend) {
                    try {
                        $this->billing->send($id, true);
                    } catch (Throwable) {
                        ++$unsent;
                    }
                }
            }
        }
        if ($failed) {
            $errors[] = "DHL-Import fehlgeschlagen fuer $failed Datei(en).";
        }
        if ($unsent) {
            $errors[] = "DHL-Versand fehlgeschlagen fuer $unsent PDF(s). Bitte manuell pruefen.";
        }

        return $errors;
    }

    private function stableHash(string $file, int $cutoff): ?string
    {
        $before = @stat($file);
        if (!$before || !$before['size'] || $before['size'] > 10 * 1024 * 1024) {
            throw new RuntimeException('Ungueltige Dateigroesse.');
        }
        if ($before['mtime'] > $cutoff) {
            return null;
        }
        $hash = @hash_file('sha256', $file);
        if (!$hash) {
            throw new RuntimeException('Datei nicht lesbar.');
        }
        clearstatcache(true, $file);
        $after = @stat($file);
        if (!$after || is_link($file) || $before['ino'] !== $after['ino']
            || $before['size'] !== $after['size'] || $before['mtime'] !== $after['mtime']) {
            return null;
        }

        return $hash;
    }
}
