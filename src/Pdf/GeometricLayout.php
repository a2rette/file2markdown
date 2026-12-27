<?php

namespace File2Markdown\Pdf;

use File2Markdown\Markdown;

/**
 * Markdown of a PDF from the geometry of its pages: lines (superscripts and subscripts attached), segments (cut at large gaps),
 * repeated headers and footers removed, text columns (gutters), tables (lines of several aligned segments), paragraphs (line
 * spacing, size, bold, sentence end), headings by size, bullets. Footnotes: reference = raised small number, note = small-size
 * paragraph starting with the number.
 */
final class GeometricLayout
{
    public const BULLETS = '•·▪▫◦‣⁃●○■□◆◇►▸–—-*';    // bullet characters at the start of a line (or in a Lbl, tagged layout)
    private const SEGMENT_EM = 1.0;                 // gap (em) beyond which a line is cut into segments (columns, cells)
    private const HEADER_MARGIN = 0.10;             // share of the page height, at the top and bottom, where repeated headers and footers are looked for
    private const REPETITION_MIN = 0.3;             // share of the pages where a header or footer must repeat (and at least 3 pages)
    private const TABLE_SIZE_RATIO = 1.25;          // lines of a table and its header: sizes within this ratio

    private ContentInterpreter $interpreter;

    public function __construct(ContentInterpreter $interpreter)
    {
        $this->interpreter = $interpreter;
    }

    /**
     * Markdown of the pages ('' without text).
     */
    public function markdown(array $pages): string
    {
        // The body size and the repeated headers need all the pages before any page can be laid out. To keep the memory low
        // (a long document has hundreds of thousands of pieces), each page keeps only its header candidates and its segments
        // compressed, laid out afterwards one page at a time.
        $packedSegments = [];
        $headerKeys = [];
        $sizeChars = [];                    // size (half points) -> characters of running-text segments (60 characters and more): body size
        $sizeCharsAll = [];                 // same, all segments (document without running text)
        foreach ($pages as $pageNumber => $page) {
            $pieces = \array_filter($this->interpreter->pieces($page), fn($piece) => ! $piece['artifact'] && ! $piece['rotated']);
            $segments = $this->segments($this->lines($this->withoutBlanks($pieces)));
            unset($pieces);
            foreach ($segments as $segment) {
                $key = (string) (\round($segment['size'] * 2) / 2);
                $sizeCharsAll[$key] = ($sizeCharsAll[$key] ?? 0) + $segment['charCount'];
                if ($segment['charCount'] >= 60) {
                    $sizeChars[$key] = ($sizeChars[$key] ?? 0) + $segment['charCount'];
                }
            }
            $headerKeys[$pageNumber] = $this->headerKeys($segments, Fragments::pageBounds($page));
            $packedSegments[$pageNumber] = \gzcompress(\serialize($segments), 1);
            unset($segments);
        }
        if (! $sizeCharsAll) {
            return '';
        }
        if (! $sizeChars) {
            $sizeChars = $sizeCharsAll;
        }
        \arsort($sizeChars);
        $bodySize = (float) \array_key_first($sizeChars);

        $headers = $this->repeatedHeaders($headerKeys);

        $paragraphs = [];
        foreach (\array_keys($packedSegments) as $pageNumber) {
            $segments = \unserialize(\gzuncompress($packedSegments[$pageNumber]));
            unset($packedSegments[$pageNumber]);
            foreach (\array_keys($headers[$pageNumber] ?? []) as $segmentIndex) {
                unset($segments[$segmentIndex]);
            }
            foreach ($this->pageBlocks(\array_values($segments), $bodySize) as $block) {
                $paragraphs[] = $block + ['page' => $pageNumber];
            }
        }

        $headingSizes = [];
        foreach ($paragraphs as $block) {
            if ($block['type'] === 'heading') {
                $headingSizes[(string) (\round($block['size'] * 2) / 2)] = true;
            }
        }
        \krsort($headingSizes, SORT_NUMERIC);
        $levels = \array_flip(\array_keys($headingSizes));

        $blocks = [];
        $previous = null;
        foreach ($paragraphs as $block) {
            if ($block['type'] === 'heading') {
                $level = \min(3, 1 + ($levels[(string) (\round($block['size'] * 2) / 2)] ?? 2));
                $blocks[] = \str_repeat('#', $level) . ' ' . $block['text'];
            } elseif ($block['type'] === 'paragraph' && $previous && $previous['type'] === 'paragraph' && $previous['page'] !== $block['page']
                && ! \preg_match('#[.:;!?»)]$#u', $previous['text']) && \preg_match('#^\p{Ll}#u', $block['text'])) {
                $blocks[\count($blocks) - 1] .= ' ' . $block['text'];          // paragraph continued on the next page
                $block['text'] = $previous['text'] . ' ' . $block['text'];
            } else {
                $blocks[] = $block['text'];
            }
            $previous = $block;
        }
        return Footnotes::resolve(\trim(\implode("\n\n", $blocks)));
    }

