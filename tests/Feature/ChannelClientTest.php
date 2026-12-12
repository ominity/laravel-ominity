<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\OminityServiceProvider;
use Ominity\Laravel\Tests\TestCase;

class ChannelClientTest extends TestCase
{
    public function test_the_client_talks_to_the_channel_api_with_the_secret_key_and_the_visitor(): void
    {
        Http::fake([self::API.'/channel' => self::hal(['id' => 3, 'name' => 'Northwind'])]);
        $this->startSession();
        $this->app->setLocale('nl');

        $channel = Ominity::api()->channel->get();

        $this->assertSame('Northwind', $channel->name);
        Http::assertSent(function (Request $request) {
            return $request->url() === self::API.'/channel'
                && $request->header('Ominity-Key')[0] === self::SECRET_KEY
                && $request->header('Accept-Language')[0] === 'nl'
                && $request->header('Ominity-Visitor-IP')[0] === '203.0.113.10'
                && $request->header('Ominity-Visitor-Agent')[0] === 'Northwind Browser/1.0'
                && ! $request->hasHeader('Authorization')
                && str_contains($request->header('User-Agent')[0], 'OminityLaravel/'.OminityServiceProvider::PACKAGE_VERSION);
        });
    }

    public function test_a_publishable_key_does_not_forward_the_visitor(): void
    {
        config(['ominity.key' => 'pk_northwind_publishable']);
        Http::fake([self::API.'/channel' => self::hal(['id' => 3])]);
        $this->startSession();

        Ominity::api()->channel->get();

        Http::assertSent(fn (Request $request) => $request->header('Ominity-Key')[0] === 'pk_northwind_publishable'
            && ! $request->hasHeader('Ominity-Visitor-IP'));
    }

    public function test_the_client_is_made_per_request(): void
    {
        $this->startSession();
        $first = $this->app->make(ChannelClient::class);

        $this->app->forgetScopedInstances();

        $this->assertNotSame($first, $this->app->make(ChannelClient::class));
    }

    public function test_the_url_must_be_configured(): void
    {
        config(['ominity.url' => null]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('OMINITY_URL');

        $this->app->make(ChannelClient::class);
    }
}
