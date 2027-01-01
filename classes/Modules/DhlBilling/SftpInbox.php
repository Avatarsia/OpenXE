<?php

declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use CurlHandle;
use RuntimeException;

final class SftpInbox
{
    private const MAX_DOWNLOADS = 10;
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const MAX_LIST_BYTES = 1024 * 1024;

    // Only null selects the environment. An empty array disables downloads.
    public function __construct(private ?array $settings = null)
    {
    }

    public static function isValidUrl(string $url): bool
    {
        return strlen($url) <= 2048
            && preg_match('~\Asftp://([a-zA-Z0-9.-]+)(?::([1-9][0-9]{0,4}))?(?:/[a-zA-Z0-9_][a-zA-Z0-9_.-]*)*/?\z~', $url, $parts)
            && filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && (int)($parts[2] ?? 0) <= 65535;
    }

    public function pull(string $directory): int
    {
        $url = $this->setting('URL');
        if ($url === '') {
            return 0;
        }
        if (!self::isValidUrl($url)) {
            throw new RuntimeException('Ungueltige DHL-SFTP-Verzeichnis-URL.');
        }
        $url = rtrim($url, '/') . '/';
        $directory = $directory === '' ? false : realpath($directory);
        if (!$directory || !is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException('DHL-Eingangsordner nicht beschreibbar.');
        }

        $curl = $this->connection();
        $listing = fopen('php://memory', 'w+b');
        $added = $attempts = $failed = 0;
        try {
            $this->transfer($curl, $url, $listing, true);
            rewind($listing);
            while ($attempts < self::MAX_DOWNLOADS && ($line = fgets($listing)) !== false) {
                $name = rtrim($line, "\r\n");
                if (!preg_match('/\A[a-z0-9][a-z0-9_.() -]{0,174}\.(pdf|xlsx|txt|csv)\z/i', $name)
                    || str_contains($name, '..')
                    || preg_match('/\A(con|prn|aux|nul|com[0-9]|lpt[0-9])[ .]/i', $name)) {
                    continue;
                }
                $target = $directory . DIRECTORY_SEPARATOR . $name;
                if (file_exists($target) || is_link($target)) {
                    continue;
                }
                ++$attempts;
                try {
                    $added += (int)$this->download($curl, $url . rawurlencode($name), $target);
                } catch (RuntimeException) {
                    ++$failed;
                }
            }
        } finally {
            fclose($listing);
        }

        if ($failed) {
            throw new RuntimeException("DHL-SFTP-Abruf fehlgeschlagen fuer $failed Datei(en).");
        }
        return $added;
    }

    private function setting(string $name): string
    {
        if ($this->settings !== null) {
            return (string)($this->settings[$name] ?? '');
        }
        return (string)getenv('DHL_BILLING_SFTP_' . $name);
    }

    private function localFile(string $name): string
    {
        $path = realpath($this->setting($name));
        if (!$path || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('DHL-SFTP-Datei fuer ' . $name . ' nicht lesbar.');
        }

        return $path;
    }

    private function connection(): CurlHandle
    {
        if (!function_exists('curl_version') || !in_array('sftp', curl_version()['protocols'], true)) {
            throw new RuntimeException('DHL-SFTP erfordert cURL mit SFTP-Unterstuetzung.');
        }
        $username = $this->setting('USERNAME');
        $password = $this->setting('PASSWORD');
        $key = $this->setting('PRIVATE_KEY');
        if ($username === '' || ($password === '') === ($key === '')) {
            throw new RuntimeException('DHL-SFTP erfordert Benutzername und Passwort oder Private Key.');
        }
        $options = [
            CURLOPT_USERNAME => $username,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'sftp';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_SFTP;
        }
        if ($key !== '') {
            $options[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PUBLICKEY;
            $options[CURLOPT_SSH_PRIVATE_KEYFILE] = $this->localFile('PRIVATE_KEY');
            $options[CURLOPT_KEYPASSWD] = $this->setting('PASSPHRASE');
        } else {
            $options[CURLOPT_SSH_AUTH_TYPES] = CURLSSH_AUTH_PASSWORD;
            $options[CURLOPT_PASSWORD] = $password;
        }

        $pin = $this->setting('HOSTKEY_SHA256');
        if ($pin === '') {
            $options[CURLOPT_SSH_KNOWNHOSTS] = $this->localFile('KNOWN_HOSTS');
        } elseif ($this->setting('KNOWN_HOSTS') !== '' || !defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')
            || !preg_match('~\ASHA256:([A-Za-z0-9+/]{43})=?\z~', $pin, $match)) {
            throw new RuntimeException('DHL-SFTP-Hostkey ungueltig, mehrdeutig oder nicht unterstuetzt.');
        } else {
            $options[CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256] = $match[1] . '=';
        }
        try {
            $curl = curl_init();
            $configured = $curl && @curl_setopt_array($curl, $options);
        } catch (\Throwable) {
            // A cURL exception trace can contain the complete options, including credentials.
            $configured = false;
        }
        if (!$configured) {
            throw new RuntimeException('DHL-SFTP-Konfiguration fehlgeschlagen.');
        }

        return $curl;
    }

    private function transfer(CurlHandle $curl, string $url, $stream, bool $listing): void
    {
        $limit = $listing ? self::MAX_LIST_BYTES : self::MAX_BYTES;
        $received = 0;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_DIRLISTONLY => $listing,
            CURLOPT_MAXFILESIZE => $limit,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use ($stream, &$received, $limit): int {
                $received += strlen($data);
                return $received > $limit ? 0 : (int)@fwrite($stream, $data);
            },
        ];
        try {
            $ok = @curl_setopt_array($curl, $options) && @curl_exec($curl);
        } catch (\Throwable) {
            $ok = false;
        }
        if (!$ok || $received > $limit || (!$listing && !$received) || !@fflush($stream)) {
            throw new RuntimeException('DHL-SFTP-Abruf fehlgeschlagen (cURL ' . curl_errno($curl) . ').');
        }
    }

    private function download(CurlHandle $curl, string $url, string $target): bool
    {
        $temp = dirname($target) . DIRECTORY_SEPARATOR . '.dhl-' . bin2hex(random_bytes(12)) . '.part';
        $stream = @fopen($temp, 'xb');
        if (!$stream) {
            throw new RuntimeException('DHL-SFTP-Zwischendatei nicht erstellbar.');
        }
        try {
            if (!@chmod($temp, 0600)) {
                throw new RuntimeException('DHL-SFTP-Dateirechte nicht setzbar.');
            }
            $this->transfer($curl, $url, $stream, false);
            fclose($stream);
            // link() publishes atomically and never replaces an existing destination.
            if (@link($temp, $target)) {
                return true;
            }
            if (file_exists($target) || is_link($target)) {
                return false;
            }
            throw new RuntimeException('DHL-SFTP-Ablage per Hardlink fehlgeschlagen.');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($temp);
        }
    }
}
