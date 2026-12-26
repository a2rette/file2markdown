<?php

namespace File2Markdown\Pdf;

use File2Markdown\Markdown;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\PDFObject;

/**
 * Markdown of a tagged PDF (logical structure, StructTreeRoot): the Markdown follows the structure tree, standard roles through
 * the RoleMap: headings H1-H6, paragraphs, lists (L, LI, Lbl, LBody), tables (Table, TR, TH, TD, ColSpan), quotes (BlockQuote),
 * code, Strong/Em; table of contents (TOC) left out (it repeats the headings), figures by their alternative text (Alt) and the
 * text drawn inside them. The text of each element is assembled from its marked contents (MCID). Artifacts (headers, footers,
 * decoration) are not in the tree, so not in the text. Footnotes: reference = Link or Reference reduced to a small number in a
 * smaller size (or a raised small number), note = Note element (or a small-size paragraph starting with the number).
 */
final class TaggedLayout
{
    private const ORPHAN_MAX = 0.10;                // share of visible text outside the tree beyond which the geometric layout is preferred
    private const MAX_TREE_DEPTH = 64;
    private const HEADING_TYPES = ['H1' => 1, 'H2' => 2, 'H3' => 3, 'H4' => 4, 'H5' => 5, 'H6' => 6, 'H' => 2, 'Title' => 1];
    private const PARAGRAPH_TYPES = ['P', 'Note', 'Caption', 'Formula', 'BibEntry', 'Lbl', 'LBody', 'Index', 'FENote', 'Sub'];
    private const IGNORED_TYPES = ['TOC', 'TOCI', 'Artifact'];
    private const NOTE_TYPES = ['Note', 'FENote', 'Footnote', 'Endnote'];   // footnotes (Footnote: common non-standard role, outside the RoleMap)
    private const BLOCK_TYPES = ['H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'H', 'Title', 'P', 'Note', 'Caption', 'Formula', 'BibEntry', 'Index', 'FENote', 'L', 'LI', 'LBody',
        'Table', 'TR', 'TH', 'TD', 'THead', 'TBody', 'TFoot', 'Figure', 'BlockQuote', 'Sect', 'Div', 'Art', 'Part', 'Document', 'Aside', 'TOC', 'TOCI'];
    private const MARGIN = 0.10;                    // share of the page height, at the top and bottom, where untagged print headers and footers are ignored

    private ContentInterpreter $interpreter;
    private GeometricLayout $geometry;
    private float $bodySize = 0.0;                  // body text size (most frequent size of long fragments): notes are smaller

    public function __construct(ContentInterpreter $interpreter, GeometricLayout $geometry)
    {
        $this->interpreter = $interpreter;
        $this->geometry = $geometry;
    }

    /**
     * Markdown of a tagged PDF; null if it is not tagged, if its tree cannot be read or if too much text is outside the tree.
     */
    public function markdown(Document $document, array $pages): ?string
    {
        $catalogs = $document->getObjectsByType('Catalog');
        $catalog = \reset($catalogs);
        if (! $catalog instanceof PDFObject || ! $catalog->has('StructTreeRoot')) {
            return null;
        }
        $root = $catalog->get('StructTreeRoot');
        if (! $root instanceof PDFObject) {
            return null;                            // unresolved reference (hybrid-reference files, whose /XRefStm smalot ignores)
        }

        $pageNumbers = [];
        foreach ($pages as $pageNumber => $page) {
            $pageNumbers[\spl_object_id($page)] = $pageNumber;
        }
        $roles = [];
        if ($root->has('RoleMap')) {
            $roleMap = $root->get('RoleMap');
            if ($roleMap instanceof PDFObject) {
                $elements = $roleMap->getHeader()->getElements();
            } elseif ($roleMap instanceof Header) {
                $elements = $roleMap->getElements();
            } else {
                $elements = [];
            }
            foreach ($elements as $name => $role) {
                $roles[$name] = (string) PdfValue::of($role);
            }
        }

        $context = ['pageNumbers' => $pageNumbers, 'roles' => $roles, 'seen' => [], 'usedMcids' => []];
        $tree = $this->node($root, null, $context, 0);
        if (! $tree || ! $context['usedMcids']) {
            return null;
        }

        $figureMcids = [];
        $this->figureMcids($tree, $tree['type'] === 'Figure', $figureMcids);
        $charCount = 0;
        $orphanCount = 0;
        $fragments = $this->fragments($pages, $figureMcids, $charCount, $orphanCount);
        $sizeChars = [];                            // size (half points) -> characters of long fragments (paragraphs)
        foreach ($fragments as $byMcid) {
            foreach ($byMcid as $fragment) {
                $length = \mb_strlen($fragment['text']);
                if ($length >= 60) {
                    $key = (string) (\round($fragment['size'] * 2) / 2);
                    $sizeChars[$key] = ($sizeChars[$key] ?? 0) + $length;
                }
            }
        }
        \arsort($sizeChars);
        $this->bodySize = $sizeChars ? (float) \array_key_first($sizeChars) : 0.0;
        foreach ($fragments as $pageNumber => $byMcid) {
            foreach ($byMcid as $mcid => $fragment) {
                if (! isset($context['usedMcids'][$pageNumber][$mcid])) {
                    $orphanCount += \mb_strlen(\str_replace(["\n", ' '], '', $fragment['text']));
                }
            }
        }
        if ($charCount === 0 || $orphanCount / $charCount > self::ORPHAN_MAX) {
            return null;
        }

        $blocks = $this->blocks($tree, $fragments);
        $text = \implode("\n\n", \array_filter($blocks, fn($block) => \trim($block) !== ''));
        return Footnotes::resolve(\trim(\preg_replace("#\n{3,}#", "\n\n", $text)));
    }

