<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use SyliusGutenbrPlugin\Controller\Admin\GutenbrGenerationController;
use SyliusGutenbrPlugin\Entity\GutenbrConfig;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Enum\GenerationStatus;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

final class GutenbrGenerationControllerTest extends TestCase
{
    public function testProductHistoryReturnsOnlyProductGenerations(): void
    {
        $generation = new GutenbrGeneration('product', 42, 'fr_FR', 'fr', 'description', [], 'hash');
        $generation->markGenerated([['result' => '<b>Texte</b>']], null);
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findBy')
            ->with(['resourceType' => 'product', 'resourceId' => 42], ['serviceCode' => 'ASC', 'createdAt' => 'DESC', 'id' => 'DESC'])
            ->willReturn([$generation]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('getRepository')->with(GutenbrGeneration::class)->willReturn($repository);

        $response = (new GutenbrGenerationController())->productHistory(42, $entityManager);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('description', $data[0]['serviceName']);
        self::assertSame(['<b>Texte</b>'], $data[0]['responses']);
        self::assertNotEmpty($data[0]['createdAt']);
    }

    public function testResourceHistoryFiltersByResourceTypeAndId(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())
            ->method('findBy')
            ->with(['resourceType' => 'taxon', 'resourceId' => 17], ['serviceCode' => 'ASC', 'createdAt' => 'DESC', 'id' => 'DESC'])
            ->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('getRepository')->with(GutenbrGeneration::class)->willReturn($repository);

        $response = (new GutenbrGenerationController())->resourceHistory('taxon', 17, $entityManager);

        self::assertSame([], json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testProductHistoryUsesChannelServiceName(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $generation = new GutenbrGeneration('product', 42, 'fr_FR', 'fr', 'description', [], 'hash');
        $generation->setChannel($channel);
        $configuration = new GutenbrConfig();
        $configuration->setServices(['description' => ['enabled' => false, 'target' => null, 'name' => 'Description produit']]);
        $generations = $this->createMock(EntityRepository::class);
        $generations->method('findBy')->willReturn([$generation]);
        $configs = $this->createMock(EntityRepository::class);
        $configs->expects(self::once())->method('findOneBy')->with(['channel' => $channel])->willReturn($configuration);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnMap([
            [GutenbrGeneration::class, $generations],
            [GutenbrConfig::class, $configs],
        ]);

        $response = (new GutenbrGenerationController())->productHistory(42, $entityManager);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('Description produit', $data[0]['serviceName']);
        self::assertSame([], $data[0]['responses']);
    }

    public function testIndexRendersGenerationList(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $generation = new GutenbrGeneration('product', 1, 'fr_FR', 'fr', 'description', ['prompt' => 'test'], 'hash123');
        $repository->expects(self::once())
            ->method('findBy')
            ->with([], ['id' => 'DESC'])
            ->willReturn([$generation])
        ;

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $channels = $this->createMock(EntityRepository::class);
        $configs = $this->createMock(EntityRepository::class);
        $configuration = new GutenbrConfig();
        $configuration->setServices(['description' => ['enabled' => false, 'target' => null, 'name' => 'Description produit'], 'legacy' => ['enabled' => true, 'target' => null]]);
        $configs->method('findAll')->willReturn([$configuration]);
        $entityManager->expects(self::exactly(3))
            ->method('getRepository')
            ->willReturnMap([[GutenbrGeneration::class, $repository], [ChannelInterface::class, $channels], [GutenbrConfig::class, $configs]])
        ;

        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())
            ->method('render')
            ->with(
                '@SyliusGutenbrPlugin/admin/gutenbr_generation/index.html.twig',
                self::callback(function (array $context) use ($generation): bool {
                    return $context['generations'] === [$generation] &&
                        $context['services'] === ['description' => 'Description produit', 'legacy' => 'legacy'] &&
                        $context['channels'] === [] &&
                        $context['selected_status'] === '' &&
                        $context['selected_resource_type'] === '' &&
                        is_array($context['statuses']);
                }),
            )
            ->willReturn('<html>Generation list</html>')
        ;

        $container = new Container();
        $container->set('twig', $twig);

        $controller = new GutenbrGenerationController();
        $controller->setContainer($container);

        $request = new Request();
        $response = $controller->index($request, $entityManager);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('<html>Generation list</html>', $response->getContent());
    }

    public function testIndexWithFilters(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())
            ->method('findBy')
            ->with([
                'status' => GenerationStatus::Generated,
                'resourceType' => 'product',
                'channel' => 3,
                'serviceCode' => 'description',
                'resourceId' => 42,
            ], ['id' => 'DESC'])
            ->willReturn([])
        ;

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $channels = $this->createMock(EntityRepository::class);
        $configs = $this->createMock(EntityRepository::class);
        $entityManager->expects(self::exactly(3))
            ->method('getRepository')
            ->willReturnMap([[GutenbrGeneration::class, $repository], [ChannelInterface::class, $channels], [GutenbrConfig::class, $configs]])
        ;

        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())
            ->method('render')
            ->with(
                '@SyliusGutenbrPlugin/admin/gutenbr_generation/index.html.twig',
                self::callback(function (array $context): bool {
                    return $context['selected_status'] === 'generated' &&
                        $context['selected_resource_type'] === 'product' &&
                        $context['selected_channel'] === '3' &&
                        $context['selected_service_code'] === 'description' &&
                        $context['services'] === ['description' => 'description'] &&
                        $context['selected_resource_id'] === '42';
                }),
            )
            ->willReturn('<html>Filtered list</html>')
        ;

