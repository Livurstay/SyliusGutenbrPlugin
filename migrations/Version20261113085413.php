<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261113085413 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE gutenbr_config (id INT AUTO_INCREMENT NOT NULL, api_key_encrypted LONGTEXT DEFAULT NULL, default_writer_code VARCHAR(20) DEFAULT NULL, locale_map JSON NOT NULL, services JSON NOT NULL, brand_source JSON NOT NULL, auto_apply TINYINT NOT NULL, enabled TINYINT NOT NULL, channel_id INT NOT NULL, UNIQUE INDEX uniq_gutenbr_config_channel (channel_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE gutenbr_generation (id INT AUTO_INCREMENT NOT NULL, resource_type VARCHAR(32) NOT NULL, resource_id INT NOT NULL, locale VARCHAR(10) NOT NULL, lang VARCHAR(10) NOT NULL, service_code VARCHAR(20) NOT NULL, writer_code VARCHAR(20) DEFAULT NULL, status VARCHAR(20) NOT NULL, input_payload JSON NOT NULL, input_hash VARCHAR(64) NOT NULL, raw_response JSON DEFAULT NULL, cost INT DEFAULT NULL, error_message LONGTEXT DEFAULT NULL, attempts SMALLINT NOT NULL, job_id VARCHAR(64) DEFAULT NULL, batch_id VARCHAR(36) DEFAULT NULL, created_at DATETIME NOT NULL, generated_at DATETIME DEFAULT NULL, applied_at DATETIME DEFAULT NULL, channel_id INT DEFAULT NULL, INDEX IDX_B178AC0872F5A1AA (channel_id), INDEX idx_gutenbr_gen_resource (resource_type, resource_id, locale, service_code), INDEX idx_gutenbr_gen_hash (input_hash), INDEX idx_gutenbr_gen_job (job_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE gutenbr_config ADD CONSTRAINT FK_7AA40FC572F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE gutenbr_generation ADD CONSTRAINT FK_B178AC0872F5A1AA FOREIGN KEY (channel_id) REFERENCES sylius_channel (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE gutenbr_config DROP FOREIGN KEY FK_7AA40FC572F5A1AA');
        $this->addSql('ALTER TABLE gutenbr_generation DROP FOREIGN KEY FK_B178AC0872F5A1AA');
        $this->addSql('DROP TABLE gutenbr_config');
        $this->addSql('DROP TABLE gutenbr_generation');
    }
}
