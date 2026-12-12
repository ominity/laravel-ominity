<?php

namespace Ominity\Laravel\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Api\Client\ApiException;
use Ominity\Api\Client\Resource;
use Ominity\Laravel\Support\Objects;

/**
 * Forms of the Forms module on the Channel API (`forms/{form}`, `forms/{form}/submissions`, `forms/{form}/uploads`).
 *
 * Forms are handed to views as plain objects (`$form->fields[0]->validation->isRequired`), cached per language.
 */
class OminityFormService
{
    /**
     * The form field type of a captcha the API checks itself (its own keys, per form).
     */
    public const FIELD_TYPE_RECAPTCHA = 'recaptcha';

    /**
     * @param  array<string, mixed>  $config  `ominity.forms`
     */
    public function __construct(
        protected ChannelClient $ominity,
        protected array $config,
    ) {}

    /**
     * A published form with its fields in order, as an object with `fields` (a list of field objects).
     *
     * @throws ApiException
     */
    public function get(int|string $formId): object
    {
        $fetch = fn (): array => $this->ominity->forms->get($formId, ['include' => 'fields'])->toArray();

        $cache = $this->config['cache'] ?? [];
        $data = ($cache['enabled'] ?? false)
            ? Cache::store($cache['store'] ?? null)->remember('forms-data-'.$formId.'-'.app()->getLocale(), $cache['expiration'] ?? 3600, $fetch)
            : $fetch();

        return $this->toObject($data);
    }

    /**
     * Turns a form as the API answers it into the object the views read; fields come from `_embedded.form_fields`.
     *
     * @param  resource|array<string, mixed>|object  $form
     */
    public function toObject(array|object $form): object
    {
        $data = Objects::toArray($form);
        $fields = $data['_embedded']['form_fields'] ?? $data['_embedded']['fields'] ?? $data['fields'] ?? [];

        $object = Objects::object($data);
        $object->fields = array_values(array_map(fn ($field) => Objects::object($field), is_array($fields) ? $fields : []));

        return $object;
    }

    /**
     * Whether the form has a captcha field the API checks itself.
     */
    public function hasApiCaptcha(object $form): bool
    {
        foreach ($form->fields ?? [] as $field) {
            if (($field->type ?? null) === self::FIELD_TYPE_RECAPTCHA) {
                return true;
            }
        }

        return false;
    }

    /**
     * Submits the answers (field name => answer). The submission belongs to the signed-in user, if any; the API
     * limits submissions per visitor and checks a form captcha against the visitor's IP address.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ApiException
     */
    public function submit(int|string $formId, array $data, ?string $recaptchaToken = null): Resource
    {
        return $this->ominity->forms->submit($formId, array_filter([
            'data' => $data,
            'recaptchaToken' => $recaptchaToken,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * Uploads a file for a file field: asks the API for a presigned upload, sends the file there and returns the
     * reference to submit as the field's answer.
     *
     * @throws ApiException
     * @throws \RuntimeException When the upload itself fails.
     */
    public function upload(int|string $formId, string $field, UploadedFile $file): mixed
    {
        $upload = $this->ominity->forms->createUpload($formId, [
            'field' => $field,
            'filename' => $file->getClientOriginalName(),
            'contentType' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
        ]);

        $url = $upload->get('url') ?? $upload->get('uploadUrl') ?? $upload->link('upload');

        if (! is_string($url) || $url === '') {
            throw new \RuntimeException('The API answered no upload URL for the file field.');
        }

        $headers = $upload->get('headers');
        $method = strtoupper((string) ($upload->get('method') ?? 'PUT'));

        $response = Http::withHeaders(is_array($headers) ? $headers : [])
            ->withBody((string) file_get_contents($file->getRealPath()), $file->getMimeType() ?: 'application/octet-stream')
            ->send($method, $url);

        if ($response->failed()) {
            throw new \RuntimeException("Uploading the file for '{$field}' failed with status {$response->status()}.");
        }

        foreach (['reference', 'id', 'key', 'path'] as $reference) {
            if ($upload->get($reference) !== null) {
                return $upload->get($reference);
            }
        }

        return $upload->toArray();
    }
}
