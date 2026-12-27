<?php

namespace File2Markdown\Pdf;

use Smalot\PdfParser\Font;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\PDFObject;
use Smalot\PdfParser\XObject\Form;

/**
 * Interpreter of PDF page content streams. smalot/pdfparser is the parser (objects, streams, fonts, string decoding);
 * the graphics state and the text state are tracked here, operator by operator (cm, q/Q, BT, Td, TD, Tm, T*, Tf, Tc, Tw,
 * Tz, TL, Ts, Tj, TJ, ', ", Do of form XObjects, marked content), to give each displayed string with its real start and end.
 *
 * pieces($page) returns the text pieces of a page, in points in the page space (y upwards):
 * ['text', 'x0', 'x1' (start and end on the baseline), 'y' (baseline), 'size' (font size in points), 'font' (BaseFont without
 * subset prefix), 'bold', 'italic', 'rotated', 'spaceBefore' (simple fonts, cut into words: a space preceded the word in its
 * string), 'mcid' (tagged PDF: marked content id, else null), 'artifact' (tagged PDF: header, footer, decoration)].
 *
 * Glyph widths are read from the font dictionaries (Widths, W/DW of CIDFonts, FontMatrix of Type3) rather than with
 * Font::calculateTextWidth, which cannot give the width of each code.
 */
final class ContentInterpreter
{
    private const IDENTITY = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    private const MAX_FORM_DEPTH = 8;                   // nested forms (Do inside a Do...)
    private const ROTATED_MIN = 0.02;                   // sine of the angle beyond which a text is rotated
    private const BOLD_PATTERN = '#bold|black|heavy|demi|semibold|extrabold|ultrabold#i';
    private const ITALIC_PATTERN = '#italic|oblique|kursiv#i';
    private const SPACED_LETTERS_MIN = 4;               // letter-spaced text: minimum number of isolated letters
    private const SPACED_GAP_MIN = 0.1;                 // letter-spaced text: minimum gap between letters (em)
    private const LEADER_MIN = 4;                       // leader dots: minimum number of dots in a row (. · or …)
    private const LEADER_PATTERN = '#[.·…]{4,}#u';

    /** @var \WeakMap<Font, array> */
    private \WeakMap $metrics;

    private array $pieces;
    private array $graphics;
    private array $stack;                               // graphics states saved by q
    private array $tm;
    private array $tlm;
    private array $marks;                               // open marked content: [['artifact' => bool, 'mcid' => int | null]]
    private bool $pendingSpace;                         // space displayed with no word after it (end of string): spaceBefore of the next piece

    public function __construct()
    {
        $this->metrics = new \WeakMap();
    }

    /**
     * Text pieces of a page (see the class comment); [] if its content cannot be read.
     */
    public function pieces(Page $page): array
    {
        $this->pieces = [];
        $this->graphics = $this->initialGraphics();
        $this->stack = [];
        $this->tm = self::IDENTITY;
        $this->tlm = self::IDENTITY;
        $this->marks = [];
        $this->pendingSpace = false;
        try {
            $commands = $page->extractRawData();
        } catch (\Throwable $exception) {
            return [];
        }
        $this->execute($commands, $page, 0);
        return $this->withoutLeaders($this->letterSpacing($this->pieces));
    }

    /**
     * Pieces without the leader dots (table of contents, "Revenue ........ 12"): a run of consecutive pieces made only of dots
     * (. · or …), on the same line and close together, with at least LEADER_MIN dots in all, is removed; the next piece gets
     * a spaceBefore. Dots drawn in the same string as text were cut apart in addPiece.
     */
    private function withoutLeaders(array $pieces): array
    {
        $result = [];
        $count = \count($pieces);
        $spaceBefore = false;
        $index = 0;
        while ($index < $count) {
            $dots = self::leaderDots($pieces[$index]['text']);
            if ($dots === 0) {
                if ($spaceBefore) {
                    $pieces[$index]['spaceBefore'] = true;
                }
                $result[] = $pieces[$index];
                $spaceBefore = false;
                $index++;
                continue;
            }
            $end = $index;
            while ($end + 1 < $count && self::leaderDots($pieces[$end + 1]['text']) > 0 && $this->isNextLeader($pieces[$end], $pieces[$end + 1])) {
                $end++;
                $dots += self::leaderDots($pieces[$end]['text']);
            }
            if ($dots >= self::LEADER_MIN) {
                $spaceBefore = true;
            } else {
                \array_push($result, ...\array_slice($pieces, $index, $end - $index + 1));
                $spaceBefore = false;
            }
            $index = $end + 1;
        }
        return $result;
    }