    /**
     * Geometric blocks of isolated pieces (text of a figure), with their own body size (most frequent size).
     */
    public function blocksFromPieces(array $pieces): array
    {
        $pieces = $this->withoutBlanks(\array_filter($pieces, fn($piece) => ! $piece['rotated']));
        if (! $pieces) {
            return [];
        }
        $sizeChars = [];
        foreach ($pieces as $piece) {
            $key = (string) (\round($piece['size'] * 2) / 2);
            $sizeChars[$key] = ($sizeChars[$key] ?? 0) + \mb_strlen($piece['text']);
        }
        \arsort($sizeChars);
        return $this->pageBlocks($this->segments($this->lines($pieces)), (float) \array_key_first($sizeChars));
    }

    /**
     * Pieces without the blanks (spaces drawn apart, in stream order): a blank becomes the spaceBefore of the next piece.
     */
    private function withoutBlanks(array $pieces): array
    {
        $result = [];
        $space = false;
        foreach ($pieces as $piece) {
            if (\trim($piece['text']) === '') {
                $space = true;
                continue;
            }
            if ($space) {
                $piece['spaceBefore'] = true;
            }
            $space = false;
            $result[] = $piece;
        }
        return $result;
    }

    /**
     * Lines of a page: pieces on the same baseline (superscripts and subscripts included), sorted by x: [['y', 'size', 'pieces']].
     */
    private function lines(array $pieces): array
    {
        \usort($pieces, fn($a, $b) => [-$a['y'], $a['x0']] <=> [-$b['y'], $b['x0']]);
        $lines = [];
        foreach ($pieces as $piece) {
            $last = \count($lines) - 1;
            if ($last >= 0) {
                $line = &$lines[$last];
                $tolerance = 0.35 * \max($line['size'], $piece['size']);
                if (\abs($line['y'] - $piece['y']) <= $tolerance) {
                    $line['pieces'][] = $piece;
                    if ($piece['size'] > $line['size']) {                  // the baseline is the one of the largest size
                        $line['size'] = $piece['size'];
                        $line['y'] = $piece['y'];
                    }
                    unset($line);
                    continue;
                }
                unset($line);
            }
            $lines[] = ['y' => $piece['y'], 'size' => $piece['size'], 'pieces' => [$piece]];
        }
        $lines = $this->attachScripts($lines);
        foreach ($lines as &$line) {
            \usort($line['pieces'], fn($a, $b) => $a['x0'] <=> $b['x0']);
        }
        unset($line);
        return $lines;
    }

    /**
     * Superscripts and subscripts attached to their line: a line in a smaller size (under 85 %), just above or below a neighbouring
     * line (less than 0.7 of its size) and within its horizontal extent, joins that line.
     */
    private function attachScripts(array $lines): array
    {
        $result = [];
        $count = \count($lines);
        for ($index = 0; $index < $count; $index++) {
            $line = $lines[$index];
            if (isset($lines[$index + 1]) && $this->isScriptOf($line, $lines[$index + 1])) {   // superscript: the next line is lower
                $lines[$index + 1]['pieces'] = \array_merge($lines[$index + 1]['pieces'], $line['pieces']);
                continue;
            }
            $last = \count($result) - 1;
            if ($last >= 0 && $this->isScriptOf($line, $result[$last])) {                      // subscript: the previous line is higher
                $result[$last]['pieces'] = \array_merge($result[$last]['pieces'], $line['pieces']);
                continue;
            }
            $result[] = $line;
        }
        return $result;
    }

