<?php

namespace Ominity\Laravel;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Ominity\Api\Client\ApiException;
use Ominity\Laravel\Auth\OminityAuth;
use Ominity\Laravel\Exceptions\MfaRequiredException;
use Ominity\Laravel\Models\User;

/**
 * The `ominity` user provider: users are accounts on the Channel API, signed in with the channel's storefront client.
 *
 * - `Auth::attempt(['email' => …, 'password' => …])` signs in with the password grant on `auth/token`. An account with
 *   MFA throws {@see MfaRequiredException}; the challenge is kept in the session and finished by
 *   `Ominity::auth()->completeMfa()` or the `AuthenticateMfa` middleware.
 * - The session guard keeps the user's id; each request reads `GET account` with the tokens in the session (refreshed
 *   when they expire) and checks it is the same user.
 */
class OminityUserProvider implements UserProvider
{
    public function __construct(protected OminityAuth $auth) {}

    public function retrieveById($identifier): ?User
    {
        $user = $this->auth->user();

        if ($user === null || (string) $user->getAuthIdentifier() !== (string) $identifier) {
            return null;
        }

        return $user;
    }

    /**
     * "Remember me" cookies are not used: the session keeps the tokens.
     */
    public function retrieveByToken($identifier, $token): ?User
    {
        return null;
    }

    public function updateRememberToken(Authenticatable $user, $token): void
    {
        //
    }

    /**
     * @param  array<string, mixed>  $credentials
     *
     * @throws MfaRequiredException
     */
    public function retrieveByCredentials(array $credentials): ?User
    {
        $email = $credentials['email'] ?? null;
        $password = $credentials['password'] ?? null;

        if (! is_string($email) || $email === '' || ! is_string($password) || $password === '') {
            return null;
        }

        try {
            $this->auth->attemptPassword($email, $password);
        } catch (ApiException $exception) {
            if ($exception->status >= 400 && $exception->status < 500 && $exception->status !== 429) {
                return null;
            }

            throw $exception;
        }

        return $this->auth->user();
    }

    /**
     * The password was checked by the API in {@see retrieveByCredentials()}: only a user it returned passes.
     *
     * @param  array<string, mixed>  $credentials
     */
    public function validateCredentials(Authenticatable $user, array $credentials): bool
    {
        return $user instanceof User && $this->auth->user() === $user;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function rehashPasswordIfRequired(Authenticatable $user, array $credentials, bool $force = false): void
    {
        // Passwords are kept by Ominity.
    }
}
