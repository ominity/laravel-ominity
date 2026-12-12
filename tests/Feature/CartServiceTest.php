<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Client\ApiException;
use Ominity\Laravel\Exceptions\InvalidPromotionCodeException;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\Services\OminityCartService;
use Ominity\Laravel\Tests\TestCase;

class CartServiceTest extends TestCase
{
    private const CART_ID = '0193b5c4-7d2a-7c1e-9f00-1a2b3c4d5e6f';

    private const CART_TOKEN = 'ct_northwind_cart_token_0123456789abcdef0123456789abcd';

    public function test_a_new_cart_keeps_its_id_and_token_in_the_session_and_a_cookie(): void
    {
        Http::fake([self::API.'/commerce/carts' => self::hal(self::cart() + ['token' => self::CART_TOKEN], 201)]);
        $this->startSession();

        $cart = Ominity::cart()->create('be', 'EUR');

        $this->assertSame(self::CART_ID, $cart->id());
        $this->assertSame(['id' => self::CART_ID, 'token' => self::CART_TOKEN], session(OminityCartService::SESSION_KEY));
        $this->assertSame(json_encode(['id' => self::CART_ID, 'token' => self::CART_TOKEN]), Cookie::queued('ominity_cart')->getValue());

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && self::body($request) === ['country' => 'BE']
            && $request->header('Ominity-Currency')[0] === 'EUR'
            && $request->hasHeader('Ominity-Visitor')
            && $request->hasHeader('Idempotency-Key'));
    }

    public function test_the_cart_is_read_with_its_token_from_the_cookie(): void
    {
        Http::fake([self::API.'/commerce/carts/'.self::CART_ID => self::hal(self::cart())]);
        $this->startSession();
        $this->app['request']->cookies->set('ominity_cart', json_encode(['id' => self::CART_ID, 'token' => self::CART_TOKEN]));

        $cart = Ominity::cart()->get();

        $this->assertSame('pending', $cart->status);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->header('Ominity-Cart-Token')[0] === self::CART_TOKEN);
    }

    public function test_a_cart_that_is_gone_or_checked_out_is_forgotten(): void
    {
        Http::fake([self::API.'/commerce/carts/'.self::CART_ID => self::hal(self::cart(['status' => 'completed']))]);
        $this->startSession();
        session([OminityCartService::SESSION_KEY => ['id' => self::CART_ID, 'token' => self::CART_TOKEN]]);

        $this->assertNull(Ominity::cart()->get());
        $this->assertNull(session(OminityCartService::SESSION_KEY));
    }

    public function test_items_are_written_to_the_cart_with_its_token(): void
    {
        Http::fake([
            self::API.'/commerce/carts/'.self::CART_ID => self::hal(self::cart()),
            self::API.'/commerce/carts/'.self::CART_ID.'/items' => self::hal(self::cart(['items' => [['id' => 9, 'productId' => 12, 'quantity' => 2]]]), 201),
            self::API.'/commerce/carts/'.self::CART_ID.'/items/9' => self::hal(self::cart()),
        ]);
        $this->startSession();
        session([OminityCartService::SESSION_KEY => ['id' => self::CART_ID, 'token' => self::CART_TOKEN]]);

        $cart = Ominity::cart()->addItem(12, null, 2);
        $this->assertSame(2, $cart->items[0]['quantity']);

        Ominity::cart()->removeItem(9);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && self::body($request) === ['productId' => 12, 'quantity' => 2]
            && $request->header('Ominity-Cart-Token')[0] === self::CART_TOKEN);
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->url() === self::API.'/commerce/carts/'.self::CART_ID.'/items/9');
    }

    public function test_a_promotion_code_the_api_does_not_keep_is_invalid(): void
    {
        Http::fake([
            self::API.'/commerce/carts/'.self::CART_ID => Http::sequence()
                ->push(self::cart(), 200, ['Content-Type' => 'application/hal+json'])
                ->push(self::cart(['promotionCodes' => []]), 200, ['Content-Type' => 'application/hal+json']),
        ]);
        $this->startSession();
        session([OminityCartService::SESSION_KEY => ['id' => self::CART_ID, 'token' => self::CART_TOKEN]]);

        $this->expectException(InvalidPromotionCodeException::class);

        Ominity::cart()->applyPromotionCode('WINTER');
    }

    public function test_checkout_reuses_its_idempotency_key_on_a_retry_and_keeps_the_order_reachable(): void
    {
        Http::fake([
            self::API.'/commerce/carts/'.self::CART_ID => self::hal(self::cart()),
            self::API.'/commerce/carts/'.self::CART_ID.'/checkout' => Http::sequence()
                ->push(['status' => 503, 'code' => 'unavailable', 'title' => 'Unavailable'], 503, ['Content-Type' => 'application/hal+json'])
                ->push(['resource' => 'order', 'id' => 1001, 'status' => 'created'], 201, ['Content-Type' => 'application/hal+json']),
            self::API.'/commerce/orders/1001' => self::hal(['resource' => 'order', 'id' => 1001]),
            self::API.'/commerce/orders/1001/payments' => self::hal(['resource' => 'payment', 'id' => 'tr_1', '_links' => ['checkout' => ['href' => 'https://pay.example.test/tr_1']]], 201),
        ]);
        $this->startSession();
        session([OminityCartService::SESSION_KEY => ['id' => self::CART_ID, 'token' => self::CART_TOKEN]]);

        try {
            Ominity::cart()->checkout(['email' => 'jamie@northwind.example']);
            $this->fail('The first checkout should fail.');
        } catch (ApiException $exception) {
            $this->assertSame(503, $exception->status);
        }

        $order = Ominity::cart()->checkout(['email' => 'jamie@northwind.example']);
        $this->assertSame(1001, $order->id());
        $this->assertNull(session(OminityCartService::SESSION_KEY));

        $keys = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/checkout'))
            ->map(fn (array $pair) => $pair[0]->header('Idempotency-Key')[0])
            ->unique();
        $this->assertCount(1, $keys);

        $this->app->forgetScopedInstances();
        $this->assertSame(1001, Ominity::cart()->order()->id());
        $payment = Ominity::cart()->pay(3, 'https://shop.example.test/thanks');
        $this->assertSame('https://pay.example.test/tr_1', $payment->link('checkout'));

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/commerce/orders/1001'
            && $request->header('Ominity-Cart-Token')[0] === self::CART_TOKEN);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/commerce/orders/1001/payments'
            && self::body($request) === ['paymentMethodId' => 3, 'redirectUrl' => 'https://shop.example.test/thanks']);
    }

    public function test_a_refused_checkout_gets_a_new_idempotency_key_next_time(): void
    {
        Http::fake([
            self::API.'/commerce/carts/'.self::CART_ID => self::hal(self::cart()),
            self::API.'/commerce/carts/'.self::CART_ID.'/checkout' => Http::sequence()
                ->push(['status' => 422, 'code' => 'validation_failed', 'title' => 'Invalid', 'errors' => ['email' => ['Required']]], 422, ['Content-Type' => 'application/hal+json'])
                ->push(['resource' => 'order', 'id' => 1002], 201, ['Content-Type' => 'application/hal+json']),
        ]);
        $this->startSession();
        session([OminityCartService::SESSION_KEY => ['id' => self::CART_ID, 'token' => self::CART_TOKEN]]);

        try {
            Ominity::cart()->checkout();
        } catch (ApiException) {
        }

        Ominity::cart()->checkout(['email' => 'jamie@northwind.example']);

        $keys = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/checkout'))
            ->map(fn (array $pair) => $pair[0]->header('Idempotency-Key')[0])
            ->unique();
        $this->assertCount(2, $keys);
    }

    public function test_payment_methods_and_issuers(): void
    {
        Http::fake([
            self::API.'/commerce/payment-methods' => self::hal(['count' => 1, '_embedded' => ['payment_methods' => [['id' => 3, 'method' => 'ideal']]]]),
            self::API.'/commerce/payment-methods/3/issuers' => self::hal(['count' => 1, '_embedded' => ['issuers' => [['id' => 'ideal_ABNANL2A', 'name' => 'ABN AMRO']]]]),
        ]);

        $this->assertSame('ideal', Ominity::cart()->paymentMethods()->items()[0]->method);
        $this->assertSame('ABN AMRO', Ominity::cart()->issuers(3)->items()[0]->name);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function cart(array $overrides = []): array
    {
        return $overrides + [
            'resource' => 'cart',
            'id' => self::CART_ID,
            'status' => 'pending',
            'country' => 'BE',
            'currency' => 'EUR',
            'items' => [],
            'promotionCodes' => [],
        ];
    }
}
