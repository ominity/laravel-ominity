<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Channel\Auth\Pkce;
use Ominity\Laravel\Tests\TestCase;

class HostedSignInTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('ominity.auth.routes.enabled', true);
        $app['config']->set('ominity.auth.hosted.channel', '7');
    }

    public function test_sign_in_redirects_to_the_hosted_page_with_pkce_and_the_callback_exchanges_the_code(): void
    {
        Http::fake([
            self::API.'/auth/token' => self::hal(self::tokens('at_hosted', 'rt_hosted')),
            self::API.'/account' => self::hal(self::account()),
        ]);

        $redirect = $this->get('/ominity/auth/sign-in')->assertRedirect();
        $location = $redirect->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith(self::URL.'/sign-in/7/authorize?', $location);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame(self::CLIENT_ID, $query['client_id']);
        $this->assertSame('http://localhost/ominity/auth/callback', $query['redirect_uri']);
        $this->assertSame('S256', $query['code_challenge_method']);

        $pending = session('ominity_auth.authorization');
        $this->assertSame(Pkce::challengeFor($pending['verifier']), $query['code_challenge']);

        $this->get('/ominity/auth/callback?code=code_1&state='.$query['state'])->assertRedirect('/');

        $this->assertAuthenticated();
        Http::assertSent(function (Request $request) use ($pending) {
            $body = self::body($request);

            return $request->url() === self::API.'/auth/token'
                && $body['grant_type'] === 'authorization_code'
                && $body['code'] === 'code_1'
                && $body['code_verifier'] === $pending['verifier']
                && $body['redirect_uri'] === 'http://localhost/ominity/auth/callback';
        });
    }

    public function test_a_callback_with_another_state_does_not_sign_in(): void
    {
        Http::fake();

        $this->get('/ominity/auth/sign-in');
        $this->get('/ominity/auth/callback?code=code_1&state=forged')
            ->assertRedirect('/')
            ->assertSessionHas('error');

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_social_providers_redirect_to_the_provider_url_from_the_api(): void
    {
        Http::fake([
            self::API.'/auth/social-providers/google/authorize' => self::hal(['url' => 'https://accounts.google.com/o/oauth2/auth?client_id=x']),
        ]);

        $this->get('/ominity/auth/sign-in?provider=google')
            ->assertRedirect('https://accounts.google.com/o/oauth2/auth?client_id=x');

        Http::assertSent(function (Request $request) {
            $body = self::body($request);

            return $body['client_id'] === self::CLIENT_ID
                && $body['redirect_uri'] === 'http://localhost/ominity/auth/callback'
                && $body['code_challenge'] === Pkce::challengeFor(session('ominity_auth.authorization.verifier'))
                && $body['state'] === session('ominity_auth.authorization.state');
        });
    }

    public function test_without_a_configured_channel_the_key_s_channel_id_is_used(): void
    {
        config(['ominity.auth.hosted.channel' => null]);
        Http::fake([self::API.'/channel' => self::hal(['resource' => 'channel', 'id' => 12, 'name' => 'Northwind'])]);

        $location = $this->get('/ominity/auth/sign-in')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith(self::URL.'/sign-in/12/authorize?', (string) $location);
    }

    public function test_a_channel_handle_is_refused(): void
    {
        config(['ominity.auth.hosted.channel' => 'main']);

        $this->withoutExceptionHandling();
        $this->expectException(\LogicException::class);

        $this->get('/ominity/auth/sign-in');
    }
}
