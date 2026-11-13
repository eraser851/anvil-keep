<?php

namespace App\Imports;

use App\Money\Money;

/**
 * What a file from another app says about a row beyond a bank's (Keep 0.3,
 * plan decision W10): the payee as that app named it, its category (by that
 * app's name, mapped to one of Keep's on the categories step), its split
 * lines, the account a transfer went to or came from, and the file's own
 * account name.
 */
final class AppRow
{
    /**
     * @param  list<array{source: string|null, amount: Money, memo: string|null}>|null  $lines  a split, its lines adding up to the row's amount
     */
    public function __construct(
        public readonly ?string $payee,
        public readonly ?string $category,
        public readonly ?array $lines = null,
        public readonly ?string $transferTo = null,
        public readonly ?string $fileAccount = null,
    ) {}

    /** @return list<string> the categories it names, its lines' included */
    public function categories(): array
    {
        if ($this->lines !== null) {
            return array_values(array_filter(array_map(static fn (array $l): ?string => $l['source'], $this->lines), static fn (?string $c): bool => $c !== null));
        }

        return $this->category === null ? [] : [$this->category];
    }
}
