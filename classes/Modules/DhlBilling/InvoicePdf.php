<?php

declare(strict_types=1);

namespace Xentral\Modules\DhlBilling;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Inspect a DHL PDF with at most one directly sized, plain or Flate-compressed attachment. */
final class InvoicePdf
{
    private const LIMIT = 5 * 1024 * 1024;
    private const UNKNOWN = ['invoice' => '', 'netCents' => null, 'seller' => ''];

    /** @return array{invoice: string, netCents: ?int, seller: string} */
    public function inspect(string $path): array
    {
        if (str_contains($path, '://') || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('DHL-PDF nicht lesbar.');
        }
        $pdf = @file_get_contents($path, false, null, 0, self::LIMIT + 1);
        if ($pdf === false || strlen($pdf) > self::LIMIT) {
            throw new RuntimeException('DHL-PDF nicht lesbar oder groesser als 5 MiB.');
        }
        // Linearized DHL PDFs have an early %%EOF. Check the final pointer to a table or stream.
        $xrefPattern = '~\G(?:xref\s+\d+\s+\d+\s+\d{10}\s+\d{5}\s+[nf]|\d+\s+\d+\s+obj\s*<<.{0,4096}?/Type\s*/XRef\b)~s';
        if (!preg_match('/\A%PDF-(?:1\.[0-7]|2\.0)[ \t]*[\r\n]/', $pdf)
            || !preg_match('/startxref\s+(\d{1,10})\s+%%EOF\s*\z/', $pdf, $xref)
            || (int)$xref[1] >= strlen($pdf)
            || !preg_match($xrefPattern, $pdf, $match, 0, (int)$xref[1])
            || !preg_match('~/Root\s+\d+\s+\d+\s+R\b~', $pdf)
            || !preg_match('~/Type\s*/(?:Page|ObjStm)\b~', $pdf)) {
            throw new RuntimeException('Ungueltige oder unvollstaendige DHL-PDF.');
        }
        if (strpos($pdf, '%PDF-', 1) !== false) {
            throw new RuntimeException('DHL-PDF mehrdeutig: mehrere PDF-Kopfzeilen.');
        }
        // PDF names can escape any byte of /Encrypt with #xx.
        if (preg_match('~/(?:E|#45)(?:n|#6[eE])(?:c|#63)(?:r|#72)(?:y|#79)(?:p|#70)(?:t|#74)\b~', $pdf)) {
            throw new RuntimeException('Die DHL-PDF ist verschluesselt.');
        }

        $xml = $this->attachment($pdf);
        if ($xml === '' || str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false
            || !class_exists(DOMDocument::class)) {
            return self::UNKNOWN;
        }
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype) {
            return self::UNKNOWN;
        }

        return $this->invoiceData(new DOMXPath($document));
    }

    private function attachment(string $pdf): string
    {
        $pattern = '~/Type\s*/EmbeddedFile\b~';
        if (!preg_match($pattern, $pdf, $match, PREG_OFFSET_CAPTURE)) {
            return '';
        }
        $position = $match[0][1];
        if (preg_match($pattern, $pdf, $match, 0, $position + 1)) {
            throw new RuntimeException('DHL-PDF mehrdeutig: mehrere eingebettete Dateien.');
        }
        $start = strrpos($pdf, 'obj', $position - strlen($pdf));
        if ($start === false || !preg_match('/\Gobj\s*(<<.{1,4096}?>>)\s*stream(?:\r\n?|\n)/s', $pdf, $header, 0, $start)
            || $position >= $start + strlen($header[0])
            || !preg_match('~/Length\s+(\d{1,10})\b(?!\s+\d+\s+R\b)~', $header[1], $length)) {
            return '';
        }
        $offset = $start + strlen($header[0]);
        $end = $offset + (int)$length[1];
        if ($end > strlen($pdf) || !preg_match('/\G\s*endstream\s*endobj\b/', $pdf, $match, 0, $end)) {
            throw new RuntimeException('Unvollstaendiger Anhang in DHL-PDF.');
        }
        $data = substr($pdf, $offset, (int)$length[1]);
        if (!preg_match('~/Filter\b~', $header[1])) {
            return $data;
        }
        if (!preg_match('~/Filter\s*(?:/FlateDecode\b|\[\s*/FlateDecode\s*\])~', $header[1])
            || !function_exists('inflate_init')) {
            return '';
        }

        // Bound each inflate step as well as the total, regardless of the advertised XML size.
        $context = inflate_init(ZLIB_ENCODING_DEFLATE);
        $xml = '';
        for ($i = 0; $i < strlen($data); $i += 1024) {
            $chunk = @inflate_add($context, substr($data, $i, 1024));
            if ($chunk === false) {
                return '';
            }
            if (strlen($xml) + strlen($chunk) > self::LIMIT) {
                throw new RuntimeException('DHL-PDF-Anhang entpackt groesser als 5 MiB.');
            }
            $xml .= $chunk;
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                return inflate_get_read_len($context) === strlen($data) ? $xml : '';
            }
        }
        return '';
    }

    private function invoiceData(DOMXPath $xpath): array
    {
        $xpath->registerNamespace('r', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
        $xpath->registerNamespace('a', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
        $value = static function (string $path) use ($xpath): string {
            $nodes = $xpath->query('/r:CrossIndustryInvoice/' . $path, null, false);
            if ($nodes->length > 1) {
                throw new RuntimeException('DHL-Rechnungsdaten in PDF mehrdeutig.');
            }
            return trim($nodes->item(0)->textContent ?? '');
        };

        $trade = 'r:SupplyChainTradeTransaction/';
        $settlement = $trade . 'a:ApplicableHeaderTradeSettlement/';
        $amount = $settlement . 'a:SpecifiedTradeSettlementHeaderMonetarySummation/a:TaxBasisTotalAmount';
        $invoice = $value('r:ExchangedDocument/a:ID');
        $seller = $value($trade . 'a:ApplicableHeaderTradeAgreement/a:SellerTradeParty/a:Name');
        $currency = $value($settlement . 'a:InvoiceCurrencyCode');
        $amountCurrency = $value($amount . '/@currencyID');
        if ($currency !== '' && $amountCurrency !== '' && $currency !== $amountCurrency) {
            throw new RuntimeException('DHL-Waehrung in PDF mehrdeutig.');
        }
        $net = $value($amount);
        $netCents = null;
        if (($currency ?: $amountCurrency) === 'EUR' && preg_match('/^(-?\d{1,12})(?:\.(\d{1,2})0*)?$/D', $net, $parts)) {
            $netCents = (int)($parts[1] . str_pad($parts[2] ?? '', 2, '0'));
        }

        return [
            'invoice' => preg_match('/^\d{1,32}$/D', $invoice) ? $invoice : '',
            'netCents' => $netCents,
            'seller' => $seller,
        ];
    }
}
