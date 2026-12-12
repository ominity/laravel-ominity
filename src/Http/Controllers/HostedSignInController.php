<?php

namespace Ominity\Laravel\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Ominity\Api\Client\ApiException;
use Ominity\Laravel\Auth\OminityAuth;

/**
 * The hosted sign-in page and social providers (authorization code + PKCE), on the routes enabled with
 * `ominity.auth.routes.enabled`:
 *
 * - `GET {prefix}/sign-in` sends the visitor to the channel's sign-in page; `?provider=google` to a social provider.
 * - `GET {prefix}/callback` finishes the sign-in and redirects to the intended page (or `ominity.auth.routes.home`).
 *
 * Register the callback URL as a redirect URI of the storefront client.
 */
class HostedSignInController extends Controller
{
    public function __construct(protected OminityAuth $auth) {}

    public function redirect(Request $request): RedirectResponse
    {
        $provider = $request->query('provider');

        if (is_string($provider) && $provider !== '') {
            return $this->auth->redirectToSocialProvider($provider);
        }

        $parameters = array_filter([
            'login_hint' => $request->query('login_hint'),
            'prompt' => $request->query('prompt'),
        ], fn (mixed $value): bool => is_string($value) && $value !== '');

        return $this->auth->redirectToHostedSignIn(null, $parameters);
    }

    public function callback(Request $request): RedirectResponse
    {
        $home = (string) config('ominity.auth.routes.home', '/');

        try {
            $this->auth->handleCallback($request);
        } catch (\InvalidArgumentException|ApiException $exception) {
            Log::warning('Ominity sign-in failed: '.$exception->getMessage());

            return redirect()->to($home)->with('error', __('ominity::auth.sign_in_failed'));
        }

        $request->session()->regenerate();

        return redirect()->intended($home);
    }
}
