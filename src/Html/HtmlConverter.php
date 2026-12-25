<?php

namespace File2Markdown\Html;

use File2Markdown\Markdown;

/**
 * HTML to Markdown: the main content (main, else a single article, else body), without menus, scripts, forms and images.
 * Headings, paragraphs, lists, tables, quotes, code, emphasis and links. Tables drawn with divs (CSS grids) are recognised
 * by their ARIA roles: role="table" (or grid, treegrid), "row", "cell" (or gridcell, rowheader, columnheader); a row with
 * aria-level > 1 has its first label shifted by one LEVEL_INDENT per level.
 */
final class HtmlConverter
{
    private const IGNORED_TAGS = ['script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'object', 'embed', 'form', 'button',
        'select', 'input', 'textarea', 'nav', 'aside', 'footer', 'dialog', 'img', 'picture', 'video', 'audio', 'map'];
    private const IGNORED_ROLES = ['navigation', 'banner', 'contentinfo', 'search', 'complementary', 'dialog', 'button'];
    // class or id of a menu, a banner... (often hidden by CSS)
    private const IGNORED_PATTERN = '#(?:^|[\s_\-])(?:nav|navbar|navigation|menu|dropdown|sidebar|breadcrumbs?|cookies?|consent|share|sharing|social|'
        . 'advert|ads|popup|modal|newsletter|skip|editsection|noprint|toc)(?:$|[\s_\-])#i';
    private const BLOCK_TAGS = ['p', 'div', 'section', 'article', 'main', 'header', 'figure', 'figcaption', 'address', 'details', 'summary',
        'center', 'fieldset', 'hgroup', 'body', 'html'];
    private const TABLE_ROLES = ['table', 'grid', 'treegrid'];
    private const CELL_ROLES = ['cell', 'gridcell', 'rowheader', 'columnheader'];
    private const LEVEL_INDENT = '› ';

    /**
     * Markdown of an HTML page or fragment in UTF-8. The page title, if any, is put first as a # heading.
     * Without $baseUrl, only links that are already absolute are kept (the others: their label).
     */
    public function convert(string $html, string $baseUrl = ''): string
    {
        $result = $this->extract($html, $baseUrl);
        $text = $result['markdown'];
        if ($result['title'] !== '' && ! \str_starts_with($text, '# ')) {
            $text = '# ' . $result['title'] . "\n\n" . $text;
        }
        return $text;
    }

