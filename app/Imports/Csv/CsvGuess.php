<?php

namespace App\Imports\Csv;

/**
 * Keep's guess at a CSV file's columns, with the reasons shown beside the
 * preview so a person can check them (mockup questions KM7 and KM8).
 */
final class CsvGuess
{
    public function __construct(
        public readonly CsvColumns $columns,
        public readonly string $dateReason,
        public readonly string $amountReason,
        public readonly string $columnsReason,
    ) {}
}
