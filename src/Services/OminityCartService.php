<?php

namespace Ominity\Laravel\Services;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Api\Client\ApiException;
use Ominity\Api\Client\Page;
use Ominity\Api\Client\RequestOptions;
use Ominity\Api\Client\Resource;
use Ominity\Api\Types\CartStatus;
use Ominity\Laravel\Exceptions\InvalidPromotionCodeException;

/**
 * The visitor's cart on the Channel API (`commerce/carts`).
 *
 * A cart is reached with its id and its token (`Ominity-Cart-Token`, answered once when the cart is made). Both are
 * kept in the session and in a cookie (`ominity.cart.cookie_name`, encrypted by Laravel), and the token is set on the
 * Channel client for the request. A cart made while signed in belongs to the user and customer of the request; the
 * API never takes them from the body.
 *
 * Checkout uses an `Idempotency-Key` kept with the cart, so a double submit or a retry gets the same order. After
 * checkout the order id and the cart token are kept (the order is reached with that token) for {@see order()} and
 * {@see pay()}, and the cart is forgotten.
 */
class OminityCartService
{
    public const SESSION_KEY = 'ominity_cart';

    public const ORDER_SESSION_KEY = 'ominity_order';

    protected ?Resource $cart = null;

    /**
     * @param  array<string, mixed>  $config  `ominity.cart`
     */
    public function __construct(
        protected ChannelClient $ominity,
        protected array $config,
        protected OminityTrackingService $tracking,
        protected Container $app,
    ) {}

    /**
     * The visitor's cart, or null when there is none (or it was checked out, abandoned or is gone).
     *
     * @param  string|null  $country  Not used to find the cart; kept for 1.x callers (see {@see getOrCreate()}).
     * @param  string|null  $currency  The currency to price the cart in (the cart follows the request's currency).
     * @param  array<string, mixed>  $query  E.g. `include`.
     */
    public function get(?string $country = null, ?string $currency = null, array $query = []): ?Resource
    {
        if ($currency !== null) {
            $this->ominity->setCurrency($currency);
        }

        if ($this->cart !== null && ($currency === null || $this->cart->currency === strtoupper($currency))) {
            return $this->cart;
        }

        $stored = $this->stored();

        if ($stored === null) {
            return null;
        }

        $this->ominity->setCartToken($stored['token']);

        try {
            $cart = $this->ominity->commerce->carts->get($stored['id'], $query);
        } catch (ApiException $exception) {
            if ($exception->status === 404 || $exception->status === 403) {
                $this->unset();

                return null;
            }

            throw $exception;
        }

        if (($cart->status ?? CartStatus::PENDING) !== CartStatus::PENDING) {
            $this->unset();

            return null;
        }

        return $this->cart = $cart;
    }

    /**
     * The visitor's cart, made when there is none.
     *
     * @param  array<string, mixed>  $data  More fields for a new cart: `email`, `items`, `promotionCodes`.
     */
    public function getOrCreate(string $country, ?string $currency = null, array $data = []): Resource
    {
        return $this->get($country, $currency) ?? $this->create($country, $currency, $data);
    }

    /**
     * Makes a cart of the key's channel and keeps its id and token.
     *
     * @param  array<string, mixed>  $data  `email`, `items` (`productId`, `productOfferId`, `quantity`), `promotionCodes`.
     */
    public function create(string $country, ?string $currency = null, array $data = []): Resource
    {
        if ($currency !== null) {
            $this->ominity->setCurrency($currency);
        }

        $visitorId = $this->tracking->getVisitorId();
        $this->tracking->queueVisitorCookie($visitorId);
        $this->ominity->setVisitorId($visitorId);

        $cart = $this->ominity->commerce->carts->create(['country' => strtoupper($country)] + $data);

        $token = $this->ominity->getCartToken();
        if (is_string($token) && $token !== '' && $cart->id() !== null) {
            $this->store((string) $cart->id(), $token);
        }

        return $this->cart = $cart;
    }

