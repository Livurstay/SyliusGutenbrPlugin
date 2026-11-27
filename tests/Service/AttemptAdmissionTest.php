<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Service;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\TestApplication\Kernel;
use SyliusGutenbrPlugin\Entity\GutenbrGeneration;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;
use SyliusGutenbrPlugin\Service\AttemptAdmission;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class AttemptAdmissionTest extends TestCase
{
    public function testInvalidConfigurationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AttemptAdmission(0, 60);
    }

    public function testUnsupportedDatabaseFailsClosed(): void
    {
        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $configured = $container->get('doctrine.orm.entity_manager');
            self::assertInstanceOf(EntityManagerInterface::class, $configured);
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $manager = new EntityManager($connection, $configured->getConfiguration(), $configured->getEventManager());
            $attempt = new GutenbrGenerationAttempt('key', $this->createMock(ChannelInterface::class), 'DESC01', 'product', 1, null, 1);
            self::assertSame('storage_error', (new AttemptAdmission())->reserve($manager, $attempt));
            self::assertNull($attempt->getId());
        } finally {
            $kernel->shutdown();
        }
    }

    public function testReservationsOnMariaDb(): void
    {
        $url = getenv('ATTEMPT_ADMISSION_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set ATTEMPT_ADMISSION_TEST_DATABASE_URL to an empty dedicated MariaDB database.');
        }

        $kernel = new Kernel('test', true);
        $created = [];
        $connection = null;

        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            self::assertInstanceOf(ContainerInterface::class, $container);
            $configured = $container->get('doctrine.orm.entity_manager');
            self::assertInstanceOf(EntityManagerInterface::class, $configured);
            $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($url);
            $connection = DriverManager::getConnection($params);
            $manager = new EntityManager($connection, $configured->getConfiguration(), $configured->getEventManager());
            $connection->executeStatement('CREATE TABLE sylius_channel (id INT PRIMARY KEY) ENGINE=InnoDB');
            $created[] = 'sylius_channel';
            $connection->executeStatement('INSERT INTO sylius_channel (id) VALUES (1), (2)');
            (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(GutenbrGeneration::class)]);
            $created[] = 'gutenbr_generation';
            (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(GutenbrGenerationAttempt::class)]);
            $created[] = 'gutenbr_generation_attempt';

            $channel = $manager->getReference(ChannelInterface::class, 1);
            $otherChannel = $manager->getReference(ChannelInterface::class, 2);
            self::assertInstanceOf(ChannelInterface::class, $channel);
            self::assertInstanceOf(ChannelInterface::class, $otherChannel);
            $admission = new AttemptAdmission(1, 60);
            $attempt = static fn (string $key, ChannelInterface $channel, int $admin): GutenbrGenerationAttempt => new GutenbrGenerationAttempt($key, $channel, 'DESC01', 'product', 1, null, $admin);
            self::assertSame('accepted', $admission->reserve($manager, $attempt('first', $channel, 1)));
            self::assertSame('duplicate', $admission->reserve($manager, $attempt('first', $channel, 1)));
            self::assertSame('rate_limited', $admission->reserve($manager, $attempt('second', $channel, 1)));
            self::assertSame('accepted', $admission->reserve($manager, $attempt('other-admin', $channel, 2)));
            self::assertSame('accepted', $admission->reserve($manager, $attempt('other-channel', $otherChannel, 1)));
            $connection->executeStatement("UPDATE gutenbr_generation_attempt SET created_at = '2000-01-01 00:00:00' WHERE attempt_key = 'first'");
            self::assertSame('accepted', $admission->reserve($manager, $attempt('after-window', $channel, 1)));
            $connection->beginTransaction();
            self::assertSame('storage_error', $admission->reserve($manager, $attempt('nested', $channel, 1)));
            self::assertTrue($connection->isTransactionActive());
            $connection->rollBack();
            self::assertSame(4, (int) $connection->fetchOne('SELECT COUNT(*) FROM gutenbr_generation_attempt'));

            if (function_exists('pcntl_fork')) {
                $connection->close();
                $sockets = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
                self::assertNotFalse($sockets);
                $pid = pcntl_fork();
                self::assertNotSame(-1, $pid);
                if ($pid === 0) {
                    fclose($sockets[0]);
                    $childConnection = DriverManager::getConnection($params);
                    $childManager = new EntityManager($childConnection, $configured->getConfiguration(), $configured->getEventManager());
                    $childChannel = $childManager->getReference(ChannelInterface::class, 1);
                    self::assertInstanceOf(ChannelInterface::class, $childChannel);
                    fwrite($sockets[1], "ready\n");
                    fgets($sockets[1]);
                    fwrite($sockets[1], $admission->reserve($childManager, $attempt('concurrent', $childChannel, 99)) . "\n");
                    fclose($sockets[1]);
                    exit(0);
                }

                fclose($sockets[1]);
                self::assertSame("ready\n", fgets($sockets[0]));
                $connection->beginTransaction();
                $connection->fetchOne('SELECT id FROM sylius_channel WHERE id = 1 FOR UPDATE');
                fwrite($sockets[0], "go\n");
                usleep(200000);
                $connection->executeStatement("INSERT INTO gutenbr_generation_attempt (channel_id, attempt_key, service_code, resource_type, resource_id, admin_id, status, created_at) VALUES (1, 'locked', 'DESC01', 'product', 1, 99, 'unknown', CURRENT_TIMESTAMP)");
                $connection->commit();
                self::assertSame("rate_limited\n", fgets($sockets[0]));
                fclose($sockets[0]);
                pcntl_waitpid($pid, $status);
                self::assertSame(0, pcntl_wexitstatus($status));
            }
        } finally {
            if ($connection !== null) {
                $connection->close();
                foreach (array_reverse($created) as $table) {
                    $connection->executeStatement('DROP TABLE ' . $connection->quoteIdentifier($table));
                }
            }
            $kernel->shutdown();
        }
    }
}
