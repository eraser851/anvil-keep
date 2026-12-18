<?php

namespace App\Taxes;

use App\Models\TaxDocument;
use RuntimeException;

/**
 * A package that wasn't made, with the reason the Package tab shows (mockup
 * package-failed), and the document that stopped it, if one did.
 */
final class PackageFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?TaxDocument $document = null)
    {
        parent::__construct($message);
    }
}
