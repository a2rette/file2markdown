<?php

namespace File2Markdown\Pdf;

/**
 * Footnotes. The layouts leave temporary markers in the text: CALL n END for a note reference, NOTE n END at the start of a note.
 * resolve() pairs each note with the last reference of the same number before it that has no note yet, and writes the pairs
 * as Markdown footnotes [^id] and [^id]: with unique ids (n, then n-2, n-3... when the numbering restarts, as on each page).
 * Markers without a partner become their plain number.
 */
final class Footnotes
{
    public const CALL = "\x1F";
    public const NOTE = "\x1D";
    public const END = "\x1E";

    public static function resolve(string $text): string
    {
        $pattern = '#' . self::CALL . '(\d{1,3})' . self::END . '|' . self::NOTE . '(\d{1,3})' . self::END . '#';
        if (! \preg_match_all($pattern, $text, $markers, PREG_SET_ORDER)) {
            return $text;
        }
        $ids = [];                                  // rank of the marker -> id (pairs only)
        $open = [];                                 // number -> ranks of the references still without a note
        $counts = [];                               // number -> number of pairs
        foreach ($markers as $rank => $marker) {
            $isCall = ($marker[1] ?? '') !== '';
            $number = $isCall ? $marker[1] : $marker[2];
            if ($isCall) {
                $open[$number][] = $rank;
                continue;
            }
            if (empty($open[$number])) {
                continue;
            }
            $callRank = \array_pop($open[$number]);
            $counts[$number] = ($counts[$number] ?? 0) + 1;
            $id = ($counts[$number] === 1) ? $number : $number . '-' . $counts[$number];
            $ids[$callRank] = $id;
            $ids[$rank] = $id;
        }
        $rank = 0;
        return \preg_replace_callback($pattern, function ($marker) use (&$rank, $ids) {
            $isCall = ($marker[1] ?? '') !== '';
            $number = $isCall ? $marker[1] : $marker[2];
            $id = $ids[$rank] ?? null;
            $rank++;
            if ($id === null) {
                return $number;
            }
            return $isCall ? '[^' . $id . ']' : '[^' . $id . ']:';
        }, $text);
    }
}
