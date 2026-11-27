<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Client;

use JsonException;
use SyliusGutenbrPlugin\Client\Exception\AuthenticationException;
use SyliusGutenbrPlugin\Client\Exception\GutenbrApiException;
use SyliusGutenbrPlugin\Client\Exception\NotFoundException;
use SyliusGutenbrPlugin\Client\Exception\RateLimitException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class GutenbrClient implements GutenbrClientInterface
{
    private readonly HttpClientInterface $httpClient;

    private string $baseUri;

    public function __construct(
        ?HttpClientInterface $httpClient = null,
        private ?string $apiKey = null,
        string $baseUri = self::DEFAULT_BASE_URI,
    ) {
        $this->httpClient = $httpClient ?? HttpClient::create();
        $this->baseUri = rtrim($baseUri, '/');
    }

    public function withApiKey(string $apiKey): self
    {
        $clone = clone $this;
        $clone->apiKey = $apiKey;

        return $clone;
    }

    public function withBaseUri(string $baseUri): self
    {
        $clone = clone $this;
        $clone->baseUri = rtrim($baseUri, '/');

        return $clone;
    }

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function getBaseUri(): string
    {
        return $this->baseUri;
    }

    public function getBrandIdentity(): array
    {
        return $this->request('GET', '/api/v1/brand-identity/');
    }

    public function updateBrandIdentity(array $data): array
    {
        return $this->request('PATCH', '/api/v1/brand-identity/', [
            'json' => $data,
        ]);
    }

    public function getConsumptions(?string $from = null, ?string $to = null, ?int $page = null): array
    {
        return $this->request('GET', '/api/v1/consumptions/', [
            'query' => [
                'from' => $from,
                'to' => $to,
                'page' => $page,
            ],
        ]);
    }

    public function getConsumption(int $id): array
    {
        return $this->request('GET', sprintf('/api/v1/consumptions/%d/', $id));
    }

    public function getBalance(): array
    {
        return $this->request('GET', '/api/v1/consumptions/balance/');
    }

    public function getLanguages(): array
    {
        return $this->request('GET', '/api/v1/languages/');
    }

    public function getOrders(?string $from = null, ?string $to = null, ?int $page = null): array
    {
        return $this->request('GET', '/api/v1/orders/', [
            'query' => [
                'from' => $from,
                'to' => $to,
                'page' => $page,
            ],
        ]);
    }

    public function getOrder(string $number): array
    {
        return $this->request('GET', sprintf('/api/v1/orders/%s/', rawurlencode($number)));
    }

    public function getServices(): array
    {
        return $this->request('GET', '/api/v1/services/');
    }

    public function getService(string $code): array
    {
        return $this->request('GET', sprintf('/api/v1/services/%s/', rawurlencode($code)));
    }

    public function generate(string $serviceCode, array $payload, ?string $writer = null): array
    {
        return $this->request(
            'POST',
            sprintf('/api/v1/services/%s/generate/', rawurlencode($serviceCode)),
            ['json' => $this->prepareGenerationPayload($payload, $writer)],
        );
    }

    public function generateAsync(string $serviceCode, array $payload, ?string $writer = null): array
    {
        return $this->request(
            'POST',
            sprintf('/api/v1/services/%s/generate/async/', rawurlencode($serviceCode)),
            ['json' => $this->prepareGenerationPayload($payload, $writer)],
        );
    }

    public function evaluateQuality(string $serviceCode, array $payload, ?string $writer = null): array
    {
        return $this->request(
            'POST',
            sprintf('/api/v1/services/%s/quality/', rawurlencode($serviceCode)),
            ['json' => $this->prepareGenerationPayload($payload, $writer)],
        );
    }

    public function getWriters(): array
    {
        return $this->request('GET', '/api/v1/writers/');
    }

    public function getWriter(string $code): array
    {
        return $this->request('GET', sprintf('/api/v1/writers/%s/', rawurlencode($code)));
    }

    public function getWritings(?string $from = null, ?string $to = null, ?int $page = null): array
    {
        return $this->request('GET', '/api/v1/writings/', [
            'query' => [
                'from' => $from,
                'to' => $to,
                'page' => $page,
            ],
        ]);
    }

    public function getWriting(int $id): array
    {
        return $this->request('GET', sprintf('/api/v1/writings/%d/', $id));
    }

    public function request(string $method, string $uri, array $options = []): array
    {
        if ($this->apiKey === null || trim($this->apiKey) === '') {
            throw new AuthenticationException('Gutenbr API key is not configured.');
        }

        $url = str_starts_with($uri, 'http://') || str_starts_with($uri, 'https://')
            ? $uri
            : $this->baseUri . '/' . ltrim($uri, '/');

        $headers = array_merge(
            [
                'Accept' => 'application/json',
                'Authorization' => 'Api-Key ' . $this->apiKey,
            ],
            $options['headers'] ?? [],
        );

        $requestOptions = $options;
        $requestOptions['headers'] = $headers;

        if (isset($requestOptions['query']) && is_array($requestOptions['query'])) {
            $requestOptions['query'] = array_filter(
                $requestOptions['query'],
                static fn (mixed $value): bool => $value !== null && $value !== '',
            );
        }

        try {
            $response = $this->httpClient->request($method, $url, $requestOptions);
            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new GutenbrApiException(
                sprintf('Transport error communicating with Gutenbr API: %s', $e->getMessage()),
                0,
                null,
                $e,
            );
        }

        $data = null;
        if ($content !== '') {
            try {
                /** @var mixed $data */
                $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                if ($statusCode >= 400) {
                    $this->handleErrorResponse($statusCode, null, $content);
                }

                throw new GutenbrApiException(
                    sprintf('Invalid JSON response from Gutenbr API: %s', $e->getMessage()),
                    $statusCode,
                    null,
                    $e,
                );
            }
        }

        if ($statusCode >= 400) {
            $this->handleErrorResponse($statusCode, is_array($data) ? $data : null, $content);
        }

        if (is_array($data)) {
            return $data;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function prepareGenerationPayload(array $payload, ?string $writer = null): array
    {
        if (isset($payload['fields']) && is_array($payload['fields'])) {
            $extra = array_diff_key($payload, ['fields' => true, 'writer' => true]);
            if ($extra !== []) {
                throw new \InvalidArgumentException(sprintf('Unsupported generation envelope parameters: %s', implode(', ', array_keys($extra))));
            }

            $body = ['fields' => $payload['fields']];
            if (array_key_exists('writer', $payload)) {
                $body['writer'] = $payload['writer'];
            }
        } else {
            $body = ['fields' => $payload];
        }

        if ($writer !== null) {
            $body['writer'] = $writer;
        }

        return $body;
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function handleErrorResponse(int $statusCode, ?array $data, string $rawContent): never
    {
        $message = $this->extractErrorMessage($data, $rawContent, $statusCode);

        match ($statusCode) {
            401, 403 => throw new AuthenticationException($message, $statusCode, $data),
            404 => throw new NotFoundException($message, $statusCode, $data),
            429 => throw new RateLimitException($message, $statusCode, $data),
            default => throw new GutenbrApiException($message, $statusCode, $data),
        };
    }

    /**
     * @param array<string, mixed>|null $data
     */
    private function extractErrorMessage(?array $data, string $rawContent, int $statusCode): string
    {
        if ($data !== null) {
            if (isset($data['detail']) && is_string($data['detail'])) {
                return $data['detail'];
            }
            if (isset($data['message']) && is_string($data['message'])) {
                return $data['message'];
            }
            if (isset($data['error']) && is_string($data['error'])) {
                return $data['error'];
            }
            if (isset($data['non_field_errors']) && is_array($data['non_field_errors'])) {
                return implode(' ', array_map('strval', $data['non_field_errors']));
            }
        }

        if ($rawContent !== '') {
            return sprintf('Gutenbr API request failed with status %d: %s', $statusCode, substr($rawContent, 0, 255));
        }

        return sprintf('Gutenbr API request failed with HTTP status %d.', $statusCode);
    }
}
