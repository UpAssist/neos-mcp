<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Editor access: when a connection (account + client) began, shown in the backend module as "since".
 */
final class Version20261127174500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Editor access: accesstoken.grantedat';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSqlPlatform),
            "Migration can only be executed safely on PostgreSQL."
        );

        $this->addSql('ALTER TABLE upassist_neos_mcp_accesstoken ADD grantedat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('COMMENT ON COLUMN upassist_neos_mcp_accesstoken.grantedat IS \'(DC2Type:datetime_immutable)\'');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSqlPlatform),
            "Migration can only be executed safely on PostgreSQL."
        );

        $this->addSql('ALTER TABLE upassist_neos_mcp_accesstoken DROP grantedat');
    }
}
