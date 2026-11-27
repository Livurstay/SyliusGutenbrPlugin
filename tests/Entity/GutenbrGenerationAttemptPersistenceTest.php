<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Entity;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\TestApplication\Kernel;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class GutenbrGenerationAttemptPersistenceTest extends TestCase
{
    public function testAttemptCannotFinishTwice(): void
    {
        $attempt = new GutenbrGenerationAttempt('key', $this->createMock(ChannelInterface::class), 'DESC01', 'product', 42, null, 7);
        $attempt->markSucceeded(['result' => 'ok']);

        $this->expectException(\LogicException::class);
        $attempt->markFailed('Erreur sécurisée');
    }

    public function testAttemptRequiresExactlyOneTarget(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new GutenbrGenerationAttempt('key', $this->createMock(ChannelInterface::class), 'DESC01', 'product', null, null, 7);
    }

    public function testAttemptsSurviveReloadAndEnforceUniqueKey(): void
    {
        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $configuredManager = $container->get('doctrine.orm.entity_manager');
            self::assertInstanceOf(EntityManagerInterface::class, $configuredManager);
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $connection->executeStatement('PRAGMA foreign_keys = ON');
            $manager = new EntityManager($connection, $configuredManager->getConfiguration(), $configuredManager->getEventManager());
            $connection->executeStatement('CREATE TABLE sylius_channel (id INTEGER PRIMARY KEY)');
            $connection->executeStatement('INSERT INTO sylius_channel (id) VALUES (1)');
            (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(GutenbrGeneration::class)]);
            $migrationFile = dirname(__DIR__, 2) . '/migrations/Version20261125150300.php';
            require_once $migrationFile;
            $schema = new Schema();
            $migrationClass = 'SyliusGutenbrPlugin\\Migrations\\' . basename($migrationFile, '.php');
            self::assertTrue(class_exists($migrationClass));
            $migration = new $migrationClass($connection, new NullLogger());
            self::assertInstanceOf(AbstractMigration::class, $migration);
            $migration->up($schema);
            foreach ($connection->getDatabasePlatform()->getCreateTableSQL($schema->getTable('gutenbr_generation_attempt')) as $sql) {
                $connection->executeStatement($sql);
            }

            $channel = $manager->getReference(ChannelInterface::class, 1);
            self::assertInstanceOf(ChannelInterface::class, $channel);
            $generation = new GutenbrGeneration('product', 42, 'fr_FR', 'FR', 'DESC01', [], str_repeat('a', 64));
            $manager->persist($generation);
            $unknown = new GutenbrGenerationAttempt('key-unknown', $channel, 'DESC01', 'product', 42, null, 7);
            $success = new GutenbrGenerationAttempt('key-success', $channel, 'DESC01', 'product', null, 'draft-1', 7);
            $success->markSucceeded(['result' => 'texte']);
            $success->setGeneration($generation);
            $failure = new GutenbrGenerationAttempt('key-failed', $channel, 'DESC01', 'product', 42, null, 7);
            $failure->markFailed('Erreur sécurisée');
            foreach ([$unknown, $success, $failure] as $attempt) {
                $manager->persist($attempt);
            }
            $manager->flush();
            $ids = [$unknown->getId(), $success->getId(), $failure->getId()];
            $manager->clear();

            $unknown = $manager->find(GutenbrGenerationAttempt::class, $ids[0]);
            $success = $manager->find(GutenbrGenerationAttempt::class, $ids[1]);
            $failure = $manager->find(GutenbrGenerationAttempt::class, $ids[2]);
            self::assertInstanceOf(GutenbrGenerationAttempt::class, $unknown);
            self::assertInstanceOf(GutenbrGenerationAttempt::class, $success);
            self::assertInstanceOf(GutenbrGenerationAttempt::class, $failure);
            self::assertSame('unknown', $unknown->getStatus());
            self::assertNull($unknown->getFinishedAt());
            self::assertNull($unknown->getResponse());
            self::assertSame(1, $unknown->getChannel()->getId());
            self::assertSame(7, $unknown->getAdminId());
            self::assertSame('key-unknown', $unknown->getAttemptKey());
            self::assertSame('product', $unknown->getResourceType());
            self::assertSame(42, $unknown->getResourceId());
            self::assertSame('DESC01', $unknown->getServiceCode());
            self::assertNotNull($unknown->getCreatedAt());
            self::assertSame('succeeded', $success->getStatus());
            self::assertSame('draft-1', $success->getDraftId());
            self::assertNull($success->getResourceId());
            self::assertSame(['result' => 'texte'], $success->getResponse());
            self::assertNotNull($success->getFinishedAt());
            self::assertNotNull($success->getGeneration());
            self::assertSame('failed', $failure->getStatus());
            self::assertSame('Erreur sécurisée', $failure->getSafeError());
            self::assertNotNull($failure->getFinishedAt());
            self::assertArrayHasKey('idx_gutenbr_attempt_quota', $connection->createSchemaManager()->listTableIndexes('gutenbr_generation_attempt'));

            $manager->persist(new GutenbrGenerationAttempt('key-unknown', $unknown->getChannel(), 'DESC01', 'product', 42, null, 7));
            $this->expectException(UniqueConstraintViolationException::class);
            $manager->flush();
        } finally {
            $kernel->shutdown();
        }
    }
}
