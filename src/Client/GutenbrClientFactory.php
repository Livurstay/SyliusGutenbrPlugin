<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Client;

use Symfony\Contracts\HttpClient\HttpClientInterface;

final class GutenbrClientFactory implements GutenbrClientFactoryInterface
{
    public function __construct(
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly string $defaultBaseUri = GutenbrClientInterface::DEFAULT_BASE_URI,
    ) {
    }

    public function createClient(string $apiKey, ?string $baseUri = null): GutenbrClientInterface
    {
        return new GutenbrClient(
            $this->httpClient,
            $apiKey,
            $baseUri ?? $this->defaultBaseUri,
        );
    }
}
