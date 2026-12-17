<?php

namespace App\Taxes;

use App\Support\KeepException;

/**
 * Something on a Taxes form Keep refuses as given, with the field the
 * reason belongs to, so the form can tie the message to it ("Amount: The
 * payment is $550.00; the linked transaction paid $500.00 out. The
 * difference is $50.00.").
 */
final class FieldRefused extends KeepException
{
    public function __construct(string $message, public readonly string $field = 'form')
    {
        parent::__construct($message);
    }
}
