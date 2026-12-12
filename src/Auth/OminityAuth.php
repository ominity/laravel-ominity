<?php

namespace Ominity\Laravel\Auth;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Ominity\Api\Channel\Auth\MfaRequiredException as ApiMfaRequiredException;
use Ominity\Api\Channel\Auth\Pkce;
use Ominity\Api\Channel\Auth\Tokens;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Api\Client\ApiException;
use Ominity\Api\Client\Page;
use Ominity\Api\Client\Resource;
use Ominity\Laravel\Exceptions\MfaRequiredException;
use Ominity\Laravel\Models\User;

/**
 * Signing users in on the Channel API with the channel's storefront client (`OMINITY_STOREFRONT_CLIENT_ID`).
 *
 * - In the page: password (with an MFA step), emailed code, passkey.
 * - Hosted: the channel's sign-in page or a social provider, with authorization code + PKCE.
 *
 * Tokens live in the session ({@see TokenStore}); the Channel client sends the access token on every call and this
 * class refreshes it when it is about to expire (refresh tokens rotate, so the new one is stored every time).
 *
 * Bound per request (scoped).
 */
class OminityAuth
{
    protected bool $refreshing = false;

    protected ?User $user = null;

    /**
     * @param  array<string, mixed>  $config  The `ominity` configuration.
     */
    public function __construct(
        protected Container $app,
        protected TokenStore $store,
        protected array $config,
    ) {}

    public function client(): ChannelClient
    {
        return $this->app->make(ChannelClient::class);
    }

    public function clientId(): string
    {
        $clientId = $this->config['storefront_client_id'] ?? null;

        if (! is_string($clientId) || trim($clientId) === '') {
            throw new \LogicException('Set OMINITY_STOREFRONT_CLIENT_ID (ominity.storefront_client_id) to sign users in.');
        }

        return trim($clientId);
    }

    public function tokens(): ?Tokens
    {
        return $this->store->tokens();
    }

    public function check(): bool
    {
        return $this->store->tokens() !== null;
    }

    /**
     * The current access token, refreshed first when it expires within `ominity.auth.refresh_leeway` seconds.
     * Null when no one is signed in, or the refresh failed (the tokens are forgotten then).
     */
    public function accessToken(): ?string
    {
        $tokens = $this->store->tokens();

        if ($tokens === null) {
            return null;
        }

        if ($this->refreshing || ! $tokens->isExpired((int) ($this->config['auth']['refresh_leeway'] ?? 60))) {
            return $tokens->accessToken;
        }

        return $this->refresh()?->accessToken;
    }

    /**
     * New tokens for the stored refresh token. Null (and the tokens forgotten) when there is none or the API refuses.
     */
    public function refresh(): ?Tokens
    {
        $tokens = $this->store->tokens();

        if ($tokens?->refreshToken === null) {
            $this->store->forgetTokens();

            return null;
        }

        $this->refreshing = true;

        try {
            $fresh = $this->anonymousClient()->auth->refresh($this->clientId(), $tokens->refreshToken);
        } catch (ApiException $exception) {
            if ($exception->status >= 400 && $exception->status < 500) {
                $this->store->forgetTokens();
                $this->user = null;
            }

            return null;
        } finally {
            $this->refreshing = false;
        }

        $this->store->putTokens($fresh);

        return $fresh;
    }

    /**
     * Signs in with an email address and password (`grant_type=password`) and keeps the tokens.
     *
     * @throws MfaRequiredException When the account needs a second factor; the challenge is kept in the session.
     * @throws ApiException When the API refuses (wrong password: `invalid_grant`, too many attempts: 429).
     */
    public function attemptPassword(string $email, string $password): Tokens
    {
        try {
            $tokens = $this->anonymousClient()->auth->signInWithPassword($this->clientId(), $email, $password);
        } catch (ApiMfaRequiredException $mfa) {
            if ($mfa->mfaToken === null) {
                throw $mfa;
            }

            $this->store->putMfaChallenge($mfa->mfaToken, $mfa->methodNames(), $email);

            throw new MfaRequiredException($mfa->methodNames(), previous: $mfa);
        }

        $this->store->forgetMfaChallenge();
        $this->store->putTokens($tokens);
        $this->user = null;

        return $tokens;
    }