    /**
     * Is the line $small a superscript or subscript of $line?
     */
    private function isScriptOf(array $small, array $line): bool
    {
        if ($small['size'] >= 0.85 * $line['size'] || \abs($small['y'] - $line['y']) > 0.7 * $line['size']) {
            return false;
        }
        $x0 = \min(\array_column($line['pieces'], 'x0'));
        $x1 = \max(\array_column($line['pieces'], 'x1'));
        foreach ($small['pieces'] as $piece) {
            if ($piece['x0'] < $x0 - $line['size'] || $piece['x1'] > $x1 + $line['size']) {
                return false;
            }
        }
        return true;
    }

    /**
     * Segments of the lines: runs of pieces without a large gap (SEGMENT_EM):
     * [['x0', 'x1', 'y', 'size', 'text', 'bold', 'line' (rank), 'pieces', 'charCount']].
     */
    private function segments(array $lines): array
    {
        $segments = [];
        foreach ($lines as $lineIndex => $line) {
            $segment = null;
            foreach ($line['pieces'] as $piece) {
                if ($segment !== null && $piece['x0'] - $segment['x1'] > self::SEGMENT_EM * \max($segment['size'], $piece['size'])) {
                    $segments[] = $this->finishSegment($segment);
                    $segment = null;
                }
                if ($segment === null) {
                    $segment = ['x0' => $piece['x0'], 'x1' => $piece['x1'], 'y' => $line['y'], 'size' => $piece['size'], 'text' => $piece['text'],
                        'bold' => $piece['bold'], 'line' => $lineIndex, 'last' => Fragments::fromPiece($piece), 'pieces' => [$piece]];
                    continue;
                }
                $next = Fragments::fromPiece($piece);
                $separator = Fragments::separator($segment['last'], $next);
                $isCall = \preg_match('#^\d{1,3}$#', $piece['text']) && $piece['size'] < 0.8 * $segment['size']
                    && $piece['y'] > $line['y'] + 0.2 * $segment['size'];        // footnote reference: raised number
                if ($isCall) {
                    $segment['text'] .= Footnotes::CALL . $piece['text'] . Footnotes::END;
                } else {
                    $segment['text'] .= (($separator === "\n") ? '' : $separator) . $piece['text'];
                }
                $segment['x1'] = \max($segment['x1'], $piece['x1']);
                $segment['size'] = \max($segment['size'], $piece['size']);
                $segment['bold'] = $segment['bold'] && ($piece['bold'] || \trim($piece['text']) === '');
                $segment['last'] = $next;
                $segment['pieces'][] = $piece;
            }
            if ($segment !== null) {
                $segments[] = $this->finishSegment($segment);
            }
        }
        return $segments;
    }

    private function finishSegment(array $segment): array
    {
        unset($segment['last']);
        $segment['text'] = Markdown::singleLine($segment['text']);
        $segment['charCount'] = \mb_strlen($segment['text']);
        return $segment;
    }

    /**
     * Header and footer candidates of a page: [segment index => key] for the segments of the top and bottom margins,
     * the key being their text in lowercase with digits neutralised.
     *
     * @param array{0: float, 1: float} $bounds bottom and top of the page
     */
    private function headerKeys(array $segments, array $bounds): array
    {
        [$bottom, $top] = $bounds;
        $margin = ($top - $bottom) * self::HEADER_MARGIN;
        $keys = [];
        foreach ($segments as $segmentIndex => $segment) {
            if ($segment['y'] < $top - $margin && $segment['y'] > $bottom + $margin) {
                continue;
            }
            $keys[$segmentIndex] = \mb_strtolower(\preg_replace('#\d+#u', '#', $segment['text']));
        }
        return $keys;
    }

    /**
     * Headers and footers to remove: [page => [segment index => true]] for the candidates whose key comes back on enough pages,
     * and the page numbers. Nothing with fewer than 3 pages.
     *
     * @param array<int, array<int, string>> $headerKeys candidates of each page (see headerKeys)
     */
    private function repeatedHeaders(array $headerKeys): array
    {
        $pageCount = \count($headerKeys);
        if ($pageCount < 3) {
            return [];
        }
        $counts = [];
        foreach ($headerKeys as $pageNumber => $keys) {
            foreach ($keys as $key) {
                $counts[$key][$pageNumber] = true;
            }
        }
        $threshold = \max(3, (int) \ceil($pageCount * self::REPETITION_MIN));
        $headers = [];
        foreach ($headerKeys as $pageNumber => $keys) {
            foreach ($keys as $segmentIndex => $key) {
                $isPageNumber = \preg_match('#^(page)?\#((sur|of)\#)?$#', \preg_replace('#[^\p{L}\#]#u', '', $key));
                if (\count($counts[$key]) >= $threshold || $isPageNumber) {
                    $headers[$pageNumber][$segmentIndex] = true;
                }
            }
        }
        return $headers;
    }

