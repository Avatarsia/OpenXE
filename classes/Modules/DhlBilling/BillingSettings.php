<?php

declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use DomainException;
use InvalidArgumentException;

final class BillingSettings
{
    // This dedicated .env belongs to one installation. Never edit the application .env.
    private const HEADER = "# OpenXE DHL billing v1 (percent-encoded values)\n";
    private const DEFAULTS = [
        'source' => 'manual',
        'folder' => 'inbox',
        'auto_send' => '0',
        'url' => '',
        'username' => '',
        'fingerprint' => '',
        'password' => '',
    ];

    private string $directory;

    public function __construct()
    {
        $path = (string)getenv('DHL_BILLING_CONFIG_DIR');
        $this->directory = $path === '' ? '/var/lib/openxe/dhl-billing' : rtrim($path, '/\\');
    }

    /** Return only information that may appear in an admin form. */
    public function view(): array
    {
        $saved = $this->read();
        $values = $saved ?? self::DEFAULTS;
        $values['has_password'] = $values['password'] !== '';
        unset($values['password']);
        $values['auto_send'] = $values['auto_send'] === '1';
        $values['external'] = $saved === null && (string)getenv('DHL_BILLING_INBOX') !== '';
        $values['directory'] = $this->directory;
        $values['writable'] = $this->available() && is_writable($this->directory);
        $values['known_hosts'] = $values['writable'] && $this->hasKnownHosts();
        $values['supports_pin'] = defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256');
        $values['supports_sftp'] = function_exists('curl_version')
            && in_array('sftp', curl_version()['protocols'], true);
        return $values;
    }

    /** @return array{directory:string,auto_send:bool,sftp:?array}|null */
    public function runtime(): ?array
    {
        $saved = $this->read();
        if ($saved === null) {
            $inbox = (string)getenv('DHL_BILLING_INBOX');
            return $inbox === '' ? null : [
                'directory' => $inbox,
                'auto_send' => getenv('DHL_BILLING_AUTO_SEND') === '1',
                'sftp' => null,
            ];
        }
        if ($saved['source'] === 'manual') {
            return null;
        }
        $this->validate($saved);
        $sftp = [];
        if ($saved['source'] === 'sftp') {
            $sftp = [
                'URL' => $saved['url'],
                'USERNAME' => $saved['username'],
                'PASSWORD' => $saved['password'],
                'HOSTKEY_SHA256' => $saved['fingerprint'],
                'KNOWN_HOSTS' => $saved['fingerprint'] === '' ? $this->directory . '/known_hosts' : '',
            ];
        }
        return [
            'directory' => $this->inbox($saved['folder'], false),
            'auto_send' => $saved['auto_send'] === '1',
            'sftp' => $sftp,
        ];
    }

    public function save(#[\SensitiveParameter] array $input): void
    {
        if (!$this->available() || !is_writable($this->directory)) {
            throw new DomainException('Bitte zuerst das geschützte DHL-Konfigurationsverzeichnis einrichten.');
        }
        $saved = $this->read();
        $values = self::DEFAULTS;
        foreach ($values as $key => $default) {
            if (isset($input[$key]) && !is_string($input[$key])) {
                throw new InvalidArgumentException('Ungültiger Wert in den DHL-Einstellungen.');
            }
        }
        $values['source'] = $input['source'] ?? '';
        if ($values['source'] !== 'manual') {
            $values['folder'] = trim($input['folder'] ?? '');
            $values['auto_send'] = $input['auto_send'] ?? '0';
        }
        if ($values['source'] === 'sftp') {
            foreach (['url', 'username', 'fingerprint'] as $name) {
                $values[$name] = trim($input[$name] ?? '');
            }
            $values['password'] = $input['password'] ?? '';
            // Never reuse a secret for a different server, host key or account.
            if ($values['password'] === '' && $saved !== null && $saved['source'] === 'sftp'
                && $saved['url'] === $values['url'] && $saved['username'] === $values['username']
                && $saved['fingerprint'] === $values['fingerprint']) {
                $values['password'] = $saved['password'];
            }
        }
        $this->validate($values);
        if ($values['source'] !== 'manual') {
            $this->inbox($values['folder'], true);
        }
        $this->write($values);
    }

    private function validate(#[\SensitiveParameter] array $values): void
    {
        if (!in_array($values['source'], ['manual', 'folder', 'sftp'], true)
            || !in_array($values['auto_send'], ['0', '1'], true)) {
            throw new InvalidArgumentException('Bitte eine gültige Importquelle und Übergabe wählen.');
        }
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/', $values['folder'])
            || strcasecmp($values['folder'], 'known_hosts') === 0) {
            throw new InvalidArgumentException('Ordnername mit 1 bis 64 Zeichen aus Buchstaben, Ziffern, - und _ wählen.');
        }
        if ($values['source'] !== 'sftp') {
            return;
        }
        if (!SftpInbox::isValidUrl($values['url'])) {
            throw new InvalidArgumentException('Bitte eine SFTP-Verzeichnis-URL ohne Zugangsdaten angeben.');
        }
        foreach (['username' => 255, 'password' => 2048] as $name => $max) {
            $value = $values[$name];
            if ($value === '' || strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new InvalidArgumentException('Bitte SFTP-Benutzer und Passwort angeben. Bei Änderungen der Verbindung das Passwort neu eingeben.');
            }
        }
        if ($values['fingerprint'] === '') {
            if (!$this->hasKnownHosts()) {
                throw new InvalidArgumentException('Bitte einen bestätigten Fingerprint angeben oder known_hosts bereitstellen.');
            }
        } elseif (!defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')
            || !preg_match('~\ASHA256:[A-Za-z0-9+/]{43}=?\z~', $values['fingerprint'])) {
            throw new InvalidArgumentException('Der SHA256-Fingerprint ist ungültig oder wird von cURL nicht unterstützt.');
        }
    }

    private function hasKnownHosts(): bool
    {
        $path = $this->directory . '/known_hosts';
        return !is_link($path) && is_file($path) && is_readable($path) && filesize($path) > 0;
    }

    private function inbox(string $name, bool $create): string
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . $name;
        if ($create && !file_exists($path) && !is_link($path)) {
            @mkdir($path, 0700);
        }
        if (is_link($path) || !is_dir($path) || !is_readable($path) || !is_writable($path)
            || realpath($path) !== realpath($this->directory) . DIRECTORY_SEPARATOR . $name
            || (DIRECTORY_SEPARATOR === '/' && (fileperms($path) & 0002))) {
            throw new DomainException('Der DHL-Eingangsordner ist nicht verfügbar oder unsicher.');
        }
        return $path;
    }

