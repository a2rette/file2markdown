<?php

namespace File2Markdown\Tests;

use File2Markdown\Pdf\PdfConverter;
use PHPUnit\Framework\TestCase;

final class PdfConverterTest extends TestCase
{
    private const UNTAGGED = "# Annual report\n\n"
        . "The budget of the association grew this year thanks to new members and a grant from the city, as shown in the table below.[^1]\n\n"
        . "| Item | 2025 | 2026 |\n"
        . "| --- | --- | --- |\n"
        . "| Members | 120 | 150 |\n"
        . "| Grants | 3000 | 4500 |\n\n"
        . "[^1]: Decision of the city council of 12 March.";

    public function testUntaggedPdfByGeometry(): void
    {
        $this->assertSame(self::UNTAGGED, (new PdfConverter())->convertFile(__DIR__ . '/fixtures/untagged.pdf'));
    }

    public function testTaggedPdfFollowsTheStructureTree(): void
    {
        $expected = "# Meeting minutes\n\n"
            . "The members approved the accounts and elected a new board for two years.\n\n"
            . "- Accounts approved\n"
            . "- Board elected\n\n"
            . "| Name | Role |\n"
            . "| --- | --- |\n"
            . "| Alice | Chair |";
        $this->assertSame($expected, (new PdfConverter())->convertFile(__DIR__ . '/fixtures/tagged.pdf'));
    }

    public function testArtifactsAreLeftOut(): void
    {
        $this->assertStringNotContainsString('Page 1', (new PdfConverter())->convertFile(__DIR__ . '/fixtures/tagged.pdf'));
    }

    public function testGeometryOnly(): void
    {
        $markdown = (new PdfConverter(false))->convertFile(__DIR__ . '/fixtures/tagged.pdf');

        $this->assertStringStartsWith('# Meeting minutes', $markdown);
        $this->assertStringContainsString("| Name | Role |\n| --- | --- |\n| Alice | Chair |", $markdown);
    }

    public function testLeaderDotsTableTitleAndColumns(): void
    {
        $expected = "| Introduction | 3 |\n"
            . "| --- | --- |\n"
            . "| Budget | 12 |\n\n"
            . "Wait... the meeting ended.\n\n"
            . "**ACTION (2 %)**\n\n"
            . "Support to the members of the association\n\n"
            . "| Item | 2025 | 2026 | Share |\n"
            . "| --- | --- | --- | --- |\n"
            . "| Members | 120 | 150 | 40 % |\n"
            . "| Grants | 3000 | 4500 | 60 % |";
        $this->assertSame($expected, (new PdfConverter())->convertFile(__DIR__ . '/fixtures/layout.pdf'));
    }

    public function testUnreadablePdf(): void
    {
        $this->assertNull((new PdfConverter())->convert('not a pdf'));
    }
}
