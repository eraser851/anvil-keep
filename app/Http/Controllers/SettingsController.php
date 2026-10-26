<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

/**
 * Settings: the way in to the shared platform's settings pages (Appearance,
 * Household, Backups, Updates and Export), each its own page as in Anvil
 * Books. Backups and Updates are listed for the owner only, as their pages are.
 */
class SettingsController extends Controller
{
    public function __invoke(): View
    {
        return view('pages.settings');
    }
}
