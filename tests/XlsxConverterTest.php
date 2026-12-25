<?php

namespace File2Markdown\Tests;

use File2Markdown\Xlsx\XlsxConverter;
use PHPUnit\Framework\TestCase;

final class XlsxConverterTest extends TestCase
{
    public function testSheetsTitleTableNotesAndFormats(): void
    {
        $markdown = (new XlsxConverter())->convert($this->workbook());

        $expected = "## Budget\n\n"
            . "Budget 2026\n\n"
            . "| Item | Amount | Share | Date | Time |\n"
            . "| --- | --- | --- | --- | --- |\n"
            . "| Rent | 1200.50 | 12.5 % | 2026-01-15 | 10:30 |\n"
            . "| Thousands | 3.5 | TRUE |  |  |\n\n"
            . "Source: accounts";
        $this->assertSame($expected, $markdown);
    }

    public function testHiddenSheetsAndRowsAreSkipped(): void
    {
        $markdown = (new XlsxConverter())->convert($this->workbook());

        $this->assertStringNotContainsString('Secret', $markdown);
        $this->assertStringNotContainsString('hidden row', $markdown);
    }

    public function testNotAWorkbook(): void
    {
        $this->assertNull((new XlsxConverter())->convert('not a zip'));
    }

    /**
     * A small workbook: a visible sheet (title, table, hidden row, note) and a hidden sheet.
     */
    private function workbook(): string
    {
        $file = \tempnam(\sys_get_temp_dir(), 'test');
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
            . '<sheet name="Budget" sheetId="1" r:id="rId1"/><sheet name="Secret" sheetId="2" state="hidden" r:id="rId2"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Target="worksheets/sheet2.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<si><t>Budget 2026</t></si><si><t>Item</t></si><si><t>Amount</t></si><si><t>Share</t></si><si><t>Date</t></si>'
            . '<si><r><t>Re</t></r><r><t>nt</t></r></si><si><t>Source: accounts</t></si><si><t>Time</t></si></sst>');
        // styles: 0 general, 1 "0.00", 2 "0.0%", 3 date (14), 4 thousands "0.0,", 5 time "h:mm"
        $zip->addFromString('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts><numFmt numFmtId="164" formatCode="0.0%"/><numFmt numFmtId="165" formatCode="0.0,"/><numFmt numFmtId="166" formatCode="h:mm"/></numFmts>'
            . '<cellXfs><xf numFmtId="0"/><xf numFmtId="2"/><xf numFmtId="164"/><xf numFmtId="14"/><xf numFmtId="165"/><xf numFmtId="166"/></cellXfs></styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c></row>'
            . '<row r="2"><c r="A2" t="s"><v>1</v></c><c r="B2" t="s"><v>2</v></c><c r="C2" t="s"><v>3</v></c><c r="D2" t="s"><v>4</v></c><c r="E2" t="s"><v>7</v></c></row>'
            . '<row r="3"><c r="A3" t="s"><v>5</v></c><c r="B3" s="1"><v>1200.5</v></c><c r="C3" s="2"><v>0.125</v></c><c r="D3" s="3"><v>46037</v></c><c r="E3" s="5"><v>0.4375</v></c></row>'
            . '<row r="4" hidden="1"><c r="A4" t="inlineStr"><is><t>hidden row</t></is></c><c r="B4"><v>1</v></c></row>'
            . '<row r="5"><c r="A5" t="inlineStr"><is><t>Thousands</t></is></c><c r="B5" s="4"><v>3456</v></c><c r="C5" t="b"><v>1</v></c></row>'
            . '<row r="7"><c r="A7" t="s"><v>6</v></c></row>'
            . '</sheetData></worksheet>');
        $zip->addFromString('xl/worksheets/sheet2.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="inlineStr"><is><t>Secret</t></is></c><c r="B1"><v>1</v></c></row></sheetData></worksheet>');
        $zip->close();
        $content = \file_get_contents($file);
        \unlink($file);
        return $content;
    }
}
