<?php

namespace App\Invest\PriceFiles;

use App\Support\KeepException;

/** A refusal of a price or positions file's columns, about one field of the columns step. */
final class PriceFileColumnsException extends KeepException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
