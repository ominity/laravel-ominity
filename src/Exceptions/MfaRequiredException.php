<?php

namespace Ominity\Laravel\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;

/**
 * A password sign-in that needs a second factor. The MFA challenge is kept in the session; finish it with
 * `Ominity::auth()->completeMfa($code, $method)` or by posting the code through the `AuthenticateMfa` middleware.
 *
 * Thrown from `Auth::attempt()`. When the application doesn't catch it, it renders as a redirect to the MFA page
 * (`ominity.auth.mfa.route`), or a 401 JSON answer with `mfaRequired` and the methods.
 */
class MfaRequiredException extends RuntimeException
{
    /**
     * @param  list<string>  $methods  The account's MFA methods, e.g. `['authenticator', 'sms', 'recovery_code']`.
     */
    public function __construct(
        public readonly array $methods = [],
        string $message = 'Multi-factor authentication required.',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return new JsonResponse([
                'message' => $this->getMessage(),
                'mfaRequired' => true,
                'methods' => $this->methods,
            ], 401);
        }

        $route = config('ominity.auth.mfa.route');

        return is_string($route) && Route::has($route)
            ? redirect()->route($route)
            : redirect()->back();
    }
}