    /**
     * Blocks of a page in reading order: [['type' => heading | paragraph | table | list | bold, 'text', 'size']].
     */
    private function pageBlocks(array $segments, float $bodySize): array
    {
        if (! $segments) {
            return [];
        }
        $blocks = [];
        foreach ($this->textColumns($segments) as $columnSegments) {
            $blocks = \array_merge($blocks, $this->flow($columnSegments, $bodySize));
        }
        return $blocks;
    }

    /**
     * Text columns of the page: segments split on both sides of the gutters (empty vertical bands, long segments on both sides);
     * a single column otherwise. Segments straddling a gutter (full-width heading) go to the first column.
     */
    private function textColumns(array $segments): array
    {
        $lineSet = [];
        foreach ($segments as $segment) {
            $lineSet[$segment['line']] = true;
        }
        $lineCount = \count($lineSet);
        $xMin = \min(\array_column($segments, 'x0'));
        $xMax = \max(\array_column($segments, 'x1'));
        if ($lineCount < 10 || $xMax - $xMin < 200) {
            return [$segments];
        }

        $step = 2.0;                                                // coverage of each 2-point band by the lines
        $bandCount = (int) \ceil(($xMax - $xMin) / $step);
        $coverage = \array_fill(0, $bandCount + 1, []);
        foreach ($segments as $segment) {
            $firstBand = (int) \floor(($segment['x0'] - $xMin) / $step);
            $lastBand = (int) \floor(($segment['x1'] - $xMin) / $step);
            for ($band = $firstBand; $band <= $lastBand; $band++) {
                $coverage[$band][$segment['line']] = true;
            }
        }

        $gutters = [];
        $start = null;
        $limit = \max(1, (int) \floor($lineCount * 0.03));
        for ($band = 0; $band <= $bandCount; $band++) {
            $empty = \count($coverage[$band]) <= $limit;
            if ($empty && $start === null) {
                $start = $band;
            }
            if (! $empty && $start !== null) {
                if (($band - $start) * $step >= 8 && $start > 0) {
                    $gutters[] = $xMin + ($start + $band) / 2 * $step;
                }
                $start = null;
            }
        }
        if (! $gutters) {
            return [$segments];
        }

        $bounds = \array_merge([-INF], $gutters, [INF]);
        $columns = \array_fill(0, \count($bounds) - 1, []);
        foreach ($segments as $segment) {
            $center = ($segment['x0'] + $segment['x1']) / 2;
            for ($column = 0; $column < \count($columns); $column++) {
                if ($center >= $bounds[$column] && $center < $bounds[$column + 1]) {
                    $columns[$column][] = $segment;
                }
            }
        }
        foreach ($columns as $columnSegments) {                     // text columns: long segments; otherwise it is a table
            $charCounts = \array_column($columnSegments, 'charCount');
            \sort($charCounts);
            if (! $charCounts || $charCounts[\intdiv(\count($charCounts), 2)] < 25) {
                return [$segments];
            }
        }
        return $columns;
    }

    /**
     * Blocks of a flow of segments (one column): tables (lines of several segments) and paragraphs, top to bottom.
     */
    private function flow(array $segments, float $bodySize): array
    {
        $byLine = [];
        foreach ($segments as $segment) {
            $byLine[$segment['line']][] = $segment;
        }
        \ksort($byLine);
        $lines = \array_values($byLine);

        $blocks = [];
        $textLines = [];                                            // text lines waiting to become paragraphs
        $index = 0;
        $count = \count($lines);
        while ($index < $count) {
            $end = $this->tableEnd($lines, $index);
            if ($end > $index) {
                $tableLines = \array_slice($lines, $index, $end - $index + 1);
                if ($textLines && $this->isHeader(\end($textLines), $tableLines)) {
                    \array_unshift($tableLines, \array_pop($textLines));
                }
                $blocks = \array_merge($blocks, $this->paragraphs($textLines, $bodySize));
                $textLines = [];
                $blocks = \array_merge($blocks, $this->geometricTable($tableLines, $bodySize));
                $index = $end + 1;
                continue;
            }
            $textLines[] = $lines[$index];
            $index++;
        }
        return \array_merge($blocks, $this->paragraphs($textLines, $bodySize));
    }

