<?php

namespace App\Invest\ActivityFiles;

use App\Support\KeepException;

/** A refusal of an activity file's mapping, about one field of the columns and actions step. */
final class MappingException extends KeepException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
