<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

// Five destinations plus Settings. Every page is a placeholder for now.
Route::get('/', HomeController::class)->name('home');
Route::view('/spending', 'pages.spending')->name('spending');
Route::view('/budget', 'pages.budget')->name('budget');
Route::view('/plan', 'pages.plan')->name('plan');
Route::view('/taxes', 'pages.taxes')->name('taxes');
Route::view('/settings', 'pages.settings')->name('settings');

// A plain-text health check for launchers and monitors. The framework's own
// health route is not used because its page loads assets from other sites.
Route::get('/up', HealthController::class)->name('health');
