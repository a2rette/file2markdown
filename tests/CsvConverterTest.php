<?php

namespace File2Markdown\Tests;

use File2Markdown\Converter;
use File2Markdown\Csv\CsvConverter;
use PHPUnit\Framework\TestCase;

final class CsvConverterTest extends TestCase
{
    public function testCommaQuotedFieldsAndEmptyColumn(): void
    {
        $csv = "level,mission,amount,\r\n"
            . "mission,\"Agriculture, food\",4088,\r\n"
            . "\r\n"
            . "program,\"Line\nbreak | pipe\",833,\r\n";

        $expected = "| level | mission | amount |\n"
            . "| --- | --- | --- |\n"
            . "| mission | Agriculture, food | 4088 |\n"
            . "| program | Line break \\| pipe | 833 |";
        $this->assertSame($expected, (new CsvConverter())->convert($csv));
    }

    public function testSemicolonAndWindows1252(): void
    {
        $csv = \mb_convert_encoding("Libellé;Montant\nCafé, crème;2,50\nThé;1,80\n", 'Windows-1252', 'UTF-8');

        $expected = "| Libellé | Montant |\n"
            . "| --- | --- |\n"
            . "| Café, crème | 2,50 |\n"
            . "| Thé | 1,80 |";
        $this->assertSame($expected, (new CsvConverter())->convert($csv));
    }

    public function testTabSeparatedValues(): void
    {
        $markdown = (new CsvConverter())->convert("a, b\tc\n1\t2\n", 'text/tab-separated-values');

        $this->assertSame("| a, b | c |\n| --- | --- |\n| 1 | 2 |", $markdown);
    }

    public function testSingleColumnGivesParagraphs(): void
    {
        $this->assertSame("one\n\ntwo", (new CsvConverter())->convert("one\ntwo\n"));
    }

    public function testConverterDispatch(): void
    {
        $converter = new Converter();

        $this->assertSame("| a | b |\n| --- | --- |\n| 1 | 2 |", $converter->convert("a;b\n1;2", 'text/csv; charset=UTF-8'));
        $this->assertSame("| a | b |\n| --- | --- |\n| 1 | 2 |", $converter->convert("a,b\n1,2", 'application/vnd.ms-excel'));
        $this->assertNull($converter->convert("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1binary", 'application/vnd.ms-excel'));
        $this->assertSame('text/tab-separated-values', Converter::mimeType('data.tsv'));
    }
}
