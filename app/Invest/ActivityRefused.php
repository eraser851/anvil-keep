<?php

namespace App\Invest;

use App\Support\KeepException;

/**
 * The replay's refusal of one activity (App\Invest\Replay), with the reason in
 * words as before and the id of the activity it is about, so a caller adding
 * many activities at once (the activity importer, plan step 10) can say which
 * of its rows was refused. Everything that caught a KeepException still does.
 */
final class ActivityRefused extends KeepException
{
    public function __construct(string $message, public readonly int|string|null $activityId = null)
    {
        parent::__construct($message);
    }
}
