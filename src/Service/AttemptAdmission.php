<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Service;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use SyliusGutenbrPlugin\Entity\GutenbrGenerationAttempt;

final class AttemptAdmission
{
    public function __construct(private int $limit = 10, private int $windowSeconds = 60)
    {
        if ($limit < 1 || $windowSeconds < 1) {
            throw new \InvalidArgumentException('The admission limit and window must be positive.');
        }
    }

    public function reserve(EntityManagerInterface $em, GutenbrGenerationAttempt $attempt): string
    {
        try {
            $connection = $em->getConnection();
        } catch (\Throwable) {
            return 'storage_error';
        }
        $started = false;

        try {
            if (!$em->isOpen() || $connection->isTransactionActive() || $attempt->getId() !== null) {
                return 'storage_error';
            }

            $platform = $connection->getDatabasePlatform();
            if (!$platform instanceof AbstractMySQLPlatform && !$platform instanceof PostgreSQLPlatform) {
                return 'storage_error';
            }

            $metadata = $em->getClassMetadata($attempt->getChannel()::class);
            $channelId = $attempt->getChannel()->getId();
            if ($channelId === null) {
                return 'storage_error';
            }

            $channelTable = $metadata->getTableName();
            $attemptTable = $em->getClassMetadata(GutenbrGenerationAttempt::class)->getTableName();
            if ($platform instanceof AbstractMySQLPlatform) {
                foreach ([$channelTable, $attemptTable] as $table) {
                    $engine = $connection->fetchOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
                    if (!is_string($engine) || strcasecmp($engine, 'InnoDB') !== 0) {
                        return 'storage_error';
                    }
                }
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            $connection->beginTransaction();
            $started = true;
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            $table = $connection->quoteIdentifier($channelTable);
            $idColumn = $connection->quoteIdentifier($metadata->getSingleIdentifierColumnName());
            if ($connection->fetchOne("SELECT $idColumn FROM $table WHERE $idColumn = ? FOR UPDATE", [$channelId]) === false) {
                throw new \RuntimeException('Channel not found.');
            }

            $table = $connection->quoteIdentifier($attemptTable);
            if ($connection->fetchOne("SELECT 1 FROM $table WHERE attempt_key = ?", [$attempt->getAttemptKey()]) !== false) {
                $connection->rollBack();

                return 'duplicate';
            }

            $since = (new DateTimeImmutable())->modify(sprintf('-%d seconds', $this->windowSeconds));
            $count = $connection->fetchOne("SELECT COUNT(*) FROM $table WHERE admin_id = ? AND channel_id = ? AND created_at >= ?", [$attempt->getAdminId(), $channelId, $since->format('Y-m-d H:i:s')]);
            if ((int) $count >= $this->limit) {
                $connection->rollBack();

                return 'rate_limited';
            }

            $em->persist($attempt);
            $em->flush();
            $connection->commit();

            return 'accepted';
        } catch (\Throwable $exception) {
            if ($started && $connection->isTransactionActive()) {
                try {
                    $connection->rollBack();
                } catch (\Throwable) {
                    return 'storage_error';
                }
            }

            if ($exception instanceof UniqueConstraintViolationException) {
                try {
                    $table = $connection->quoteIdentifier($em->getClassMetadata(GutenbrGenerationAttempt::class)->getTableName());
                    if ($connection->fetchOne("SELECT 1 FROM $table WHERE attempt_key = ?", [$attempt->getAttemptKey()]) !== false) {
                        return 'duplicate';
                    }
                } catch (\Throwable) {
                }
            }

            return 'storage_error';
        }
    }
}