        $container = new Container();
        $container->set('twig', $twig);

        $controller = new GutenbrGenerationController();
        $controller->setContainer($container);

        $request = new Request(['status' => 'generated', 'resource_type' => 'product', 'channel' => '3', 'service_code' => 'description', 'resource_id' => '42']);
        $response = $controller->index($request, $entityManager);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testIndexIgnoresInvalidNumericFilters(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findBy')->with([], ['id' => 'DESC'])->willReturn([]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $channels = $this->createMock(EntityRepository::class);
        $configs = $this->createMock(EntityRepository::class);
        $entityManager->method('getRepository')->willReturnMap([[GutenbrGeneration::class, $repository], [ChannelInterface::class, $channels], [GutenbrConfig::class, $configs]]);
        $twig = $this->createMock(Environment::class);
        $twig->method('render')->willReturn('');
        $container = new Container();
        $container->set('twig', $twig);
        $controller = new GutenbrGenerationController();
        $controller->setContainer($container);

        $controller->index(new Request(['channel' => 'invalid', 'resource_id' => '12abc']), $entityManager);
    }

    public function testShowRendersGenerationDetail(): void
    {
        $generation = new GutenbrGeneration('product', 42, 'fr_FR', 'fr', 'description', ['prompt' => 'test'], 'hash42');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('find')
            ->with(GutenbrGeneration::class, 42)
            ->willReturn($generation)
        ;

        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())
            ->method('render')
            ->with(
                '@SyliusGutenbrPlugin/admin/gutenbr_generation/show.html.twig',
                ['generation' => $generation],
            )
            ->willReturn('<html>Detail</html>')
        ;

        $container = new Container();
        $container->set('twig', $twig);

        $controller = new GutenbrGenerationController();
        $controller->setContainer($container);

        $response = $controller->show(42, $entityManager);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('<html>Detail</html>', $response->getContent());
    }

    public function testShowThrowsNotFoundExceptionWhenEntityDoesNotExist(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('find')
            ->with(GutenbrGeneration::class, 999)
            ->willReturn(null)
        ;

        $controller = new GutenbrGenerationController();

        $this->expectException(NotFoundHttpException::class);
        $controller->show(999, $entityManager);
    }
}
