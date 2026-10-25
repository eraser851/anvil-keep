<?php

namespace App\Imports;

use App\Money\Money;

/**
 * The bank's own balance from an OFX or QFX file beside Keep's balance on the
 * same day after the import (mockup question KM12). It is only shown: Keep
 * never changes anything to make them agree.
 */
final class LedgerCheck
{
    /**
     * @param  Money|null  $keep  Keep's balance at the end of that day after the import, or null when it has none
     * @param  bool|null  $agrees  null when there is nothing to compare
     */
    public function __construct(
        public readonly Money $bank,
        public readonly string $date,
        public readonly ?Money $keep,
        public readonly ?bool $agrees,
        public readonly string $message,
    ) {}
}
