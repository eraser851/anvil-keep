<?php

namespace Tests\Concerns;

use DOMDocument;
use DOMXPath;

trait ParsesHtml
{
    /**
     * Parse an HTML page into a document that XPath can search.
     */
    protected function htmlDocument(string $html): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document;
    }

    protected function xpath(DOMDocument $document): DOMXPath
    {
        return new DOMXPath($document);
    }
}
