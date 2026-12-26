<?php

namespace File2Markdown;

use File2Markdown\Csv\CsvConverter;
use File2Markdown\Html\HtmlConverter;
use File2Markdown\Pdf\PdfConverter;
use File2Markdown\Text\Encoding;
use File2Markdown\Xlsx\XlsxConverter;

/**
 * Entry point: picks the converter from the MIME type.
 * Supported: text/html and application/xhtml+xml, application/pdf, Excel workbooks (xlsx, xlsm), CSV and TSV, other
 * text/* types (normalised plain text). The result is null when the type is not supported or the content cannot be read.
 */
final class Converter
{
    public const XLSX_TYPES = ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.ms-excel.sheet.macroenabled.12'];
    public const CSV_TYPES = ['text/csv', 'text/comma-separated-values', 'text/tab-separated-values', 'application/csv'];
    private const OLE_SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";   // old binary Office files (xls)

    private const EXTENSION_TYPES = [
        'html' => 'text/html',
        'htm' => 'text/html',
        'xhtml' => 'application/xhtml+xml',
        'pdf' => 'application/pdf',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xlsm' => 'application/vnd.ms-excel.sheet.macroenabled.12',
        'txt' => 'text/plain',
        'md' => 'text/markdown',
        'csv' => 'text/csv',
        'tsv' => 'text/tab-separated-values',
    ];

    private HtmlConverter $html;
    private PdfConverter $pdf;
    private XlsxConverter $xlsx;
    private CsvConverter $csv;

    public function __construct(?HtmlConverter $html = null, ?PdfConverter $pdf = null, ?XlsxConverter $xlsx = null, ?CsvConverter $csv = null)
    {
        $this->html = $html ?? new HtmlConverter();
        $this->pdf = $pdf ?? new PdfConverter();
        $this->xlsx = $xlsx ?? new XlsxConverter();
        $this->csv = $csv ?? new CsvConverter();
    }

    /**
     * Markdown of a content. $mimeType may carry parameters (text/html; charset=ISO-8859-1).
     * application/vnd.ms-excel is read as CSV unless the content is a binary xls (browsers on Windows send CSV with it).
     */
    public function convert(string $content, string $mimeType): ?string
    {
        $type = \strtolower(\trim(\explode(';', $mimeType)[0]));
        if ($type === 'text/html' || $type === 'application/xhtml+xml') {
            return $this->html->convert(Encoding::toUtf8($content, $mimeType, true));
        }
        if (\in_array($type, self::CSV_TYPES) || ($type === 'application/vnd.ms-excel' && ! \str_starts_with($content, self::OLE_SIGNATURE))) {
            return $this->csv->convert($content, $mimeType);
        }
        if (\str_starts_with($type, 'text/')) {
            return Encoding::normalize($content);
        }
        if ($type === 'application/pdf') {
            return $this->pdf->convert($content);
        }
        if (\in_array($type, self::XLSX_TYPES)) {
            return $this->xlsx->convert($content);
        }
        return null;
    }

    /**
     * Markdown of a file. Without $mimeType, the type comes from the extension, else from fileinfo when available.
     */
    public function convertFile(string $path, ?string $mimeType = null): ?string
    {
        if (! \is_file($path)) {
            return null;
        }
        $mimeType ??= self::mimeType($path);
        if ($mimeType === null) {
            return null;
        }
        $content = \file_get_contents($path);
        if ($content === false) {
            return null;
        }
        return $this->convert($content, $mimeType);
    }

    /**
     * MIME type of a file from its extension, else from fileinfo; null if unknown.
     */
    public static function mimeType(string $path): ?string
    {
        $extension = \strtolower(\pathinfo($path, PATHINFO_EXTENSION));
        if (isset(self::EXTENSION_TYPES[$extension])) {
            return self::EXTENSION_TYPES[$extension];
        }
        if (! \function_exists('finfo_open')) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        return ($type === false) ? null : $type;
    }
}
