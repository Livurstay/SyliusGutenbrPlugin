<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Client;

use PHPUnit\Framework\TestCase;
use SyliusGutenbrPlugin\Client\GutenbrClient;
use SyliusGutenbrPlugin\Client\GutenbrClientFactory;
use SyliusGutenbrPlugin\Client\GutenbrClientInterface;
use Symfony\Component\HttpClient\MockHttpClient;

final class GutenbrClientFactoryTest extends TestCase
{
    public function testCreatesClientWithDefaultBaseUri(): void
    {
        $mockHttpClient = new MockHttpClient();
        $factory = new GutenbrClientFactory($mockHttpClient);

        $client = $factory->createClient('sk_test_123');

        self::assertInstanceOf(GutenbrClient::class, $client);
        self::assertSame('sk_test_123', $client->getApiKey());
        self::assertSame(GutenbrClientInterface::DEFAULT_BASE_URI, $client->getBaseUri());
    }

    public function testCreatesClientWithCustomBaseUri(): void
    {
        $mockHttpClient = new MockHttpClient();
        $factory = new GutenbrClientFactory($mockHttpClient, 'https://default.gutenbr.fr');

        $client = $factory->createClient('sk_test_456', 'https://custom.gutenbr.fr/');

        self::assertInstanceOf(GutenbrClient::class, $client);
        self::assertSame('sk_test_456', $client->getApiKey());
        self::assertSame('https://custom.gutenbr.fr', $client->getBaseUri());
    }
}