    /**
     * Signs in with a password and logs the user in to the guard.
     *
     * @throws MfaRequiredException
     * @throws ApiException
     */
    public function signInWithPassword(string $email, string $password, bool $remember = false): User
    {
        return $this->signIn($this->attemptPassword($email, $password), $remember);
    }

    /**
     * @return array{token: string, methods: list<string>, email: string|null}|null
     */
    public function mfaChallenge(): ?array
    {
        return $this->store->mfaChallenge();
    }

    public function hasPendingMfa(): bool
    {
        return $this->store->mfaChallenge() !== null;
    }

    /**
     * Sends the code of the pending MFA challenge for its `email` or `sms` method.
     *
     * @throws ApiException
     */
    public function sendMfaCode(string $method): Resource
    {
        return $this->anonymousClient()->auth->sendMfaCode($this->clientId(), $this->pendingMfa()['token'], $method);
    }

    /**
     * Finishes the pending password sign-in with a code of one of its methods (`authenticator`, `email`, `sms`) or,
     * with `recovery_code`, a recovery code (`grant_type=mfa`), then logs the user in. Without `$method`, the
     * challenge's first method is used.
     *
     * @throws ApiException When the code is wrong or the challenge expired.
     */
    public function completeMfa(string $code, ?string $method = null, bool $remember = false): User
    {
        $challenge = $this->pendingMfa();
        $method ??= $challenge['methods'][0] ?? 'authenticator';

        $tokens = $this->anonymousClient()->auth->exchangeMfaCode($this->clientId(), $challenge['token'], $method, $code);

        $this->store->forgetMfaChallenge();

        return $this->signIn($tokens, $remember);
    }

    /**
     * Emails a one-time sign-in code (and, with `$redirectUrl`, a link on one of the channel's domains).
     *
     * @throws ApiException
     */
    public function sendEmailCode(string $email, ?string $redirectUrl = null): Resource
    {
        return $this->anonymousClient()->auth->sendEmailCode($email, $redirectUrl);
    }

    /**
     * @throws ApiException
     */
    public function signInWithEmailCode(string $email, string $code, bool $remember = false): User
    {
        return $this->signIn($this->anonymousClient()->auth->exchangeEmailCode($this->clientId(), $email, $code), $remember);
    }

    /**
     * Creates an account (`auth/sign-up`): `email`, `password` (when the channel signs in with passwords), `firstName`,
     * `lastName`, `language`, `phone` (international format), `marketingTopics`, `consentText` and `redirectUrl` (the
     * link in the code email, on one of the channel's domains). Never signs in, and answers the same for an address
     * that already has an account.
     *
     * @param  array<string, mixed>  $data
     * @return bool Whether the address got a code to confirm: confirm it with {@see confirmEmailVerification()}, or
     *              confirm it and sign in at once with {@see signInWithEmailCode()}.
     *
     * @throws ApiException 403 `sign_up.disabled` when the channel takes no new accounts; 422 for invalid fields.
     */
    public function signUp(array $data): bool
    {
        return $this->anonymousClient()->auth->signUp($data)->get('emailVerification') === true;
    }

    /**
     * Emails the verification code again to an account that has not confirmed its address yet.
     *
     * @throws ApiException
     */
    public function resendEmailVerification(string $email, ?string $redirectUrl = null): void
    {
        $this->anonymousClient()->auth->resendEmailVerification($email, $redirectUrl);
    }

    /**
     * Confirms an address with the code from the email, without signing in.
     *
     * @throws ApiException 422 `email_verification.invalid_code` for a wrong code.
     */
    public function confirmEmailVerification(string $email, string $code): void
    {
        $this->anonymousClient()->auth->confirmEmailVerification($email, $code);
    }

    /**
     * Emails a password reset link: `$redirectUrl` (on one of the channel's domains) with `token` and `uid` added,
     * for {@see resetPassword()}. Answers the same for an unknown address.
     *
     * @throws ApiException 403 `password.unavailable` when the channel doesn't sign in with passwords.
     */
    public function requestPasswordReset(string $email, string $redirectUrl): void
    {
        $this->anonymousClient()->auth->requestPasswordReset($email, $redirectUrl);
    }

