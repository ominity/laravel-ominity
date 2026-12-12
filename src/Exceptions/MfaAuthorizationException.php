<?php

namespace Ominity\Laravel\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MfaAuthorizationException extends Exception
{
    /**
     * The path the user should be redirected to.
     *
     * @var string|null
     */
    protected $redirectTo;

    /**
     * Create a new MFA authorization exception.
     *
     * @param  string  $message
     * @param  string|null  $redirectTo
     * @return void
     */
    public function __construct($message = 'Unauthorized. Multi-factor authentication not enabled.', $redirectTo = null)
    {
        parent::__construct($message);

        $this->redirectTo = $redirectTo;
    }

    /**
     * Get the path the user should be redirected to.
     *
     * @return string|null
     */
    public function redirectTo()
    {
        return $this->redirectTo;
    }

    /**
     * A redirect to the MFA page, or a 403 JSON answer. Without a page to send the user to, the application's
     * exception handler decides.
     */
    public function render(Request $request): JsonResponse|RedirectResponse|null
    {
        if ($request->expectsJson()) {
            return new JsonResponse(['message' => $this->getMessage()], 403);
        }

        return $this->redirectTo === null ? null : new RedirectResponse($this->redirectTo);
    }
}
