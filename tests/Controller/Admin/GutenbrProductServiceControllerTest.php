<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Controller\Admin;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Component\Core\Model\CatalogPromotionInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use SyliusGutenbrPlugin\Client\Exception\AuthenticationException;
use SyliusGutenbrPlugin\Client\Exception\GutenbrApiException;
use SyliusGutenbrPlugin\Client\Exception\NotFoundException as GutenbrNotFoundException;
use SyliusGutenbrPlugin\Client\Exception\RateLimitException;
use SyliusGutenbrPlugin\Client\GutenbrClientFactoryInterface;
use SyliusGutenbrPlugin\Client\GutenbrClientInterface;
use SyliusGutenbrPlugin\Controller\Admin\GutenbrGenerationController;
use SyliusGutenbrPlugin\Controller\Admin\GutenbrProductServiceController;
use SyliusGutenbrPlugin\Entity\GutenbrConfig;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;
use SyliusGutenbrPlugin\Enum\GenerationStatus;
use SyliusGutenbrPlugin\Security\ApiKeyEncryptor;
use SyliusGutenbrPlugin\Service\AttemptAdmission;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class GutenbrProductServiceControllerTest extends TestCase
{
    public function testAdmissionRejectsBeforeCreatingClient(): void
    {
        foreach (['duplicate' => [409, 'generation_duplicate'], 'rate_limited' => [429, 'generation_rate_limit'], 'storage_error' => [503, 'generation_storage_error']] as $outcome => [$status, $error]) {
            [$controller, $em, , $config, $encryptor] = $this->createContext();
            $config->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);
            $this->configureAdmission($em, $outcome);
            $em->expects(self::never())->method('persist');
            $factory = $this->createMock(GutenbrClientFactoryInterface::class);
            $factory->expects(self::never())->method('createClient');
            $csrf = $this->createMock(CsrfTokenManagerInterface::class);
            $csrf->method('isTokenValid')->willReturn(true);
            $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['channel_code' => 'WEB', 'fields' => [], 'request_key' => str_repeat('a', 32)], \JSON_THROW_ON_ERROR));

            $response = $controller->generate(42, 'DESC01', $request, $em, $encryptor, $factory, $csrf, new AttemptAdmission());

            self::assertSame($status, $response->getStatusCode());
            self::assertSame(['error' => $error], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
        }
    }

    public function testAttemptIsReservedAndResultFlushedBeforeHistoryLookup(): void
    {
        [$controller, $em, $channel, $config, $encryptor] = $this->createContext();
        $config->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);
        $this->configureAdmission($em);
        $attempt = null;
        $flushes = 0;
        $historySnapshot = null;
        $em->method('persist')->willReturnCallback(static function ($entity) use (&$attempt): void {
            if ($entity instanceof GutenbrGenerationAttempt) {
                $attempt = $entity;
            }
        });
        $em->method('flush')->willReturnCallback(static function () use (&$flushes): void {
            ++$flushes;
        });
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())->method('generate')->willReturnCallback(static function () use (&$attempt, &$flushes, $channel): array {
            self::assertInstanceOf(GutenbrGenerationAttempt::class, $attempt);
            self::assertSame(1, $flushes);
            self::assertSame(GutenbrGenerationAttempt::UNKNOWN, $attempt->getStatus());
            self::assertSame(str_repeat('a', 32), $attempt->getAttemptKey());
            self::assertSame(17, $attempt->getAdminId());
            self::assertSame($channel, $attempt->getChannel());
            self::assertSame(42, $attempt->getResourceId());

            return [['result' => 'Generated']];
        });
        $client->expects(self::once())->method('getWritings')->willReturnCallback(static function () use (&$attempt, &$flushes, &$historySnapshot): array {
            self::assertInstanceOf(GutenbrGenerationAttempt::class, $attempt);
            $historySnapshot = [$flushes, $attempt->getStatus(), $attempt->getResponse()];

            return ['count' => 0, 'results' => []];
        });
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['channel_code' => 'WEB', 'fields' => [], 'request_key' => str_repeat('a', 32)], \JSON_THROW_ON_ERROR));

        self::assertSame(200, $controller->generate(42, 'DESC01', $request, $em, $encryptor, $factory, $csrf, new AttemptAdmission())->getStatusCode());
        self::assertSame([2, GutenbrGenerationAttempt::SUCCEEDED, [['result' => 'Generated']]], $historySnapshot);
        self::assertSame(3, $flushes);
        self::assertInstanceOf(GutenbrGenerationAttempt::class, $attempt);
        self::assertInstanceOf(GutenbrGeneration::class, $attempt->getGeneration());
    }

    public function testUncertainErrorsRemainUnknownAndCertainErrorsAreSafe(): void
    {
        $cases = [
            [new \RuntimeException('private transport'), null],
            [new GutenbrApiException('private api', 500, ['detail' => 'private api']), null],
            [new AuthenticationException('private', 401), 'authentication'],
            [new GutenbrNotFoundException('private', 404), 'not_found'],
            [new RateLimitException('private', 429), 'rate_limited'],
            [new GutenbrApiException('private', 400), '400'],
            [new GutenbrApiException('private', 422), '422'],
            [new GutenbrApiException('private', 429), '429'],
        ];
        foreach ($cases as [$exception, $safeError]) {
            [$controller, $em, , $config, $encryptor] = $this->createContext();
            $config->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);
            $this->configureAdmission($em);
            $attempt = null;
            $em->expects(self::once())->method('persist')->willReturnCallback(static function ($entity) use (&$attempt): void {
                $attempt = $entity;
            });
            $em->expects(self::exactly($safeError === null ? 1 : 2))->method('flush');
            $client = $this->createMock(GutenbrClientInterface::class);
            $client->expects(self::once())->method('generate')->willThrowException($exception);
            $client->expects(self::never())->method('getWritings');
            $factory = $this->createMock(GutenbrClientFactoryInterface::class);
            $factory->method('createClient')->willReturn($client);
            $csrf = $this->createMock(CsrfTokenManagerInterface::class);
            $csrf->method('isTokenValid')->willReturn(true);
            $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['channel_code' => 'WEB', 'fields' => [], 'request_key' => str_repeat('a', 32)], \JSON_THROW_ON_ERROR));
            $response = $controller->generate(42, 'DESC01', $request, $em, $encryptor, $factory, $csrf, new AttemptAdmission());
            self::assertSame($safeError === null ? GutenbrGenerationAttempt::UNKNOWN : GutenbrGenerationAttempt::FAILED, $attempt->getStatus());
            self::assertSame($safeError, $attempt->getSafeError());
            self::assertNull($attempt->getResponse());
            self::assertStringNotContainsString('private', (string) $response->getContent());
        }
    }

    public function testGenerationRejectsInvalidRequestKeysWithoutCallingApi(): void
    {
        foreach ([null, '', str_repeat('A', 32), str_repeat('a', 31), str_repeat('a', 32) . "\n", 123] as $key) {
            [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
            $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);
            $factory = $this->createMock(GutenbrClientFactoryInterface::class);
            $factory->expects(self::never())->method('createClient');
            $entityManager->expects(self::never())->method('persist');
            $csrf = $this->createMock(CsrfTokenManagerInterface::class);
            $csrf->method('isTokenValid')->willReturn(true);
            $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
                'channel_code' => 'WEB', 'fields' => [], 'request_key' => $key,
            ], \JSON_THROW_ON_ERROR));

            $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrf, new AttemptAdmission());

            self::assertSame(JsonResponse::HTTP_BAD_REQUEST, $response->getStatusCode());
            self::assertSame('{"error":"invalid_request"}', $response->getContent());
        }
    }

    public function testIndexOnlyReturnsEnabledConfiguredServicesWithoutApiKey(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices([
            'zService' => ['enabled' => true, 'target' => null, 'category' => ['code' => 'product', 'name' => 'Product'], 'name' => 'A name', 'fields' => [['name' => 'title']]],
            'Bservice' => ['enabled' => true, 'target' => null, 'category' => ' SEO ', 'name' => 'M name'],
            'cService' => ['enabled' => false, 'target' => null, 'category' => ['code' => 'product', 'name' => 'Product']],
            'aService' => ['enabled' => true, 'target' => null, 'category' => ['code' => ' Product ', 'name' => 'Product'], 'name' => 'Z name'],
            'mService' => ['enabled' => true, 'target' => null, 'category' => ['code' => 'seo', 'name' => 'SEO'], 'name' => null],
            'uncategorized' => ['enabled' => true, 'target' => null, 'name' => 'No category'],
            'otherCategory' => ['enabled' => true, 'target' => null, 'category' => 'blog', 'name' => 'Other category'],
            'unnamedOtherCategory' => ['enabled' => true, 'target' => null, 'category' => ['code' => 'blog', 'name' => 'Blog'], 'name' => null],
            'invalidCategory' => ['enabled' => true, 'target' => null, 'category' => ['name' => 'Product'], 'name' => 'Invalid category'],
        ]);

        $response = $controller->index(42, new Request(), $entityManager, $encryptor, $this->createMock(GutenbrClientFactoryInterface::class));
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(JsonResponse::HTTP_OK, $response->getStatusCode());
        self::assertSame([['code' => 'WEB', 'name' => 'Web Store']], $data['channels']);
        self::assertSame([
            ['code' => 'aService', 'name' => 'Z name'],
            ['code' => 'Bservice', 'name' => 'M name'],
            ['code' => 'zService', 'name' => 'A name'],
        ], $data['services']);
        self::assertTrue($data['hasUnnamedServices']);
        self::assertArrayNotHasKey('api_key', $data);
        self::assertStringNotContainsString('secret-api-key', (string) $response->getContent());
    }

    public function testIndexReturnsSelectedChannelBalanceAndServiceCosts(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices([
            'CACHED' => ['enabled' => true, 'target' => null, 'category' => 'product', 'name' => 'Cached service', 'cost' => 0],
            'UNCACHED' => ['enabled' => true, 'target' => null, 'category' => 'product', 'name' => 'Uncached service'],
        ]);
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())
            ->method('getBalance')
            ->willReturn(['credits_remaining' => 0])
        ;
        $client->expects(self::once())
            ->method('getService')
            ->with('UNCACHED')
            ->willReturn(['cost' => 4])
        ;
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::once())
            ->method('createClient')
            ->with('secret-api-key')
            ->willReturn($client)
        ;

        $response = $controller->index(42, new Request(), $entityManager, $encryptor, $factory);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(0, $data['balance']);
        self::assertSame([
            ['code' => 'CACHED', 'name' => 'Cached service', 'cost' => 0],
            ['code' => 'UNCACHED', 'name' => 'Uncached service', 'cost' => 4],
        ], $data['services']);
    }

    public function testIndexKeepsServicesAvailableWhenBalanceAndLegacyCostLookupsFail(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices([
            'LEGACY' => ['enabled' => true, 'target' => null, 'category' => 'product', 'name' => 'Legacy service'],
        ]);
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())
            ->method('getBalance')
            ->willThrowException(new \RuntimeException('private balance details'))
        ;
        $client->expects(self::once())
            ->method('getService')
            ->with('LEGACY')
            ->willThrowException(new \RuntimeException('private service details'))
        ;
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);

        $response = $controller->index(42, new Request(), $entityManager, $encryptor, $factory);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('balance', $data);
        self::assertSame([['code' => 'LEGACY', 'name' => 'Legacy service']], $data['services']);
        self::assertStringNotContainsString('private', (string) $response->getContent());
    }

    public function testIndexSupportsLegacyBalanceResponseKey(): void
    {
        [$controller, $entityManager, , , $encryptor] = $this->createContext();
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->method('getBalance')->willReturn(['balance' => 12]);
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);

        $response = $controller->index(42, new Request(), $entityManager, $encryptor, $factory);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(12, $data['balance']);
    }

    public function testTaxonAndCatalogPromotionServicesUseTheirOwnCategories(): void
    {
        [$controller, $entityManager, $taxon, $promotion, $configuration, $encryptor] = $this->createResourceContext();
        $configuration->setServices([
            'content' => ['enabled' => true, 'target' => null, 'category' => ['code' => 'content', 'name' => 'Contenu'], 'name' => 'Content service', 'fields' => []],
            'contenu' => ['enabled' => true, 'target' => null, 'category' => 'contenu', 'name' => 'French content service', 'fields' => []],
            'seo' => ['enabled' => true, 'target' => null, 'category' => 'seo', 'name' => 'SEO service', 'fields' => []],
            'marketing' => ['enabled' => true, 'target' => null, 'category' => ['code' => 'marketing', 'name' => 'Marketing'], 'name' => 'Marketing service', 'fields' => []],
        ]);

        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $taxonServices = json_decode((string) $controller->resourceIndex('taxon', 10, new Request(), $entityManager, $encryptor, $factory)->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $promotionServices = json_decode((string) $controller->resourceIndex('catalog_promotion', 20, new Request(), $entityManager, $encryptor, $factory)->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(['content', 'contenu'], array_column($taxonServices['services'], 'code'));
        self::assertSame(['marketing'], array_column($promotionServices['services'], 'code'));
        self::assertInstanceOf(TaxonInterface::class, $taxon);
        self::assertInstanceOf(CatalogPromotionInterface::class, $promotion);
    }

    public function testDirectGenerationCannotUseAServiceOutsideTheResourceCategory(): void
    {
        [$controller, $entityManager, , , $configuration, $encryptor] = $this->createResourceContext();
        $configuration->setServices(['marketing' => ['enabled' => true, 'target' => null, 'category' => 'marketing', 'fields' => []]]);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB',
            'fields' => ['title' => 'Example'],
        ], \JSON_THROW_ON_ERROR));
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);

        $this->expectException(NotFoundHttpException::class);
        $controller->resourceGenerate('taxon', 10, 'marketing', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());
    }

    public function testDraftGenerationAndHistoryStayInSessionUntilTheResourceIsCreated(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setLocaleMap(['fr_FR' => 'FR']);
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => [['name' => 'title'], ['name' => 'lang']], 'name' => 'Description']]);
        $draftId = str_repeat('c', 32);
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'draft_id' => $draftId,
            'request_key' => str_repeat('a', 32),
            'channel_code' => 'WEB',
            'locale' => 'fr_FR',
            'fields' => ['lang' => 'FR', 'title' => 'Shoes'],
        ], \JSON_THROW_ON_ERROR));
        $request->setSession($session);
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->method('generate')->willReturn([['result' => 'Texte généré']]);
        $client->method('getWritings')->willReturn(['count' => 0, 'results' => []]);
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $this->configureAdmission($entityManager);

        $response = $controller->draftGenerate('product', 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());
        $historyRequest = Request::create('/?draft_id=' . $draftId);
        $historyRequest->setSession($session);
        $history = (new GutenbrGenerationController())->draftHistory('product', $historyRequest);
        $otherHistory = (new GutenbrGenerationController())->draftHistory('taxon', $historyRequest);

        self::assertSame(JsonResponse::HTTP_OK, $response->getStatusCode());
        self::assertSame('Description', json_decode((string) $history->getContent(), true, 512, \JSON_THROW_ON_ERROR)[0]['serviceName']);
        self::assertSame(str_repeat('a', 32), $session->get('gutenbr.pending_generations')['product'][$draftId][0]['request_key']);
        self::assertSame(['Texte généré'], json_decode((string) $history->getContent(), true, 512, \JSON_THROW_ON_ERROR)[0]['responses']);
        self::assertSame([], json_decode((string) $otherHistory->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testProductServiceDetailsRejectOtherCategories(): void
    {
        [$controller, $entityManager, , $configuration] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'blog', 'fields' => []]]);

        $this->expectException(NotFoundHttpException::class);
        $controller->show(42, 'DESC01', new Request(), $entityManager);
    }

    public function testServiceDetailsIncludeCachedFieldsWithoutCallingTheApi(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $fields = [['name' => 'title', 'type' => 'text']];
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'name' => 'Description', 'fields' => $fields]]);

        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');

        $response = $controller->show(42, 'DESC01', new Request(), $entityManager);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(['code' => 'DESC01', 'name' => 'Description', 'fields' => $fields], $data['service']);
    }

    public function testAnExplicitEmptyCachedFieldDefinitionIsDifferentFromMissingFields(): void
    {
        [$controller, $entityManager, , $configuration] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);

        $response = $controller->show(42, 'DESC01', new Request(), $entityManager);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(JsonResponse::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $data['service']['fields']);
        self::assertSame(['code' => 'DESC01', 'name' => null, 'fields' => []], $data['service']);
    }

    public function testServiceDetailsExposeOnlySelectedChannelLocaleMappings(): void
    {
        [$controller, $entityManager, , $configuration] = $this->createContext([
            'ADMIN' => ['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => [['name' => 'lang']]]],
        ]);
        $configuration->setLocaleMap(['fr_FR' => 'FR']);
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => [['name' => 'lang']]]]);

        $web = $controller->show(42, 'DESC01', new Request(['channel_code' => 'WEB']), $entityManager);
        $admin = $controller->show(42, 'DESC01', new Request(['channel_code' => 'ADMIN']), $entityManager);

        self::assertSame(['fr_FR' => 'FR'], json_decode((string) $web->getContent(), true, 512, \JSON_THROW_ON_ERROR)['locale_map']);
        self::assertSame([], json_decode((string) $admin->getContent(), true, 512, \JSON_THROW_ON_ERROR)['locale_map']);
    }

    public function testIndexRequiresChannelSelectionWhenProductHasMultipleConfiguredChannels(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext([
            'ADMIN' => [
                'zService' => ['enabled' => true, 'target' => null, 'category' => ['code' => 'seo', 'name' => 'SEO'], 'name' => 'Administrative description'],
                'aService' => ['enabled' => true, 'target' => null, 'category' => ['code' => 'product', 'name' => 'Product'], 'name' => 'Administrative title'],
            ],
        ]);
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'name' => 'Description', 'fields' => []]]);

        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $unselectedResponse = $controller->index(42, new Request(), $entityManager, $encryptor, $factory);
        $unselectedData = json_decode((string) $unselectedResponse->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([
            ['code' => 'WEB', 'name' => 'Web Store'],
            ['code' => 'ADMIN', 'name' => 'ADMIN Store'],
        ], $unselectedData['channels']);
        self::assertSame([], $unselectedData['services']);

        $selectedResponse = $controller->index(
            42,
            new Request(['channel_code' => 'ADMIN']),
            $entityManager,
            $encryptor,
            $factory,
        );
        $selectedData = json_decode((string) $selectedResponse->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([
            ['code' => 'aService', 'name' => 'Administrative title'],
            ['code' => 'zService', 'name' => 'Administrative description'],
        ], $selectedData['services']);
        self::assertFalse($selectedData['hasUnnamedServices']);
    }

    public function testIndexIgnoresUnnamedServicesOutsideProductAndSeoCategories(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices([
            'uncategorized' => ['enabled' => true, 'target' => null, 'name' => null],
            'otherCategory' => ['enabled' => true, 'target' => null, 'category' => ['code' => 'blog', 'name' => 'Blog'], 'name' => null],
        ]);

        $response = $controller->index(42, new Request(), $entityManager, $encryptor, $this->createMock(GutenbrClientFactoryInterface::class));
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame([], $data['services']);
        self::assertFalse($data['hasUnnamedServices']);
    }

    public function testServiceCannotBeLoadedForAnotherProductChannel(): void
    {
        [$controller, $entityManager, , , $encryptor, $repository] = $this->createContext();
        $foreignChannel = $this->createChannel('ADMIN', 'Admin Store');
        $foreignConfiguration = $this->createConfiguration($foreignChannel, ['DESC01' => ['enabled' => true, 'target' => null]], $encryptor);
        $repository->method('findBy')->willReturn([$foreignConfiguration]);

        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');

        $this->expectException(NotFoundHttpException::class);
        $controller->show(
            42,
            'DESC01',
            new Request(['channel_code' => 'ADMIN']),
            $entityManager,
        );
    }

    public function testMissingCachedFieldsReturnAnUpdateServicesErrorWithoutCallingTheApi(): void
    {
        [$controller, $entityManager, , $configuration] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product']]);

        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');

        $response = $controller->show(42, 'DESC01', new Request(), $entityManager);

        self::assertSame(JsonResponse::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame('{"error":"service_fields_missing"}', $response->getContent());
    }

    public function testGenerationRejectsInvalidFieldsBeforeCallingApi(): void
    {
        $cases = [
            [['title' => ['type' => 'text', 'required' => true]], []],
            [['title' => ['type' => 'text']], ['unknown' => 'secret']],
            [['count' => ['type' => 'integer']], ['count' => '1']],
            [['title' => ['type' => 'unsupported']], ['title' => 'secret']],
            [[], ['title' => 'secret']],
        ];
        foreach ($cases as [$definitions, $fields]) {
            [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
            $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => $definitions]]);
            $entityManager->expects(self::never())->method('persist');
            $entityManager->expects(self::never())->method('flush');
            $factory = $this->createMock(GutenbrClientFactoryInterface::class);
            $factory->expects(self::never())->method('createClient');
            $csrf = $this->createMock(CsrfTokenManagerInterface::class);
            $csrf->method('isTokenValid')->willReturn(true);
            $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
                'channel_code' => 'WEB', 'fields' => $fields,
            ], \JSON_THROW_ON_ERROR));

            $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrf, new AttemptAdmission());

            self::assertSame(JsonResponse::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
            self::assertSame('{"error":"generation_invalid_fields"}', $response->getContent());
        }
    }

    public function testGenerationAcceptsEmptyDefinitionsAndValues(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);
        $this->configureAdmission($entityManager);
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())->method('generate')->with('DESC01', [], null)->willReturn(['text' => 'OK']);
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB', 'fields' => [], 'request_key' => str_repeat('a', 32),
        ], \JSON_THROW_ON_ERROR));

        $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrf, new AttemptAdmission());

        self::assertSame(JsonResponse::HTTP_OK, $response->getStatusCode());
        self::assertSame(['result' => ['text' => 'OK']], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testGenerationUsesSelectedChannelAndReturnsTheApiResult(): void
    {
        [$controller, $entityManager, $channel, $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => ['title', 'lang']]]);
        $configuration->setLocaleMap(['fr_FR' => 'FR', 'fr_BE' => 'FR']);
        $configuration->setDefaultWriterCode('WR01');
        $payload = ['title' => 'A story', 'lang' => 'FR'];
        $result = [['result' => 'Generated copy']];
        $writingCreatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
        $this->configureAdmission($entityManager);

        $entityManager->expects(self::exactly(2))->method('persist')->with(self::callback(static function ($generation) use ($channel, $payload, $result): bool {
            if ($generation instanceof GutenbrGenerationAttempt) {
                return true;
            }
            self::assertSame($channel, $generation->getChannel());
            self::assertSame('product', $generation->getResourceType());
            self::assertSame(42, $generation->getResourceId());
            self::assertSame('fr_BE', $generation->getLocale());
            self::assertSame('FR', $generation->getLang());
            self::assertSame('DESC01', $generation->getServiceCode());
            self::assertSame('WR01', $generation->getWriterCode());
            self::assertSame($payload, $generation->getInputPayload());
            self::assertSame(hash('sha256', json_encode($payload, \JSON_THROW_ON_ERROR)), $generation->getInputHash());
            self::assertSame(GenerationStatus::Generated, $generation->getStatus());
            self::assertSame(1, $generation->getCost());
            self::assertSame($result, $generation->getRawResponse());
            self::assertSame(['Generated copy'], $generation->getResponses());
            self::assertNotNull($generation->getGeneratedAt());

            return true;
        }));
        $entityManager->expects(self::exactly(3))->method('flush');

        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())
            ->method('generate')
            ->with('DESC01', $payload, 'WR01')
            ->willReturn($result);
        $client->expects(self::once())
            ->method('getWritings')
            ->with(self::isType('string'), self::isType('string'), 1)
            ->willReturn([
                'count' => 1,
                'results' => [[
                    'service' => 'DESC01',
                    'responses' => ['Generated copy'],
                    'created_at' => $writingCreatedAt,
                    'cost' => 1,
                ]],
            ]);
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::once())->method('createClient')->with('secret-api-key')->willReturn($client);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->expects(self::once())
            ->method('isTokenValid')
            ->with(self::callback(static fn (CsrfToken $token): bool => $token->getId() === 'gutenbr_generate42' && $token->getValue() === 'valid-token'))
            ->willReturn(true);
        $request = Request::create('/', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => 'valid-token',
        ], content: json_encode(['channel_code' => 'WEB', 'locale' => 'fr_BE', 'fields' => $payload, 'request_key' => str_repeat('a', 32)], \JSON_THROW_ON_ERROR));

        $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());

        self::assertSame(JsonResponse::HTTP_OK, $response->getStatusCode());
        self::assertSame(['result' => $result], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testGenerationCanFindAZeroCostWritingOnAnotherHistoryPage(): void
    {
        $generation = $this->generateWithHistory([
            1 => [
                'count' => 2,
                'results' => [$this->writing('A different result', 5)],
            ],
            2 => [
                'count' => 2,
                'results' => [$this->writing('Generated copy', 0)],
            ],
        ]);

        self::assertSame(0, $generation->getCost());
        self::assertSame(['Generated copy'], $generation->getResponses());
    }

    public function testGenerationLeavesCostUnknownForMissingInvalidAmbiguousOrUnverifiedHistory(): void
    {
        $cases = [
            'no match' => [1 => ['count' => 1, 'results' => [$this->writing('Other copy', 1)]]],
            'outside time window' => [1 => ['count' => 1, 'results' => [$this->writing('Generated copy', 1, '2000-01-01T00:00:00+00:00')]]],
            'missing cost' => [1 => ['count' => 1, 'results' => [$this->writing('Generated copy')]]],
            'invalid cost' => [1 => ['count' => 1, 'results' => [$this->writing('Generated copy', 'one')]]],
            'negative cost' => [1 => ['count' => 1, 'results' => [$this->writing('Generated copy', -1)]]],
            'ambiguous match' => [1 => ['count' => 2, 'results' => [$this->writing('Generated copy', 1), $this->writing('Generated copy', 1)]]],
            'incomplete pagination' => array_fill_keys(range(1, 5), ['count' => 6, 'results' => [$this->writing('Generated copy', 1)]]),
        ];

        foreach ($cases as $case => $pages) {
            self::assertNull($this->generateWithHistory($pages)->getCost(), $case);
        }
    }

    public function testHistoryLookupFailureDoesNotDiscardTheSuccessfulGeneration(): void
    {
        $generation = $this->generateWithHistory([], new \RuntimeException('private history error'));

        self::assertNull($generation->getCost());
        self::assertSame(['Generated copy'], $generation->getResponses());
        self::assertSame([['result' => 'Generated copy']], $generation->getRawResponse());
        self::assertSame(GenerationStatus::Generated, $generation->getStatus());
    }

    public function testGenerationReturnsGenericUpdateServicesErrorWhenApiFails(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => ['title']]]);
        $this->configureAdmission($entityManager);
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())->method('generate')->willThrowException(new \RuntimeException('private upstream details'));
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB',
            'request_key' => str_repeat('a', 32),
            'fields' => ['title' => 'A story'],
        ], \JSON_THROW_ON_ERROR));

        $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());

        self::assertSame(JsonResponse::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame('{"error":"generation_error"}', $response->getContent());
        self::assertStringNotContainsString('private upstream details', (string) $response->getContent());
    }

    public function testGenerationReturnsSafeActionableErrorsForKnownGutenbrApiFailures(): void
    {
        $cases = [
            [new AuthenticationException('private upstream details', 401, ['detail' => 'private upstream details']), 'generation_authentication_error', JsonResponse::HTTP_BAD_GATEWAY, null],
            [new GutenbrNotFoundException('private upstream details', 404, ['detail' => 'private upstream details']), 'generation_service_error', JsonResponse::HTTP_BAD_GATEWAY, null],
            [new RateLimitException('private upstream details', 429, ['detail' => 'private upstream details']), 'generation_rate_limit', JsonResponse::HTTP_TOO_MANY_REQUESTS, null],
            [new GutenbrApiException('An error occurred during generation.', 400, ['error' => 'An error occurred during generation.']), 'generation_api_error', JsonResponse::HTTP_BAD_GATEWAY, 400],
            [new GutenbrApiException('private upstream details', 400, ['detail' => 'private upstream details']), 'generation_api_error', JsonResponse::HTTP_BAD_GATEWAY, 400],
            [new GutenbrApiException('private upstream details', 422, ['detail' => 'private upstream details']), 'generation_api_error', JsonResponse::HTTP_BAD_GATEWAY, 422],
            [new GutenbrApiException('private upstream details', 400, ['title' => ['This field is required.']]), 'generation_invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY, null],
        ];

        foreach ($cases as [$apiException, $expectedError, $expectedStatus, $upstreamStatus]) {
            [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
            $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => ['title']]]);
            $this->configureAdmission($entityManager);
            $client = $this->createMock(GutenbrClientInterface::class);
            $client->expects(self::once())->method('generate')->willThrowException($apiException);
            $factory = $this->createMock(GutenbrClientFactoryInterface::class);
            $factory->method('createClient')->willReturn($client);
            $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
            $csrfTokenManager->method('isTokenValid')->willReturn(true);
            $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
                'channel_code' => 'WEB',
                'request_key' => str_repeat('a', 32),
                'fields' => ['title' => 'A story'],
            ], \JSON_THROW_ON_ERROR));

            $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());

            self::assertSame($expectedStatus, $response->getStatusCode());
            $expectedBody = ['error' => $expectedError];
            if ($upstreamStatus !== null) {
                $expectedBody['status'] = $upstreamStatus;
            }
            self::assertSame($expectedBody, json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('private upstream details', (string) $response->getContent());
        }
    }

    public function testPersistenceFailurePreservesTheSuccessfulResult(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => ['title']]]);
        $this->configureAdmission($entityManager);
        $flushes = 0;
        $entityManager->expects(self::exactly(2))->method('flush')->willReturnCallback(static function () use (&$flushes): void {
            if (++$flushes === 2) {
                throw new \RuntimeException('database secret');
            }
        });
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->expects(self::once())->method('generate')->willReturn(['text' => 'Generated copy']);
        $client->expects(self::never())->method('getWritings');
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB', 'fields' => ['title' => 'A story'], 'request_key' => str_repeat('a', 32),
        ], \JSON_THROW_ON_ERROR));

        $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());

        self::assertSame(['result' => ['text' => 'Generated copy'], 'persistence_error' => true], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('database secret', (string) $response->getContent());
    }

    public function testHistoryPersistenceFailureKeepsTheSuccessfulAttempt(): void
    {
        [$controller, $em, , $config, $encryptor] = $this->createContext();
        $config->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);
        $this->configureAdmission($em);
        $attempt = null;
        $em->method('persist')->willReturnCallback(static function ($entity) use (&$attempt): void {
            if ($entity instanceof GutenbrGenerationAttempt) {
                $attempt = $entity;
            }
        });
        $flushes = 0;
        $em->method('flush')->willReturnCallback(static function () use (&$flushes): void {
            if (++$flushes === 3) {
                throw new \RuntimeException('database error');
            }
        });
        $client = $this->createMock(GutenbrClientInterface::class);
        $client->method('generate')->willReturn(['text' => 'OK']);
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);
        $csrf = $this->createMock(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['channel_code' => 'WEB', 'fields' => [], 'request_key' => str_repeat('a', 32)], \JSON_THROW_ON_ERROR));

        $response = $controller->generate(42, 'DESC01', $request, $em, $encryptor, $factory, $csrf, new AttemptAdmission());

        self::assertSame(['result' => ['text' => 'OK'], 'persistence_error' => true], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
        self::assertInstanceOf(GutenbrGenerationAttempt::class, $attempt);
        self::assertSame(GutenbrGenerationAttempt::SUCCEEDED, $attempt->getStatus());
        self::assertSame(['text' => 'OK'], $attempt->getResponse());
        self::assertSame(3, $flushes);
    }

    public function testGenerationRejectsLocaleAndLanguageMismatchBeforeCallingApi(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);
        $configuration->setLocaleMap(['fr_FR' => 'FR']);
        $entityManager->expects(self::never())->method('persist');
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB', 'locale' => 'fr_FR', 'fields' => ['lang' => 'EN'],
        ], \JSON_THROW_ON_ERROR));

        $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());

        self::assertSame(JsonResponse::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('{"error":"invalid_request"}', $response->getContent());
    }

    public function testGenerationRejectsInvalidCsrfBeforeCallingTheApi(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]]);
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->expects(self::once())->method('isTokenValid')->willReturn(false);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB',
            'fields' => [],
        ], \JSON_THROW_ON_ERROR));

        $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());

        self::assertSame(JsonResponse::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('{"error":"csrf_error"}', $response->getContent());
    }

    public function testGenerationCannotUseAServiceFromAnotherProductChannel(): void
    {
        [$controller, $entityManager, , , $encryptor] = $this->createContext([
            'ADMIN' => ['OTHER' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => []]],
        ]);
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'ADMIN',
            'fields' => [],
        ], \JSON_THROW_ON_ERROR));

        $this->expectException(NotFoundHttpException::class);
        $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());
    }

    public function testProductGenerationRejectsOtherCategoriesBeforeCallingApi(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'blog', 'fields' => []]]);
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB', 'fields' => [],
        ], \JSON_THROW_ON_ERROR));

        $this->expectException(NotFoundHttpException::class);
        $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());
    }

    public function testUnconfiguredServiceIsRejectedBeforeGenerating(): void
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => false, 'target' => null]]);

        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->expects(self::never())->method('createClient');
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB',
            'fields' => [],
        ], \JSON_THROW_ON_ERROR));

        $this->expectException(NotFoundHttpException::class);
        $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());
    }

    /**
     * @param array<int, array<string, mixed>> $pages
     */
    private function generateWithHistory(array $pages, ?\Throwable $historyException = null): GutenbrGeneration
    {
        [$controller, $entityManager, , $configuration, $encryptor] = $this->createContext();
        $configuration->setServices(['DESC01' => ['enabled' => true, 'target' => null, 'category' => 'product', 'fields' => ['lang']]]);
        $configuration->setLocaleMap(['fr_FR' => 'FR']);
        $result = [['result' => 'Generated copy']];
        $generation = null;
        $this->configureAdmission($entityManager);

        $entityManager->expects(self::exactly(2))->method('persist')->with(self::callback(static function ($persistedGeneration) use (&$generation): bool {
            if ($persistedGeneration instanceof GutenbrGeneration) {
                $generation = $persistedGeneration;
            }

            return true;
        }));
        $entityManager->expects(self::exactly(3))->method('flush');

        $client = $this->createMock(GutenbrClientInterface::class);
        $client->method('generate')->willReturn($result);
        $client->method('getWritings')->willReturnCallback(static function (?string $from, ?string $to, ?int $page) use ($pages, $historyException): array {
            if ($historyException !== null) {
                throw $historyException;
            }

            return $pages[$page ?? 1] ?? [];
        });
        $factory = $this->createMock(GutenbrClientFactoryInterface::class);
        $factory->method('createClient')->willReturn($client);
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('isTokenValid')->willReturn(true);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'channel_code' => 'WEB',
            'locale' => 'fr_FR',
            'request_key' => str_repeat('a', 32),
            'fields' => ['lang' => 'FR'],
        ], \JSON_THROW_ON_ERROR));

        $response = $controller->generate(42, 'DESC01', $request, $entityManager, $encryptor, $factory, $csrfTokenManager, new AttemptAdmission());

        self::assertSame(JsonResponse::HTTP_OK, $response->getStatusCode());
        self::assertInstanceOf(GutenbrGeneration::class, $generation);

        return $generation;
    }

    /**
     * @return array<string, mixed>
     */
    private function writing(string $response, mixed $cost = null, ?string $createdAt = null): array
    {
        $writing = [
            'service' => 'DESC01',
            'responses' => [$response],
            'created_at' => $createdAt ?? (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
        ];
        if ($cost !== null) {
            $writing['cost'] = $cost;
        }

        return $writing;
    }

    /**
     * @param array<string, array<string, array{enabled: bool, target: string|null, category?: string|array{code: string, name: string, ...}, name?: string, fields?: mixed}>> $additionalChannelServices
     *
     * @return array{GutenbrProductServiceController, MockObject&EntityManagerInterface, ChannelInterface, GutenbrConfig, ApiKeyEncryptor, MockObject&EntityRepository<GutenbrConfig>}
     */
    private function createContext(array $additionalChannelServices = []): array
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $channel = $this->createChannel('WEB', 'Web Store');
        $configuration = $this->createConfiguration($channel, [], $encryptor);
        $additionalChannels = [];
        $additionalConfigurations = [];
        foreach ($additionalChannelServices as $channelCode => $services) {
            $additionalChannel = $this->createChannel($channelCode, $channelCode . ' Store');
            $additionalChannels[] = $additionalChannel;
            $additionalConfigurations[] = $this->createConfiguration($additionalChannel, $services, $encryptor);
        }
        $product = $this->createMock(ProductInterface::class);
        $product->method('getChannels')->willReturn(new ArrayCollection([$channel, ...$additionalChannels]));

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('find')->with(ProductInterface::class, 42)->willReturn($product);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->with(['enabled' => true])->willReturn([$configuration, ...$additionalConfigurations]);
        $entityManager->method('getRepository')->with(GutenbrConfig::class)->willReturn($repository);

        return [$this->createController(), $entityManager, $channel, $configuration, $encryptor, $repository];
    }

    /**
     * @return array{GutenbrProductServiceController, MockObject&EntityManagerInterface, TaxonInterface, CatalogPromotionInterface, GutenbrConfig, ApiKeyEncryptor}
     */
    private function createResourceContext(): array
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $channel = $this->createChannel('WEB', 'Web Store');
        $configuration = $this->createConfiguration($channel, [], $encryptor);
        $taxon = $this->createMock(TaxonInterface::class);
        $promotion = $this->createMock(CatalogPromotionInterface::class);
        $promotion->method('getChannels')->willReturn(new ArrayCollection([$channel]));

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->with(['enabled' => true])->willReturn([$configuration]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('find')->willReturnCallback(static function (string $class, int $id) use ($taxon, $promotion): mixed {
            return match ([$class, $id]) {
                [TaxonInterface::class, 10] => $taxon,
                [CatalogPromotionInterface::class, 20] => $promotion,
                default => null,
            };
        });
        $entityManager->method('getRepository')->with(GutenbrConfig::class)->willReturn($repository);

        return [
            $this->createController(),
            $entityManager,
            $taxon,
            $promotion,
            $configuration,
            $encryptor,
        ];
    }

    private function createController(): GutenbrProductServiceController
    {
        $user = $this->createMock(AdminUserInterface::class);
        $user->method('getId')->willReturn(17);
        $token = $this->createMock(TokenInterface::class);
        $token->method('getUser')->willReturn($user);
        $storage = $this->createMock(TokenStorageInterface::class);
        $storage->method('getToken')->willReturn($token);
        $container = new Container();
        $container->set('security.token_storage', $storage);
        $controller = new GutenbrProductServiceController(ProductInterface::class, TaxonInterface::class, CatalogPromotionInterface::class);
        $controller->setContainer($container);

        return $controller;
    }

    /** @param EntityManagerInterface&MockObject $entityManager */
    private function configureAdmission(EntityManagerInterface $entityManager, string $outcome = 'accepted'): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('quoteIdentifier')->willReturnCallback(static fn (string $identifier): string => $identifier);
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql) use ($outcome): mixed {
            if (str_contains($sql, 'FOR UPDATE')) {
                return 7;
            }
            if (str_contains($sql, 'attempt_key')) {
                return $outcome === 'duplicate' ? 1 : false;
            }

            return $outcome === 'rate_limited' ? 10 : 0;
        });
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('isOpen')->willReturn($outcome !== 'storage_error');
        $entityManager->method('getClassMetadata')->willReturnCallback(static function (string $class): ClassMetadata {
            self::assertTrue(class_exists($class) || interface_exists($class));
            $metadata = new ClassMetadata($class);
            $metadata->setPrimaryTable(['name' => $class === GutenbrGenerationAttempt::class ? 'attempts' : 'channels']);
            $metadata->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);

            return $metadata;
        });
    }

    private function createChannel(string $code, string $name): ChannelInterface
    {
        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn($code);
        $channel->method('getName')->willReturn($name);
        $channel->method('getId')->willReturn(7);

        return $channel;
    }

    /**
     * @param array<string, array{enabled: bool, target: string|null, category?: string|array{code: string, name: string, ...}, name?: string, fields?: mixed}> $services
     */
    private function createConfiguration(ChannelInterface $channel, array $services, ApiKeyEncryptor $encryptor): GutenbrConfig
    {
        $configuration = new GutenbrConfig();
        $configuration->setChannel($channel);
        $configuration->setApiKeyEncrypted($encryptor->encrypt('secret-api-key'));
        foreach ($services as $code => $service) {
            if (!array_key_exists('category', $service)) {
                $services[$code]['category'] = 'product';
            }
        }
        $configuration->setServices($services);
        $configuration->setEnabled(true);

        return $configuration;
    }
}