    /**
     * Does the dot piece $next continue the leader of $piece? Same line, size and marked content, gap of less than 1 em.
     */
    private function isNextLeader(array $piece, array $next): bool
    {
        if (\abs($piece['y'] - $next['y']) > 0.1 || \abs($piece['size'] - $next['size']) > 0.1 || $piece['artifact'] !== $next['artifact']) {
            return false;
        }
        $gap = $next['x0'] - $piece['x1'];
        return $gap > -0.2 * $piece['size'] && $gap < $piece['size'];
    }

    /**
     * Number of dots (. · or …) of a text made only of leader dots and spaces, 0 for any other text.
     */
    private static function leaderDots(string $text): int
    {
        if (! \preg_match('#^[\s.·…]*[.·…][\s.·…]*$#u', $text)) {
            return 0;
        }
        return \preg_match_all('#[.·…]#u', $text);
    }

    /**
     * Letter-spaced text (letters drawn one by one, apart): a run of at least SPACED_LETTERS_MIN one-character pieces on the same
     * line, whose smallest gap is at least SPACED_GAP_MIN em, becomes words; a space where the gap exceeds that smallest gap by 0.15 em.
     */
    private function letterSpacing(array $pieces): array
    {
        $result = [];
        $count = \count($pieces);
        $index = 0;
        while ($index < $count) {
            $end = $index;
            while ($end + 1 < $count && $this->nextLetter($pieces[$end], $pieces[$end + 1])) {
                $end++;
            }
            if ($end - $index + 1 < self::SPACED_LETTERS_MIN) {
                $result[] = $pieces[$index];
                $index++;
                continue;
            }
            $run = \array_slice($pieces, $index, $end - $index + 1);
            $size = $run[0]['size'];
            $minGap = INF;
            for ($rank = 1; $rank < \count($run); $rank++) {
                $minGap = \min($minGap, $run[$rank]['x0'] - $run[$rank - 1]['x1']);
            }
            if ($minGap < self::SPACED_GAP_MIN * $size) {
                \array_push($result, ...$run);
                $index = $end + 1;
                continue;
            }
            $word = $run[0];
            for ($rank = 1; $rank < \count($run); $rank++) {
                $letter = $run[$rank];
                $gap = $letter['x0'] - $run[$rank - 1]['x1'];
                if ($letter['spaceBefore'] || $gap > $minGap + 0.15 * $size) {
                    $result[] = $word;
                    $word = $letter;
                    $word['spaceBefore'] = true;
                    continue;
                }
                $word['text'] .= $letter['text'];
                $word['x1'] = $letter['x1'];
            }
            $result[] = $word;
            $index = $end + 1;
        }
        return $result;
    }

    /**
     * Does $next continue a run of isolated letters started by $piece? One character each, same line, size and marked content,
     * positive gap of less than 1.5 em.
     */
    private function nextLetter(array $piece, array $next): bool
    {
        if (\mb_strlen($piece['text']) !== 1 || \mb_strlen($next['text']) !== 1) {
            return false;
        }
        if (\abs($piece['y'] - $next['y']) > 0.1 || \abs($piece['size'] - $next['size']) > 0.1) {
            return false;
        }
        if ($piece['mcid'] !== $next['mcid'] || $piece['artifact'] !== $next['artifact']) {
            return false;
        }
        $gap = $next['x0'] - $piece['x1'];
        return $gap >= 0 && $gap < 1.5 * $piece['size'];
    }

    /**
     * Initial graphics state: current transformation matrix (CTM) and text parameters, saved and restored together by q and Q.
     */
    private function initialGraphics(): array
    {
        return ['ctm' => self::IDENTITY, 'font' => null, 'size' => 0.0, 'Tc' => 0.0, 'Tw' => 0.0, 'Tz' => 100.0, 'TL' => 0.0, 'Ts' => 0.0];
    }