    private function available(): bool
    {
        $dir = $this->directory;
        $real = realpath($dir);
        if (!$real || dirname($real) === $real || !is_dir($dir) || !is_readable($dir)
            || str_replace('/', DIRECTORY_SEPARATOR, $dir) !== $real || is_link($dir)
            || (DIRECTORY_SEPARATOR === '/' && (fileperms($dir) & 0077))) {
            return false;
        }
        foreach ([dirname(__DIR__, 3), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
            if ($root !== '' && ($root = realpath($root)) !== false) {
                $prefix = rtrim($root, '/\\') . DIRECTORY_SEPARATOR;
                if (strncasecmp($real . DIRECTORY_SEPARATOR, $prefix, strlen($prefix)) === 0) {
                    return false;
                }
            }
        }
        return true;
    }

    private function read(): ?array
    {
        if (!$this->available()) {
            if (file_exists($this->directory) || is_link($this->directory)) {
                throw new DomainException('Das DHL-Verzeichnis muss privat (0700) und außerhalb des Webverzeichnisses liegen.');
            }
            return null;
        }
        $path = $this->directory . '/.env';
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        $error = new DomainException('Die DHL-.env ist nicht lesbar, unsicher oder gehört nicht zum DHL-Import.');
        if (is_link($path) || !is_file($path) || (DIRECTORY_SEPARATOR === '/' && (fileperms($path) & 0077))) {
            throw $error;
        }
        $content = @file_get_contents($path, false, null, 0, 16384);
        if ($content === false || strlen($content) >= 16384 || !str_starts_with($content, self::HEADER)) {
            throw $error;
        }
        $lines = explode("\n", substr($content, strlen(self::HEADER)));
        $values = [];
        foreach (self::DEFAULTS as $key => $default) {
            $prefix = 'DHL_BILLING_' . strtoupper($key) . '=';
            $line = array_shift($lines);
            if ($line === null || !str_starts_with($line, $prefix)) {
                throw $error;
            }
            $values[$key] = rawurldecode(substr($line, strlen($prefix)));
        }
        if ($lines !== ['']) {
            throw $error;
        }
        return $values;
    }

    private function write(#[\SensitiveParameter] array $values): void
    {
        $content = self::HEADER;
        foreach ($values as $key => $value) {
            $content .= 'DHL_BILLING_' . strtoupper($key) . '=' . rawurlencode($value) . "\n";
        }
        $path = $this->directory . '/.env';
        $temp = $this->directory . '/.env-' . bin2hex(random_bytes(12));
        $stream = @fopen($temp, 'xb');
        if (!$stream) {
            throw new DomainException('Die DHL-Einstellungen können nicht geschrieben werden.');
        }
        try {
            $ok = @chmod($temp, 0600) && @fwrite($stream, $content) === strlen($content) && @fflush($stream);
            fclose($stream);
            if (!$ok || !@rename($temp, $path)) {
                throw new DomainException('Die DHL-Einstellungen konnten nicht gespeichert werden.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (file_exists($temp)) {
                @unlink($temp);
            }
        }
    }
}
