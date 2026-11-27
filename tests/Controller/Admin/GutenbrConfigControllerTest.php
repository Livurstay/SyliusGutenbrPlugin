<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use SyliusGutenbrPlugin\Client\GutenbrClientFactoryInterface;
use SyliusGutenbrPlugin\Client\GutenbrClientInterface;
use SyliusGutenbrPlugin\Controller\Admin\GutenbrConfigController;
use SyliusGutenbrPlugin\Entity\GutenbrConfig;
use SyliusGutenbrPlugin\Security\ApiKeyEncryptor;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class GutenbrConfigControllerTest extends TestCase
{
    public function testIndexRendersConfigurationsWithBalance(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $controller = new GutenbrConfigController($translator, $this->createMock(RepositoryInterface::class));

        $apiKeyEncryptor = new ApiKeyEncryptor('test_secret_key_32_bytes_long_!');
        $encryptedKey = $apiKeyEncryptor->encrypt('sk_test_123');

        $config = new GutenbrConfig();
        $ref = new \ReflectionProperty(GutenbrConfig::class, 'id');
        $ref->setValue($config, 1);
        $config->setApiKeyEncrypted($encryptedKey);

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())
            ->method('findBy')
            ->with([], ['id' => 'DESC'])
            ->willReturn([$config])
        ;

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('getRepository')
            ->with(GutenbrConfig::class)
            ->willReturn($repository)
        ;

        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())
            ->method('getBalance')
            ->willReturn(['credits_remaining' => 150])
        ;

        $clientFactory = $this->createMock(GutenbrClientFactoryInterface::class);
        $clientFactory->expects(self::once())
            ->method('createClient')
            ->with('sk_test_123')
            ->willReturn($client)
        ;

        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())
            ->method('render')
            ->with(
                '@SyliusGutenbrPlugin/admin/gutenbr_config/index.html.twig',
                [
                    'configurations' => [$config],
                    'balances' => [1 => ['credits_remaining' => 150]],
                ],
            )
            ->willReturn('<html>Config list</html>')
        ;

        $container = new Container();
        $container->set('twig', $twig);
        $controller->setContainer($container);

        $response = $controller->index($entityManager, $apiKeyEncryptor, $clientFactory);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('<html>Config list</html>', $response->getContent());
    }

    public function testIndexHandlesBalanceExceptionGracefully(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $controller = new GutenbrConfigController($translator, $this->createMock(RepositoryInterface::class));

        $apiKeyEncryptor = new ApiKeyEncryptor('test_secret_key_32_bytes_long_!');

        $config = new GutenbrConfig();
        $ref = new \ReflectionProperty(GutenbrConfig::class, 'id');
        $ref->setValue($config, 2);
        // Invalid ciphertext that will fail to decrypt
        $config->setApiKeyEncrypted('invalid_encrypted_data');

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())
            ->method('findBy')
            ->with([], ['id' => 'DESC'])
            ->willReturn([$config])
        ;

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('getRepository')
            ->with(GutenbrConfig::class)
            ->willReturn($repository)
        ;

        $clientFactory = $this->createMock(GutenbrClientFactoryInterface::class);

        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())
            ->method('render')
            ->with(
                '@SyliusGutenbrPlugin/admin/gutenbr_config/index.html.twig',
                self::callback(function (array $context) use ($config): bool {
                    return $context['configurations'] === [$config] &&
                        isset($context['balances'][2]['error']);
                }),
            )
            ->willReturn('<html>Config list error</html>')
        ;

        $container = new Container();
        $container->set('twig', $twig);
        $controller->setContainer($container);

        $response = $controller->index($entityManager, $apiKeyEncryptor, $clientFactory);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testLanguagesReturnsOnlyValidLanguageCodesAndNames(): void
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $configuration = new GutenbrConfig();
        $configuration->setApiKeyEncrypted($encryptor->encrypt('secret-api-key'));

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('find')
            ->with(GutenbrConfig::class, 12)
            ->willReturn($configuration)
        ;

        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())
            ->method('getLanguages')
            ->willReturn(['results' => [
                ['code' => 'FR', 'name' => 'Français'],
                ['code' => 'EN'],
                ['name' => 'Invalid'],
            ]])
        ;

        $clientFactory = $this->createMock(GutenbrClientFactoryInterface::class);
        $clientFactory->expects(self::once())
            ->method('createClient')
            ->with('secret-api-key')
            ->willReturn($client)
        ;

        $controller = new GutenbrConfigController(
            $this->createMock(TranslatorInterface::class),
            $this->createMock(RepositoryInterface::class),
        );

        $response = $controller->languages(12, $entityManager, $encryptor, $clientFactory);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            ['languages' => [
                ['code' => 'FR', 'name' => 'Français'],
                ['code' => 'EN', 'name' => 'EN'],
            ]],
            json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR),
        );
        self::assertStringNotContainsString('secret-api-key', (string) $response->getContent());
    }

    public function testServicesReturnsServiceNamesAndCachedFieldDefinitions(): void
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $configuration = new GutenbrConfig();
        $configuration->setApiKeyEncrypted($encryptor->encrypt('secret-api-key'));

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('find')->with(GutenbrConfig::class, 12)->willReturn($configuration);

        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())
            ->method('getServices')
            ->willReturn(['services' => [
                ['code' => 'DESC01', 'name' => 'Description', 'category' => ['code' => 'catalog-product', 'name' => 'Catalog Product']],
                ['code' => 'TITLE', 'category' => ['code' => 'seo', 'name' => 'SEO', 'source' => 'catalog']],
                ['code' => 'CATALOG_NAME', 'name' => 'Catalog fallback', 'category' => ['code' => 'catalog-other', 'name' => 'Catalog Other']],
                ['code' => 'NO_NAME'],
                ['code' => 'LEGACY', 'category' => 'catalog-legacy'],
                ['code' => 'INVALID', 'category' => ['code' => '', 'name' => 'Invalid']],
            ]])
        ;
        $client->expects(self::exactly(6))
            ->method('getService')
            ->willReturnMap([
                ['DESC01', ['code' => 'DESC01', 'name' => 'Description', 'category' => ['code' => 'product', 'name' => 'Product', 'source' => 'detail'], 'fields' => [['name' => 'title']], 'cost' => 3]],
                ['TITLE', ['code' => 'TITLE', 'fields' => []]],
                ['CATALOG_NAME', ['code' => 'CATALOG_NAME', 'category' => ['code' => '', 'name' => 'Invalid'], 'fields' => []]],
                ['NO_NAME', ['code' => 'NO_NAME', 'fields' => []]],
                ['LEGACY', ['code' => 'LEGACY', 'category' => 'legacy-detail', 'fields' => []]],
                ['INVALID', ['code' => 'INVALID', 'category' => ['code' => 'blog'], 'fields' => []]],
            ])
        ;
        $configuration->setServices([
            'TITLE' => ['enabled' => true, 'target' => null, 'name' => 'Existing title'],
        ]);

        $clientFactory = $this->createMock(GutenbrClientFactoryInterface::class);
        $clientFactory->method('createClient')->willReturn($client);
        $controller = new GutenbrConfigController(
            $this->createMock(TranslatorInterface::class),
            $this->createMock(RepositoryInterface::class),
        );

        $response = $controller->services(12, $entityManager, $encryptor, $clientFactory);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            ['services' => [
                ['code' => 'DESC01', 'name' => 'Description', 'category' => ['code' => 'product', 'name' => 'Product', 'source' => 'detail'], 'fields' => [['name' => 'title']], 'cost' => 3],
                ['code' => 'TITLE', 'name' => 'Existing title', 'category' => ['code' => 'seo', 'name' => 'SEO', 'source' => 'catalog'], 'fields' => []],
                ['code' => 'CATALOG_NAME', 'name' => 'Catalog fallback', 'category' => ['code' => 'catalog-other', 'name' => 'Catalog Other'], 'fields' => []],
                ['code' => 'NO_NAME', 'name' => null, 'fields' => []],
                ['code' => 'LEGACY', 'name' => null, 'category' => 'legacy-detail', 'fields' => []],
                ['code' => 'INVALID', 'name' => null, 'fields' => []],
            ]],
            json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR),
        );
        self::assertStringNotContainsString('secret-api-key', (string) $response->getContent());
    }

    public function testServicesReturnsGenericGatewayErrorWhenDetailsOmitFieldDefinitions(): void
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $configuration = new GutenbrConfig();
        $configuration->setApiKeyEncrypted($encryptor->encrypt('secret-api-key'));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('find')->with(GutenbrConfig::class, 12)->willReturn($configuration);

        $client = $this->createMock(GutenbrClientInterface::class);
        $client->method('getServices')->willReturn(['services' => [['code' => 'DESC01', 'name' => 'Description']]]);
        $client->method('getService')->with('DESC01')->willReturn(['code' => 'DESC01', 'name' => 'Description']);
        $clientFactory = $this->createMock(GutenbrClientFactoryInterface::class);
        $clientFactory->method('createClient')->willReturn($client);
        $controller = new GutenbrConfigController(
            $this->createMock(TranslatorInterface::class),
            $this->createMock(RepositoryInterface::class),
        );

        $response = $controller->services(12, $entityManager, $encryptor, $clientFactory);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame('{"error":"api_error"}', $response->getContent());
    }

    public function testApiFailureReturnsGenericGatewayError(): void
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $configuration = new GutenbrConfig();
        $configuration->setApiKeyEncrypted($encryptor->encrypt('secret-api-key'));

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('find')->with(GutenbrConfig::class, 12)->willReturn($configuration);

        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())
            ->method('getServices')
            ->willThrowException(new \RuntimeException('private upstream details'))
        ;
        $clientFactory = $this->createMock(GutenbrClientFactoryInterface::class);
        $clientFactory->method('createClient')->willReturn($client);
        $controller = new GutenbrConfigController(
            $this->createMock(TranslatorInterface::class),
            $this->createMock(RepositoryInterface::class),
        );

        $response = $controller->services(12, $entityManager, $encryptor, $clientFactory);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame('{"error":"api_error"}', $response->getContent());
        self::assertStringNotContainsString('private upstream details', (string) $response->getContent());
    }

    public function testCatalogReturnsApiKeyMissingErrorWithoutCallingClientFactory(): void
    {
        $configuration = new GutenbrConfig();
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('find')->with(GutenbrConfig::class, 12)->willReturn($configuration);
        $clientFactory = $this->createMock(GutenbrClientFactoryInterface::class);
        $clientFactory->expects(self::never())->method('createClient');
        $controller = new GutenbrConfigController(
            $this->createMock(TranslatorInterface::class),
            $this->createMock(RepositoryInterface::class),
        );

        $response = $controller->services(12, $entityManager, new ApiKeyEncryptor('test-application-secret'), $clientFactory);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('{"error":"api_key_missing"}', $response->getContent());
    }

    public function testMalformedCatalogReturnsGatewayError(): void
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $configuration = new GutenbrConfig();
        $configuration->setApiKeyEncrypted($encryptor->encrypt('secret-api-key'));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('find')->with(GutenbrConfig::class, 12)->willReturn($configuration);

        $client = $this->createMock(GutenbrClientInterface::class);
        $client->method('getLanguages')->willReturn(['results' => [['unexpected' => 'shape']]]);
        $clientFactory = $this->createMock(GutenbrClientFactoryInterface::class);
        $clientFactory->method('createClient')->willReturn($client);
        $controller = new GutenbrConfigController(
            $this->createMock(TranslatorInterface::class),
            $this->createMock(RepositoryInterface::class),
        );

        $response = $controller->languages(12, $entityManager, $encryptor, $clientFactory);

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame('{"error":"api_error"}', $response->getContent());
    }
}
