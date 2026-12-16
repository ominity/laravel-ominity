<?php

namespace Ominity\Laravel\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Ominity\Laravel\Tests\TestCase;

class FormsTest extends TestCase
{
    public function test_the_form_component_renders_the_fields_of_the_form(): void
    {
        Http::fake([self::API.'/extensions/forms/7?include=fields' => self::hal(self::form())]);

        $html = $this->blade('<x-ominity::form :form="7" />');

        $html->assertSee('id="form-7"', false);
        $html->assertSee('enctype="multipart/form-data"', false);
        $html->assertSee('name="name"', false);
        $html->assertSee('type="email"', false);
        $html->assertSee('type="file"', false);
        $html->assertSee('Your name');
    }

    public function test_a_submission_uploads_files_and_posts_the_answers(): void
    {
        Http::fake([
            self::API.'/extensions/forms/7?include=fields' => self::hal(self::form()),
            // The answer of POST extensions/forms/{form}/uploads (FormsController::upload of the Forms module).
            self::API.'/extensions/forms/7/uploads' => Http::response([
                'key' => 'forms/tmp/7/01jf3q7r8m2x5v9c6b1n0k4t2y.pdf',
                'url' => 'https://uploads.example.test/abc?signature=1',
                'method' => 'PUT',
                'headers' => ['Content-Type' => 'application/pdf'],
                'expiresAt' => '2026-12-12T10:35:00+00:00',
                'field' => 'cv',
                'filename' => 'cv.pdf',
                'mimeType' => 'application/pdf',
                'size' => 10240,
            ], 201, ['Content-Type' => 'application/json']),
            'https://uploads.example.test/*' => Http::response('', 200),
            self::API.'/extensions/forms/7/submissions' => self::hal(['resource' => 'form_submission', 'id' => 99], 201),
        ]);

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post('/submit-form', [
                '_form' => 7,
                'name' => 'Jamie Peeters',
                'email' => 'jamie@northwind.example',
                'cv' => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf'),
            ], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJson(['success' => true]);

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/extensions/forms/7/uploads'
            && self::body($request) === ['field' => 'cv', 'filename' => 'cv.pdf', 'mimeType' => 'application/pdf', 'size' => 10240]);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_starts_with($request->url(), 'https://uploads.example.test/abc')
            && $request->header('Content-Type')[0] === 'application/pdf');
        Http::assertSent(function (Request $request) {
            $body = self::body($request);

            return $request->url() === self::API.'/extensions/forms/7/submissions'
                && $body['data']['name'] === 'Jamie Peeters'
                && $body['data']['cv'] === ['key' => 'forms/tmp/7/01jf3q7r8m2x5v9c6b1n0k4t2y.pdf', 'filename' => 'cv.pdf', 'mimeType' => 'application/pdf', 'size' => 10240]
                && ! isset($body['recaptchaToken'])
                && $request->header('Ominity-Visitor-IP')[0] === '127.0.0.1';
        });
    }

    public function test_invalid_answers_are_not_submitted(): void
    {
        Http::fake([self::API.'/extensions/forms/7?include=fields' => self::hal(self::form())]);

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post('/submit-form', ['_form' => 7, 'email' => 'not an address'])
            ->assertSessionHasErrors(['name', 'email']);

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/submissions'));
    }

    public function test_a_form_with_its_own_captcha_leaves_the_check_to_the_api(): void
    {
        config(['ominity.forms.recaptcha.enabled' => true]);
        $form = self::form();
        $form['_embedded']['formFields'][] = ['id' => 5, 'type' => 'recaptcha', 'name' => 'captcha', 'label' => '', 'validation' => []];

        Http::fake([
            self::API.'/extensions/forms/7?include=fields' => self::hal($form),
            self::API.'/extensions/forms/7/submissions' => self::hal(['id' => 100], 201),
        ]);

        $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post('/submit-form', ['_form' => 7, 'name' => 'Jamie', 'email' => 'jamie@northwind.example', 'g-recaptcha-response' => 'token_1'], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertJson(['success' => true]);

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'google.com'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/submissions')
            && self::body($request)['recaptchaToken'] === 'token_1');
    }

    /**
     * @return array<string, mixed>
     */
    private static function form(): array
    {
        $field = fn (int $id, string $type, string $name, string $label, bool $required) => [
            'id' => $id, 'formId' => 7, 'type' => $type, 'name' => $name, 'label' => $label, 'isLabelVisible' => true,
            'placeholder' => null, 'helper' => null, 'defaultValue' => null, 'width' => null, 'isInline' => false,
            'css' => ['id' => null, 'classes' => null], 'validation' => ['isRequired' => $required, 'message' => null, 'rules' => []],
            'options' => [], 'order' => $id,
        ];

        return [
            'resource' => 'form',
            'id' => 7,
            'name' => 'Contact',
            '_embedded' => ['formFields' => [
                $field(1, 'text', 'name', 'Your name', true),
                $field(2, 'email', 'email', 'Email', true),
                $field(3, 'file', 'cv', 'CV', false),
                $field(4, 'button', 'send', 'Send', false),
            ]],
        ];
    }
}
