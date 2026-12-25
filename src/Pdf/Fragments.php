<?php

namespace File2Markdown\Pdf;

use File2Markdown\Markdown;
use Smalot\PdfParser\Page;

/**
 * Text fragments shared by the two layouts. A fragment is text with the position of its start and end:
 * ['text', 'xStart', 'yStart', 'xEnd', 'yEnd', 'size', 'spaceBefore', 'breaks' (one per "\n" of the text, see lineBreak)].
 */
final class Fragments
{
    private const SPACE_EM = 0.25;                  // gap (em) beyond which two pieces of a line are separated by a space

    /**
     * Fragment of a text piece (see ContentInterpreter).
     */
    public static function fromPiece(array $piece): array
    {
        return ['text' => $piece['text'], 'xStart' => $piece['x0'], 'yStart' => $piece['y'], 'xEnd' => $piece['x1'], 'yEnd' => $piece['y'],
            'size' => $piece['size'], 'spaceBefore' => $piece['spaceBefore'], 'breaks' => []];
    }

    /**
     * Line break between two fragments, to decide later whether it ends a paragraph (paragraphSeparators):
     * ['gap' => line spacing (positive: next line lower), 'end' => x of the end of the line left, 'size', 'punctuation' => the line ends a sentence].
     */
    public static function lineBreak(array $before, array $after): array
    {
        return ['gap' => $before['yEnd'] - $after['yStart'], 'end' => $before['xEnd'], 'size' => \max($before['size'], $after['size']),
            'punctuation' => (bool) \preg_match('#[.!?:;»)]\s*$#u', $before['text'])];
    }

    /**
     * Extends a fragment with the next piece (or a fragment with the next one): space, nothing or line break according to their positions.
     * A small raised number is a footnote reference.
     */
    public static function extend(array &$fragment, array $next): void
    {
        if (! isset($next['xStart'])) {
            $next = self::fromPiece($next);
        }
        if (\preg_match('#^\d{1,3}$#', $next['text']) && $next['size'] < 0.85 * $fragment['size']) {     // footnote reference in superscript
            $height = $next['yStart'] - $fragment['yEnd'];
            $next['breaks'] = [];
            if (\str_ends_with($fragment['text'], Footnotes::END) && \abs($height) < 0.1 * $fragment['size']) {   // next digit of the same reference
                $fragment['text'] = \substr($fragment['text'], 0, -1) . $next['text'] . Footnotes::END;
                $fragment['xEnd'] = $next['xEnd'];
                return;
            }
            if ($height > 0.15 * $fragment['size'] && $height < $fragment['size']) {
                $fragment['text'] .= Footnotes::CALL . $next['text'] . Footnotes::END;
                $fragment['xEnd'] = $next['xEnd'];
                $fragment['yEnd'] = $next['yEnd'];
                return;
            }
        }
        $separator = self::separator($fragment, $next);
        if ($separator === "\n") {
            $fragment['breaks'][] = self::lineBreak($fragment, $next);
        }
        $fragment['breaks'] = \array_merge($fragment['breaks'], $next['breaks']);
        $fragment['text'] .= $separator . $next['text'];
        $fragment['xEnd'] = $next['xEnd'];
        $fragment['yEnd'] = $next['yEnd'];
        $fragment['size'] = \max($fragment['size'], $next['size']);
    }

    /**
     * Separator between the end of a fragment and the start of the next one: '' (same word), ' ' (same line, gap or space), "\n" (other line).
     */
    public static function separator(array $before, array $after): string
    {
        $size = \max($before['size'], $after['size'], 1.0);
        $sameLine = \abs($after['yStart'] - $before['yEnd']) < 0.5 * $size && $after['xStart'] > $before['xEnd'] - $size;
        if (! $sameLine) {
            return "\n";
        }
        if (\str_ends_with($before['text'], ' ') || \str_starts_with($after['text'], ' ')) {
            return '';
        }
        if ($after['spaceBefore'] || $after['xStart'] - $before['xEnd'] > self::SPACE_EM * $size) {
            return ' ';
        }
        return '';
    }

