<?php

declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Xentral\Components\Database\Database;
use Xentral\Core\DependencyInjection\ContainerInterface;
use Xentral\Modules\LexwareOffice\Exception\LexwareOfficeException;
use Xentral\Modules\LexwareOffice\Service\LexwareOfficeApiClient;

final class BillingService
{
    private const FIELDS = 'id, number, pdf_hash IS NOT NULL AS has_pdf, format, net_cents, state, voucher_id, created_at';

    public function __construct(
        private Database $db,
        private LexwareOfficeApiClient $client,
        private Closure $apiKey
    ) {
        $db->perform("CREATE TABLE IF NOT EXISTS dhl_billing_invoice (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            number VARCHAR(32) NOT NULL UNIQUE,
            pdf_hash CHAR(64) UNIQUE, detail_hash CHAR(64) UNIQUE,
            pdf MEDIUMBLOB, seller VARCHAR(255) NOT NULL DEFAULT '',
            auto_eligible TINYINT NOT NULL DEFAULT 0, net_cents BIGINT,
            format VARCHAR(12) NOT NULL DEFAULT '', state VARCHAR(12) NOT NULL DEFAULT 'ready',
            voucher_id VARCHAR(128), file_id VARCHAR(128), created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->perform("CREATE TABLE IF NOT EXISTS dhl_billing_line (
            invoice_id INT UNSIGNED NOT NULL, line_no INT UNSIGNED NOT NULL,
            tracking VARCHAR(40) NOT NULL, product TEXT NOT NULL, service TEXT NOT NULL,
            weight_grams BIGINT, amount_cents BIGINT,
            PRIMARY KEY (invoice_id, line_no), KEY tracking_invoice (tracking, invoice_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function fromContainer(ContainerInterface $container): self
    {
        return new self(
            $container->get('Database'),
            $container->get('LexwareOfficeApiClient'),
            static fn() => $container->get('LexwareOfficeConfigService')->getApiKey()
        );
    }

    public function known(string $sha256): bool
    {
        return (bool)$this->db->fetchValue(
            'SELECT 1 FROM dhl_billing_invoice WHERE pdf_hash = :hash OR detail_hash = :hash LIMIT 1',
            ['hash' => $sha256]
        );
    }

    public function import(?string $pdfPath, ?string $detailPath, string $detailName = '', string $number = ''): int
    {
        if (!$pdfPath && !$detailPath) {
            throw new InvalidArgumentException('Bitte Rechnung oder Positionsdatei auswaehlen.');
        }
        $pdfHash = $pdfPath ? hash_file('sha256', $pdfPath) : null;
        $detailHash = $detailPath ? hash_file('sha256', $detailPath) : null;
        try {
            $meta = $pdfPath ? (new InvoicePdf())->inspect($pdfPath) : null;
            $details = $detailPath ? (new ShipmentFile())->parse($detailPath, $detailName) : null;
        } catch (RuntimeException $error) {
            throw new InvalidArgumentException($error->getMessage());
        }
        $numbers = array_unique(array_diff([trim($number), $meta['invoice'] ?? '', $details['invoice'] ?? ''], ['']));
        if (count($numbers) > 1) {
            throw new InvalidArgumentException('Rechnungsnummern stimmen nicht ueberein.');
        }
        $number = reset($numbers);
        if (!$number || !preg_match('/^\d{1,32}$/D', $number)) {
            throw new InvalidArgumentException('Bitte die numerische DHL-Rechnungsnummer angeben.');
        }
        $pdf = $pdfPath ? file_get_contents($pdfPath, false, null, 0, LexwareOfficeApiClient::MAX_UPLOAD_FILE_BYTES + 1) : null;
        if (($pdfPath && (!$pdf || hash('sha256', $pdf) !== $pdfHash))
            || ($detailPath && (!$detailHash || hash_file('sha256', $detailPath) !== $detailHash))) {
            throw new DomainException('Datei waehrend des Imports veraendert. Bitte erneut importieren.');
        }

        $this->db->beginTransaction();
        try {
            // Serialize supplements for the same invoice. Never replace a stored document.
            $this->db->perform(
                'INSERT INTO dhl_billing_invoice (number, created_at) VALUES (:number, NOW())
                 ON DUPLICATE KEY UPDATE id = id',
                ['number' => $number]
            );
            $previous = $this->db->fetchRow(
                'SELECT id, pdf_hash, detail_hash FROM dhl_billing_invoice WHERE number = :number FOR UPDATE',
                ['number' => $number]
            );
            $id = (int)$previous['id'];
            foreach (['pdf_hash' => $pdfHash, 'detail_hash' => $detailHash] as $key => $hash) {
                if ($hash === null || $previous[$key] === $hash) {
                    continue;
                }
                if ($previous[$key] !== null) {
                    throw new DomainException('Zu dieser Nummer liegt bereits eine andere Datei dieses Typs vor.');
                }
                if ($this->known($hash)) {
                    throw new DomainException('Diese Datei wurde bereits einer anderen Rechnung zugeordnet.');
                }
            }
            if ($pdf && !$previous['pdf_hash']) {
                // The mysqli adapter binds strings. Decode the binary data explicitly on the server.
                $this->db->perform(
                    'UPDATE dhl_billing_invoice SET pdf_hash = :hash, pdf = FROM_BASE64(:content),
                        seller = :seller, net_cents = :net, auto_eligible = :eligible WHERE id = :id',
                    [
                        'hash' => $pdfHash, 'content' => base64_encode($pdf), 'id' => $id,
                        'seller' => mb_substr($meta['seller'], 0, 255), 'net' => $meta['netCents'],
                        'eligible' => $meta['invoice'] === $number
                            && in_array($meta['seller'], ['DHL Paket GmbH', 'Deutsche Post AG'], true),
                    ]
                );
            }
            if ($details && !$previous['detail_hash']) {
                $this->db->perform(
                    'UPDATE dhl_billing_invoice SET detail_hash = :hash, format = :format WHERE id = :id',
                    ['hash' => $detailHash, 'format' => $details['format'], 'id' => $id]
                );
                $this->saveLines($id, $details['rows']);
            }
            $this->db->commit();
            return $id;
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function saveLines(int $id, array $rows): void
    {
        foreach (array_chunk($rows, 100, true) as $batch) {
            $values = $params = [];
            foreach ($batch as $n => $row) {
                $values[] = "(:id$n, :line$n, :track$n, :product$n, :service$n, :grams$n, :cents$n)";
                $params += [
                    "id$n" => $id, "line$n" => $n, "track$n" => strtoupper($row['tracking']),
                    "product$n" => $row['product'], "service$n" => $row['service'],
                    "grams$n" => $row['weightGrams'], "cents$n" => $row['amountCents'],
                ];
            }
            $this->db->perform(
                'INSERT INTO dhl_billing_line
                    (invoice_id, line_no, tracking, product, service, weight_grams, amount_cents) VALUES '
                . implode(',', $values), $params
            );
        }
    }

    public function invoices(int $offset = 0, int $limit = 50): array
    {
        return $this->db->fetchAll('SELECT ' . self::FIELDS . ' FROM dhl_billing_invoice ORDER BY id DESC LIMIT '
            . max(0, $offset) . ', ' . min(200, max(1, $limit)));
    }

    public function detail(int $id): array
    {
        $invoice = $this->db->fetchRow(
            'SELECT ' . self::FIELDS . ', seller FROM dhl_billing_invoice WHERE id = :id', ['id' => $id]
        );
        if (!$invoice) {
            throw new DomainException('DHL-Rechnung nicht gefunden.');
        }
        $rows = $this->db->fetchAll(
            'SELECT tracking, product, service, weight_grams AS weightGrams, amount_cents AS amountCents
             FROM dhl_billing_line WHERE invoice_id = :id ORDER BY line_no', ['id' => $id]
        );
        foreach ($rows as &$row) {
            foreach (['weightGrams', 'amountCents'] as $field) {
                if ($row[$field] !== null) {
                    $row[$field] = (int)$row[$field];
                }
            }
        }
        unset($row);
        $amounts = array_column($rows, 'amountCents');
        $sumCents = !$rows || in_array(null, $amounts, true) ? null : array_sum($amounts);
        $shipments = (new ShipmentMatcher($this->db))->match($rows);
        $duplicates = $this->db->fetchAll(
            "SELECT DISTINCT other.tracking, i.number FROM dhl_billing_line other
             JOIN dhl_billing_invoice i ON i.id = other.invoice_id
             WHERE other.invoice_id <> :id AND other.tracking IN (
                 SELECT tracking FROM dhl_billing_line WHERE invoice_id = :id AND tracking <> ''
             )", ['id' => $id]
        );
        $otherNumbers = [];
        foreach ($duplicates as $duplicate) {
            $otherNumbers[$duplicate['tracking']][] = $duplicate['number'];
        }
        foreach ($shipments as &$shipment) {
            if (isset($otherNumbers[$shipment['tracking']])) {
                $shipment['issues'][] = 'Auch auf Rechnung ' . implode(', ', $otherNumbers[$shipment['tracking']]);
            }
        }
        unset($shipment);
        return $invoice + compact('shipments', 'sumCents');
    }

    public function send(int $id, bool $automatic = false): void
    {
        $row = $this->db->fetchRow(
            'SELECT number, state, auto_eligible, pdf_hash, TO_BASE64(pdf) AS content
             FROM dhl_billing_invoice WHERE id = :id', ['id' => $id]
        );
        if (!$row || !$row['pdf_hash']) {
            throw new DomainException('Das Rechnungs-PDF fehlt.');
        }
        if ($automatic && (!$row['auto_eligible'] || $row['state'] !== 'ready')) {
            return;
        }
        if (!in_array($row['state'], ['ready', 'rejected'], true)) {
            throw new DomainException('Versand gesperrt. Bitte zuerst den Lexware-Belegeingang pruefen.');
        }
        $key = ($this->apiKey)();
        if (!$key) {
            throw new DomainException('Bitte zuerst den Lexware-API-Schluessel hinterlegen.');
        }
        $pdf = base64_decode((string)$row['content'], true);
        if (!$pdf || hash('sha256', $pdf) !== $row['pdf_hash']) {
            throw new DomainException('Gespeichertes PDF unvollstaendig. Versand abgebrochen.');
        }
        $tmp = tmpfile();
        if (!$tmp) {
            throw new RuntimeException('PDF-Zwischenspeicher fehlt.');
        }
        try {
            if (fwrite($tmp, $pdf) !== strlen($pdf) || !fflush($tmp)) {
                throw new RuntimeException('PDF konnte nicht bereitgestellt werden.');
            }
            $claimed = $this->db->fetchAffected(
                "UPDATE dhl_billing_invoice SET state = 'sending' WHERE id = :id AND state = :state",
                ['id' => $id, 'state' => $row['state']]
            );
            if ($claimed !== 1) {
                throw new DomainException('Diese Rechnung wird bereits uebertragen.');
            }
            try {
                $result = $this->client->uploadIncomingVoucher(
                    $key, stream_get_meta_data($tmp)['uri'], 'DHL-' . $row['number'] . '.pdf'
                );
            } catch (Throwable $error) {
                $status = $error instanceof LexwareOfficeException ? $error->getCode() : 0;
                $rejected = $status >= 400 && $status < 500 && $status !== 408;
                $this->db->perform(
                    'UPDATE dhl_billing_invoice SET state = :state WHERE id = :id',
                    ['state' => $rejected ? 'rejected' : 'uncertain', 'id' => $id]
                );
                throw new DomainException($rejected
                    ? "Lexware Office hat das PDF abgelehnt (HTTP $status)."
                    : 'Versand unklar. Bitte Belegeingang in Lexware Office pruefen.');
            }
            $this->db->perform(
                "UPDATE dhl_billing_invoice SET state = 'sent', file_id = :file, voucher_id = :voucher WHERE id = :id",
                ['id' => $id, 'file' => $result['id'], 'voucher' => $result['voucherId']]
            );
        } finally {
            fclose($tmp);
        }
    }
}
