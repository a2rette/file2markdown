<?php

/**
 * Generates the PDF fixtures of the tests: php tests/fixtures/generate.php
 * - untagged.pdf: a heading, a paragraph on two lines with a footnote reference, a small table, a footnote.
 * - tagged.pdf: the same kind of content with a structure tree (H1, P, L/LI, Table).
 * - layout.pdf: leader dots (in the text string, then dot by dot), an ellipsis, a table under a title in a larger size,
 *   a column whose header does not overlap its values.
 */

/**
 * PDF file from its objects (dictionary strings, streams given as ['dict' => ..., 'stream' => ...]); object 1 is the catalog.
 */
function pdf(array $objects): string
{
    $pdf = "%PDF-1.7\n";
    $offsets = [];
    foreach ($objects as $index => $object) {
        $number = $index + 1;
        $offsets[$number] = \strlen($pdf);
        if (\is_array($object)) {
            $body = \rtrim($object['dict'], '>') . ' /Length ' . \strlen($object['stream']) . " >>\nstream\n" . $object['stream'] . "\nendstream";
        } else {
            $body = $object;
        }
        $pdf .= $number . " 0 obj\n" . $body . "\nendobj\n";
    }
    $xref = \strlen($pdf);
    $pdf .= "xref\n0 " . (\count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $pdf .= \sprintf("%010d 00000 n \n", $offset);
    }
    $pdf .= "trailer\n<< /Size " . (\count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    return $pdf;
}

$font = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
$bold = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

$untagged = <<<'PDF'
BT /F2 20 Tf 72 760 Td (Annual report) Tj ET
BT /F1 11 Tf 72 720 Td (The budget of the association grew this year thanks to new members and a) Tj ET
BT /F1 11 Tf 72 706 Td (grant from the city, as shown in the table below.) Tj ET
BT /F1 7 Tf 342 710 Td (1) Tj ET
BT /F2 11 Tf 72 660 Td (Item) Tj 150 0 Td (2025) Tj 100 0 Td (2026) Tj ET
BT /F1 11 Tf 72 645 Td (Members) Tj 150 0 Td (120) Tj 100 0 Td (150) Tj ET
BT /F1 11 Tf 72 630 Td (Grants) Tj 150 0 Td (3000) Tj 100 0 Td (4500) Tj ET
BT /F1 8 Tf 72 80 Td (1 Decision of the city council of 12 March.) Tj ET
PDF;

file_put_contents(__DIR__ . '/untagged.pdf', pdf([
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R >>',
    ['dict' => '<< >>', 'stream' => $untagged],
    $font,
    $bold,
]));

$tagged = <<<'PDF'
/H1 << /MCID 0 >> BDC BT /F2 20 Tf 72 760 Td (Meeting minutes) Tj ET EMC
/P << /MCID 1 >> BDC BT /F1 11 Tf 72 720 Td (The members approved the accounts and elected a new board for two years.) Tj ET EMC
/LI << /MCID 2 >> BDC BT /F1 11 Tf 72 690 Td (Accounts approved) Tj ET EMC
/LI << /MCID 3 >> BDC BT /F1 11 Tf 72 676 Td (Board elected) Tj ET EMC
/TD << /MCID 4 >> BDC BT /F2 11 Tf 72 640 Td (Name) Tj ET EMC
/TD << /MCID 5 >> BDC BT /F2 11 Tf 222 640 Td (Role) Tj ET EMC
/TD << /MCID 6 >> BDC BT /F1 11 Tf 72 625 Td (Alice) Tj ET EMC
/TD << /MCID 7 >> BDC BT /F1 11 Tf 222 625 Td (Chair) Tj ET EMC
/Artifact BMC BT /F1 8 Tf 72 40 Td (Page 1) Tj ET EMC
PDF;

file_put_contents(__DIR__ . '/tagged.pdf', pdf([
    '<< /Type /Catalog /Pages 2 0 R /MarkInfo << /Marked true >> /StructTreeRoot 7 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R /StructParents 0 >>',
    ['dict' => '<< >>', 'stream' => $tagged],
    $font,
    $bold,
    '<< /Type /StructTreeRoot /K 8 0 R >>',
    '<< /Type /StructElem /S /Document /P 7 0 R /K [9 0 R 10 0 R 11 0 R 14 0 R] >>',
    '<< /Type /StructElem /S /H1 /P 8 0 R /Pg 3 0 R /K 0 >>',
    '<< /Type /StructElem /S /P /P 8 0 R /Pg 3 0 R /K 1 >>',
    '<< /Type /StructElem /S /L /P 8 0 R /K [12 0 R 13 0 R] >>',
    '<< /Type /StructElem /S /LI /P 11 0 R /Pg 3 0 R /K 2 >>',
    '<< /Type /StructElem /S /LI /P 11 0 R /Pg 3 0 R /K 3 >>',
    '<< /Type /StructElem /S /Table /P 8 0 R /K [15 0 R 16 0 R] >>',
    '<< /Type /StructElem /S /TR /P 14 0 R /K [17 0 R 18 0 R] >>',
    '<< /Type /StructElem /S /TR /P 14 0 R /K [19 0 R 20 0 R] >>',
    '<< /Type /StructElem /S /TH /P 15 0 R /Pg 3 0 R /K 4 >>',
    '<< /Type /StructElem /S /TH /P 15 0 R /Pg 3 0 R /K 5 >>',
    '<< /Type /StructElem /S /TD /P 16 0 R /Pg 3 0 R /K 6 >>',
    '<< /Type /StructElem /S /TD /P 16 0 R /Pg 3 0 R /K 7 >>',
]));

// leader dots in the same string as the text, then drawn dot by dot; a table under a title in a larger size, whose two
// parts are far apart, with a column whose header does not overlap its values
$layout = <<<'PDF'
BT /F1 11 Tf 72 760 Td (Introduction.........................................) Tj 260 0 Td (3) Tj ET
BT /F1 11 Tf 72 745 Td (Budget) Tj [(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)(.)] TJ 255 0 Td (12) Tj ET
BT /F1 11 Tf 72 700 Td (Wait... the meeting ended.) Tj ET
BT /F2 14 Tf 72 640 Td (ACTION) Tj 80 0 Td (\(2 %\)) Tj ET
BT /F1 14 Tf 72 622 Td (Support to the members of the association) Tj ET
BT /F2 10 Tf 72 595 Td (Item) Tj 150 0 Td (2025) Tj 100 0 Td (2026) Tj 80 0 Td (Share) Tj ET
BT /F1 10 Tf 72 582 Td (Members) Tj 150 0 Td (120) Tj 100 0 Td (150) Tj 110 0 Td (40 %) Tj ET
BT /F1 10 Tf 72 569 Td (Grants) Tj 150 0 Td (3000) Tj 100 0 Td (4500) Tj 110 0 Td (60 %) Tj ET
PDF;

file_put_contents(__DIR__ . '/layout.pdf', pdf([
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R >>',
    ['dict' => '<< >>', 'stream' => $layout],
    $font,
    $bold,
]));

echo "untagged.pdf, tagged.pdf and layout.pdf written\n";
