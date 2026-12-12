<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\Tests\TestCase;

class TrackingTest extends TestCase
{
    public function test_tracking_events_forward_the_visitor_with_the_secret_key(): void
    {
        config(['ominity.tracking.enabled' => true, 'ominity.tracking.send_in_local' => true]);
        $this->app['env'] = 'production';
        Http::fake([self::API.'/tracking/events' => self::hal(['success' => true], 202)]);

        $this->postJson('/ominity/tracking/events', ['event' => 'page_view', 'url' => 'https://shop.example.test/'], ['X-Forwarded-For' => '198.51.100.7'])
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/tracking/events'
            && self::body($request)['event'] === 'page_view'
            && $request->header('Ominity-Visitor-IP')[0] === '198.51.100.7'
            && $request->header('Ominity-Visitor')[0] === self::body($request)['visitorId']);
    }

    public function test_only_a_publishable_key_is_handed_to_the_browser(): void
    {
        config(['ominity.tracking.enabled' => true, 'ominity.publishable_key' => 'pk_northwind']);
        $this->startSession();

        $this->assertSame(
            ['url' => self::API, 'publishableKey' => 'pk_northwind'],
            Ominity::tracking()->buildBootstrapConfiguration()['channelApi'],
        );

        config(['ominity.publishable_key' => self::SECRET_KEY]);
        $script = Ominity::tracking()->renderBootstrapScript();

        $this->assertStringNotContainsString(self::SECRET_KEY, $script);
        $this->assertArrayNotHasKey('channelApi', Ominity::tracking()->buildBootstrapConfiguration());
    }
}
