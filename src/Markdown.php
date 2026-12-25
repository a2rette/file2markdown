<?php

namespace File2Markdown;

/**
 * Small Markdown helpers shared by the converters.
 */
final class Markdown
{
    /**
     * Text on a single line: runs of whitespace reduced to one space, trimmed.
     */
    public static function singleLine($text): string
    {
        return \trim(\preg_replace('#\s+#u', ' ', (string) $text));
    }

    /**
     * GFM table from rows of cells (cells already escaped); the first row is the header.
     * A single column gives paragraphs instead of a table.
     *
     * @param list<list<string>> $rows
     */
    public static function table(array $rows): string
    {
        if (! $rows) {
            return '';
        }
        $columnCount = \max(\array_map('count', $rows));
        if ($columnCount === 1) {
            return \implode("\n\n", \array_column($rows, 0));
        }
        $text = '';
        foreach ($rows as $index => $cells) {
            $text .= '| ' . \implode(' | ', \array_pad($cells, $columnCount, '')) . " |\n";
            if ($index === 0) {
                $text .= '|' . \str_repeat(' --- |', $columnCount) . "\n";
            }
        }
        return \rtrim($text);
    }

    /**
     * Cell text escaped for a GFM table.
     */
    public static function escapeCell(string $text): string
    {
        return \str_replace('|', '\|', $text);
    }
}