    /**
     * Last line of the table that starts at line $index (at least two lines of several segments, single-segment lines at most
     * 2 in a row between them: continuation of a cell), $index - 1 if there is none. A line that is the title of the next
     * line of several segments (see isTitleAbove) is not part of its table.
     */
    private function tableEnd(array $lines, int $index): int
    {
        if (\count($lines[$index]) < 2) {
            return $index - 1;
        }
        $end = $index;
        $multiCount = 1;
        $next = $index + 1;
        $singleCount = 0;
        while ($next < \count($lines)) {
            $gap = $lines[$next - 1][0]['y'] - $lines[$next][0]['y'];
            if ($gap > 3 * $lines[$next - 1][0]['size']) {
                break;                                              // large blank: end of the table
            }
            if (\count($lines[$next]) >= 2 && $this->isTitleAbove($lines[$end], $lines[$next])) {
                break;
            }
            if (\count($lines[$next]) >= 2) {
                $end = $next;
                $multiCount++;
                $singleCount = 0;
            } else {
                $singleCount++;
                if ($singleCount > 2) {
                    break;
                }
            }
            $next++;
        }
        return ($multiCount >= 2) ? $end : $index - 1;
    }

    /**
     * Blocks of a geometric table: columns = union of the intervals of the segments of the multi-segment lines; a multi-segment
     * line opens a row, a single-segment line extends the cell it overlaps. Two columns of long text: two text flows.
     */
    private function geometricTable(array $lines, float $bodySize): array
    {
        $columns = $this->tableColumns($lines);
        $columnCount = \count($columns);
        if ($columnCount < 2) {
            return $this->paragraphs($lines, $bodySize);
        }

        $rows = [];
        foreach ($lines as $segments) {
            if (\count($segments) >= 2 || ! $rows) {
                $rows[] = \array_fill(0, $columnCount, '');
            }
            $row = &$rows[\count($rows) - 1];
            foreach ($segments as $segment) {
                foreach ($this->splitSegment($segment, $columns) as $column => $text) {
                    $row[$column] = \trim($row[$column] . ' ' . $text);
                }
            }
            unset($row);
        }

        [$rows, $columns] = $this->withoutComplementaryColumns($rows, $columns);
        $columnCount = \count($columns);
        if ($columnCount < 2) {
            return $this->paragraphs($lines, $bodySize);
        }

        if ($columnCount === 2) {                                   // two columns of long text: not a table
            $lengths = [];
            foreach ($rows as $row) {
                foreach ($row as $cell) {
                    if ($cell !== '') {
                        $lengths[] = \mb_strlen($cell);
                    }
                }
            }
            \sort($lengths);
            if ($lengths && $lengths[\intdiv(\count($lengths), 2)] > 40) {
                $left = [];
                $right = [];
                foreach ($lines as $segments) {
                    foreach ($segments as $segment) {
                        if ($this->columnOf($segment, $columns) === 0) {
                            $left[] = [$segment];
                        } else {
                            $right[] = [$segment];
                        }
                    }
                }
                return \array_merge($this->paragraphs($left, $bodySize), $this->paragraphs($right, $bodySize));
            }
        }
        $cells = \array_map(fn($row) => \array_map(fn($cell) => Markdown::escapeCell($cell), $row), $rows);
        return [['type' => 'table', 'text' => Markdown::table($cells), 'size' => $bodySize]];
    }

    /**
     * Rows and columns of a geometric table, two neighbouring columns merged when no row fills both: a centered header over
     * right-aligned numbers, page numbers of different widths, do not overlap but are one column. Two real columns are
     * kept apart by any row (the header, usually) that fills both.
     *
     * @return array{0: list<list<string>>, 1: list<array{0: float, 1: float}>}
     */
    private function withoutComplementaryColumns(array $rows, array $columns): array
    {
        $column = 0;
        while ($column < \count($columns) - 1) {
            $isComplementary = true;
            foreach ($rows as $row) {
                if ($row[$column] !== '' && $row[$column + 1] !== '') {
                    $isComplementary = false;
                    break;
                }
            }
            if (! $isComplementary) {
                $column++;
                continue;
            }
            foreach ($rows as &$row) {
                $row[$column] .= $row[$column + 1];
                \array_splice($row, $column + 1, 1);
            }
            unset($row);
            $columns[$column][1] = $columns[$column + 1][1];
            \array_splice($columns, $column + 1, 1);
        }
        return [$rows, $columns];
    }

