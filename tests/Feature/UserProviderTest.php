<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Channel\Auth\Tokens;
use Ominity\Laravel\Auth\TokenStore;
use Ominity\Laravel\Exceptions\MfaAuthorizationException;
use Ominity\Laravel\Exceptions\MfaRequiredException;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\Models\User;
use Ominity\Laravel\Tests\TestCase;

class UserProviderTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->middleware('web')->group(function () use ($router) {
            $router->get('/mfa', fn () => 'enter your code')->name('mfa.validate');
            $router->post('/mfa', fn () => 'signed in as '.Auth::user()->email)->middleware('ominity.mfa');
            $router->get('/account', fn () => 'hello '.Auth::user()->firstName)->middleware('ominity.mfa');
            $router->get('/strict', fn () => 'secure')->middleware('ominity.mfa:strict');
        });
    }

    public function test_attempt_signs_in_with_the_password_grant_of_the_storefront_client(): void
    {
        Http::fake([
            self::API.'/auth/token' => self::hal(self::tokens()),
            self::API.'/account' => self::hal(self::account()),
        ]);
        $this->startSession();

        $this->assertTrue(Auth::attempt(['email' => 'jamie@northwind.example', 'password' => 'correct horse']));

        $this->assertSame(42, Auth::id());
        $this->assertSame('Jamie', Auth::user()->firstName);
        $this->assertSame('at_1', $this->app->make(TokenStore::class)->tokens()->accessToken);

        Http::assertSent(function (Request $request) {
            $body = self::body($request);

            return $request->url() === self::API.'/auth/token'
                && $body['grant_type'] === 'password'
                && $body['client_id'] === self::CLIENT_ID
                && $body['username'] === 'jamie@northwind.example'
                && ! isset($body['email'])
                && ! isset($body['client_secret'])
                && ! $request->hasHeader('Authorization');
        });
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/account'
            && $request->header('Authorization')[0] === 'Bearer at_1');
    }

    public function test_a_wrong_password_fails_the_attempt(): void
    {
        Http::fake([self::API.'/auth/token' => self::oauthError(400, 'invalid_grant')]);
        $this->startSession();

        $this->assertFalse(Auth::attempt(['email' => 'jamie@northwind.example', 'password' => 'wrong']));
        $this->assertNull($this->app->make(TokenStore::class)->tokens());
    }

    public function test_an_account_with_mfa_keeps_the_challenge_and_throws(): void
    {
        Http::fake([self::API.'/auth/token' => self::oauthError(401, 'mfa_required', [
            'mfa_token' => 'mfa_abc',
            'mfa_methods' => [['method' => 'authenticator', 'hint' => null], ['method' => 'sms', 'hint' => '•••• 56']],
        ])]);
        $this->startSession();

        try {
            Auth::attempt(['email' => 'jamie@northwind.example', 'password' => 'correct horse']);
            $this->fail('MfaRequiredException was not thrown.');
        } catch (MfaRequiredException $exception) {
            $this->assertSame(['authenticator', 'sms'], $exception->methods);
        }

        $this->assertFalse(Auth::check());
        $this->assertSame('mfa_abc', Ominity::auth()->mfaChallenge()['token']);
    }

    public function test_the_mfa_middleware_sends_a_pending_sign_in_to_the_mfa_page(): void
    {
        $this->withSession(['ominity_auth' => ['mfa' => ['token' => 'mfa_abc', 'methods' => ['authenticator']]]])
            ->get('/account')
            ->assertRedirect('/mfa');
    }

    public function test_the_mfa_middleware_completes_the_sign_in_with_the_mfa_grant(): void
    {
        Http::fake([
            self::API.'/auth/token' => self::hal(self::tokens('at_mfa', 'rt_mfa')),
            self::API.'/account' => self::hal(self::account()),
        ]);

        $this->withSession(['ominity_auth' => ['mfa' => ['token' => 'mfa_abc', 'methods' => ['sms', 'authenticator']]]])
            ->post('/mfa', ['mfa_code' => '123456', 'mfa_method' => 'authenticator'])
            ->assertOk()
            ->assertSee('signed in as jamie@northwind.example');

        $this->assertAuthenticated();
        $this->assertNull(Ominity::auth()->mfaChallenge());
        Http::assertSent(function (Request $request) {
            $body = self::body($request);

            return $request->url() === self::API.'/auth/token'
                && $body['grant_type'] === 'mfa'
                && $body['mfa_token'] === 'mfa_abc'
                && $body['method'] === 'authenticator'
                && $body['code'] === '123456';
        });
    }

    public function test_a_wrong_mfa_code_is_a_validation_error(): void
    {
        Http::fake([self::API.'/auth/token' => self::oauthError(400, 'invalid_grant')]);

        $this->withSession(['ominity_auth' => ['mfa' => ['token' => 'mfa_abc', 'methods' => ['authenticator']]]])
            ->from('/mfa')
            ->post('/mfa', ['mfa_code' => '000000'])
            ->assertRedirect('/mfa')
            ->assertSessionHasErrors('mfa_code');

        $this->assertGuest();
        $this->assertNotNull(Ominity::auth()->mfaChallenge());
    }

    public function test_strict_routes_need_an_account_with_mfa(): void
    {
        Http::fake([self::API.'/account' => self::hal(self::account())]);

        $this->withoutExceptionHandling();
        $this->expectException(MfaAuthorizationException::class);

        $this->withSession(['ominity_auth' => ['tokens' => self::storedTokens()], 'login_web_'.sha1(SessionGuard::class) => 42])
            ->get('/strict');
    }

    public function test_each_request_reads_the_account_with_the_session_tokens(): void
    {
        Http::fake([self::API.'/account' => self::hal(self::account())]);

        $this->withSession(['ominity_auth' => ['tokens' => self::storedTokens()], 'login_web_'.sha1(SessionGuard::class) => 42])
            ->get('/account')
            ->assertOk()
            ->assertSee('hello Jamie');
    }

    public function test_tokens_of_another_user_do_not_sign_in(): void
    {
        Http::fake([self::API.'/account' => self::hal(self::account(7))]);
        $this->startSession();
        $this->app->make(TokenStore::class)->putTokens(Tokens::fromArray(self::storedTokens()));

        $this->assertNull(Auth::getProvider()->retrieveById(42));
        $this->assertInstanceOf(User::class, Auth::getProvider()->retrieveById(7));
    }

    public function test_an_expiring_access_token_is_refreshed_and_the_new_refresh_token_kept(): void
    {
        Http::fake([
            self::API.'/auth/token' => self::hal(self::tokens('at_new', 'rt_new')),
            self::API.'/account' => self::hal(self::account()),
        ]);
        $this->startSession();
        $this->app->make(TokenStore::class)->putTokens(Tokens::fromArray(self::storedTokens(issuedAt: time() - 3590)));

        $user = Ominity::auth()->user();

        $this->assertSame(42, $user->id);
        $this->assertSame('rt_new', $this->app->make(TokenStore::class)->tokens()->refreshToken);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/auth/token'
            && self::body($request)['grant_type'] === 'refresh_token'
            && self::body($request)['refresh_token'] === 'rt_old'
            && ! $request->hasHeader('Authorization'));
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/account'
            && $request->header('Authorization')[0] === 'Bearer at_new');
    }

    public function test_a_refused_refresh_signs_out(): void
    {
        Http::fake([self::API.'/auth/token' => self::oauthError(400, 'invalid_grant')]);
        $this->startSession();
        $this->app->make(TokenStore::class)->putTokens(Tokens::fromArray(self::storedTokens(issuedAt: time() - 7200)));

        $this->assertNull(Ominity::auth()->user());
        $this->assertNull($this->app->make(TokenStore::class)->tokens());
    }

    public function test_logout_revokes_the_tokens_and_forgets_the_session(): void
    {
        Http::fake([
            self::API.'/auth/token' => self::hal(self::tokens()),
            self::API.'/account' => self::hal(self::account()),
            self::API.'/auth/sign-out' => Http::response(null, 204),
        ]);
        $this->startSession();
        Auth::attempt(['email' => 'jamie@northwind.example', 'password' => 'correct horse']);
        session([User::CUSTOMER_SESSION_KEY => 5]);

        Auth::logout();

        $this->assertNull($this->app->make(TokenStore::class)->tokens());
        $this->assertNull(session(User::CUSTOMER_SESSION_KEY));
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/auth/sign-out'
            && $request->header('Authorization')[0] === 'Bearer at_1');
    }

    public function test_the_customer_the_user_acts_for_is_sent_as_ominity_customer(): void
    {
        Http::fake([
            self::API.'/account' => self::hal(self::account()),
            self::API.'/account/customers' => self::hal(['count' => 1, '_embedded' => ['customers' => [['id' => 5, 'name' => 'Northwind Supplies BV']]]]),
            self::API.'/commerce/customers/5' => self::hal(['id' => 5, 'name' => 'Northwind Supplies BV']),
        ]);
        $this->startSession();
        $this->app->make(TokenStore::class)->putTokens(Tokens::fromArray(self::storedTokens()));

        $user = Ominity::auth()->user();
        $this->assertSame(5, $user->customers()->items()[0]->id);

        $user->setCurrentCustomer(5);
        $this->assertSame('Northwind Supplies BV', $user->getCurrentCustomer()->name);

        $this->app->forgetScopedInstances();
        Ominity::api()->account->get();

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/commerce/customers/5'
            && $request->header('Ominity-Customer')[0] === '5');
        Http::assertSentInOrder([
            fn (Request $request) => $request->url() === self::API.'/account',
            fn (Request $request) => $request->url() === self::API.'/account/customers' && ! $request->hasHeader('Ominity-Customer'),
            fn (Request $request) => $request->url() === self::API.'/commerce/customers/5',
            fn (Request $request) => $request->url() === self::API.'/account' && $request->header('Ominity-Customer')[0] === '5',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function storedTokens(?int $issuedAt = null): array
    {
        return self::tokens('at_old', 'rt_old') + ['issued_at' => $issuedAt ?? time()];
    }
}
