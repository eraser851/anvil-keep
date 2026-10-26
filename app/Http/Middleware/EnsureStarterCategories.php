<?php

namespace App\Http\Middleware;

use App\Categories\CategoryService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The starter categories (plan decision K5), added the first time a signed-in
 * person opens one of Keep's pages on an install that has no categories at all.
 *
 * Setup cannot add them itself: a restore or an import of an export must go
 * into an empty database, so nothing may be in it when setup finishes. An
 * install that has any category group already (its own, or one that came with
 * a restore) is left as it is. CategoryService::installStarterSet() does
 * nothing then, so this costs one small query a page.
 */
final class EnsureStarterCategories
{
    public function __construct(private readonly CategoryService $categories) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->categories->installStarterSet();

        return $next($request);
    }
}
