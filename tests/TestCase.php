<?php

namespace Ominity\Laravel\Tests;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Ominity\Laravel\OminityServiceProvider;

/**
 * Feature tests run the package in a Laravel app (Testbench) against the Channel API faked with `Http::fake()`: the
 * SDK's requests go through Laravel's HTTP client (OminityLaravelHttpClientAdapter).
 */
abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    public const URL = 'https://shop.example.test';

    public const API = self::URL.'/api/channel/v1';

    public const SECRET_KEY = 'sk_test_northwind_secret';

    public const CLIENT_ID = '9d4c2f1e-storefront';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * Get package providers.
     *
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app)
    {
        return [OminityServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('ominity.url', self::URL);
        $app['config']->set('ominity.key', self::SECRET_KEY);
        $app['config']->set('ominity.storefront_client_id', self::CLIENT_ID);
        $app['config']->set('ominity.pages.cache.store', 'array');
        $app['config']->set('ominity.menus.cache.store', 'array');
        $app['config']->set('ominity.forms.cache.store', 'array');
        $app['config']->set('ominity.routes.cache.store', 'array');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('auth.guards.web', ['driver' => 'session', 'provider' => 'ominity_users']);
        $app['config']->set('auth.providers.ominity_users', ['driver' => 'ominity']);
    }

    /**
     * Gives the current request a started session, for tests that call services directly.
     */
    protected function startSession(): void
    {
        $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => '203.0.113.10', 'HTTP_USER_AGENT' => 'Northwind Browser/1.0']);
        $session = $this->app['session']->driver();
        $session->start();
        $request->setLaravelSession($session);

        $this->app->instance('request', $request);
        $this->app->forgetScopedInstances();
    }

    /**
     * A HAL answer of the API.
     *
     * @param  array<string, mixed>  $data
     */
    protected static function hal(array $data, int $status = 200): PromiseInterface
    {
        return Http::response($data, $status, ['Content-Type' => 'application/hal+json']);
    }

    /**
     * An API problem document.
     *
     * @param  array<string, mixed>  $extra
     */
    protected static function problem(int $status, string $code, array $extra = []): PromiseInterface
    {
        return Http::response([
            'status' => $status,
            'code' => $code,
            'title' => 'Error',
            'detail' => $code,
        ] + $extra, $status, ['Content-Type' => 'application/hal+json']);
    }

    /**
     * An error of `POST auth/token`, as the Channel API answers it (OAuth style: `error`, `error_description`).
     *
     * @param  array<string, mixed>  $extra
     */
    protected static function oauthError(int $status, string $error, array $extra = []): PromiseInterface
    {
        return Http::response([
            'error' => $error,
            'error_description' => $error,
            'message' => $error,
        ] + $extra, $status, ['Content-Type' => 'application/json']);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function tokens(string $access = 'at_1', string $refresh = 'rt_1', int $expiresIn = 3600): array
    {
        return ['token_type' => 'Bearer', 'access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => $expiresIn];
    }

    /**
     * @return array<string, mixed>
     */
    protected static function account(int $id = 42): array
    {
        return [
            'resource' => 'user',
            'id' => $id,
            'firstName' => 'Jamie',
            'lastName' => 'Peeters',
            'email' => 'jamie@northwind.example',
            'isMfaEnabled' => false,
            '_links' => ['self' => ['href' => self::API.'/account']],
        ];
    }

    /**
     * The JSON body of a recorded request.
     *
     * @return array<string, mixed>
     */
    protected static function body(HttpRequest $request): array
    {
        return json_decode($request->body(), true) ?? [];
    }
}
