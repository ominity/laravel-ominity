<?php

namespace Ominity\Laravel\Listeners;

use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Session;
use Ominity\Laravel\Auth\OminityAuth;
use Ominity\Laravel\Models\User;

/**
 * On logout: revokes the user's tokens on the API (best effort) and forgets them, a pending MFA challenge and the
 * customer the user acted for.
 */
class ClearUserSession
{
    public function __construct(protected OminityAuth $auth) {}

    public function handle(Logout $event): void
    {
        if ($event->user !== null && ! $event->user instanceof User) {
            return;
        }

        $this->auth->forget();

        Session::forget(User::CUSTOMER_SESSION_KEY);
    }
}