    /**
     * Adds a product (or one of its offers) to the cart.
     */
    public function addItem(int|string $productId, int|string|null $productOfferId = null, int $quantity = 1): ?Resource
    {
        return $this->write(fn (string $cartId) => $this->ominity->commerce->carts->addItem($cartId, array_filter([
            'productId' => $productId,
            'productOfferId' => $productOfferId,
            'quantity' => $quantity,
        ], fn (mixed $value): bool => $value !== null)));
    }

    public function updateItem(int|string $itemId, int $quantity): ?Resource
    {
        return $this->write(fn (string $cartId) => $this->ominity->commerce->carts->updateItem($cartId, $itemId, ['quantity' => $quantity]));
    }

    public function removeItem(int|string $itemId): ?Resource
    {
        return $this->write(fn (string $cartId) => $this->ominity->commerce->carts->removeItem($cartId, $itemId));
    }

    /**
     * Applies a promotion code.
     *
     * @throws InvalidPromotionCodeException When the API does not accept the code.
     */
    public function applyPromotionCode(string $promotionCode): ?Resource
    {
        if ($this->current() === null) {
            return null;
        }

        try {
            $cart = $this->update(['promotionCodes' => array_values(array_unique([...$this->promotionCodes(), $promotionCode]))]);
        } catch (ApiException $exception) {
            if ($exception->status === 422) {
                throw new InvalidPromotionCodeException(previous: $exception);
            }

            throw $exception;
        }

        if (! in_array($promotionCode, $this->promotionCodes(), true)) {
            throw new InvalidPromotionCodeException;
        }

        return $cart;
    }

    /**
     * Removes one promotion code, or all of them.
     */
    public function removePromotionCode(?string $promotionCode = null): ?Resource
    {
        if ($this->current() === null) {
            return null;
        }

        $codes = $promotionCode === null
            ? []
            : array_values(array_filter($this->promotionCodes(), fn (string $code): bool => $code !== $promotionCode));

        return $this->update(['promotionCodes' => $codes]);
    }

    /**
     * Updates the cart: contact and address details, `shippingMethodId`, promotion codes.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(array $data = []): ?Resource
    {
        if ($data === []) {
            return $this->refresh();
        }

        return $this->write(fn (string $cartId) => $this->ominity->commerce->carts->update($cartId, $data));
    }

    /**
     * Reads the cart again.
     */
    public function refresh(): ?Resource
    {
        $this->cart = null;

        return $this->get();
    }

    /**
     * The shipping methods the cart can use.
     */
    public function shippingMethods(): ?Page
    {
        $cart = $this->current();

        return $cart === null ? null : $this->ominity->commerce->carts->shippingMethods((string) $cart->id());
    }

    /**
     * The channel's payment methods that apply (`commerce/payment-methods`).
     *
     * @param  array<string, mixed>  $query
     */
    public function paymentMethods(array $query = []): Page
    {
        return $this->ominity->commerce->paymentMethods->list($query);
    }

    /**
     * The issuers (banks, gift cards) of a payment method.
     */
    public function issuers(int|string $paymentMethodId): Page
    {
        return $this->ominity->commerce->paymentMethods->issuers($paymentMethodId);
    }

    /**
     * Places the order, priced on the server. The `Idempotency-Key` is kept with the cart until the checkout
     * succeeds (or is refused), so submitting twice or retrying after a lost connection gives the same order. The cart is forgotten afterwards; the order
     * stays reachable with {@see order()}.
     *
     * @param  array<string, mixed>  $data  `email`, `notes`.
     */
    public function checkout(array $data = []): ?Resource
    {
        $cart = $this->current();
        $stored = $this->stored();

        if ($cart === null || $stored === null) {
            return null;
        }

        $idempotencyKey = $stored['checkout_key'] ?? null;
        if (! is_string($idempotencyKey) || $idempotencyKey === '') {
            $idempotencyKey = (string) Str::uuid();
            $this->store($stored['id'], $stored['token'], $idempotencyKey);
        }

        try {
            $order = $this->ominity->commerce->carts->checkout($stored['id'], $data, RequestOptions::idempotent($idempotencyKey));
        } catch (ApiException $exception) {
            // A refused checkout (e.g. a missing address) is not retried with the same key: the API would answer the
            // same refusal. Connection errors, 409 (still running) and 5xx keep the key, so a retry can't double the order.
            if ($exception->status >= 400 && $exception->status < 500 && $exception->status !== 409) {
                $this->store($stored['id'], $stored['token']);
            }

            throw $exception;
        }

        $this->session()?->put(self::ORDER_SESSION_KEY, ['id' => $order->id(), 'token' => $stored['token']]);
        $this->unset();

        return $order;
    }

