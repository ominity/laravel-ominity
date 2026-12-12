<?php

namespace Ominity\Laravel\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Ominity\Api\Client\ApiException;
use Ominity\Api\Types\Modules\Forms\FieldType;
use Ominity\Laravel\Services\FormValidationService;
use Ominity\Laravel\Services\OminityFormService;

class FormController extends Controller
{
    public function __construct(
        protected FormValidationService $validationService,
        protected OminityFormService $forms,
    ) {}

    public function submit(Request $request)
    {
        if ($request->input('_locale')) {
            app()->setLocale($request->input('_locale'));
        }

        $request->validate([
            '_form' => ['required', 'numeric'],
        ]);

        try {
            $form = $this->forms->get($request->input('_form'));
        } catch (ApiException $e) {
            if ($e->status !== 404) {
                report($e);
            }

            $form = null;
        }

        if (! $form) {
            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => __('ominity::forms.not_found')]);
            }

            return redirect()->back()->with('error', __('ominity::forms.not_found'));
        }

        // A captcha field of the form itself is checked by the API (its token is single-use, so it is not checked
        // here as well); otherwise the site's own reCAPTCHA settings apply.
        $apiCaptcha = $this->forms->hasApiCaptcha($form);
        $recaptchaConfig = config('ominity.forms.recaptcha');
        if (! $apiCaptcha && $recaptchaConfig['enabled']) {
            $this->validateRecaptcha($request, $recaptchaConfig);
        }

        $this->validationService->validate($request, $form);

        $data = $request->except('_token', '_form', '_locale', 'g-recaptcha-response');

        foreach ($form->fields as $field) {
            if ($field->type == FieldType::METADATA) {
                $fieldKey = $field->name;
                if (! isset($data[$fieldKey])) {
                    $data[$fieldKey] = [];
                }

                foreach ((array) ($field->options ?? []) as $option) {
                    $option = is_object($option) ? ($option->value ?? null) : $option;

                    switch ($option) {
                        case 'ip_address':
                            $data[$fieldKey]['ip_address'] = $request->ip();
                            break;
                        case 'user_agent':
                            $data[$fieldKey]['user_agent'] = $request->header('User-Agent');
                            break;
                        case 'referrer':
                            $data[$fieldKey]['referrer'] = $request->headers->get('referer');
                            break;
                        case 'locale':
                            $data[$fieldKey]['locale'] = app()->getLocale();
                            break;
                    }
                }
            }
        }

        try {
            foreach ($form->fields as $field) {
                if ($field->type == FieldType::FILE && $request->hasFile($field->name)) {
                    $files = $request->file($field->name);
                    $data[$field->name] = is_array($files)
                        ? array_map(fn (UploadedFile $file) => $this->forms->upload($form->id, $field->name, $file), $files)
                        : $this->forms->upload($form->id, $field->name, $files);
                }
            }

            $recaptchaToken = $request->input('g-recaptcha-response');

            $this->forms->submit($form->id, $data, $apiCaptcha && is_string($recaptchaToken) ? $recaptchaToken : null);

            if ($request->ajax()) {
                return response()->json(['success' => true, 'message' => __('ominity::forms.success')]);
            }

            return redirect()->back()->with('success', __('ominity::forms.success'));
        } catch (\Exception $e) {
            Log::error($e->getMessage(), ['exception' => $e]);

            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => __('ominity::forms.error')]);
            }

            return redirect()->back()->with('error', __('ominity::forms.error'));
        }
    }

    protected function validateRecaptcha(Request $request, array $config)
    {
        $token = $request->input('g-recaptcha-response');

        if (! $token) {
            abort(422, __('ominity::forms.recaptcha_missing'));
        }

        $driver = $config['driver'] ?? 'classic';
        if ($driver === 'enterprise') {
            $this->validateEnterpriseRecaptcha($request, $config, $token);

            return;
        }

        $this->validateClassicRecaptcha($request, $config, $token);
    }

    protected function validateClassicRecaptcha(Request $request, array $config, string $token): void
    {
        $response = Http::asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
            'secret' => $config['secret_key'],
            'response' => $token,
            'remoteip' => $request->ip(),
        ]);

        $result = $response->json();

        if (empty($result['success'])) {
            abort(422, __('ominity::forms.recaptcha_failed'));
        }

        if ($config['version'] === 'v3') {
            $expectedAction = $this->resolveRecaptchaAction($config);
            $actualAction = trim((string) ($result['action'] ?? ''));
            if ($expectedAction !== '' && $actualAction !== '' && $actualAction !== $expectedAction) {
                abort(422, __('ominity::forms.recaptcha_failed'));
            }

            $score = (float) ($result['score'] ?? 0);
            $threshold = (float) ($config['score'] ?? 0.5);

            if ($score < $threshold) {
                abort(422, __('ominity::forms.recaptcha_low_score'));
            }
        }
    }

    protected function validateEnterpriseRecaptcha(Request $request, array $config, string $token): void
    {
        $projectId = trim((string) data_get($config, 'enterprise.project_id', ''));
        $apiKey = trim((string) data_get($config, 'enterprise.api_key', ''));
        $siteKey = trim((string) ($config['site_key'] ?? ''));

        if ($projectId === '' || $apiKey === '' || $siteKey === '') {
            throw new \RuntimeException(
                'reCAPTCHA Enterprise is enabled, but OMINITY_FORMS_RECAPTCHA_SITE_KEY, '
                .'OMINITY_FORMS_RECAPTCHA_ENTERPRISE_PROJECT_ID, or '
                .'OMINITY_FORMS_RECAPTCHA_ENTERPRISE_API_KEY is missing.'
            );
        }

        $expectedAction = $this->resolveRecaptchaAction($config);
        $event = array_filter([
            'token' => $token,
            'siteKey' => $siteKey,
            'expectedAction' => $expectedAction,
            'userAgent' => $request->userAgent(),
            'userIpAddress' => $request->ip(),
        ], static fn ($value) => $value !== null && $value !== '');

        $response = Http::withQueryParameters([
            'key' => $apiKey,
        ])->post("https://recaptchaenterprise.googleapis.com/v1/projects/{$projectId}/assessments", [
            'event' => $event,
        ]);

        if (! $response->successful()) {
            abort(422, __('ominity::forms.recaptcha_failed'));
        }

        $result = $response->json();
        if (! data_get($result, 'tokenProperties.valid')) {
            abort(422, __('ominity::forms.recaptcha_failed'));
        }

        $actualAction = trim((string) data_get($result, 'tokenProperties.action', ''));
        if ($expectedAction !== '' && $actualAction !== '' && $actualAction !== $expectedAction) {
            abort(422, __('ominity::forms.recaptcha_failed'));
        }

        if (($config['version'] ?? 'v2') === 'v3') {
            $score = (float) data_get($result, 'riskAnalysis.score', 0);
            $threshold = (float) ($config['score'] ?? 0.5);

            if ($score < $threshold) {
                abort(422, __('ominity::forms.recaptcha_low_score'));
            }
        }
    }

    protected function resolveRecaptchaAction(array $config): string
    {
        $action = trim((string) ($config['action'] ?? 'submit'));

        return $action !== '' ? $action : 'submit';
    }
}
