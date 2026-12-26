<?php

namespace File2Markdown\Csv;

use File2Markdown\Markdown;
use File2Markdown\Text\Encoding;

/**
 * CSV or TSV to Markdown: a GFM table whose header is the first record. The delimiter (comma, semicolon, tab, pipe) is
 * detected from the first records; quoted fields may hold delimiters and line breaks. Values are kept as written, on a
 * single line; empty records and columns are removed. A single column gives paragraphs instead of a table.
 */
final class CsvConverter
{
    private const DELIMITERS = [',', ';', "\t", '|'];
    private const SAMPLE_RECORDS = 20;                  // records read to detect the delimiter

    /**
     * Markdown of a CSV content. $mimeType may carry a charset; text/tab-separated-values forces the tab delimiter.
     */
    public function convert(string $content, string $mimeType = ''): string
    {
        $content = Encoding::toUtf8($content, $mimeType);
        $type = \strtolower(\trim(\explode(';', $mimeType)[0]));
        if ($type === 'text/tab-separated-values') {
            $delimiter = "\t";
        } else {
            $delimiter = $this->delimiter($content);
        }
        return Markdown::table($this->withoutEmptyColumns($this->records($content, $delimiter)));
    }

    /**
     * Markdown of a CSV file, null if it cannot be read.
     */
    public function convertFile(string $path, string $mimeType = ''): ?string
    {
        $content = \is_file($path) ? \file_get_contents($path) : false;
        if ($content === false) {
            return null;
        }
        return $this->convert($content, $mimeType);
    }

    /**
     * Delimiter giving the most fields while keeping the same count on the first records; comma when none splits.
     */
    private function delimiter(string $content): string
    {
        $best = ',';
        $bestScore = 0;
        foreach (self::DELIMITERS as $delimiter) {
            $counts = \array_map('count', $this->records($content, $delimiter, self::SAMPLE_RECORDS));
            if (! $counts) {
                continue;
            }
            $usual = \array_count_values($counts);
            \arsort($usual);
            $fieldCount = \array_key_first($usual);
            if ($fieldCount < 2) {
                continue;
            }
            $score = $usual[$fieldCount] * $fieldCount;  // records with the usual count × fields: regular and wide wins
            if ($score > $bestScore) {
                $best = $delimiter;
                $bestScore = $score;
            }
        }
        return $best;
    }

    /**
     * Non-empty records, cells on a single line and escaped for a GFM table.
     *
     * @return list<list<string>>
     */
    private function records(string $content, string $delimiter, int $limit = 0): array
    {
        $stream = \fopen('php://memory', 'r+');
        \fwrite($stream, $content);
        \rewind($stream);
        $records = [];
        while (($fields = \fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $cells = [];
            foreach ($fields as $field) {
                $cells[] = Markdown::escapeCell(Markdown::singleLine($field));
            }
            if (\implode('', $cells) === '') {
                continue;
            }
            $records[] = $cells;
            if (\count($records) === $limit) {
                break;
            }
        }
        \fclose($stream);
        return $records;
    }

    /**
     * Records without the columns empty in every record (trailing delimiters for instance).
     *
     * @param list<list<string>> $records
     * @return list<list<string>>
     */
    private function withoutEmptyColumns(array $records): array
    {
        $filled = [];
        foreach ($records as $cells) {
            foreach ($cells as $column => $text) {
                if ($text !== '') {
                    $filled[$column] = true;
                }
            }
        }
        \ksort($filled);
        $columns = \array_keys($filled);
        $result = [];
        foreach ($records as $cells) {
            $row = [];
            foreach ($columns as $column) {
                $row[] = $cells[$column] ?? '';
            }
            $result[] = $row;
        }
        return $result;
    }
}
