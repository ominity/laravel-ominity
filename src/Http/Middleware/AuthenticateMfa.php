<?php

namespace Ominity\Laravel\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Ominity\Api\Client\ApiException;
use Ominity\Laravel\Auth\OminityAuth;
use Ominity\Laravel\Exceptions\MfaAuthenticationException;
use Ominity\Laravel\Exceptions\MfaAuthorizationException;
use Ominity\Laravel\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards routes for users signed in with a password that may need a second factor.
 *
 * - Signed in: passes. With `ominity.mfa:strict`, the account must have MFA enabled (else
 *   {@see MfaAuthorizationException}).
 * - A password sign-in waiting for its second factor, and the request carries the code (`mfa_code`, optionally
 *   `mfa_method`): finishes the sign-in with the `mfa` grant and passes; a wrong code is a validation error on
 *   `mfa_code`. Put the middleware on the route your MFA form posts to.
 * - Waiting for the second factor without a code: {@see MfaAuthenticationException}, which redirects to the MFA page
 *   (`ominity.auth.mfa.route`).
 * - Otherwise: {@see AuthenticationException}.
 */
class AuthenticateMfa
{
    /**
     * @param  array<string, mixed>  $config  `ominity.auth`
     */
    public function __construct(
        protected OminityAuth $auth,
        protected array $config = [],
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws AuthenticationException
     * @throws MfaAuthenticationException
     * @throws MfaAuthorizationException
     * @throws ValidationException
     */
    public function handle(Request $request, Closure $next, ?string $attribute = null): mixed
    {
        $guard = $this->auth->guard();

        if (! $guard->check() && $this->auth->hasPendingMfa()) {
            $codeInput = $this->config['mfa']['code_input'] ?? 'mfa_code';
            $code = $request->input($codeInput);

            if (! is_string($code) || trim($code) === '') {
                $this->unauthenticated($request);
            }

            $method = $request->input($this->config['mfa']['method_input'] ?? 'mfa_method');

            try {
                $this->auth->completeMfa(trim($code), is_string($method) && $method !== '' ? $method : null);
            } catch (ApiException $exception) {
                if ($exception->status >= 500) {
                    throw $exception;
                }

                throw ValidationException::withMessages([
                    $codeInput => __('ominity::auth.mfa_invalid'),
                ]);
            }
        }

        $user = $guard->user();

        if ($user === null) {
            throw new AuthenticationException;
        }

        if ($attribute === 'strict' && ! ($user instanceof User && $user->isMfaEnabled)) {
            $this->unauthorized($request);
        }

        return $next($request);
    }

    /**
     * @throws MfaAuthenticationException
     */
    protected function unauthenticated(Request $request): never
    {
        throw new MfaAuthenticationException(
            'Unauthenticated. Multi-factor authentication not validated.', $this->redirectTo($request)
        );
    }

    /**
     * @throws MfaAuthorizationException
     */
    protected function unauthorized(Request $request): never
    {
        throw new MfaAuthorizationException(
            'Unauthorized. Multi-factor authentication not enabled.', $this->redirectTo($request)
        );
    }

    /**
     * The MFA page the user is sent to (`ominity.auth.mfa.route`), when the request wants HTML.
     */
    protected function redirectTo(Request $request): ?string
    {
        $route = $this->config['mfa']['route'] ?? 'mfa.validate';

        if ($request->expectsJson() || ! is_string($route) || ! Route::has($route)) {
            return null;
        }

        return route($route);
    }
}