    /**
     * Title (og:title, else title) and Markdown body of an HTML document in UTF-8.
     * $baseUrl: address of the page, to make links absolute; '': only links that are already absolute are kept.
     *
     * @return array{title: string, markdown: string}
     */
    public function extract(string $html, string $baseUrl = ''): array
    {
        $html = \preg_replace('#<meta[^>]+charset[^>]*>#i', '', $html);    // already UTF-8: the announced charset must not apply again
        $document = new \DOMDocument();
        $previous = \libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING);
        \libxml_clear_errors();
        \libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);

        $title = '';
        $titleNode = $xpath->query('//meta[@property="og:title"]/@content')->item(0) ?? $xpath->query('//title')->item(0);
        if ($titleNode) {
            $title = \trim(\preg_replace('#\s+#u', ' ', $titleNode->textContent));
        }
        if ($baseUrl !== '') {
            $baseNode = $xpath->query('//base[@href]/@href')->item(0);
            if ($baseNode) {
                $baseUrl = Url::absolute($baseNode->textContent, $baseUrl);
            }
        }

        $articles = $xpath->query('//article');
        $root = $xpath->query('//main')->item(0)
            ?? ($articles->length === 1 ? $articles->item(0) : null)
            ?? $xpath->query('//body')->item(0)
            ?? $document->documentElement;
        if (! $root) {
            return ['title' => $title, 'markdown' => ''];
        }

        $ignored = [];      // removed: ignored tags, navigation roles, hidden elements, site header
        $query = './/' . \implode(' | .//', self::IGNORED_TAGS)
            . ' | .//*[@hidden] | .//*[@aria-hidden="true"] | .//*[contains(@style, "display:none") or contains(@style, "display: none")]';
        foreach (self::IGNORED_ROLES as $role) {
            $query .= ' | .//*[@role="' . $role . '"]';
        }
        if ($root->nodeName === 'body') {
            $query .= ' | ./header | ./div/header';
        }
        foreach ($xpath->query($query, $root) as $node) {
            $ignored[] = $node;
        }
        foreach ($xpath->query('.//*[@class or @id]', $root) as $node) {
            if (\preg_match(self::IGNORED_PATTERN, $node->getAttribute('class')) || \preg_match(self::IGNORED_PATTERN, $node->getAttribute('id'))) {
                $ignored[] = $node;
            }
        }
        foreach ($ignored as $node) {
            if ($node->parentNode) {
                $node->parentNode->removeChild($node);
            }
        }

        $parts = \preg_split('#(\n```\n.*?\n```\n)#s', $this->block($root, $baseUrl), -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $index => &$part) {
            if ($index % 2 === 0) {                                                 // outside code blocks
                $part = \preg_replace('#(?<=\S)[ \t]{2,}#', ' ', $part);           // double spaces (between inline elements)
                $part = \preg_replace('#[ \t]+\n#', "\n", $part);                  // spaces at line end
                $part = \preg_replace('#\n[ \t]++(?![-*>\d|])#', "\n", $part);     // spaces at line start, except list indentation
                $part = \preg_replace('#\n{3,}#', "\n\n", $part);
            }
        }
        unset($part);
        return ['title' => $title, 'markdown' => \trim(\implode('', $parts))];
    }

    /**
     * Inline element: its text wrapped (bold, italic...), keeping the whitespace around it.
     */
    private function inline(string $raw, string $before, ?string $after = null): string
    {
        $text = Markdown::singleLine($raw);
        if ($text === '') {
            return \preg_match('#\s#u', $raw) ? ' ' : '';
        }
        return (\preg_match('#^\s#u', $raw) ? ' ' : '') . $before . $text . ($after ?? $before) . (\preg_match('#\s$#u', $raw) ? ' ' : '');
    }

    private function children(\DOMNode $node, string $baseUrl, int $level = 0): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->block($child, $baseUrl, $level);
        }
        return $text;
    }

    /**
     * Markdown of a node. $level: depth in lists.
     */
    private function block(\DOMNode $node, string $baseUrl, int $level = 0): string
    {
        if ($node instanceof \DOMText) {
            return \preg_replace('#\s+#u', ' ', $node->textContent);
        }
        if (! $node instanceof \DOMElement) {
            return '';
        }
        if (\in_array(\strtolower($node->getAttribute('role')), self::TABLE_ROLES)) {   // table drawn with divs (CSS grid)
            return $this->table($node, $baseUrl);
        }

        $tag = \strtolower($node->nodeName);
        switch ($tag) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $heading = Markdown::singleLine($this->children($node, $baseUrl));
                return ($heading === '') ? '' : "\n\n" . \str_repeat('#', (int) $tag[1]) . ' ' . $heading . "\n\n";
            case 'br':
                return "\n";
            case 'hr':
                return "\n\n---\n\n";
            case 'a':
                $raw = $this->children($node, $baseUrl, $level);
                if ($baseUrl === '') {
                    $link = \trim($node->getAttribute('href'));
                } else {
                    $link = Url::absolute($node->getAttribute('href'), $baseUrl);
                }
                if (! \preg_match('#^https?://[^/]#i', $link) || Markdown::singleLine($raw) === $link) {
                    return $this->inline($raw, '', '');
                }
                return $this->inline(\str_replace(['[', ']'], ['\[', '\]'], $raw), '[', '](' . \str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $link) . ')');
            case 'strong':
            case 'b':
                return $this->inline($this->children($node, $baseUrl, $level), '**');
            case 'em':
            case 'i':
                return $this->inline($this->children($node, $baseUrl, $level), '*');
            case 's':
            case 'del':
            case 'strike':
                return $this->inline($this->children($node, $baseUrl, $level), '~~');
            case 'code':
            case 'kbd':
            case 'samp':
                return $this->inline(\str_replace('`', "'", $node->textContent), '`');
            case 'pre':
                return "\n\n```\n" . \rtrim(\str_replace("\r", '', $node->textContent)) . "\n```\n\n";
            case 'blockquote':
                $text = \trim(\preg_replace('#\n{3,}#', "\n\n", $this->children($node, $baseUrl, $level)));
                return ($text === '') ? '' : "\n\n> " . \str_replace("\n", "\n> ", $text) . "\n\n";
            case 'ul':
            case 'ol':
                return $this->listing($node, $baseUrl, $level, $tag === 'ol');
            case 'li':                                                                  // li outside a list
                return "\n- " . Markdown::singleLine($this->children($node, $baseUrl, $level)) . "\n";
            case 'dt':
                $text = Markdown::singleLine($this->children($node, $baseUrl, $level));
                return ($text === '') ? '' : "\n\n**" . $text . "**\n";
            case 'dd':
                return "\n" . \trim($this->children($node, $baseUrl, $level)) . "\n";
            case 'table':
                return $this->table($node, $baseUrl);
            default:
                $text = $this->children($node, $baseUrl, $level);
                if (\in_array($tag, self::BLOCK_TAGS) || $tag === 'dl') {
                    return "\n\n" . $text . "\n\n";
                }
                return $text;
        }
    }

    /**
     * Bulleted or numbered list; nested lists are indented by 2 spaces per level.
     */
    private function listing(\DOMElement $list, string $baseUrl, int $level, bool $numbered): string
    {
        $indent = \str_repeat('  ', $level);
        $text = '';
        $number = (int) ($list->getAttribute('start') ?: 1);
        foreach ($list->childNodes as $item) {
            if (! $item instanceof \DOMElement || \strtolower($item->nodeName) !== 'li') {
                continue;
            }
            $content = \trim(\preg_replace('#\n{2,}#', "\n", $this->children($item, $baseUrl, $level + 1)));   // nested lists: already indented
            if ($content === '') {
                continue;
            }
            $content = \preg_replace('#(?<=\S)[ \t]{2,}#', ' ', $content);     // double spaces, not the indentation of nested lists
            $content = \preg_replace('#\n(?!' . \preg_quote(\str_repeat('  ', $level + 1), '#') . ')#', "\n" . $indent . '  ', $content);  // rest of the same item
            if ($numbered) {
                $marker = $number . '. ';
                $number++;
            } else {
                $marker = '- ';
            }
            $text .= "\n" . $indent . $marker . $content;
        }
        if ($level === 0) {
            return "\n\n" . \ltrim($text, "\n") . "\n\n";
        }
        return "\n" . \ltrim($text, "\n") . "\n";
    }

    /**
     * GFM table of an HTML table or an ARIA table. The first row is the header; layout tables (one column) give their text.
     */
    private function table(\DOMElement $table, string $baseUrl): string
    {
        $xpath = new \DOMXPath($table->ownerDocument);
        $aria = \in_array(\strtolower($table->getAttribute('role')), self::TABLE_ROLES);
        if ($aria) {
            $rows = $xpath->query('.//*[@role="row"]', $table);
        } else {
            $rows = $xpath->query('./tr | ./thead/tr | ./tbody/tr | ./tfoot/tr', $table);
        }

        $lines = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if (! $cell instanceof \DOMElement) {
                    continue;
                }
                if ($aria) {
                    $isCell = \in_array(\strtolower($cell->getAttribute('role')), self::CELL_ROLES);
                } else {
                    $isCell = \in_array(\strtolower($cell->nodeName), ['td', 'th']);
                }
                if ($isCell) {
                    $cells[] = Markdown::escapeCell(Markdown::singleLine($this->children($cell, $baseUrl)));
                }
            }
            $level = (int) $row->getAttribute('aria-level');
            if ($level > 1 && ($cells[0] ?? '') !== '') {
                $cells[0] = \str_repeat(self::LEVEL_INDENT, $level - 1) . $cells[0];
            }
            if (\array_filter($cells, fn($cell) => $cell !== '')) {
                $lines[] = $cells;
            }
        }
        if (! $lines) {
            return '';
        }
        return "\n\n" . Markdown::table($lines) . "\n\n";
    }
}