    /**
     * Executes the commands of a content stream; $container (page or form) gives the resources (fonts, forms).
     */
    private function execute(array $commands, Page $container, int $depth): void
    {
        foreach ($commands as $command) {
            $content = $command['c'];
            switch ($command['o']) {
                case 'q':
                    $this->stack[] = $this->graphics;
                    break;
                case 'Q':
                    if ($this->stack) {
                        $this->graphics = \array_pop($this->stack);
                    }
                    break;
                case 'cm':
                    $this->graphics['ctm'] = self::multiply(self::numbers($content), $this->graphics['ctm']);
                    break;
                case 'BT':
                    $this->tm = self::IDENTITY;
                    $this->tlm = self::IDENTITY;
                    break;
                case 'Tf':
                    [$name, $size] = \array_pad(\preg_split('#\s+#', \trim($content)), 2, '0');
                    $this->graphics['font'] = $container->getFont(\ltrim($name, '/'));
                    $this->graphics['size'] = (float) $size;
                    break;
                case 'Tc':
                case 'Tw':
                case 'Tz':
                case 'TL':
                case 'Ts':
                    $this->graphics[$command['o']] = (float) $content;
                    break;
                case 'Td':
                    [$tx, $ty] = \array_pad(self::numbers($content), 2, 0.0);
                    $this->moveLine($tx, $ty);
                    break;
                case 'TD':
                    [$tx, $ty] = \array_pad(self::numbers($content), 2, 0.0);
                    $this->graphics['TL'] = -$ty;
                    $this->moveLine($tx, $ty);
                    break;
                case 'Tm':
                    $this->tm = \array_pad(self::numbers($content), 6, 0.0);
                    $this->tlm = $this->tm;
                    break;
                case 'T*':
                    $this->moveLine(0.0, -$this->graphics['TL']);
                    break;
                case 'Tj':
                    $this->show(self::rawString($command));
                    break;
                case "'":
                    $this->moveLine(0.0, -$this->graphics['TL']);
                    $this->show(self::rawString($command));
                    break;
                case '"':                                                       // aw ac (string) " : spacings, then like '
                    if (\is_string($content) && \preg_match('#^\s*(\S+)\s+(\S+)\s+(.*)$#s', $content, $match)) {
                        $this->graphics['Tw'] = (float) $match[1];
                        $this->graphics['Tc'] = (float) $match[2];
                        $command['c'] = \preg_replace('#^\((.*)\)$#s', '$1', \trim($match[3]));
                    }
                    $this->moveLine(0.0, -$this->graphics['TL']);
                    $this->show(self::rawString($command));
                    break;
                case 'TJ':
                    foreach ((array) $content as $element) {
                        if ($element['t'] === 'n') {
                            $this->advance(-(float) $element['c'] / 1000 * $this->graphics['size'] * $this->graphics['Tz'] / 100);
                        } elseif ($element['t'] !== '') {
                            $this->show(self::rawString($element));
                        }
                    }
                    break;
                case 'BMC':
                    $this->marks[] = ['artifact' => \trim($content, '/ ') === 'Artifact', 'mcid' => null];
                    break;
                case 'BDC':
                    $mcid = \preg_match('#/MCID\s+(\d+)#', (string) $content, $match) ? (int) $match[1] : null;
                    $this->marks[] = ['artifact' => \str_starts_with(\ltrim((string) $content, '/ '), 'Artifact'), 'mcid' => $mcid];
                    break;
                case 'EMC':
                    \array_pop($this->marks);
                    break;
                case 'Do':
                    $form = $container->getXObject(\trim($content, '/ '));
                    if ($form instanceof Form && $depth < self::MAX_FORM_DEPTH) {
                        $this->form($form, $depth);
                    }
                    break;
            }
        }
    }

    /**
     * Form XObject: its stream executed inside a q/Q, its Matrix composed with the CTM; its resources are its own.
     */
    private function form(Form $form, int $depth): void
    {
        $this->stack[] = $this->graphics;
        if ($form->has('Matrix')) {
            $matrix = \array_pad(\array_map('floatval', PdfValue::of($form->get('Matrix'))), 6, 0.0);
            $this->graphics['ctm'] = self::multiply($matrix, $this->graphics['ctm']);
        }
        $commands = [];
        try {
            foreach ($form->getSectionsText($form->getContent()) as $section) {
                foreach ($form->getCommandsText($section) as $command) {
                    $commands[] = $command;
                }
            }
        } catch (\Throwable $exception) {
            $commands = [];
        }
        $textMatrices = [$this->tm, $this->tlm];
        $this->execute($commands, $form, $depth + 1);
        [$this->tm, $this->tlm] = $textMatrices;
        $this->graphics = \array_pop($this->stack);
    }

