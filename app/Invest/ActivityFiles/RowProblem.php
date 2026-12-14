<?php

namespace App\Invest\ActivityFiles;

use RuntimeException;

/**
 * Why a row of an activity file makes no activity, with the state it ends in
 * (and, for a refused row, the value it needs typed).
 */
final class RowProblem extends RuntimeException
{
    public function __construct(public readonly string $state, string $message, public readonly ?string $needs = null, public readonly ?string $typedError = null)
    {
        parent::__construct($message);
    }
}
