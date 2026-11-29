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
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\MySqlPlatform),
            "Migration can only be executed safely on MySQL or MariaDB."
        );

        $this->addSql('ALTER TABLE upassist_neos_mcp_accesstoken ADD grantedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\MySqlPlatform),
            "Migration can only be executed safely on MySQL or MariaDB."
        );

        $this->addSql('ALTER TABLE upassist_neos_mcp_accesstoken DROP grantedat');
    }
}