    /**
     * Start of the next line, offset by ($tx, $ty) from the start of the current line (Td).
     */
    private function moveLine($tx, $ty): void
    {
        $this->tlm = self::multiply([1.0, 0.0, 0.0, 1.0, (float) $tx, (float) $ty], $this->tlm);
        $this->tm = $this->tlm;
    }

    /**
     * Horizontal advance of $tx (text space, horizontal scaling included) after a glyph or a TJ offset.
     */
    private function advance($tx): void
    {
        $this->tm = self::multiply([1.0, 0.0, 0.0, 1.0, (float) $tx, 0.0], $this->tm);
    }

    /**
     * Shows a string (raw bytes): its pieces, then the text matrix advances by its width.
     * Simple font (one byte per code): one piece per word, the string cut at its spaces, because Tw stretches them (column
     * alignment, justification) and a piece containing them would hide the position of its words; spaceBefore: a space
     * preceded it in the string. Composite font: one piece per string (Tw does not apply, its spaces keep their width).
     */
    private function show(string $raw): void
    {
        $graphics = $this->graphics;
        $font = $graphics['font'];
        if (! $font instanceof Font || $raw === '') {
            return;
        }
        $metrics = $this->metrics($font);
        $horizontalScale = $graphics['Tz'] / 100;
        $split = ($metrics['bytes'] === 1);

        $width = 0.0;
        $word = '';                                     // bytes of the current word
        $start = 0.0;                                   // advance at the start of the word
        $spaceBefore = $this->pendingSpace;             // space at the end of the previous string, or string of spaces
        foreach (self::codes($raw, $metrics['bytes']) as $code) {
            $glyph = ($metrics['widths'][$code] ?? $metrics['default']) * $metrics['scale'];
            $wordSpacing = ($split && $code === 32) ? $graphics['Tw'] : 0.0;          // Tw: only code 32 on one byte
            $advance = ($glyph * $graphics['size'] + $graphics['Tc'] + $wordSpacing) * $horizontalScale;
            if (isset($metrics['spaces'][$code])) {                                  // cut at decoded spaces
                if ($word !== '') {
                    $this->addPiece($font, $word, $start, $width, $spaceBefore);
                }
                $word = '';
                $spaceBefore = true;
                $width += $advance;
                $start = $width;
                continue;
            }
            if ($split) {
                $word .= \chr($code);
            }
            $width += $advance;
        }
        if (! $split) {
            $this->addPiece($font, $raw, 0.0, $width, $spaceBefore);
        } elseif ($word !== '') {
            $this->addPiece($font, $word, $start, $width, $spaceBefore);
        } else {
            $this->pendingSpace = $spaceBefore;        // the string ends with a space (or has only spaces): for the next piece
        }
        $this->advance($width);
    }

    /**
     * Adds the piece of bytes $raw, from advance $start to $end on the current line (text space). Text and leader dots in
     * the same piece ("Revenue........"): cut apart, the dots becoming their own piece (removed by withoutLeaders).
     */
    private function addPiece(Font $font, string $raw, float $start, float $end, bool $spaceBefore, bool $mayCut = true): void
    {
        $text = \str_replace("\t", ' ', $font->decodeContent($raw));
        if ($text === '') {
            return;
        }
        if ($mayCut && \preg_match(self::LEADER_PATTERN, $text) && self::leaderDots($text) === 0) {
            $this->addLeaderParts($font, $raw, $start, $spaceBefore);
            return;
        }
        $this->pendingSpace = false;
        $graphics = $this->graphics;
        $matrix = self::multiply($this->tm, $graphics['ctm']);
        [$x0, $y0] = self::point($start, $graphics['Ts'], $matrix);
        [$x1] = self::point($end, $graphics['Ts'], $matrix);
        $scale = \hypot($matrix[0], $matrix[1]);
        $mark = $this->currentMark();
        $name = \preg_replace('#^[A-Z]{6}\+#', '', (string) $font->get('BaseFont')->getContent());
        $this->pieces[] = [
            'text' => $text,
            'x0' => $x0,
            'x1' => $x1,
            'y' => $y0,
            'size' => \abs($graphics['size']) * \hypot($matrix[2], $matrix[3]),
            'font' => $name,
            'bold' => (bool) \preg_match(self::BOLD_PATTERN, $name),
            'italic' => (bool) \preg_match(self::ITALIC_PATTERN, $name),
            'rotated' => $scale > 0 && \abs($matrix[1]) / $scale > self::ROTATED_MIN,
            'spaceBefore' => $spaceBefore,
            'mcid' => $mark['mcid'],
            'artifact' => $mark['artifact'],
        ];
    }

