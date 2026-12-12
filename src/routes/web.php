<?php

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Ominity\Laravel\Http\Controllers\FormController;
use Ominity\Laravel\Http\Controllers\HostedSignInController;
use Ominity\Laravel\Http\Controllers\TrackingController;

Route::middleware('web')
    ->post('/submit-form', [FormController::class, 'submit'])
    ->name('ominity.form.submit');

Route::middleware('web')
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->post(ltrim((string) config('ominity.tracking.route.path', '/ominity/tracking/events'), '/'), [TrackingController::class, 'event'])
    ->name('ominity.tracking.events');

if (config('ominity.auth.routes.enabled')) {
    Route::middleware((array) config('ominity.auth.routes.middleware', ['web']))
        ->prefix(trim((string) config('ominity.auth.routes.prefix', 'ominity/auth'), '/'))
        ->group(function () {
            Route::get('sign-in', [HostedSignInController::class, 'redirect'])->name('ominity.auth.sign-in');
            Route::get('callback', [HostedSignInController::class, 'callback'])->name('ominity.auth.callback');
        });
}