    /**
     * Sets a new password with the reset link's `token` and its `uid` (or the address as `$email`). The account is
     * signed out everywhere and its address is confirmed; it does not sign in.
     *
     * @throws ApiException For an invalid or expired token, or a password the API refuses (422).
     * @throws \InvalidArgumentException Without `$uid` and `$email`.
     */
    public function resetPassword(string $token, string $password, ?string $uid = null, ?string $email = null): void
    {
        $this->anonymousClient()->auth->confirmPasswordReset($token, $password, $uid, $email);
    }

    /**
     * A WebAuthn challenge for the page's origin; pass `publicKey` to `navigator.credentials.get()` in the browser.
     *
     * @throws ApiException
     */
    public function passkeyChallenge(?string $origin = null, ?string $email = null): Resource
    {
        $origin ??= $this->currentOrigin();

        return $this->anonymousClient()->auth->passkeyChallenge($origin, $email);
    }

    /**
     * @param  string|array<mixed>  $credential  `PublicKeyCredential.toJSON()` from the browser.
     *
     * @throws ApiException
     */
    public function signInWithPasskey(string $challengeId, string|array $credential, bool $remember = false): User
    {
        return $this->signIn($this->anonymousClient()->auth->exchangePasskey($this->clientId(), $challengeId, $credential), $remember);
    }

    /**
     * The URL of the channel's hosted sign-in page. The PKCE verifier and state are kept in the session for
     * {@see handleCallback()}.
     *
     * @param  array<string, string>  $parameters  Extra query parameters, e.g. `login_hint`.
     */
    public function hostedSignInUrl(?string $redirectUri = null, array $parameters = []): string
    {
        $redirectUri ??= $this->redirectUri();
        $pkce = Pkce::create();
        $state = Pkce::state();

        $this->store->putAuthorization($pkce->verifier, $state, $redirectUri);

        $scope = $this->config['auth']['hosted']['scope'] ?? null;

        return $this->client()->auth->authorizationUrl(
            $this->hostedChannel(),
            $this->clientId(),
            $redirectUri,
            $pkce,
            $state,
            is_string($scope) && $scope !== '' ? $scope : null,
            $parameters,
        );
    }

    /**
     * @param  array<string, string>  $parameters
     */
    public function redirectToHostedSignIn(?string $redirectUri = null, array $parameters = []): RedirectResponse
    {
        return new RedirectResponse($this->hostedSignInUrl($redirectUri, $parameters));
    }

    /**
     * The channel's social sign-in providers (`social_providers`).
     *
     * @throws ApiException
     */
    public function socialProviders(): Page
    {
        return $this->anonymousClient()->auth->socialProviders();
    }

    /**
     * The sign-in URL of a social provider (the `url` of `auth/social-providers/{provider}/authorize`). The provider
     * returns to Ominity, which redirects to the redirect URI with an authorization code for {@see handleCallback()}.
     *
     * @throws ApiException
     */
    public function socialProviderUrl(string $provider, ?string $redirectUri = null): string
    {
        $redirectUri ??= $this->redirectUri();
        $pkce = Pkce::create();
        $state = Pkce::state();

        $this->store->putAuthorization($pkce->verifier, $state, $redirectUri);

        $url = $this->anonymousClient()->auth->authorizeSocialProvider($provider, $this->clientId(), $redirectUri, $pkce, $state)->get('url');

        if (! is_string($url) || $url === '') {
            throw new \UnexpectedValueException("The API answered no sign-in URL for the social provider '{$provider}'.");
        }

        return $url;
    }

    /**
     * @throws ApiException
     */
    public function redirectToSocialProvider(string $provider, ?string $redirectUri = null): RedirectResponse
    {
        return new RedirectResponse($this->socialProviderUrl($provider, $redirectUri));
    }

    /**
     * Finishes the hosted or social sign-in on the redirect URI: compares the state, exchanges the code with the PKCE
     * verifier and logs the user in.
     *
     * @throws \InvalidArgumentException When the state doesn't match or nothing was pending (the user is not signed in).
     * @throws ApiException When the provider or the API refused.
     */
    public function handleCallback(Request $request, bool $remember = false): User
    {
        $pending = $this->store->pullAuthorization();
        $state = $request->query('state');
        $code = $request->query('code');

        if ($pending === null || ! is_string($state) || ! hash_equals($pending['state'], $state)) {
            throw new \InvalidArgumentException('The sign-in state does not match; start signing in again.');
        }

        if (! is_string($code) || $code === '') {
            $error = $request->query('error');

            throw new \InvalidArgumentException(is_string($error) && $error !== '' ? "Sign-in was not completed: {$error}." : 'The sign-in answer has no code.');
        }

        $tokens = $this->anonymousClient()->auth->exchangeAuthorizationCode($this->clientId(), $code, $pending['redirect_uri'], $pending['verifier']);

        return $this->signIn($tokens, $remember);
    }

