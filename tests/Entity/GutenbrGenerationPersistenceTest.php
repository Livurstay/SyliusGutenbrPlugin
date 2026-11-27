<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Entity;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Sylius\TestApplication\Kernel;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Enum\GenerationStatus;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class GutenbrGenerationPersistenceTest extends TestCase
{
    public function testGeneratedResponseSurvivesDoctrineReload(): void
    {
        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $configuredManager = $container->get('doctrine.orm.entity_manager');
            self::assertInstanceOf(EntityManagerInterface::class, $configuredManager);
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $manager = new EntityManager($connection, $configuredManager->getConfiguration(), $configuredManager->getEventManager());
            $connection->executeStatement('CREATE TABLE sylius_channel (id INTEGER PRIMARY KEY)');
            (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(GutenbrGeneration::class)]);

            $fields = ['lang' => 'FR', 'title' => 'A story'];
            $generation = new GutenbrGeneration('product', 42, 'fr_FR', 'FR', 'DESC01', $fields, hash('sha256', json_encode($fields, \JSON_THROW_ON_ERROR)));
            $generation->setWriterCode('WR01');
            $generation->markGenerated([['result' => 'Generated copy']], null);
            $manager->persist($generation);
            $manager->flush();
            $id = $generation->getId();
            $manager->clear();

            $reloaded = $manager->find(GutenbrGeneration::class, $id);
            self::assertInstanceOf(GutenbrGeneration::class, $reloaded);
            self::assertSame(GenerationStatus::Generated, $reloaded->getStatus());
            self::assertSame($fields, $reloaded->getInputPayload());
            self::assertSame('fr_FR', $reloaded->getLocale());
            self::assertSame('FR', $reloaded->getLang());
            self::assertSame('WR01', $reloaded->getWriterCode());
            self::assertSame([['result' => 'Generated copy']], $reloaded->getRawResponse());
            self::assertSame(['Generated copy'], $reloaded->getResponses());
            self::assertNotNull($reloaded->getGeneratedAt());
        } finally {
            $kernel->shutdown();
        }
    }
}
