<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Editor access (OAuth): access tokens, authorization codes and refresh tokens. The final schema of the 1.x line in one
 * migration: including grantedat on the access tokens and the index on refreshtoken.accesstokenid.
 */
final class Version20261128120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Editor access: tables upassist_neos_mcp_accesstoken, upassist_neos_mcp_authcode and upassist_neos_mcp_refreshtoken';
    }

    public function up(Schema $schema): void
    {
        $this->guard();

        $this->addSql('CREATE TABLE upassist_neos_mcp_accesstoken (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid LONGTEXT NOT NULL, scopes JSON NOT NULL COMMENT \'(DC2Type:json)\', expiresat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', revokedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', lastusedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', grantedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX upassist_neos_mcp_accesstoken_account (accountidentifier), UNIQUE INDEX UNIQ_C50BB034225A4421 (tokenid), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE upassist_neos_mcp_authcode (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid LONGTEXT NOT NULL, scopes JSON NOT NULL COMMENT \'(DC2Type:json)\', expiresat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', revokedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX upassist_neos_mcp_authcode_account (accountidentifier), UNIQUE INDEX UNIQ_573BE522225A4421 (tokenid), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE upassist_neos_mcp_refreshtoken (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid LONGTEXT NOT NULL, scopes JSON NOT NULL COMMENT \'(DC2Type:json)\', accesstokenid VARCHAR(80) NOT NULL, expiresat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', revokedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX upassist_neos_mcp_refreshtoken_account (accountidentifier), INDEX upassist_neos_mcp_refreshtoken_accesstoken (accesstokenid), UNIQUE INDEX UNIQ_5B3A722D225A4421 (tokenid), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->guard();

        $this->addSql('DROP TABLE upassist_neos_mcp_accesstoken');
        $this->addSql('DROP TABLE upassist_neos_mcp_authcode');
        $this->addSql('DROP TABLE upassist_neos_mcp_refreshtoken');
    }

    private function guard(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !($platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform || $platform instanceof \Doctrine\DBAL\Platforms\MariaDBPlatform),
            "Migration can only be executed safely on MySQL or MariaDB."
        );
    }
}