    /**
     * The order of the last checkout (or another order reachable with the kept cart token or by the signed-in user).
     *
     * @param  array<string, mixed>  $query
     */
    public function order(int|string|null $orderId = null, array $query = []): ?Resource
    {
        $orderId ??= $this->lastOrder()['id'] ?? null;

        if ($orderId === null) {
            return null;
        }

        $this->useLastOrderToken();

        return $this->ominity->commerce->orders->get($orderId, $query);
    }

    /**
     * Starts a payment of the order's unpaid amount; send the visitor to `$payment->link('checkout')`.
     *
     * @param  string  $redirectUrl  Where the visitor returns to, on one of the channel's domains.
     * @param  array<string, mixed>  $data  E.g. `issuerId`.
     */
    public function pay(int $paymentMethodId, string $redirectUrl, array $data = [], int|string|null $orderId = null): ?Resource
    {
        $orderId ??= $this->lastOrder()['id'] ?? null;

        if ($orderId === null) {
            return null;
        }

        $this->useLastOrderToken();

        return $this->ominity->commerce->orders->createPayment($orderId, $paymentMethodId, $redirectUrl, $data);
    }

    /**
     * Forgets the cart (id, token and cookie).
     */
    public function unset(): void
    {
        $this->cart = null;
        $this->session()?->forget(self::SESSION_KEY);
        Cookie::queue(Cookie::forget($this->cookieName()));
    }

    /**
     * The id and token of the visitor's cart, from the session or the cookie.
     *
     * @return array{id: string, token: string, checkout_key?: string}|null
     */
    public function stored(): ?array
    {
        $stored = $this->session()?->get(self::SESSION_KEY);

        if (! is_array($stored)) {
            $cookie = $this->request()?->cookie($this->cookieName());
            $stored = is_string($cookie) ? json_decode($cookie, true) : null;
        }

        if (! is_array($stored) || ! is_string($stored['id'] ?? null) || ! is_string($stored['token'] ?? null)) {
            return null;
        }

        return $stored;
    }

    protected function store(string $cartId, string $token, ?string $checkoutKey = null): void
    {
        $value = array_filter(['id' => $cartId, 'token' => $token, 'checkout_key' => $checkoutKey]);

        $this->session()?->put(self::SESSION_KEY, $value);
        Cookie::queue($this->cookieName(), (string) json_encode($value), (int) ($this->config['cookie_expiration'] ?? 60 * 24 * 30));
    }

    /**
     * @param  \Closure(string): resource  $write
     */
    protected function write(\Closure $write): ?Resource
    {
        $cart = $this->current();

        if ($cart === null) {
            return null;
        }

        $answer = $write((string) $cart->id());

        if ($answer->get('resource') === 'cart' || $answer->has('items')) {
            return $this->cart = $answer;
        }

        return $this->refresh();
    }

    protected function current(): ?Resource
    {
        return $this->cart ?? $this->get();
    }

    /**
     * @return list<string>
     */
    protected function promotionCodes(): array
    {
        return array_values(array_filter((array) ($this->cart?->promotionCodes ?? []), 'is_string'));
    }

    /**
     * @return array{id?: int|string, token?: string}
     */
    protected function lastOrder(): array
    {
        $order = $this->session()?->get(self::ORDER_SESSION_KEY);

        return is_array($order) ? $order : [];
    }

    protected function useLastOrderToken(): void
    {
        $token = $this->lastOrder()['token'] ?? null;

        if (is_string($token) && $token !== '') {
            $this->ominity->setCartToken($token);
        }
    }

    protected function cookieName(): string
    {
        return (string) ($this->config['cookie_name'] ?? 'ominity_cart');
    }

    protected function request(): ?Request
    {
        return $this->app->bound('request') ? $this->app->make('request') : null;
    }

    protected function session(): ?Session
    {
        $request = $this->request();

        return $request?->hasSession() ? $request->session() : null;
    }
}
