<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Editor access: storage for OAuth access tokens, refresh tokens and authorization codes (token ids only).
 */
final class Version20261126133231 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Editor access: OAuth token storage';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\MySqlPlatform),
            "Migration can only be executed safely on MySQL or MariaDB."
        );

        $this->addSql('CREATE TABLE upassist_neos_mcp_accesstoken (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid LONGTEXT NOT NULL, scopes JSON NOT NULL COMMENT \'(DC2Type:json)\', expiresat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', revokedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', lastusedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX upassist_neos_mcp_accesstoken_account (accountidentifier), UNIQUE INDEX UNIQ_C50BB034225A4421 (tokenid), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE upassist_neos_mcp_authcode (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid LONGTEXT NOT NULL, scopes JSON NOT NULL COMMENT \'(DC2Type:json)\', expiresat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', revokedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX upassist_neos_mcp_authcode_account (accountidentifier), UNIQUE INDEX UNIQ_573BE522225A4421 (tokenid), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE upassist_neos_mcp_refreshtoken (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid LONGTEXT NOT NULL, scopes JSON NOT NULL COMMENT \'(DC2Type:json)\', accesstokenid VARCHAR(80) NOT NULL, expiresat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', revokedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX upassist_neos_mcp_refreshtoken_account (accountidentifier), UNIQUE INDEX UNIQ_5B3A722D225A4421 (tokenid), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\MySqlPlatform),
            "Migration can only be executed safely on MySQL or MariaDB."
        );

        $this->addSql('DROP TABLE upassist_neos_mcp_accesstoken');
        $this->addSql('DROP TABLE upassist_neos_mcp_authcode');
        $this->addSql('DROP TABLE upassist_neos_mcp_refreshtoken');
    }
}
