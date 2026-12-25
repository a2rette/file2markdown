<?php

namespace File2Markdown\Text;

/**
 * Conversion of text to UTF-8.
 */
final class Encoding
{
    /**
     * Body converted to UTF-8, according to the charset of $contentType (Content-Type header or MIME type with parameters),
     * else to the meta tag (HTML), else detected (UTF-8 if valid, Windows-1252 otherwise).
     */
    public static function toUtf8(string $body, string $contentType = '', bool $isHtml = false): string
    {
        if (\str_starts_with($body, "\xEF\xBB\xBF")) {
            return \substr($body, 3);
        }
        $charset = '';
        if (\preg_match('#charset\s*=\s*["\']?([\w\-]+)#i', $contentType, $match)) {
            $charset = $match[1];
        }
        if ($charset === '' && $isHtml && \preg_match('#<meta[^>]+charset\s*=\s*["\']?([\w\-]+)#i', \substr($body, 0, 4096), $match)) {
            $charset = $match[1];
        }
        $charset = \strtoupper($charset);
        if ($charset === '' || $charset === 'UTF-8' || $charset === 'UTF8') {
            if (\mb_check_encoding($body, 'UTF-8')) {
                return $body;
            }
            return \mb_convert_encoding($body, 'UTF-8', 'Windows-1252');
        }
        if (\in_array($charset, ['ISO-8859-1', 'LATIN1', 'US-ASCII', 'ASCII'])) {
            $charset = 'WINDOWS-1252';                      // what browsers do
        }
        if (\in_array($charset, \array_map('strtoupper', \mb_list_encodings()))) {
            return \mb_convert_encoding($body, 'UTF-8', $charset);
        }
        return \mb_convert_encoding($body, 'UTF-8', 'UTF-8');   // unknown charset: invalid characters replaced
    }

    /**
     * Plain text in UTF-8 (Windows-1252 assumed if not valid UTF-8), without BOM: horizontal whitespace (spaces, tabs,
     * no-break spaces) reduced to one space, a single line feed between two non-empty lines.
     */
    public static function normalize($text): string
    {
        $text = (string) $text;
        if (! \mb_check_encoding($text, 'UTF-8')) {
            $text = \mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        if (\str_starts_with($text, "\u{FEFF}")) {
            $text = \substr($text, 3);
        }
        $text = \preg_replace('#\h+#u', ' ', $text);
        return \trim(\preg_replace('#\s*[\r\n]\s*#u', "\n", $text));    // CRLF, CR, empty lines, spaces around line ends: one \n
    }
}