    /**
     * Node of the structure tree: ['type', 'children' => [node | ['mcid', 'page']], 'alt', 'text' (ActualText), 'colSpan'], null to ignore.
     */
    private function node($element, $inheritedPage, array &$context, int $depth): ?array
    {
        if ($depth > self::MAX_TREE_DEPTH) {
            return null;
        }
        if ($element instanceof PDFObject) {
            $id = \spl_object_id($element);
            if (isset($context['seen'][$id])) {
                return null;
            }
            $context['seen'][$id] = true;
        }

        $type = $element->has('S') ? (string) PdfValue::of($element->get('S')) : 'Document';
        for ($step = 0; $step < 5 && isset($context['roles'][$type]) && $context['roles'][$type] !== $type; $step++) {
            $type = $context['roles'][$type];
        }
        $page = $this->elementPage($element, $context) ?? $inheritedPage;
        $node = ['type' => $type, 'children' => [], 'alt' => $this->textString($element, 'Alt'), 'text' => $this->textString($element, 'ActualText'),
            'colSpan' => $this->colSpan($element)];

        if (! $element->has('K')) {
            return $node;
        }
        $children = PdfValue::of($element->get('K'), false);
        if (! \is_array($children)) {
            $children = [$children];
        }
        foreach ($children as $child) {
            if (\is_numeric($child)) {
                $node['children'][] = ['mcid' => (int) $child, 'page' => $page];
                $context['usedMcids'][$page][(int) $child] = true;
                continue;
            }
            if (! $child instanceof PDFObject && ! $child instanceof Header) {
                continue;
            }
            if ($child->has('S')) {
                $sub = $this->node($child, $page, $context, $depth + 1);
                if ($sub) {
                    $node['children'][] = $sub;
                }
            } elseif ($child->has('MCID')) {                    // marked content reference (MCR), possibly on another page
                $mcrPage = $this->elementPage($child, $context) ?? $page;
                $mcid = (int) PdfValue::of($child->get('MCID'));
                $node['children'][] = ['mcid' => $mcid, 'page' => $mcrPage];
                $context['usedMcids'][$mcrPage][$mcid] = true;
            }                                                   // OBJR (annotation, form field): no text
        }
        return $node;
    }

    /**
     * Page number of a structure element (Pg), null if it has none.
     */
    private function elementPage($element, array $context): ?int
    {
        if (! $element->has('Pg')) {
            return null;
        }
        $page = $element->get('Pg');
        if (! $page instanceof PDFObject) {
            return null;
        }
        return $context['pageNumbers'][\spl_object_id($page)] ?? null;
    }

