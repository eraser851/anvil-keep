<?php

namespace App\Export;

/**
 * A cell written as it is, not as text: a date (2026-10-12), an amount as a
 * plain decimal (-54.00) or an id. See CsvWriter.
 */
final class Plain
{
    public function __construct(public readonly string $value) {}
}
