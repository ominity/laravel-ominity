<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Client\ApiException;
use Ominity\Laravel\Facades\Ominity;
use Ominity\Laravel\Tests\TestCase;

class SignUpAndPasswordResetTest extends TestCase
{
    public function test_sign_up_answers_whether_the_address_must_be_confirmed_and_does_not_sign_in(): void
    {
        Http::fake([self::API.'/auth/sign-up' => Http::response(['emailVerification' => true], 202, ['Content-Type' => 'application/json'])]);
        $this->startSession();

        $data = ['email' => 'jamie@northwind.example', 'password' => 'correct horse battery', 'firstName' => 'Jamie', 'redirectUrl' => 'https://shop.example.test/verify'];

        $this->assertTrue(Ominity::auth()->signUp($data));
        $this->assertGuest();
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/auth/sign-up'
            && self::body($request) === $data
            && ! $request->hasHeader('Authorization'));
    }

    public function test_the_address_is_confirmed_with_the_emailed_code(): void
    {
        Http::fake([
            self::API.'/auth/email-verification' => Http::response('', 202),
            self::API.'/auth/email-verification/confirm' => Http::response('', 204),
        ]);

        Ominity::auth()->resendEmailVerification('jamie@northwind.example', 'https://shop.example.test/verify');
        Ominity::auth()->confirmEmailVerification('jamie@northwind.example', '482915');

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/auth/email-verification'
            && self::body($request) === ['email' => 'jamie@northwind.example', 'redirectUrl' => 'https://shop.example.test/verify']);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/auth/email-verification/confirm'
            && self::body($request) === ['email' => 'jamie@northwind.example', 'code' => '482915']);
    }

    public function test_a_wrong_verification_code_throws(): void
    {
        Http::fake([self::API.'/auth/email-verification/confirm' => self::problem(422, 'email_verification.invalid_code')]);

        $this->expectException(ApiException::class);

        Ominity::auth()->confirmEmailVerification('jamie@northwind.example', '000000');
    }

    public function test_a_password_is_reset_with_the_token_and_uid_of_the_link(): void
    {
        Http::fake([
            self::API.'/auth/password-reset' => Http::response('', 202),
            self::API.'/auth/password-reset/confirm' => Http::response('', 204),
        ]);

        Ominity::auth()->requestPasswordReset('jamie@northwind.example', 'https://shop.example.test/reset');
        Ominity::auth()->resetPassword('tok_reset', 'a new long password', uid: '42');

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/auth/password-reset'
            && self::body($request) === ['email' => 'jamie@northwind.example', 'redirectUrl' => 'https://shop.example.test/reset']);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/auth/password-reset/confirm'
            && self::body($request) === ['token' => 'tok_reset', 'uid' => '42', 'password' => 'a new long password']);
    }

    public function test_a_reset_needs_the_uid_or_the_address(): void
    {
        Http::fake();

        $this->expectException(\InvalidArgumentException::class);

        try {
            Ominity::auth()->resetPassword('tok_reset', 'a new long password');
        } finally {
            Http::assertNothingSent();
        }
    }
}