    /**
     * Text string of an attribute (Alt, ActualText): UTF-16BE with BOM or PDFDocEncoding (close to Windows-1252), '' otherwise.
     */
    private function textString($element, string $key): string
    {
        if (! $element->has($key)) {
            return '';
        }
        $text = PdfValue::of($element->get($key));
        if (! \is_string($text) || $text === '') {
            return '';
        }
        if (\str_starts_with($text, "\xFE\xFF")) {
            return \mb_convert_encoding(\substr($text, 2), 'UTF-8', 'UTF-16BE');
        }
        if (\mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        return \mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }

    /**
     * Number of columns spanned by a cell (ColSpan of its attribute dictionary or attribute array A), 1 by default.
     */
    private function colSpan($element): int
    {
        if (! $element->has('A')) {
            return 1;
        }
        $attributes = PdfValue::of($element->get('A'), false);
        if (! \is_array($attributes)) {
            $attributes = [$attributes];
        }
        foreach ($attributes as $attribute) {
            if (($attribute instanceof PDFObject || $attribute instanceof Header) && $attribute->has('ColSpan')) {
                return \max(1, (int) PdfValue::of($attribute->get('ColSpan')));
            }
        }
        return 1;
    }

    /**
     * Marked contents whose pieces the layout of figures needs (see nodePieces): [page => [mcid => true]] for the MCIDs inside a Figure,
     * captions excluded (unless they hold a figure themselves).
     */
    private function figureMcids(array $node, bool $inFigure, array &$mcids): void
    {
        foreach ($node['children'] as $child) {
            if (isset($child['mcid'])) {
                if ($inFigure) {
                    $mcids[$child['page']][$child['mcid']] = true;
                }
                continue;
            }
            if ($inFigure && $child['type'] === 'Caption') {
                $this->figureMcids($child, false, $mcids);
                continue;
            }
            $this->figureMcids($child, $inFigure || $child['type'] === 'Figure', $mcids);
        }
    }

    /**
     * Text fragments by page and MCID: pieces of the same marked content joined (spaces, line breaks), artifacts excluded.
     * The fragments of $figureMcids also keep their pieces (geometric layout of figures); the others do not, to save memory.
     * Counts the visible characters ($charCount) and those without MCID ($orphanCount), except in the top and bottom margins
     * (untagged print headers and footers, ignored).
     */
    private function fragments(array $pages, array $figureMcids, int &$charCount, int &$orphanCount): array
    {
        $fragments = [];
        foreach ($pages as $pageNumber => $page) {
            [$bottom, $top] = Fragments::pageBounds($page);
            $margin = ($top - $bottom) * self::MARGIN;
            foreach ($this->interpreter->pieces($page) as $piece) {
                if ($piece['artifact']) {
                    continue;
                }
                if ($piece['mcid'] === null) {
                    if ($piece['y'] > $bottom + $margin && $piece['y'] < $top - $margin) {
                        $length = \mb_strlen(\str_replace(' ', '', $piece['text']));
                        $charCount += $length;
                        $orphanCount += $length;
                    }
                    continue;
                }
                $charCount += \mb_strlen(\str_replace(' ', '', $piece['text']));
                if (isset($fragments[$pageNumber][$piece['mcid']])) {
                    Fragments::extend($fragments[$pageNumber][$piece['mcid']], $piece);
                } else {
                    $fragments[$pageNumber][$piece['mcid']] = Fragments::fromPiece($piece);
                }
                if (isset($figureMcids[$pageNumber][$piece['mcid']])) {
                    $fragments[$pageNumber][$piece['mcid']]['pieces'][] = $piece;  // geometric layout of figures
                }
            }
        }
        return $fragments;
    }

    /**
     * Pieces of the marked contents of a node and its descendants, captions excluded, by page: [page => [piece]].
     */
    private function nodePieces(array $node, array $fragments): array
    {
        $byPage = [];
        foreach ($node['children'] as $child) {
            if (isset($child['mcid'])) {
                foreach ($fragments[$child['page']][$child['mcid']]['pieces'] ?? [] as $piece) {
                    $byPage[$child['page']][] = $piece;
                }
                continue;
            }
            if ($child['type'] === 'Caption') {
                continue;
            }
            foreach ($this->nodePieces($child, $fragments) as $pageNumber => $pieces) {
                $byPage[$pageNumber] = \array_merge($byPage[$pageNumber] ?? [], $pieces);
            }
        }
        return $byPage;
    }

    /**
     * Markdown blocks of a tree node.
     */
    private function blocks(array $node, array $fragments): array
    {
        $type = $node['type'];
        if (\in_array($type, self::IGNORED_TYPES)) {
            return [];
        }
        if (isset(self::HEADING_TYPES[$type])) {
            $text = Markdown::singleLine($this->inlineText($node, $fragments));
            return ($text === '') ? [] : [\str_repeat('#', self::HEADING_TYPES[$type]) . ' ' . $text];
        }
        switch ($type) {
            case 'Table':
                return [$this->table($node, $fragments)];
            case 'L':
                return [\implode("\n", $this->listing($node, $fragments))];
            case 'Figure':
                $blocks = [];
                if ($node['alt'] !== '') {
                    $blocks[] = '*' . Markdown::singleLine($node['alt']) . '*';
                }
                foreach ($node['children'] as $child) {                                 // caption inside the figure
                    if (isset($child['type']) && $child['type'] === 'Caption') {
                        $blocks = \array_merge($blocks, $this->blocks($child, $fragments));
                    }
                }
                foreach ($this->nodePieces($node, $fragments) as $pieces) {             // text drawn in the figure (pasted table, chart): geometry
                    foreach ($this->geometry->blocksFromPieces($pieces) as $block) {
                        $blocks[] = ($block['type'] === 'heading') ? '**' . $block['text'] . '**' : $block['text'];
                    }
                }
                return $blocks;
            case 'BlockQuote':
                $blocks = $this->container($node, $fragments);
                return \array_map(fn($block) => '> ' . \str_replace("\n", "\n> ", $block), $blocks);
            case 'Code':
                $text = \trim($this->inlineText($node, $fragments, true), "\n");
                return ($text === '') ? [] : ["```\n" . $text . "\n```"];
        }
        if (\in_array($type, self::NOTE_TYPES)) {                                       // footnote: its number at the start of the first block
            $blocks = $this->container($node, $fragments);
            if ($blocks) {
                $blocks[0] = \preg_replace('#^(\d{1,3})\s+#u', Footnotes::NOTE . '$1' . Footnotes::END . ' ', $blocks[0]);
            }
            return $blocks;
        }
        if (\in_array($type, self::PARAGRAPH_TYPES) && ! $this->hasBlocks($node, $fragments)) {
            $blocks = [];
            $collected = $this->collect($node, $fragments);
            $text = Fragments::simpleParagraphs(Fragments::assemble($collected));
            if ($text !== '') {
                $size = \max(\array_column($collected, 'size'));
                if ($size < 0.95 * $this->bodySize) {                                   // note tagged as a plain paragraph
                    $text = \preg_replace('#^(\d{1,3})\s+(?=\S)#u', Footnotes::NOTE . '$1' . Footnotes::END . ' ', $text);
                }
                $blocks[] = $text;
            }
            foreach ($this->innerNotes($node) as $note) {                               // nested notes (P/Link/Footnote...): after the paragraph
                $blocks = \array_merge($blocks, $this->blocks($note, $fragments));
            }
            return $blocks;
        }
        return $this->container($node, $fragments);
    }

    /**
     * Blocks of a container (Document, Sect, Div, Art, NonStruct, P holding a list...): consecutive inline contents form a paragraph.
     */
    private function container(array $node, array $fragments): array
    {
        if ($node['text'] !== '') {
            return [Markdown::singleLine($node['text'])];
        }
        $blocks = [];
        $inlines = [];
        foreach ($node['children'] as $child) {
            if ($this->isInline($child, $fragments)) {
                $inlines[] = $child;
                continue;
            }
            if ($inlines) {
                $blocks = \array_merge($blocks, $this->inlineParagraph($inlines, $fragments));
                $inlines = [];
            }
            $blocks = \array_merge($blocks, $this->blocks($child, $fragments));
        }
        if ($inlines) {
            $blocks = \array_merge($blocks, $this->inlineParagraph($inlines, $fragments));
        }
        return \array_values(\array_filter($blocks, fn($block) => $block !== ''));
    }

    /**
     * Blocks of consecutive inline contents: their paragraph, then the notes nested in these contents (P/Link/Footnote...).
     */
    private function inlineParagraph(array $inlines, array $fragments): array
    {
        $node = ['type' => 'Span', 'children' => $inlines, 'text' => ''];
        $blocks = [Fragments::simpleParagraphs(Fragments::assemble($this->collect($node, $fragments)))];
        foreach ($this->innerNotes($node) as $note) {
            $blocks = \array_merge($blocks, $this->blocks($note, $fragments));
        }
        return $blocks;
    }

    /**
     * Notes nested in an inline content (descendants of a NOTE_TYPES type, without going into these notes).
     */
    private function innerNotes(array $node): array
    {
        $notes = [];
        foreach ($node['children'] as $child) {
            if (isset($child['mcid'])) {
                continue;
            }
            if (\in_array($child['type'], self::NOTE_TYPES)) {
                $notes[] = $child;
            } else {
                $notes = \array_merge($notes, $this->innerNotes($child));
            }
        }
        return $notes;
    }

    /**
     * Does the node contain a block element (list, table, paragraph...)?
     */
    private function hasBlocks(array $node, array $fragments): bool
    {
        foreach ($node['children'] as $child) {
            if (isset($child['type']) && $child['type'] !== 'Lbl' && ! $this->isInline($child, $fragments)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Inline content: MCID, element without a block element in its subtree (Span, Strong, NonStruct of browser PDFs...), single-line code.
     */
    private function isInline(array $child, array $fragments): bool
    {
        if (isset($child['mcid'])) {
            return true;
        }
        if (\in_array($child['type'], self::BLOCK_TYPES) || \in_array($child['type'], self::NOTE_TYPES)) {
            return false;
        }
        if ($child['type'] === 'Code') {
            return ! \str_contains(\trim($this->inlineText($child, $fragments, true)), "\n");
        }
        foreach ($child['children'] as $sub) {                  // a nested note (link to the note) does not prevent the content from being inline
            if (! isset($sub['type']) || ! \in_array($sub['type'], self::NOTE_TYPES)) {
                if (! $this->isInline($sub, $fragments)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Inline text of a node: its fragments in tree order; $keepLines: line breaks kept (code), else joined.
     */
    private function inlineText(array $node, array $fragments, bool $keepLines = false): string
    {
        return Fragments::assemble($this->collect($node, $fragments), $keepLines);
    }

    /**
     * Fragments of a node, in order: those of its MCIDs, those of its descendants; Strong, Em and inline Code wrapped in **, * and `,
     * ActualText instead of the content (with the position of the replaced content).
     */
    private function collect(array $node, array $fragments): array
    {
        $collected = [];
        foreach ($node['children'] as $child) {
            if (isset($child['mcid'])) {
                if (isset($fragments[$child['page']][$child['mcid']])) {
                    $collected[] = $fragments[$child['page']][$child['mcid']];
                }
                continue;
            }
            if (\in_array($child['type'], self::IGNORED_TYPES) || \in_array($child['type'], self::NOTE_TYPES)) {   // notes: separate blocks
                continue;
            }
            $sub = $this->collect($child, $fragments);
            if ($sub && $collected && \in_array($child['type'], ['Link', 'Reference'])) {     // footnote reference: small number in a smaller size
                $number = \trim(Markdown::singleLine(Fragments::assemble($sub)));
                if (\preg_match('#^\d{1,3}$#', $number) && $sub[0]['size'] < 0.85 * \end($collected)['size']) {
                    $call = $sub[0];
                    $call['text'] = Footnotes::CALL . $number . Footnotes::END;
                    $call['spaceBefore'] = false;
                    $call['breaks'] = [];
                    $collected[] = $call;
                    continue;
                }
            }
            $mark = ['Strong' => '**', 'Em' => '*', 'Code' => '`'][$child['type']] ?? '';
            if ($child['text'] !== '' || ($mark !== '' && $sub)) {
                if ($child['text'] !== '') {
                    $text = Markdown::singleLine($child['text']);
                } else {
                    $text = \trim(Markdown::singleLine(Fragments::assemble($sub)));
                }
                if ($text === '') {
                    continue;
                }
                if ($sub) {
                    $synthetic = $sub[0];
                } else {
                    $synthetic = ['xStart' => 0, 'yStart' => 0, 'xEnd' => 0, 'yEnd' => 0, 'size' => 1, 'spaceBefore' => true];
                }
                $synthetic['text'] = $mark . $text . $mark;
                $synthetic['breaks'] = [];
                if ($sub) {
                    $last = \end($sub);
                    $synthetic['xEnd'] = $last['xEnd'];
                    $synthetic['yEnd'] = $last['yEnd'];
                }
                $collected[] = $synthetic;
                continue;
            }
            $collected = \array_merge($collected, $sub);
        }
        for ($index = 1; $index < \count($collected); $index++) {            // superscript footnote references outside links: small raised number
            $before = $collected[$index - 1];
            $fragment = $collected[$index];
            if (\preg_match('#^\d{1,3}$#', $fragment['text']) && $fragment['size'] < 0.85 * $before['size']
                && $fragment['yStart'] > $before['yEnd'] + 0.15 * $before['size'] && $fragment['yStart'] < $before['yEnd'] + $before['size']) {
                $collected[$index]['text'] = Footnotes::CALL . $fragment['text'] . Footnotes::END;
                $collected[$index]['spaceBefore'] = false;
            }
        }
        return $collected;
    }

    /**
     * GFM table of a Table element: TR rows (under THead, TBody, TFoot), TH and TD cells (ColSpan: empty cells added).
     */
    private function table(array $node, array $fragments): string
    {
        $rows = [];
        foreach ($this->tableRows($node) as $tr) {
            $cells = [];
            foreach ($tr['children'] as $cell) {
                if (! isset($cell['type'])) {
                    continue;
                }
                $cells[] = Markdown::escapeCell(Markdown::singleLine($this->inlineText($cell, $fragments)));
                for ($extra = 1; $extra < $cell['colSpan']; $extra++) {
                    $cells[] = '';
                }
            }
            if (\array_filter($cells, fn($cell) => $cell !== '')) {
                $rows[] = $cells;
            }
        }
        return Markdown::table($rows);
    }

    /**
     * TR rows of a table (not those of nested tables).
     */
    private function tableRows(array $node): array
    {
        $rows = [];
        foreach ($node['children'] as $child) {
            if (! isset($child['type'])) {
                continue;
            }
            if ($child['type'] === 'TR') {
                $rows[] = $child;
            } elseif (\in_array($child['type'], ['THead', 'TBody', 'TFoot'])) {
                $rows = \array_merge($rows, $this->tableRows($child));
            }
        }
        return $rows;
    }

    /**
     * Markdown lines of a list L: one LI element per line ("- " or its number), nested lists indented by 2 spaces.
     */
    private function listing(array $node, array $fragments): array
    {
        $lines = [];
        foreach ($node['children'] as $item) {
            if (! isset($item['type'])) {
                continue;
            }
            if ($item['type'] === 'L') {                                    // direct nested list
                foreach ($this->listing($item, $fragments) as $line) {
                    $lines[] = '  ' . $line;
                }
                continue;
            }
            $label = '';
            $body = [];
            $parts = ($item['type'] === 'LI') ? $item['children'] : [$item];
            foreach ($parts as $part) {
                if (isset($part['type']) && $part['type'] === 'Lbl') {
                    $label = Markdown::singleLine($this->inlineText($part, $fragments));
                } else {
                    $body[] = $part;
                }
            }
            $blocks = $this->container(['type' => 'LBody', 'children' => $body, 'text' => ''], $fragments);
            $marker = $this->listMarker($label);
            if (! $blocks) {
                if (\trim($label, GeometricLayout::BULLETS . ' ') !== '') {
                    $lines[] = '- ' . $label;
                }
                continue;
            }
            if ($marker === '- ') {                                         // bullet left in the body (Lbl missing or empty)
                $blocks[0] = \preg_replace('#^[' . \preg_quote(GeometricLayout::BULLETS, '#') . ']\s+#u', '', $blocks[0]);
            }
            $layoutList = false;                    // layout list (outline of a law, articles): heading or table in the item, even further down
            foreach ($blocks as $block) {
                if (\preg_match('#^\s*(\#|\|)#m', $block)) {
                    $layoutList = true;
                }
            }
            if ($layoutList) {                      // blocks without indentation, leading text (title of a part...) in bold
                if (! \preg_match('#^(\#|\||- |\d+[.)] |> |```|\*\*)#', $blocks[0])) {
                    $blocks[0] = '**' . $blocks[0] . '**';
                }
                $lines[] = "\n" . \implode("\n\n", \array_map('trim', $blocks)) . "\n";
                continue;
            }
            foreach ($blocks as $index => $block) {
                $indented = \preg_replace('#\n(?=[^\n])#', "\n  ", $block);          // empty lines (between paragraphs) without indentation
                $lines[] = (($index === 0) ? $marker : '  ') . $indented;
            }
        }
        return $lines;
    }

    /**
     * Markdown marker of a list item according to its Lbl: "1. ", "a) " kept, bullets and empty Lbl -> "- ", other text -> "- <text> ".
     */
    private function listMarker(string $label): string
    {
        if ($label === '' || \trim($label, GeometricLayout::BULLETS . ' ') === '') {
            return '- ';
        }
        if (\preg_match('#^\(?[0-9]{1,3}[.)]$#u', $label)) {
            return \trim($label, '(') . ' ';
        }
        return '- ' . $label . ' ';
    }
}
