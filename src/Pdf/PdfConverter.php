<?php

namespace File2Markdown\Pdf;

use File2Markdown\Text\Encoding;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Parser;

/**
 * PDF to Markdown, in pure PHP: smalot/pdfparser parses the file, ContentInterpreter reads the text with its positions,
 * then the layout is rebuilt from the tags of the PDF (TaggedLayout) or, failing that, from the geometry of the pages
 * (GeometricLayout). If the layout fails, the plain text of smalot/pdfparser (getText) is returned.
 * A scanned PDF (images without text) gives an empty text: there is no OCR.
 */
final class PdfConverter
{
    private bool $useTags;

    /**
     * @param bool $useTags false: geometric layout only, even for tagged PDFs (comparison, poor-quality tags)
     */
    public function __construct(bool $useTags = true)
    {
        $this->useTags = $useTags;
    }

    /**
     * Markdown of a PDF given as its bytes; null if it cannot be read (encrypted, corrupt).
     */
    public function convert(string $content): ?string
    {
        $config = new Config();
        $config->setRetainImageContent(false);         // images are useless for the text: saves memory
        $config->setFontSpaceLimit(-200);              // for the getText fallback (default -50: letter-spaced titles came out as "T I T L E")
        $parser = new Parser([], $config);
        try {
            $document = $parser->parseContent($content);
        } catch (\Throwable $exception) {
            return null;
        }
        try {
            return $this->convertDocument($document);
        } catch (\Throwable $exception) {
            // layout failed: plain text below
        }
        try {
            return Encoding::normalize($document->getText());
        } catch (\Throwable $exception) {
            return null;
        }
    }

    /**
     * Markdown of a PDF file; null if it cannot be read.
     */
    public function convertFile(string $path): ?string
    {
        $content = @\file_get_contents($path);
        if ($content === false) {
            return null;
        }
        return $this->convert($content);
    }

    /**
     * Markdown of a document already parsed by smalot/pdfparser ('' without text). Exceptions of the layout are not caught.
     */
    public function convertDocument(Document $document): string
    {
        $pages = $document->getPages();
        $interpreter = new ContentInterpreter();
        $geometry = new GeometricLayout($interpreter);
        if ($this->useTags) {
            $text = (new TaggedLayout($interpreter, $geometry))->markdown($document, $pages);
            if ($text !== null) {
                return $text;
            }
        }
        return $geometry->markdown($pages);
    }
}
