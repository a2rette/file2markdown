<?php

namespace File2Markdown\Tests;

use File2Markdown\Html\HtmlConverter;
use File2Markdown\Html\Url;
use PHPUnit\Framework\TestCase;

final class HtmlConverterTest extends TestCase
{
    public function testHeadingsParagraphsAndEmphasis(): void
    {
        $html = '<html><head><title>My page</title></head><body><h2>Section</h2><p>Some <strong>bold</strong> and <em>italic</em> text.</p></body></html>';

        $this->assertSame("# My page\n\n## Section\n\nSome **bold** and *italic* text.", (new HtmlConverter())->convert($html));
    }

    public function testNavigationScriptsAndHiddenElementsAreRemoved(): void
    {
        $html = '<body><nav>Menu</nav><script>alert(1)</script><div class="cookie-banner">Accept</div>'
            . '<main><p>Content</p><p hidden>Hidden</p></main><footer>Footer</footer></body>';

        $this->assertSame('Content', (new HtmlConverter())->convert($html));
    }

    public function testNestedLists(): void
    {
        $html = '<ul><li>One<ul><li>One A</li></ul></li><li>Two</li></ul><ol start="3"><li>Three</li><li>Four</li></ol>';

        $this->assertSame("- One\n  - One A\n- Two\n\n3. Three\n4. Four", (new HtmlConverter())->convert($html));
    }

    public function testTable(): void
    {
        $html = '<table><tr><th>Name</th><th>Note</th></tr><tr><td>A|B</td><td>1</td></tr></table>';

        $this->assertSame("| Name | Note |\n| --- | --- |\n| A\\|B | 1 |", (new HtmlConverter())->convert($html));
    }

    public function testAriaTableWithLevels(): void
    {
        $html = '<div role="table"><div role="row"><span role="columnheader">Item</span><span role="columnheader">Amount</span></div>'
            . '<div role="row" aria-level="2"><span role="cell">Sub-item</span><span role="cell">10</span></div></div>';

        $this->assertSame("| Item | Amount |\n| --- | --- |\n| › Sub-item | 10 |", (new HtmlConverter())->convert($html));
    }

    public function testLinksAreKeptOnlyWhenAbsolute(): void
    {
        $html = '<p><a href="https://example.org/a">absolute</a> and <a href="/b">relative</a></p>';

        $this->assertSame('[absolute](https://example.org/a) and relative', (new HtmlConverter())->convert($html));
        $this->assertSame(
            '[absolute](https://example.org/a) and [relative](https://example.com/b)',
            (new HtmlConverter())->convert($html, 'https://example.com/page')
        );
    }

    public function testCodeBlocksKeepTheirSpaces(): void
    {
        $html = "<pre>if (a) {\n    b();\n}</pre>";

        $this->assertSame("```\nif (a) {\n    b();\n}\n```", (new HtmlConverter())->convert($html));
    }

    public function testExtractReturnsTitleSeparately(): void
    {
        $result = (new HtmlConverter())->extract('<head><meta property="og:title" content="Shared title"><title>Tab</title></head><p>Text</p>');

        $this->assertSame(['title' => 'Shared title', 'markdown' => 'Text'], $result);
    }

    public function testAbsoluteUrls(): void
    {
        $this->assertSame('https://example.com/a/c', Url::absolute('../c', 'https://example.com/a/b/page'));
        $this->assertSame('https://example.com/x?y=1', Url::absolute('/x?y=1', 'https://example.com/a/'));
        $this->assertSame('http://cdn.example.com/f', Url::absolute('//cdn.example.com/f', 'http://example.com/'));
        $this->assertSame('https://example.com/a/page#top', Url::absolute('#top', 'https://example.com/a/page#old'));
    }
}
