<?php

declare(strict_types=1);

function invoicePdf(array $attachments = [], string $trailer = ''): string
{
    $objects = [
        1 => '<</Type/Catalog/Pages 2 0 R>>',
        2 => '<</Type/Pages/Count 1/Kids[3 0 R]>>',
        3 => '<</Type/Page/Parent 2 0 R/MediaBox[0 0 595 842]/Resources<<>>>>',
    ];
    $files = '';
    foreach ($attachments as [$data, $filter]) {
        $id = count($objects) + 1;
        $objects[] = '<</Type/EmbeddedFile/Subtype/text#2Fxml' . $filter . '/Length ' . strlen($data)
            . ">>stream\r\n" . $data . "\nendstream";
        $objects[] = "<</Type/Filespec/F(factur-x.xml)/EF<</F $id 0 R>>>>";
        $files .= ($id + 1) . ' 0 R ';
    }
    if ($files !== '') {
        $objects[1] = "<</Type/Catalog/Pages 2 0 R/AF[$files]>>";
    }
    $pdf = "%PDF-1.7\n";
    $xref = "0000000000 65535 f \n";
    foreach ($objects as $id => $object) {
        $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= "$id 0 obj\n$object\nendobj\n";
    }
    $size = count($objects) + 1;
    return $pdf . "xref\n0 $size\n$xref" . "trailer\n<</Size $size/Root 1 0 R$trailer>>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
}

return <<<'XML'
<r:CrossIndustryInvoice xmlns:r="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"
    xmlns:a="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100">
    <r:ExchangedDocumentContext><a:ID>888</a:ID></r:ExchangedDocumentContext>
    <r:ExchangedDocument><a:ID>0012345</a:ID></r:ExchangedDocument>
    <r:SupplyChainTradeTransaction>
        <a:ApplicableHeaderTradeAgreement>
            <a:SellerTradeParty><a:Name>DHL &amp; Test</a:Name></a:SellerTradeParty>
        </a:ApplicableHeaderTradeAgreement>
        <a:ApplicableHeaderTradeSettlement>
            <a:InvoiceCurrencyCode>EUR</a:InvoiceCurrencyCode>
            <a:SpecifiedTradeSettlementHeaderMonetarySummation>
                <a:LineTotalAmount>123.45</a:LineTotalAmount>
                <a:TaxBasisTotalAmount>12.29</a:TaxBasisTotalAmount>
                <a:GrandTotalAmount>14.63</a:GrandTotalAmount>
            </a:SpecifiedTradeSettlementHeaderMonetarySummation>
        </a:ApplicableHeaderTradeSettlement>
    </r:SupplyChainTradeTransaction>
</r:CrossIndustryInvoice>
XML;
