<?php

namespace Ominity\Laravel\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Channel\ChannelClient;
use Ominity\Api\Channel\Endpoints\Modules\FormsEndpoint;
use Ominity\Api\Client\ApiException;
use Ominity\Api\Client\Resource;
use Ominity\Laravel\Support\Objects;

/**
 * Forms of the Forms module on the Channel API (`extensions/forms/{form}`, `extensions/forms/{form}/submissions`, `extensions/forms/{form}/uploads`).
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
     * Turns a form as the API answers it into the object the views read; fields come from `_embedded.formFields`.
     *
     * @param  resource|array<string, mixed>|object  $form
     */
    public function toObject(array|object $form): object
    {
        $data = Objects::toArray($form);
        $fields = $data['_embedded']['formFields'] ?? [];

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
        return $this->ominity->forms->submit($formId, $data, $recaptchaToken);
    }

    /**
     * Uploads a file for a file field: asks the API for a presigned upload (`extensions/forms/{form}/uploads`), `PUT`s the file
     * to its `url` with its `headers`, and returns the field's answer for {@see submit()}:
     * `{key, filename, mimeType, size}`.
     *
     * @return array{key: string, filename: string, mimeType: string, size: int}
     *
     * @throws ApiException When the API refuses the file (type, size, too many uploads).
     * @throws \RuntimeException When the upload itself fails.
     */
    public function upload(int|string $formId, string $field, UploadedFile $file): array
    {
        $mimeType = $file->getMimeType() ?: 'application/octet-stream';

        $upload = $this->ominity->forms->createUpload(
            $formId,
            $field,
            $file->getClientOriginalName(),
            $mimeType,
            (int) $file->getSize(),
        );

        $url = $upload->get('url');

        if (! is_string($url) || $url === '') {
            throw new \RuntimeException('The API answered no upload URL for the file field.');
        }

        $headers = is_array($upload->get('headers')) ? $upload->get('headers') : [];
        $contentType = $headers['Content-Type'] ?? $mimeType;

        $response = Http::withHeaders($headers)
            ->withBody((string) file_get_contents($file->getRealPath()), is_string($contentType) ? $contentType : $mimeType)
            ->send(strtoupper((string) ($upload->get('method') ?? 'PUT')), $url);

        if ($response->failed()) {
            throw new \RuntimeException("Uploading the file for '{$field}' failed with status {$response->status()}.");
        }

        return FormsEndpoint::fileAnswer($upload);
    }
}
