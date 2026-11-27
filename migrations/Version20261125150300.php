<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125150300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add durable generation attempts.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('gutenbr_generation_attempt');
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('channel_id', 'integer');
        $table->addColumn('generation_id', 'integer', ['notnull' => false]);
        $table->addColumn('attempt_key', 'string', ['length' => 255]);
        $table->addColumn('service_code', 'string', ['length' => 20]);
        $table->addColumn('resource_type', 'string', ['length' => 32]);
        $table->addColumn('resource_id', 'integer', ['notnull' => false]);
        $table->addColumn('draft_id', 'string', ['length' => 255, 'notnull' => false]);
        $table->addColumn('admin_id', 'integer');
        $table->addColumn('status', 'string', ['length' => 20]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('finished_at', 'datetime_immutable', ['notnull' => false]);
        $table->addColumn('response', 'json', ['notnull' => false]);
        $table->addColumn('safe_error', 'text', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['attempt_key'], 'uniq_gutenbr_attempt_key');
        $table->addIndex(['admin_id', 'channel_id', 'created_at'], 'idx_gutenbr_attempt_quota');
        $table->addForeignKeyConstraint('sylius_channel', ['channel_id'], ['id']);
        $table->addForeignKeyConstraint('gutenbr_generation', ['generation_id'], ['id'], ['onDelete' => 'SET NULL']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('gutenbr_generation_attempt');
    }
}
