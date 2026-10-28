<?php

namespace App\Http\Controllers;

use App\Sample\SampleHousehold;
use App\Support\KeepException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * Sample data (Keep 0.2, plan decision V11; mockup question VM17): loaded
 * from Home's first run on an install with no accounts, labelled on every
 * page while it is there, and removed in one step after a page that lists
 * exactly what goes.
 */
class SampleDataController extends Controller
{
    public function __construct(private readonly SampleHousehold $sample) {}

    public function store(): RedirectResponse
    {
        // A slow computer can take longer than a web request is usually allowed, as
        // the platform's backups and exports can (only here, not in the loader itself,
        // so a long-running process that loads it keeps its own limit).
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        try {
            $this->sample->load();
        } catch (KeepException $e) {
            return redirect()->route('home')->withErrors(['form' => $e->getMessage()]);
        }

        return redirect()->route('home')->with('status', 'The sample household is here: the Morenos\' twelve months.')
            ->with('status_detail', 'Look around Spending, Budget and Bills. Remove it in one step when you are ready to add your own.');
    }

    public function confirm(): View|RedirectResponse
    {
        if (! $this->sample->isLoaded()) {
            return redirect()->route('home');
        }

        return view('sample.remove', ['summary' => $this->sample->summary()]);
    }

    public function destroy(): RedirectResponse
    {
        if ($this->sample->isLoaded()) {
            $this->sample->remove();
        }

        return redirect()->route('home')->with('status', 'Removed the sample data.')->with('status_detail', 'Everything it added is gone. Add your first account when you are ready.');
    }
}