    /**
     * Adds the piece of bytes $raw (starting at advance $start) cut into runs of dots and runs of other characters, each code
     * decoded alone; a run of fewer than LEADER_MIN dots stays with its neighbours.
     */
    private function addLeaderParts(Font $font, string $raw, float $start, bool $spaceBefore): void
    {
        $metrics = $this->metrics($font);
        $bytes = $metrics['bytes'];
        $horizontalScale = $this->graphics['Tz'] / 100;
        $parts = [];                                    // ['raw', 'start', 'end', 'dots' (0: not a leader)]
        $position = $start;
        foreach (self::codes($raw, $bytes) as $code) {
            $codeRaw = ($bytes === 1) ? \chr($code) : \pack('n', $code);
            $glyph = ($metrics['widths'][$code] ?? $metrics['default']) * $metrics['scale'];
            $advance = ($glyph * $this->graphics['size'] + $this->graphics['Tc']) * $horizontalScale;
            $text = $font->decodeContent($codeRaw);
            $dots = (\trim($text) === '') ? 0 : self::leaderDots($text);
            $last = \count($parts) - 1;
            if ($last >= 0 && ($parts[$last]['dots'] > 0) === ($dots > 0)) {
                $parts[$last]['raw'] .= $codeRaw;
                $parts[$last]['end'] = $position + $advance;
                $parts[$last]['dots'] += $dots;
            } else {
                $parts[] = ['raw' => $codeRaw, 'start' => $position, 'end' => $position + $advance, 'dots' => $dots];
            }
            $position += $advance;
        }

        $merged = [];                                   // short runs of dots joined to the text around them
        foreach ($parts as $part) {
            $isLeader = $part['dots'] >= self::LEADER_MIN;
            $last = \count($merged) - 1;
            if ($last >= 0 && ! $isLeader && ! $merged[$last]['leader']) {
                $merged[$last]['raw'] .= $part['raw'];
                $merged[$last]['end'] = $part['end'];
            } else {
                $merged[] = ['raw' => $part['raw'], 'start' => $part['start'], 'end' => $part['end'], 'leader' => $isLeader];
            }
        }
        foreach ($merged as $rank => $part) {
            $this->addPiece($font, $part['raw'], $part['start'], $part['end'], $rank === 0 && $spaceBefore, false);
        }
    }

    /**
     * Current marked content: artifact if one of the open contents is, MCID of the innermost one that has one.
     */
    private function currentMark(): array
    {
        $mark = ['artifact' => false, 'mcid' => null];
        foreach ($this->marks as $open) {
            if ($open['artifact']) {
                $mark['artifact'] = true;
            }
            if ($open['mcid'] !== null) {
                $mark['mcid'] = $open['mcid'];
            }
        }
        return $mark;
    }

    /**
     * Raw bytes of a string (Tj command or TJ element), as Font::decodeText does: hexadecimal or literal (octal, escapes).
     */
    private static function rawString(array $command): string
    {
        if (! \is_string($command['c'])) {
            return '';
        }
        if ($command['t'] === '<') {
            $text = Font::decodeHexadecimal('<' . $command['c'] . '>');
        } else {
            $text = Font::decodeOctal($command['c']);
        }
        return \str_replace(
            ['\\\\', '\(', '\)', '\n', '\r', '\t', '\f', '\ ', '\b'],
            [\chr(92), \chr(40), \chr(41), \chr(10), \chr(13), \chr(9), \chr(12), \chr(32), \chr(8)],
            $text
        );
    }

    /**
     * Character codes of a raw string: one byte (simple fonts) or two (composite fonts Identity-H/V).
     */
    private static function codes(string $raw, int $bytes): array
    {
        if ($bytes === 1) {
            return \array_values(\unpack('C*', $raw));
        }
        if (\strlen($raw) % 2 === 1) {
            $raw .= "\0";
        }
        return \array_values(\unpack('n*', $raw));
    }

