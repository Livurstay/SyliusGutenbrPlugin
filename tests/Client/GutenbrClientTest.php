<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Client;

use PHPUnit\Framework\TestCase;
use SyliusGutenbrPlugin\Client\Exception\AuthenticationException;
use SyliusGutenbrPlugin\Client\Exception\GutenbrApiException;
use SyliusGutenbrPlugin\Client\Exception\NotFoundException;
use SyliusGutenbrPlugin\Client\Exception\RateLimitException;
use SyliusGutenbrPlugin\Client\GutenbrClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class GutenbrClientTest extends TestCase
{
    public function testThrowsExceptionWhenApiKeyIsMissing(): void
    {
        $client = new GutenbrClient();

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Gutenbr API key is not configured.');

        $client->getBalance();
    }

    public function testThrowsExceptionWhenApiKeyIsEmpty(): void
    {
        $client = new GutenbrClient(null, '   ');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Gutenbr API key is not configured.');

        $client->getBalance();
    }

    public function testWithApiKeyAndWithBaseUriReturnNewInstance(): void
    {
        $client = new GutenbrClient(null, 'key-1', 'https://example.com');
        $newClient = $client->withApiKey('key-2')->withBaseUri('https://custom.gutenbr.fr/');

        self::assertSame('key-1', $client->getApiKey());
        self::assertSame('https://example.com', $client->getBaseUri());

        self::assertSame('key-2', $newClient->getApiKey());
        self::assertSame('https://custom.gutenbr.fr', $newClient->getBaseUri());
    }

    public function testGetBrandIdentity(): void
    {
        $expected = [['brand_name' => 'My Brand']];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($expected): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/brand-identity/', $url);
            self::assertContains('Authorization: Api-Key sk_test_123', $options['headers']);
            self::assertContains('Accept: application/json', $options['headers']);

            return new MockResponse(json_encode($expected, \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getBrandIdentity();

        self::assertSame($expected, $result);
    }

    public function testUpdateBrandIdentity(): void
    {
        $payload = ['brand_name' => 'Updated Brand'];
        $expected = [['brand_name' => 'Updated Brand']];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($expected, $payload): ResponseInterface {
            self::assertSame('PATCH', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/brand-identity/', $url);
            self::assertSame(json_encode($payload), $options['body']);

            return new MockResponse(json_encode($expected, \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->updateBrandIdentity($payload);

        self::assertSame($expected, $result);
    }

    public function testGetConsumptions(): void
    {
        $expected = ['count' => 1, 'results' => [['id' => 10, 'credits' => 5]]];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($expected): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertStringStartsWith('https://app.gutenbr.fr/api/v1/consumptions/?', $url);
            self::assertStringContainsString('from=2026-01-01', $url);
            self::assertStringContainsString('to=2026-01-31', $url);
            self::assertStringContainsString('page=2', $url);

            return new MockResponse(json_encode($expected, \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getConsumptions('2026-01-01', '2026-01-31', 2);

        self::assertSame($expected, $result);
    }

    public function testGetConsumption(): void
    {
        $expected = ['id' => 42, 'credits' => 3];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/consumptions/42/', $url);

            return new MockResponse(json_encode(['id' => 42, 'credits' => 3], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getConsumption(42);

        self::assertSame($expected, $result);
    }

    public function testGetBalance(): void
    {
        $expected = ['credits_remaining' => 120];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/consumptions/balance/', $url);

            return new MockResponse(json_encode(['credits_remaining' => 120], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getBalance();

        self::assertSame($expected, $result);
    }

    public function testGetLanguages(): void
    {
        $expected = [['code' => 'FR', 'name' => 'Français']];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/languages/', $url);

            return new MockResponse(json_encode([['code' => 'FR', 'name' => 'Français']], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getLanguages();

        self::assertSame($expected, $result);
    }

    public function testGetOrders(): void
    {
        $expected = ['count' => 1, 'results' => []];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/orders/', $url);

            return new MockResponse(json_encode(['count' => 1, 'results' => []], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getOrders();

        self::assertSame($expected, $result);
    }

    public function testGetOrder(): void
    {
        $expected = ['number' => 'CMD123', 'amount' => 100];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/orders/CMD123/', $url);

            return new MockResponse(json_encode(['number' => 'CMD123', 'amount' => 100], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getOrder('CMD123');

        self::assertSame($expected, $result);
    }

    public function testGetServices(): void
    {
        $expected = [['code' => 'DESC01', 'name' => 'Fiche Produit']];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/services/', $url);

            return new MockResponse(json_encode([['code' => 'DESC01', 'name' => 'Fiche Produit']], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getServices();

        self::assertSame($expected, $result);
    }

    public function testGetService(): void
    {
        $expected = ['code' => 'DESC01', 'name' => 'Fiche Produit'];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/services/DESC01/', $url);

            return new MockResponse(json_encode(['code' => 'DESC01', 'name' => 'Fiche Produit'], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getService('DESC01');

        self::assertSame($expected, $result);
    }

    public function testGenerateWithDirectFieldsAndWriter(): void
    {
        $fields = ['designation' => 'iPad Air 13', 'brand' => 'Apple', 'lang' => 'fr'];
        $expected = [['result' => 'Generated text']];

        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($fields, $expected): ResponseInterface {
            self::assertSame('POST', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/services/DESC01/generate/', $url);

            $decoded = json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame([
                'fields' => $fields,
                'writer' => 'WR01',
            ], $decoded);

            return new MockResponse(json_encode($expected, \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->generate('DESC01', $fields, 'WR01');

        self::assertSame($expected, $result);
    }

    public function testGenerateAsync(): void
    {
        $payload = [
            'fields' => ['designation' => 'iPad Air 13'],
            'writer' => 'WR02',
        ];
        $expected = ['job_id' => '123e4567-e89b-12d3-a456-426614174000'];

        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($payload, $expected): ResponseInterface {
            self::assertSame('POST', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/services/DESC01/generate/async/', $url);

            $decoded = json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame($payload, $decoded);

            return new MockResponse(json_encode($expected, \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->generateAsync('DESC01', $payload);

        self::assertSame($expected, $result);
    }

    public function testEvaluateQuality(): void
    {
        $fields = ['designation' => 'iPad Air 13'];
        $expected = [['quality_score' => 95]];

        $mockHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($fields, $expected): ResponseInterface {
            self::assertSame('POST', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/services/DESC01/quality/', $url);

            $decoded = json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame(['fields' => $fields], $decoded);

            return new MockResponse(json_encode($expected, \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->evaluateQuality('DESC01', $fields);

        self::assertSame($expected, $result);
    }

    public function testGenerationRejectsAdditionalEnvelopeParameters(): void
    {
        foreach (['generate', 'generateAsync', 'evaluateQuality'] as $method) {
            $httpClient = new MockHttpClient();
            $client = new GutenbrClient($httpClient, 'sk_test_123');

            try {
                $client->$method('DESC01', ['fields' => ['designation' => 'Product'], 'extra' => 'unexpected']);
                self::fail('Additional envelope parameters must be rejected.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('extra', $exception->getMessage());
                self::assertSame(0, $httpClient->getRequestsCount());
            }
        }
    }

    public function testExplicitWriterOverridesEnvelopeWriter(): void
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            self::assertSame(['fields' => ['designation' => 'Product'], 'writer' => 'WR02'], json_decode($options['body'], true, 512, \JSON_THROW_ON_ERROR));

            return new MockResponse('{}');
        });
        $client = new GutenbrClient($httpClient, 'sk_test_123');

        $client->generate('DESC01', ['fields' => ['designation' => 'Product'], 'writer' => 'WR01'], 'WR02');
    }

    public function testGetWriters(): void
    {
        $expected = [['code' => 'WR01', 'name' => 'Standard Writer']];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/writers/', $url);

            return new MockResponse(json_encode([['code' => 'WR01', 'name' => 'Standard Writer']], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getWriters();

        self::assertSame($expected, $result);
    }

    public function testGetWriter(): void
    {
        $expected = ['code' => 'WR01', 'name' => 'Standard Writer'];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/writers/WR01/', $url);

            return new MockResponse(json_encode(['code' => 'WR01', 'name' => 'Standard Writer'], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getWriter('WR01');

        self::assertSame($expected, $result);
    }

    public function testGetWritings(): void
    {
        $expected = ['count' => 1, 'results' => [['id' => 1]]];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/writings/', $url);

            return new MockResponse(json_encode(['count' => 1, 'results' => [['id' => 1]]], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getWritings();

        self::assertSame($expected, $result);
    }

    public function testGetWriting(): void
    {
        $expected = ['id' => 99, 'cost' => 3];
        $mockHttpClient = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            self::assertSame('GET', $method);
            self::assertSame('https://app.gutenbr.fr/api/v1/writings/99/', $url);

            return new MockResponse(json_encode(['id' => 99, 'cost' => 3], \JSON_THROW_ON_ERROR));
        });

        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');
        $result = $client->getWriting(99);

        self::assertSame($expected, $result);
    }

    public function testThrowsAuthenticationExceptionOn401(): void
    {
        $mockHttpClient = new MockHttpClient(new MockResponse(json_encode(['detail' => 'Invalid API key.'], \JSON_THROW_ON_ERROR), ['http_code' => 401]));
        $client = new GutenbrClient($mockHttpClient, 'invalid_key');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid API key.');

        try {
            $client->getBalance();
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->getStatusCode());
            self::assertSame(['detail' => 'Invalid API key.'], $e->getResponseBody());

            throw $e;
        }
    }

    public function testThrowsNotFoundExceptionOn404(): void
    {
        $mockHttpClient = new MockHttpClient(new MockResponse(json_encode(['detail' => 'Service not found.'], \JSON_THROW_ON_ERROR), ['http_code' => 404]));
        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Service not found.');

        try {
            $client->getService('UNKNOWN');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->getStatusCode());
            self::assertSame(['detail' => 'Service not found.'], $e->getResponseBody());

            throw $e;
        }
    }

    public function testThrowsRateLimitExceptionOn429(): void
    {
        $mockHttpClient = new MockHttpClient(new MockResponse(json_encode(['detail' => 'Too many requests.'], \JSON_THROW_ON_ERROR), ['http_code' => 429]));
        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');

        $this->expectException(RateLimitException::class);
        $this->expectExceptionMessage('Too many requests.');

        try {
            $client->getBalance();
        } catch (RateLimitException $e) {
            self::assertSame(429, $e->getStatusCode());
            self::assertSame(['detail' => 'Too many requests.'], $e->getResponseBody());

            throw $e;
        }
    }

    public function testThrowsGutenbrApiExceptionOn500(): void
    {
        $mockHttpClient = new MockHttpClient(new MockResponse('Internal server error', ['http_code' => 500]));
        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');

        $this->expectException(GutenbrApiException::class);
        $this->expectExceptionMessage('Gutenbr API request failed with status 500: Internal server error');

        $client->getBalance();
    }

    public function testThrowsGutenbrApiExceptionOnInvalidJson(): void
    {
        $mockHttpClient = new MockHttpClient(new MockResponse('Not a JSON string', ['http_code' => 200]));
        $client = new GutenbrClient($mockHttpClient, 'sk_test_123');

        $this->expectException(GutenbrApiException::class);
        $this->expectExceptionMessage('Invalid JSON response from Gutenbr API');

        $client->getBalance();
    }
}
