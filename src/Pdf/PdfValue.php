<?php

namespace File2Markdown\Pdf;

use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Element\ElementXRef;
use Smalot\PdfParser\Font;
use Smalot\PdfParser\PDFObject;

/**
 * PHP values of smalot/pdfparser elements.
 */
final class PdfValue
{
    /**
     * PHP value of an element: number, string, array (recursive), references resolved.
     * $scalar false: objects stay objects (else null).
     */
    public static function of($element, bool $scalar = true)
    {
        if ($element instanceof ElementXRef) {
            $element = $element->getObject();
        }
        if ($element instanceof ElementArray) {
            return \array_map(fn($item) => self::of($item, $scalar), $element->getContent());
        }
        if ($element instanceof PDFObject && ! $element instanceof Font) {
            $items = $element->getHeader()->getElements();          // indirect array object: its items are in the header
            if ($items && \array_is_list($items)) {
                return \array_map(fn($item) => self::of($item, $scalar), $items);
            }
            return $scalar ? null : $element;
        }
        if ($element instanceof PDFObject) {
            return $scalar ? null : $element;
        }
        if (\is_array($element)) {
            return \array_map(fn($item) => self::of($item, $scalar), $element);
        }
        if (\is_object($element) && \method_exists($element, 'getContent')) {
            return $element->getContent();
        }
        return $element;
    }
}