    /**
     * Columns of a geometric table: union of the intervals [x0, x1] of the segments of its multi-segment lines.
     */
    private function tableColumns(array $lines): array
    {
        $intervals = [];
        foreach ($lines as $segments) {
            if (\count($segments) >= 2) {
                foreach ($segments as $segment) {
                    $intervals[] = [$segment['x0'], $segment['x1']];
                }
            }
        }
        \usort($intervals, fn($a, $b) => $a[0] <=> $b[0]);
        $columns = [];
        foreach ($intervals as [$x0, $x1]) {
            $last = \count($columns) - 1;
            if ($last >= 0 && $x0 <= $columns[$last][1]) {
                $columns[$last][1] = \max($columns[$last][1], $x1);
            } else {
                $columns[] = [$x0, $x1];
            }
        }
        return $columns;
    }

    /**
     * Text of a segment by column: [column => text]; a segment straddling several columns is split word by word.
     */
    private function splitSegment(array $segment, array $columns): array
    {
        $byColumn = [];
        foreach ($segment['pieces'] as $piece) {
            $byColumn[$this->columnOf($piece, $columns)][] = $piece;
        }
        if (\count($byColumn) < 2) {
            return [$this->columnOf($segment, $columns) => $segment['text']];
        }
        $texts = [];
        foreach ($byColumn as $column => $pieces) {
            $fragments = \array_map(fn($piece) => Fragments::fromPiece($piece), $pieces);
            $texts[$column] = Markdown::singleLine(Fragments::assemble($fragments));
        }
        return $texts;
    }

    /**
     * Is the text line before a table its header? Close (4 sizes at most), in the size of the table (else a title), its words in
     * at least two columns, not a sentence (no final period).
     */
    private function isHeader(array $segments, array $tableLines): bool
    {
        $first = $tableLines[0][0];
        if ($segments[0]['y'] - $first['y'] > 4 * \max($segments[0]['size'], $first['size'])) {
            return false;
        }
        if (! $this->isSameSize($segments, $tableLines[0])) {
            return false;
        }
        $callPattern = '#' . Footnotes::CALL . '\d{1,3}' . Footnotes::END . '$#';
        $text = \preg_replace($callPattern, '', \end($segments)['text']);        // a sentence ended by a footnote reference is still a sentence
        if (\preg_match('#[.:;]$#u', $text)) {
            return false;
        }
        $columns = $this->tableColumns($tableLines);
        $touched = [];
        foreach ($segments as $segment) {
            foreach ($segment['pieces'] as $piece) {
                $touched[$this->columnOf($piece, $columns)] = true;
            }
        }
        return \count($touched) >= 2;
    }

    /**
     * Is the line $above (its segments) a title over the table line $below rather than a row of its table? In a clearly
     * different size, and far above (more than 3 times the larger size: a header row is close to the rows under it).
     */
    private function isTitleAbove(array $above, array $below): bool
    {
        $size = \max(\max(\array_column($above, 'size')), \max(\array_column($below, 'size')));
        return ! $this->isSameSize($above, $below) && $above[0]['y'] - $below[0]['y'] > 3 * $size;
    }

    /**
     * Are two lines (their segments) in about the same size (largest segment size, ratio under TABLE_SIZE_RATIO)?
     */
    private function isSameSize(array $segments, array $otherSegments): bool
    {
        $size = \max(\array_column($segments, 'size'));
        $otherSize = \max(\array_column($otherSegments, 'size'));
        return \max($size, $otherSize) <= self::TABLE_SIZE_RATIO * \min($size, $otherSize);
    }