    /**
     * Keeps the tokens, reads the account and logs the user in to the guard.
     *
     * @throws ApiException
     */
    public function signIn(Tokens $tokens, bool $remember = false): User
    {
        $this->store->putTokens($tokens);
        $this->user = null;

        $user = $this->user();

        if ($user === null) {
            throw new \RuntimeException('The account of the new tokens could not be read.');
        }

        $this->guard()->login($user, $remember);

        return $user;
    }

    /**
     * The signed-in user (`GET account`), read once per request. Null when there are no tokens or they no longer work.
     */
    public function user(): ?User
    {
        if ($this->user !== null) {
            return $this->user;
        }

        if ($this->accessToken() === null) {
            return null;
        }

        try {
            $account = $this->client()->account->get();
        } catch (ApiException $exception) {
            if ($exception->status === 401) {
                $this->store->forgetTokens();
            }

            return null;
        }

        return $this->user = new User($account, $this->store->tokens());
    }

    /**
     * Logs the user out of the guard; the Logout listener revokes the tokens.
     */
    public function signOut(): void
    {
        $this->guard()->logout();
        $this->forget();
    }

    /**
     * Revokes the access token and its refresh token on the API (best effort) and forgets everything kept in the
     * session.
     */
    public function forget(): void
    {
        $tokens = $this->store->tokens();

        if ($tokens !== null) {
            try {
                $this->anonymousClient()->setAccessToken($tokens->accessToken)->auth->signOut();
            } catch (ApiException) {
                // The token may already be expired or revoked; it is forgotten either way.
            }
        }

        $this->store->flush();
        $this->user = null;
    }

    public function guard(): StatefulGuard
    {
        $guard = $this->app->make(AuthFactory::class)->guard($this->config['auth']['guard'] ?? null);

        if (! $guard instanceof StatefulGuard) {
            throw new \LogicException('Ominity sign-in needs a stateful (session) guard.');
        }

        return $guard;
    }

    public function redirectUri(): string
    {
        $configured = $this->config['auth']['hosted']['redirect_uri'] ?? null;

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        if (Route::has('ominity.auth.callback')) {
            return route('ominity.auth.callback');
        }

        throw new \LogicException('Set OMINITY_REDIRECT_URI (ominity.auth.hosted.redirect_uri) or enable the package\'s auth routes.');
    }

    /**
     * The numeric id of the channel the hosted sign-in page belongs to (`/sign-in/{channel}/authorize`): configured,
     * or the key's channel (`GET channel`).
     */
    protected function hostedChannel(): int
    {
        $channel = $this->config['auth']['hosted']['channel'] ?? null;

        if ($channel !== null && $channel !== '') {
            if (! is_numeric($channel) || (int) $channel < 1) {
                throw new \LogicException('OMINITY_CHANNEL (ominity.auth.hosted.channel) is the channel\'s numeric id.');
            }

            return (int) $channel;
        }

        $id = $this->anonymousClient()->channel->get()->id;

        if (! is_numeric($id)) {
            throw new \LogicException('Set OMINITY_CHANNEL (ominity.auth.hosted.channel): the channel could not be read from the key.');
        }

        return (int) $id;
    }

    /**
     * @return array{token: string, methods: list<string>, email: string|null}
     */
    protected function pendingMfa(): array
    {
        $challenge = $this->store->mfaChallenge();

        if ($challenge === null) {
            throw new \LogicException('There is no MFA challenge to complete; sign in with a password first.');
        }

        return $challenge;
    }

    /**
     * The request's client without the user's token: for the token endpoint itself and sign-in calls.
     */
    protected function anonymousClient(): ChannelClient
    {
        return (clone $this->client())->setAccessToken(null)->setCustomer(null);
    }

    protected function currentOrigin(): string
    {
        $request = $this->app->make('request');

        return $request->getSchemeAndHttpHost();
    }
}
