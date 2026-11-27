<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use SyliusGutenbrPlugin\Controller\Admin\GutenbrAttemptController;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Twig\Environment;

final class GutenbrAttemptControllerTest extends TestCase
{
    public function testRouteIsRestrictedToAdministrators(): void
    {
        $controller = new \ReflectionClass(GutenbrAttemptController::class);
        self::assertSame('ROLE_ADMINISTRATION_ACCESS', $controller->getAttributes(IsGranted::class)[0]->newInstance()->attribute);
        $route = $controller->getMethod('index')->getAttributes(Route::class)[0]->newInstance();
        self::assertSame(['GET'], $route->methods);
    }

    public function testIndexIncludesUnlinkedUnknownAttempts(): void
    {
        $attempt = new GutenbrGenerationAttempt('key', $this->createMock(ChannelInterface::class), 'service', 'product', 1, null, 2);
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())->method('findBy')->with([], ['id' => 'DESC'])->willReturn([$attempt]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(GutenbrGenerationAttempt::class)->willReturn($repository);
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->with('@SyliusGutenbrPlugin/admin/gutenbr_generation/attempts.html.twig', ['attempts' => [$attempt]])->willReturn('log');
        $container = new Container();
        $container->set('twig', $twig);
        $controller = new GutenbrAttemptController();
        $controller->setContainer($container);

        self::assertSame('log', $controller->index($entityManager)->getContent());
    }
}