    /**
     * Column (rank) of a segment or piece: the one containing its center, else the nearest.
     */
    private function columnOf(array $segment, array $columns): int
    {
        $center = ($segment['x0'] + $segment['x1']) / 2;
        $best = 0;
        $distance = INF;
        foreach ($columns as $index => [$x0, $x1]) {
            if ($center >= $x0 && $center <= $x1) {
                return $index;
            }
            $gap = \min(\abs($center - $x0), \abs($center - $x1));
            if ($gap < $distance) {
                $distance = $gap;
                $best = $index;
            }
        }
        return $best;
    }

    /**
     * Paragraphs of text lines (each line: its segments): new paragraph after a large line spacing, a change of size or boldness,
     * a short line ended by a strong punctuation, or before a bullet. Headings: size clearly larger than the body, 3 lines at most.
     */
    private function paragraphs(array $lines, float $bodySize): array
    {
        if (! $lines) {
            return [];
        }
        $gaps = [];
        for ($index = 1; $index < \count($lines); $index++) {
            $gaps[] = $lines[$index - 1][0]['y'] - $lines[$index][0]['y'];
        }
        \sort($gaps);
        $lineSpacing = $gaps ? $gaps[\intdiv(\count($gaps), 2)] : 0;
        $widths = \array_map(fn($segments) => \end($segments)['x1'] - $segments[0]['x0'], $lines);
        $maxWidth = \max($widths);
        $bulletPattern = '#^[' . \preg_quote(self::BULLETS, '#') . ']\s#u';

        $paragraphs = [];
        $current = null;
        foreach ($lines as $index => $segments) {
            $text = Markdown::singleLine(\implode(' ', \array_column($segments, 'text')));
            if ($text === '') {
                continue;
            }
            $size = \max(\array_column($segments, 'size'));
            $bold = ! \in_array(false, \array_column($segments, 'bold'), true);
            $bullet = \preg_match($bulletPattern, $text) || \preg_match('#^\d{1,3}[.)]\s#u', $text);
            $isNew = $current === null;
            if (! $isNew) {
                $gap = $lines[$index - 1][0]['y'] - $segments[0]['y'];
                $isNew = ($lineSpacing > 0 && $gap > 1.4 * $lineSpacing + 0.5)
                    || \abs($size - $current['size']) > 0.1 * $current['size']
                    || $bold !== $current['bold']
                    || $bullet
                    || ($widths[$index - 1] < 0.7 * $maxWidth && \preg_match('#[.:;!?»]$#u', $current['lastLine']));
            }
            if ($isNew) {
                if ($current !== null) {
                    $paragraphs[] = $current;
                }
                $current = ['lines' => [$text], 'size' => $size, 'bold' => $bold, 'bullet' => $bullet, 'lastLine' => $text];
            } else {
                $current['lines'][] = $text;
                $current['lastLine'] = $text;
            }
        }
        if ($current !== null) {
            $paragraphs[] = $current;
        }

        $blocks = [];
        foreach ($paragraphs as $paragraph) {
            $text = Markdown::singleLine(Fragments::join(\implode("\n", $paragraph['lines'])));
            $lineCount = \count($paragraph['lines']);
            $isHeading = $paragraph['size'] >= 1.2 * $bodySize && $lineCount <= 3 && \mb_strlen($text) <= 200
                && ! \preg_match('#\.{4,}|…{2,}|[.;,:]$#u', $text) && \preg_match('#[\p{L}\p{N}]#u', $text);    // no leader dots (table of contents), no finished sentence
            if (! $isHeading && $paragraph['size'] < 0.95 * $bodySize) {                                        // possible footnote
                $text = \preg_replace('#^(\d{1,3})\s+(?=\S)#', Footnotes::NOTE . '$1' . Footnotes::END . ' ', $text);
            }
            if ($isHeading) {
                $blocks[] = ['type' => 'heading', 'text' => $text, 'size' => $paragraph['size']];
            } elseif ($paragraph['bullet']) {
                $blocks[] = ['type' => 'list', 'text' => \preg_replace('#^[' . \preg_quote(self::BULLETS, '#') . ']\s*#u', '- ', $text), 'size' => $paragraph['size']];
            } elseif ($paragraph['bold'] && $lineCount === 1 && \mb_strlen($text) <= 120) {
                $blocks[] = ['type' => 'bold', 'text' => '**' . $text . '**', 'size' => $paragraph['size']];
            } else {
                $blocks[] = ['type' => 'paragraph', 'text' => $text, 'size' => $paragraph['size']];
            }
        }
        return $blocks;
    }
}
