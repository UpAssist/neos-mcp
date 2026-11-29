<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Editor access: index on the access token a refresh token belongs to (looked up when listing and revoking connections).
 */
final class Version20261127172119 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Editor access: index on refreshtoken.accesstokenid';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\MySqlPlatform),
            "Migration can only be executed safely on MySQL or MariaDB."
        );

        $this->addSql('CREATE INDEX upassist_neos_mcp_refreshtoken_accesstoken ON upassist_neos_mcp_refreshtoken (accesstokenid)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\MySqlPlatform),
            "Migration can only be executed safely on MySQL or MariaDB."
        );

        $this->addSql('DROP INDEX upassist_neos_mcp_refreshtoken_accesstoken ON upassist_neos_mcp_refreshtoken');
    }
}
