<?php

namespace File2Markdown\Xlsx;

use File2Markdown\Markdown;

/**
 * Excel workbook (xlsx, xlsm) to Markdown, read without a library (ZipArchive, XMLReader): a "## <sheet name>" section
 * per visible sheet, its content as a GFM table. Values as close as possible to what Excel shows: numbers rounded to the
 * decimals of their format (no thousands separator, decimal point), percentages, dates as Y-m-d; formulas by their last
 * computed value. Hidden rows and empty columns are removed. Rows with a single filled cell at the start (title) and at the
 * end (notes, source) of the sheet are text, outside the table.
 */
final class XlsxConverter
{
    private const NS_RELATIONSHIP = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const DATE_FORMATS = [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47];      // built-in number formats that are dates or times
    private const BUILTIN_FORMATS = [1 => '0', 2 => '0.00', 3 => '#,##0', 4 => '#,##0.00', 9 => '0%', 10 => '0.00%', 11 => '0.00E+00'];  // others: general
    private const GENERAL_STYLE = ['date' => false, 'percent' => false, 'decimals' => null, 'scale' => 1];

    /**
     * Markdown of a workbook given as its bytes, null if it is not a readable workbook.
     */
    public function convert(string $content): ?string
    {
        $file = \tempnam(\sys_get_temp_dir(), 'xlsx');         // ZipArchive only reads files
        \file_put_contents($file, $content);
        try {
            return $this->convertFile($file);
        } finally {
            \unlink($file);
        }
    }

