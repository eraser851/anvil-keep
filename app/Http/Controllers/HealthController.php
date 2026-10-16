<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;

class HealthController extends Controller
{
    /**
     * Answer "OK" when the application can handle a request.
     *
     * Listeners for DiagnosingHealth may throw to report a problem.
     */
    public function __invoke(): Response
    {
        Event::dispatch(new DiagnosingHealth);

        return response('OK', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
