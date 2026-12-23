<?php

namespace App\People;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Something this person's role may not ask for (Keep 0.7, plan section B):
 * 403, with what App\Http\RefusalPage needs to say it in words.
 */
final class RefusedByRole extends HttpException
{
    /** @param  string|null  $mark  the route's "people:" mark, or null for a request that isn't a GET */
    public function __construct(public readonly ?Role $role, public readonly ?string $mark)
    {
        parent::__construct(403);
    }
}
