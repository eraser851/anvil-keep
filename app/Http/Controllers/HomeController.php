<?php

namespace App\Http\Controllers;

use Anvil\Platform\DataDirectory;
use Illuminate\Contracts\View\View;

class HomeController extends Controller
{
    /**
     * Show Home, with the place where this install keeps its data.
     */
    public function __invoke(DataDirectory $dataDirectory): View
    {
        return view('pages.home', [
            'dataDir' => $dataDirectory->path(),
        ]);
    }
}
