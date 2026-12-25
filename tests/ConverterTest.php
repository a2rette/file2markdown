<?php

namespace File2Markdown\Tests;

use File2Markdown\Converter;
use PHPUnit\Framework\TestCase;

final class ConverterTest extends TestCase
{
    public function testHtmlInAnotherCharset(): void
    {
        $html = \mb_convert_encoding('<p>Café crème</p>', 'Windows-1252', 'UTF-8');

        $this->assertSame('Café crème', (new Converter())->convert($html, 'text/html; charset=ISO-8859-1'));
    }

    public function testPlainTextIsNormalized(): void
    {
        $this->assertSame("one two\nthree", (new Converter())->convert("\u{FEFF}one \t two\r\n\r\n  three  ", 'text/plain'));
    }

    public function testUnsupportedType(): void
    {
        $this->assertNull((new Converter())->convert('...', 'image/png'));
    }

    public function testFileTypeFromExtension(): void
    {
        $this->assertSame('application/pdf', Converter::mimeType('report.PDF'));
        $this->assertSame('text/html', Converter::mimeType('page.htm'));
    }

    public function testConvertFile(): void
    {
        $markdown = (new Converter())->convertFile(__DIR__ . '/fixtures/tagged.pdf');

        $this->assertStringStartsWith('# Meeting minutes', $markdown);
    }

    public function testMissingFile(): void
    {
        $this->assertNull((new Converter())->convertFile(__DIR__ . '/fixtures/none.pdf'));
    }
}
