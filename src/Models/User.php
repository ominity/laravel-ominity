<?php

namespace Ominity\Laravel\Models;

use ArrayAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Facades\Session;
use JsonSerializable;
use Ominity\Api\Channel\Auth\Tokens;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Api\Client\ApiException;
use Ominity\Api\Client\Page;
use Ominity\Api\Client\Resource;

/**
 * The signed-in user, as `GET account` answers on the Channel API. Fields read as properties or array keys
 * (`$user->firstName`, `$user['email']`, `$user->isMfaEnabled`).
 *
 * @property-read int|string $id
 * @property-read string|null $firstName
 * @property-read string|null $lastName
 * @property-read string|null $email
 * @property-read string|null $phone
 * @property-read bool|null $isMfaEnabled
 *
 * @implements ArrayAccess<string, mixed>
 * @implements Arrayable<string, mixed>
 */
class User implements Arrayable, ArrayAccess, Authenticatable, JsonSerializable
{
    /**
     * The session key of the customer the user acts for (sent as `Ominity-Customer`).
     */
    public const CUSTOMER_SESSION_KEY = 'ominity_customer_account';

    protected ?Resource $currentCustomer = null;

    public function __construct(
        protected Resource $account,
        protected ?Tokens $tokens = null,
    ) {}

    public function __get(string $name): mixed
    {
        return $this->account->get($name);
    }

    public function __isset(string $name): bool
    {
        return isset($this->account->{$name});
    }

    /**
     * The account as the API answered it.
     */
    public function resource(): Resource
    {
        return $this->account;
    }

    /**
     * The tokens this user was signed in with in this request (null when read from the session).
     */
    public function tokens(): ?Tokens
    {
        return $this->tokens;
    }

    /**
     * The customers the user owns or belongs to (`GET account/customers`).
     *
     * @throws ApiException
     */
    public function customers(): Page
    {
        return $this->client()->account->customers();
    }

    /**
     * Act for one of the user's customers from now on (`Ominity-Customer` on every call).
     */
    public function setCurrentCustomer(int|string|null $customerId): void
    {
        if ($customerId === null) {
            Session::forget(self::CUSTOMER_SESSION_KEY);
        } else {
            Session::put(self::CUSTOMER_SESSION_KEY, $customerId);
        }

        $this->currentCustomer = null;
        $this->client()->setCustomer($customerId);
    }

    public function currentCustomerId(): int|string|null
    {
        $customerId = Session::get(self::CUSTOMER_SESSION_KEY);

        return is_int($customerId) || is_string($customerId) ? $customerId : null;
    }

    /**
     * The customer the user acts for (`GET commerce/customers/{customer}`), or null when none is set or it is no
     * longer reachable.
     */
    public function getCurrentCustomer(): ?Resource
    {
        if ($this->currentCustomer !== null) {
            return $this->currentCustomer;
        }

        $customerId = $this->currentCustomerId();

        if ($customerId === null) {
            return null;
        }

        try {
            return $this->currentCustomer = $this->client()->commerce->customers->get($customerId);
        } catch (ApiException) {
            return null;
        }
    }

    /**
     * Always true: on the Channel API a user only gets tokens after the second factor, so a signed-in user has
     * passed MFA. Kept for 1.x callers.
     */
    public function isMfaValidated(): bool
    {
        return true;
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->account->id();
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    /**
     * Passwords are checked by the API, never here.
     */
    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void
    {
        // The session keeps the tokens; "remember me" lasts as long as the refresh token.
    }

    public function getRememberTokenName(): string
    {
        return '';
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->account[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->account[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('The user is read-only; update it with Ominity::api()->account->update().');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('The user is read-only.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->account->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    protected function client(): ChannelClient
    {
        return app(ChannelClient::class);
    }
}