    /**
     * Text of consecutive fragments, separated according to their positions (separator).
     * $keepLines: line breaks kept (code); else lines joined into paragraphs (paragraphSeparators, join).
     */
    public static function assemble(array $fragments, bool $keepLines = false): string
    {
        $text = '';
        $breaks = [];
        $before = null;
        foreach ($fragments as $fragment) {
            if ($before !== null) {
                $separator = self::separator($before, $fragment);
                if ($separator === "\n") {
                    $breaks[] = self::lineBreak($before, $fragment);
                }
                $text .= $separator;
            }
            $breaks = \array_merge($breaks, $fragment['breaks'] ?? []);
            $text .= $fragment['text'];
            $before = $fragment;
        }
        if ($keepLines) {
            return \rtrim($text);
        }
        $lines = \explode("\n", $text);
        if ($before === null || \count($lines) !== \count($breaks) + 1) {     // breaks miscounted (should not happen): a single paragraph
            return self::join($text);
        }
        $separators = self::paragraphSeparators($breaks, $before['xEnd']);
        $text = $lines[0];
        foreach ($separators as $index => $separator) {
            $text .= $separator . $lines[$index + 1];
        }
        return self::join($text);
    }

    /**
     * Separator of each line break of an inline content: "\n\n" (end of paragraph) or "\n" (next line of the paragraph).
     * End of paragraph: line spacing clearly larger than the usual one of the content (median of the downward breaks; 1.25 size
     * with fewer than 3 breaks), or line ended by a sentence punctuation well before the right edge (rightmost line end).
     */
    private static function paragraphSeparators(array $breaks, float $lastEnd): array
    {
        $gaps = [];
        $edge = $lastEnd;
        foreach ($breaks as $break) {
            if ($break['gap'] > 0) {
                $gaps[] = $break['gap'];
            }
            $edge = \max($edge, $break['end']);
        }
        \sort($gaps);
        $lineSpacing = (\count($gaps) >= 3) ? $gaps[\intdiv(\count($gaps), 2)] : null;
        $separators = [];
        foreach ($breaks as $break) {
            $usual = $lineSpacing ?? 1.25 * $break['size'];
            $end = ($break['gap'] > 0 && $break['gap'] > 1.3 * $usual)
                || ($break['punctuation'] && $break['end'] < $edge - 4 * $break['size']);
            $separators[] = $end ? "\n\n" : "\n";
        }
        return $separators;
    }

    /**
     * Lines of a paragraph joined: a word hyphenated at the end of a line (hyphen between lowercase letters) is rejoined,
     * other line breaks become spaces; paragraph ends ("\n\n") stay.
     */
    public static function join(string $text): string
    {
        $text = \preg_replace('#(\p{Ll})-\n(?!\n)(\p{Ll})#u', '$1$2', $text);
        return \preg_replace('#(?<!\n)\n(?!\n)#', ' ', $text);
    }

    /**
     * Paragraphs of a text (separated by an empty line), each on one line, whitespace reduced.
     */
    public static function simpleParagraphs($text): string
    {
        $paragraphs = \array_map(fn($paragraph) => Markdown::singleLine($paragraph), \preg_split('#\n\s*\n#u', (string) $text));
        return \implode("\n\n", \array_filter($paragraphs, fn($paragraph) => $paragraph !== ''));
    }

    /**
     * Bottom and top of a page (MediaBox; A4 by default).
     *
     * @return array{0: float, 1: float}
     */
    public static function pageBounds(Page $page): array
    {
        $box = $page->has('MediaBox') ? PdfValue::of($page->get('MediaBox')) : null;
        if (! \is_array($box) || \count($box) < 4) {
            return [0.0, 842.0];
        }
        return [(float) $box[1], (float) $box[3]];
    }
}
