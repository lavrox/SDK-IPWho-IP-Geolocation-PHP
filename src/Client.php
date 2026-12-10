<?php

namespace IpWho\SDK;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Uri;
use IpWho\SDK\Exception\APIResponseException;
use IpWho\SDK\Exception\InvalidIPException;
use IpWho\SDK\Exception\RateLimitException;
use IpWho\SDK\Models\IpGeoResponse;

class Client
{
    private const DEFAULT_BASE_URL = 'https://api.ipwho.org';

    /** @var string */
    private $apiKey;

    /** @var Uri|null */
    private $baseUrl;

    /** @var float|null */
    private $timeout;

    /** @var HttpClient */
    private $http;

    /**
     * @param string      $apiKey    Your IPWho API key (required).
     * @param array       $options
     * @param string|null $options['baseUrl']  Override base URL.
     * @param float       $options['timeout']  Request timeout in seconds (default 30).
     * @param HttpClient|null $httpClient      Inject a custom Guzzle client.
     */
    public function __construct(string $apiKey, array $options = [], ?HttpClient $httpClient = null)
    {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new APIResponseException('apiKey is required');
        }
        // The key is sent in a header. Reject it here, without repeating it,
        // rather than let the HTTP library quote it in an error message.
        if (preg_match('/[^\x20-\x7e]/', $apiKey)) {
            throw new APIResponseException('apiKey contains characters that are not allowed');
        }
        $this->apiKey  = $apiKey;
        $baseUrl = $options['baseUrl'] ?? ($httpClient === null ? self::DEFAULT_BASE_URL : null);
        $this->baseUrl = $baseUrl === null ? null : new Uri($baseUrl);
        $this->timeout = $options['timeout'] ?? null;
        $this->http    = $httpClient ?? new HttpClient([
            'timeout'  => 30.0,
            'headers'  => [
                'Accept'     => 'application/json',
                'User-Agent' => 'ipwho-php-sdk/3.0.0',
            ],
        ]);
    }

    // ── public API ──────────────────────────────────────────────────

    /**
     * Look up geolocation for a specific IPv4 or IPv6 address.
     *
     * @param string        $ip
     * @param array         $options
     * @param string        $options['format']  json|xml|csv (default json)
     * @param string|null   $options['get']     Comma-separated fields filter
     * @return IpGeoResponse
     * @throws InvalidIPException       – 404
     * @throws RateLimitException       – 429
     * @throws APIResponseException     – other errors
     */
    public function lookup(string $ip, array $options = []): IpGeoResponse
    {
        $params = $this->buildParams($options);
        return $this->get('/ip/' . rawurlencode($ip), $params, $options['format'] ?? 'json');
    }

    /**
     * Look up geolocation for the caller's own IP address.
     *
     * @param array         $options
     * @param string        $options['format']  json|xml|csv (default json)
     * @param string|null   $options['get']     Comma-separated fields filter
     * @return IpGeoResponse
     * @throws APIResponseException
     */
    public function me(array $options = []): IpGeoResponse
    {
        $params = $this->buildParams($options);
        return $this->get('/me', $params, $options['format'] ?? 'json');
    }

    /**
     * Batch-lookup multiple IP addresses.
     *
     * @param string[] $ips  List of IPv4 or IPv6 addresses.
     * @return IpGeoResponse  Response with data.responseArray of IpGeoResponse, one per
     *                        address. Check each row's success and optional error
     *                        code. A failed flat row has only the ip in its data.
     * @throws APIResponseException
     */
    public function bulk(array $ips): IpGeoResponse
    {
        if (empty($ips)) {
            throw new APIResponseException('ips must not be empty');
        }
        $bulkParam = implode(',', $ips);
        return $this->get('/bulk/' . rawurlencode($bulkParam), [], 'json', true);
    }

    // ── internal ────────────────────────────────────────────────────

    /**
     * Build query params for lookup/me endpoints.
     * The API key is not a query parameter: it is sent in a request header.
     */
    private function buildParams(array $options): array
    {
        $params = [];
        $format = $options['format'] ?? 'json';
        if ($format !== 'json') {
            $params['format'] = $format;
        }
        if (!empty($options['get'])) {
            $params['get'] = $options['get'];
        }
        return $params;
    }

    /**
     * Execute GET request and parse response.
     */
    private function get(string $path, array $params, string $format, bool $bulk = false): IpGeoResponse
    {
        $uri = $this->baseUrl === null
            ? $path
            : $this->baseUrl->withPath(rtrim($this->baseUrl->getPath(), '/') . $path);
        $options = [
            'query'   => $params,
            'headers' => ['Authorization' => 'Bearer ' . $this->apiKey],
        ];
        if ($this->timeout !== null) {
            $options['timeout'] = $this->timeout;
        }
        try {
            $response = $this->http->request('GET', $uri, $options);
        } catch (GuzzleException $e) {
            if (!$e instanceof RequestException || !$e->hasResponse()) {
                // The original Guzzle exception can contain the request and its headers.
                throw new APIResponseException('Request failed: ' . $this->redact($e->getMessage()));
            }
            $response = $e->getResponse();
        }

        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();

        // Rate limit
        if ($statusCode === 429) {
            throw new RateLimitException($this->errorMessage($body), $statusCode);
        }

        // Not found
        if ($statusCode === 404) {
            throw new InvalidIPException($this->errorMessage($body), $statusCode);
        }

        // Other HTTP errors
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new APIResponseException("HTTP {$statusCode}: {$this->errorMessage($body)}", $statusCode);
        }

        // An endpoint can return a JSON envelope even when another format was requested.
        $isObject = substr(ltrim($body), 0, 1) === '{';
        if (strtolower($format) !== 'json' && !$isObject) {
            return new IpGeoResponse([
                'success' => true,
                'data'    => ['ip' => $body],
            ]);
        }

        // JSON success path
        $payload = json_decode($body, true);
        if (!$isObject || !is_array($payload)) {
            throw new APIResponseException('Invalid JSON response', $statusCode);
        }

        // Logical error in success=false
        if (isset($payload['success']) && $payload['success'] === false) {
            throw new APIResponseException($this->errorMessage($body, 'API returned success=false'), $statusCode);
        }

        $payload = $this->redactResponse($payload);
        if ($bulk) {
            $rows = $payload['data']['responseArray'] ?? null;
            if (!is_array($rows) || array_values($rows) !== $rows) {
                throw new APIResponseException('Invalid bulk response: expected a responseArray list', $statusCode);
            }
            foreach ($rows as $index => $row) {
                if (!is_array($row) || (isset($row['data']) && !is_array($row['data']))) {
                    throw new APIResponseException('Invalid bulk response row', $statusCode);
                }
                $payload['data']['responseArray'][$index] = $this->redactResponse($row);
            }
        }

        try {
            return IpGeoResponse::fromArray($payload);
        } catch (\TypeError $e) {
            throw new APIResponseException('Invalid JSON response data', $statusCode);
        }
    }

    /**
     * Best-effort extraction of error message.
     */
    private function errorMessage(string $body, ?string $fallback = null): string
    {
        $decoded = json_decode($body, true);
        $message = $decoded['message'] ?? null;
        $error = $decoded['error'] ?? null;
        if (is_string($message) && $message !== '') {
            if (is_string($error) && $error !== '' && $error !== $message) {
                $message = $error . ': ' . $message;
            }
            return $this->redact($message);
        }
        if (is_string($error) && $error !== '') {
            return $this->redact($error);
        }
        return $this->redact($fallback ?? ($body ?: 'Unknown API error'));
    }

    private function redactResponse(array $payload): array
    {
        foreach (['message', 'error'] as $field) {
            if (isset($payload[$field])) {
                $payload[$field] = is_string($payload[$field]) ? $this->redact($payload[$field]) : null;
            }
        }
        return $payload;
    }

    private function redact(string $value): string
    {
        return str_replace(
            [$this->apiKey, rawurlencode($this->apiKey), urlencode($this->apiKey)],
            '[redacted]',
            $value
        );
    }
}