    /**
     * Markdown of a workbook file, null if it is not a readable workbook.
     */
    public function convertFile(string $path): ?string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        try {
            $text = $this->workbook($zip);
        } catch (\Throwable $exception) {
            $text = null;
        }
        $zip->close();
        return $text;
    }

    /**
     * Markdown of the visible sheets of an open workbook, null if it has no workbook.xml.
     */
    private function workbook(\ZipArchive $zip): ?string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        if ($workbook === false) {
            return null;
        }
        $targets = [];                                          // relationship Id -> path of the sheet in the zip
        $relationships = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($relationships !== false) {
            foreach (\simplexml_load_string($relationships)->Relationship as $relationship) {
                $target = (string) $relationship['Target'];
                if (\str_starts_with($target, '/')) {
                    $target = \substr($target, 1);
                } else {
                    $target = 'xl/' . $target;
                }
                $targets[(string) $relationship['Id']] = $target;
            }
        }
        $strings = $this->sharedStrings($zip->getFromName('xl/sharedStrings.xml'));
        $styles = $this->numberStyles($zip->getFromName('xl/styles.xml'));

        $sections = [];
        foreach (\simplexml_load_string($workbook)->sheets->sheet as $sheet) {
            if (\in_array((string) $sheet['state'], ['hidden', 'veryHidden'])) {
                continue;
            }
            $id = (string) $sheet->attributes(self::NS_RELATIONSHIP)['id'];
            $xml = isset($targets[$id]) ? $zip->getFromName($targets[$id]) : false;
            if ($xml === false) {
                continue;
            }
            $text = $this->sheet($xml, $strings, $styles);
            if ($text !== '') {
                $sections[] = '## ' . Markdown::singleLine((string) $sheet['name']) . "\n\n" . $text;
            }
        }
        return \implode("\n\n", $sections);
    }

    /**
     * Shared strings (sharedStrings.xml): [index => text], rich text concatenated, without phonetic hints (rPh).
     *
     * @param string|false $xml
     * @return list<string>
     */
    private function sharedStrings($xml): array
    {
        $strings = [];
        if ($xml === false) {
            return $strings;
        }
        $reader = new \XMLReader();
        $reader->XML($xml);
        $string = null;
        $inPhonetic = false;
        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::ELEMENT) {
                if ($reader->localName === 'si') {
                    $string = '';
                } elseif ($reader->localName === 'rPh' && ! $reader->isEmptyElement) {
                    $inPhonetic = true;
                } elseif ($reader->localName === 't' && $string !== null && ! $inPhonetic && ! $reader->isEmptyElement) {
                    $string .= $reader->readString();
                }
            } elseif ($reader->nodeType === \XMLReader::END_ELEMENT) {
                if ($reader->localName === 'si') {
                    $strings[] = $string;
                    $string = null;
                } elseif ($reader->localName === 'rPh') {
                    $inPhonetic = false;
                }
            }
        }
        $reader->close();
        return $strings;
    }

    /**
     * Number formats of the cell styles (styles.xml, cellXfs): [style index => ['date' => bool, 'percent' => bool,
     * 'decimals' => int | null, 'scale' => divisor (1000 per trailing comma: "0.0," shows thousands)]]. decimals null: general format.
     *
     * @param string|false $xml
     */
    private function numberStyles($xml): array
    {
        $styles = [];
        if ($xml === false) {
            return $styles;
        }
        $stylesheet = \simplexml_load_string($xml);
        $codes = self::BUILTIN_FORMATS;
        if (isset($stylesheet->numFmts)) {
            foreach ($stylesheet->numFmts->numFmt as $format) {
                $codes[(int) $format['numFmtId']] = (string) $format['formatCode'];
            }
        }
        if (! isset($stylesheet->cellXfs)) {
            return $styles;
        }

        foreach ($stylesheet->cellXfs->xf as $xf) {
            $formatId = (int) $xf['numFmtId'];
            $code = $codes[$formatId] ?? '';
            $section = \explode(';', $code)[0];                                             // format of positive numbers
            $section = \preg_replace('#"[^"]*"|\[[^\]]*\]|\\\\.|_.|\*.#', '', $section);    // without literal text, colours, conditions, spacing (_x, *x)
            $section = \str_ireplace('General', '', $section);
            $style = self::GENERAL_STYLE;
            $isDate = \preg_match('#[dmyhs]#i', $section) && ! \preg_match('#[0\#]#', $section);
            if (\in_array($formatId, self::DATE_FORMATS) || $isDate) {
                $style['date'] = true;
            } elseif (\preg_match('#[0\#?]#', $section) && ! \preg_match('#E[+\-]#i', $section)) {
                $style['percent'] = \str_contains($section, '%');
                $style['decimals'] = \preg_match('#\.([0\#?]+)#', $section, $match) ? \strlen($match[1]) : 0;
                if (\preg_match('#[0\#?](,+)(?![,0\#?])#', $section, $match)) {          // commas after the last digit: divided by 1000 each
                    $style['scale'] = 1000 ** \strlen($match[1]);
                }
            }
            $styles[] = $style;
        }
        return $styles;
    }

    /**
     * Markdown of a sheet (worksheet XML): text of the single-cell rows at the start and at the end, GFM table in between.
     */
    private function sheet(string $xml, array $strings, array $styles): string
    {
        $rows = [];                                     // non-empty rows: [column (0..) => text]
        $reader = new \XMLReader();
        $reader->XML($xml);
        while ($reader->read()) {
            if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->localName !== 'row') {
                continue;
            }
            $row = \simplexml_load_string($reader->readOuterXml());
            if ((string) $row['hidden'] === '1') {
                continue;
            }
            $cells = [];
            $column = 0;
            foreach ($row->c as $cell) {
                if (isset($cell['r'])) {
                    $column = $this->columnIndex((string) $cell['r']);
                }
                $text = Markdown::singleLine($this->cellValue($cell, $strings, $styles));
                if ($text !== '') {
                    $cells[$column] = Markdown::escapeCell($text);
                }
                $column++;
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }
        $reader->close();

        $before = [];                                   // title: single-cell rows at the start
        while ($rows && \count($rows[0]) === 1) {
            $cells = \array_shift($rows);
            $before[] = \reset($cells);
        }
        $after = [];                                    // notes, source: single-cell rows at the end
        while ($rows && \count($rows[\count($rows) - 1]) === 1) {
            $cells = \array_pop($rows);
            \array_unshift($after, \reset($cells));
        }

        $columns = [];                                  // filled columns of the table, in order
        foreach ($rows as $cells) {
            $columns += \array_fill_keys(\array_keys($cells), true);
        }
        \ksort($columns);
        $columns = \array_keys($columns);

        $table = '';
        foreach ($rows as $index => $cells) {
            $texts = [];
            foreach ($columns as $column) {
                $texts[] = $cells[$column] ?? '';
            }
            $table .= '| ' . \implode(' | ', $texts) . " |\n";
            if ($index === 0) {
                $table .= '|' . \str_repeat(' --- |', \count($columns)) . "\n";
            }
        }

        $parts = [];
        if ($before) {
            $parts[] = \implode("\n\n", $before);
        }
        if ($table !== '') {
            $parts[] = \rtrim($table);
        }
        if ($after) {
            $parts[] = \implode("\n\n", $after);
        }
        return \implode("\n\n", $parts);
    }

    /**
     * Index (0..) of the column of a cell reference (AB12 -> 27).
     */
    private function columnIndex(string $reference): int
    {
        $letters = \preg_replace('#[^A-Z]#', '', \strtoupper($reference));
        $index = 0;
        foreach (\str_split($letters) as $letter) {
            $index = $index * 26 + \ord($letter) - 64;
        }
        return $index - 1;
    }

    /**
     * Text of a cell (element c): shared string, inline string, formula result, boolean, error, date or number according to its style.
     */
    private function cellValue(\SimpleXMLElement $cell, array $strings, array $styles): string
    {
        $type = (string) $cell['t'];
        $value = (string) $cell->v;
        switch ($type) {
            case 's':
                return $strings[(int) $value] ?? '';
            case 'inlineStr':
                $text = '';
                foreach ($cell->is->xpath('.//*[local-name()="t"][not(ancestor::*[local-name()="rPh"])]') as $t) {
                    $text .= (string) $t;
                }
                return $text;
            case 'b':
                return ($value === '1') ? 'TRUE' : 'FALSE';
            case 'str':
            case 'e':
            case 'd':
                return $value;
        }
        if ($value === '' || ! \is_numeric($value)) {
            return $value;
        }

        $style = $styles[(int) $cell['s']] ?? self::GENERAL_STYLE;
        $number = (float) $value;
        if ($style['date']) {
            return $this->date1900($number);
        }
        if ($style['percent']) {
            $number *= 100;
        }
        $number /= $style['scale'];
        if ($style['decimals'] === null) {
            $text = \sprintf('%.15G', $number);                         // general: without binary rounding noise (0.30000000000000004)
        } else {
            $text = \number_format($number, $style['decimals'], '.', '');
        }
        if ($text === '-0' || \preg_match('#^-0\.0+$#', $text)) {
            $text = \ltrim($text, '-');
        }
        return $style['percent'] ? $text . ' %' : $text;
    }

    /**
     * Date (Y-m-d, plus H:i if there is a time) of an Excel serial number (1900 calendar: day 1 = 1900-01-01, 60 = the false 29 February 1900).
     */
    private function date1900(float $serial): string
    {
        $day = (int) \floor($serial);
        $second = (int) \round(($serial - $day) * 86400);
        if ($day === 0 && $second !== 0) {
            return \gmdate('H:i', $second);                             // time only
        }
        if ($day < 60) {
            $day++;                                                     // before the false 29 February
        }
        $date = (new \DateTimeImmutable('1899-12-30', new \DateTimeZone('UTC')))->modify('+' . $day . ' days')->modify('+' . $second . ' seconds');
        if ($second === 0) {
            return $date->format('Y-m-d');
        }
        return $date->format('Y-m-d H:i');
    }
}
