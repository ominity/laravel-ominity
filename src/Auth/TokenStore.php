<?php

namespace Ominity\Laravel\Auth;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Session\Session;
use Ominity\Api\Channel\Auth\Tokens;

/**
 * Keeps the signed-in user's tokens, a pending MFA challenge and a pending hosted sign-in (PKCE verifier and state)
 * in the session, under one key (`ominity.auth.session_key`).
 *
 * Bound per request (scoped). Without a session (console, queue) nothing is kept.
 */
class TokenStore
{
    public function __construct(
        protected Container $app,
        protected string $key = 'ominity_auth',
    ) {}

    public function tokens(): ?Tokens
    {
        $data = $this->get('tokens');

        if (! is_array($data)) {
            return null;
        }

        try {
            return Tokens::fromArray($data);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    public function putTokens(Tokens $tokens): void
    {
        $this->put('tokens', $tokens->toArray());
    }

    public function forgetTokens(): void
    {
        $this->forget('tokens');
    }

    /**
     * @param  list<string>  $methods
     */
    public function putMfaChallenge(string $mfaToken, array $methods, ?string $email = null): void
    {
        $this->put('mfa', ['token' => $mfaToken, 'methods' => $methods, 'email' => $email]);
    }

    /**
     * @return array{token: string, methods: list<string>, email: string|null}|null
     */
    public function mfaChallenge(): ?array
    {
        $challenge = $this->get('mfa');

        if (! is_array($challenge) || ! is_string($challenge['token'] ?? null) || $challenge['token'] === '') {
            return null;
        }

        return [
            'token' => $challenge['token'],
            'methods' => array_values(array_filter((array) ($challenge['methods'] ?? []), 'is_string')),
            'email' => is_string($challenge['email'] ?? null) ? $challenge['email'] : null,
        ];
    }

    public function forgetMfaChallenge(): void
    {
        $this->forget('mfa');
    }

    public function putAuthorization(string $verifier, string $state, string $redirectUri): void
    {
        $this->put('authorization', ['verifier' => $verifier, 'state' => $state, 'redirect_uri' => $redirectUri]);
    }

    /**
     * The pending hosted sign-in; reading it removes it (a state is used once).
     *
     * @return array{verifier: string, state: string, redirect_uri: string}|null
     */
    public function pullAuthorization(): ?array
    {
        $authorization = $this->get('authorization');
        $this->forget('authorization');

        if (! is_array($authorization)) {
            return null;
        }

        foreach (['verifier', 'state', 'redirect_uri'] as $field) {
            if (! is_string($authorization[$field] ?? null) || $authorization[$field] === '') {
                return null;
            }
        }

        return $authorization;
    }

    public function flush(): void
    {
        $this->session()?->forget($this->key);
    }

    protected function get(string $field): mixed
    {
        return $this->session()?->get($this->key.'.'.$field);
    }

    protected function put(string $field, mixed $value): void
    {
        $this->session()?->put($this->key.'.'.$field, $value);
    }

    protected function forget(string $field): void
    {
        $this->session()?->forget($this->key.'.'.$field);
    }

    protected function session(): ?Session
    {
        if ($this->app->bound('request')) {
            $request = $this->app->make('request');

            if ($request->hasSession()) {
                return $request->session();
            }
        }

        return $this->app->bound('session.store') && ! $this->app->runningInConsole()
            ? $this->app->make('session.store')
            : null;
    }
}
