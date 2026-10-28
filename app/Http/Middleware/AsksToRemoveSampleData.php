<?php

namespace App\Http\Middleware;

use App\Sample\SampleHousehold;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adding an account or importing a statement asks to remove the sample data
 * first (Keep 0.2, plan decision V11), so sample and real data never mix.
 */
class AsksToRemoveSampleData
{
    public function __construct(private readonly SampleHousehold $sample) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->sample->isLoaded()) {
            return redirect()->route('sample.remove')->with('status', 'Remove the sample household first.')
                ->with('status_detail', 'Your own accounts and statements never mix with the sample. Once it is removed, add yours.');
        }

        return $next($request);
    }
}