    /**
     * Metrics of a font, cached: ['bytes' => 1 | 2, 'widths' => [code => width], 'default' => width, 'scale' => factor to the em,
     * 'spaces' => [code => true] (simple fonts: codes decoded as a space, not always 32 in a subset)].
     * Simple fonts: Widths from FirstChar, MissingWidth of the FontDescriptor, Type3 scaled by FontMatrix; composite fonts (Type0):
     * W and DW of the descendant CIDFont (Identity: code = CID).
     */
    private function metrics(Font $font): array
    {
        if (isset($this->metrics[$font])) {
            return $this->metrics[$font];
        }

        $metrics = ['bytes' => 1, 'widths' => [], 'default' => 500.0, 'scale' => 0.001, 'spaces' => []];
        $subtype = (string) $font->get('Subtype')->getContent();
        if ($subtype === 'Type0') {
            $metrics['bytes'] = 2;
            $metrics['default'] = 1000.0;
            $descendant = self::descendant($font);
            if ($descendant) {
                if ($descendant->has('DW')) {
                    $metrics['default'] = (float) PdfValue::of($descendant->get('DW'));
                }
                if ($descendant->has('W')) {
                    $metrics['widths'] = self::cidWidths(PdfValue::of($descendant->get('W')));
                }
            }
        } else {
            $first = (int) PdfValue::of($font->get('FirstChar'));
            $widths = PdfValue::of($font->get('Widths'));
            if (\is_array($widths)) {                   // missing for the standard 14 fonts (the missing element's value is false)
                foreach ($widths as $index => $width) {
                    $metrics['widths'][$first + $index] = (float) $width;
                }
            }
            $descriptor = $font->get('FontDescriptor');
            if ($descriptor instanceof PDFObject && $descriptor->has('MissingWidth')) {
                $metrics['default'] = (float) PdfValue::of($descriptor->get('MissingWidth'));
            } elseif ($metrics['widths']) {
                $metrics['default'] = \array_sum($metrics['widths']) / \count($metrics['widths']);
            }
            if ($subtype === 'Type3' && $font->has('FontMatrix')) {
                $metrics['scale'] = (float) (PdfValue::of($font->get('FontMatrix'))[0] ?? 0.001);
            }
            foreach (\array_keys($metrics['widths'] + [32 => 0]) as $code) {
                if ($code < 0 || $code > 255) {
                    continue;
                }
                $text = $font->decodeContent(\chr($code));
                if ($text !== '' && \trim($text, " \t") === '') {
                    $metrics['spaces'][$code] = true;
                }
            }
        }
        $this->metrics[$font] = $metrics;
        return $metrics;
    }

    /**
     * Descendant CIDFont of a Type0 font (DescendantFonts: direct array or indirect array object).
     */
    private static function descendant(Font $font): ?PDFObject
    {
        $descendants = PdfValue::of($font->get('DescendantFonts'), false);
        foreach ((array) $descendants as $descendant) {
            if ($descendant instanceof PDFObject) {
                return $descendant;
            }
        }
        return null;
    }

    /**
     * Widths by CID from the W array: "c [w1 w2 ...]" (consecutive CIDs from c) or "c1 c2 w" (same width from c1 to c2).
     */
    private static function cidWidths(array $w): array
    {
        $widths = [];
        $index = 0;
        $count = \count($w);
        while ($index < $count) {
            $first = (int) $w[$index];
            if (\is_array($w[$index + 1] ?? null)) {
                foreach ($w[$index + 1] as $offset => $width) {
                    $widths[$first + $offset] = (float) $width;
                }
                $index += 2;
            } else {
                $last = (int) ($w[$index + 1] ?? $first);
                $width = (float) ($w[$index + 2] ?? 0);
                for ($cid = $first; $cid <= $last && $cid - $first < 65536; $cid++) {
                    $widths[$cid] = $width;
                }
                $index += 3;
            }
        }
        return $widths;
    }

    /**
     * Numbers of an operand ("1 0 0 1 72 720").
     */
    private static function numbers($text): array
    {
        return \array_map('floatval', \preg_split('#\s+#', \trim((string) $text), -1, PREG_SPLIT_NO_EMPTY));
    }

    /**
     * Product of PDF matrices [a b c d e f] (row vectors: $a then $b).
     */
    private static function multiply(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2],
            $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2],
            $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4],
            $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }

    /**
     * Image of the point ($x, $y) by the matrix $m.
     */
    private static function point($x, $y, array $m): array
    {
        return [$x * $m[0] + $y * $m[2] + $m[4], $x * $m[1] + $y * $m[3] + $m[5]];
    }
}
