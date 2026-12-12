<?php

namespace Ominity\Laravel;

use Illuminate\Http\Client\ConnectionException as LaravelConnectionException;
use Illuminate\Support\Facades\Http;
use Ominity\Api\Client\ConnectionException;
use Ominity\Api\HttpAdapter\HttpResponse;
use Ominity\Api\HttpAdapter\ResponseAwareHttpAdapterInterface;

/**
 * Sends the SDK's requests through Laravel's HTTP client, so `Http::fake()` works in tests and the application's
 * HTTP middleware (logging, retries you add) applies.
 */
class OminityLaravelHttpClientAdapter implements ResponseAwareHttpAdapterInterface
{
    public function __construct(protected int $timeout = 10) {}

    /**
     * @param  array<string, string>  $headers
     *
     * @throws ConnectionException
     */
    public function sendRequest(string $httpMethod, string $url, array $headers, ?string $httpBody): HttpResponse
    {
        $contentType = $headers['Content-Type'] ?? 'application/json';
        unset($headers['Content-Type']);

        $request = Http::withHeaders($headers)->timeout($this->timeout);

        if ($httpBody !== null) {
            $request = $request->withBody($httpBody, $contentType);
        }

        try {
            $response = $request->send($httpMethod, $url);
        } catch (LaravelConnectionException $exception) {
            throw new ConnectionException('Unable to reach the Ominity API: '.$exception->getMessage(), $exception);
        }

        return new HttpResponse($response->status(), $response->headers(), $response->body());
    }

    public function versionString(): string
    {
        return 'Laravel/HttpClient';
    }
}
