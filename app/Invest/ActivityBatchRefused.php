<?php

namespace App\Invest;

use App\Support\KeepException;

/**
 * Many activities added at once (ActivityService::addMany(), the activity
 * importer of plan step 10) were refused, and nothing was kept: the reason in
 * words, and the caller's key of the entry it is about (a file's line), or
 * null when it is about an activity already in Keep (a later sale the new rows
 * would leave short, say).
 */
final class ActivityBatchRefused extends KeepException
{
    public function __construct(public readonly int|string|null $key, string $message)
    {
        parent::__construct($message);
    }
}
