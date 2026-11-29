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
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSqlPlatform),
            "Migration can only be executed safely on PostgreSQL."
        );

        $this->addSql('CREATE TABLE upassist_neos_mcp_accesstoken (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid TEXT NOT NULL, scopes JSON NOT NULL, expiresat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, revokedat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, lastusedat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(persistence_object_identifier))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C50BB034225A4421 ON upassist_neos_mcp_accesstoken (tokenid)');
        $this->addSql('CREATE INDEX upassist_neos_mcp_accesstoken_account ON upassist_neos_mcp_accesstoken (accountidentifier)');
        $this->addSql('COMMENT ON COLUMN upassist_neos_mcp_accesstoken.expiresat IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN upassist_neos_mcp_accesstoken.revokedat IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN upassist_neos_mcp_accesstoken.lastusedat IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE TABLE upassist_neos_mcp_authcode (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid TEXT NOT NULL, scopes JSON NOT NULL, expiresat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, revokedat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(persistence_object_identifier))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_573BE522225A4421 ON upassist_neos_mcp_authcode (tokenid)');
        $this->addSql('CREATE INDEX upassist_neos_mcp_authcode_account ON upassist_neos_mcp_authcode (accountidentifier)');
        $this->addSql('COMMENT ON COLUMN upassist_neos_mcp_authcode.expiresat IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN upassist_neos_mcp_authcode.revokedat IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('CREATE TABLE upassist_neos_mcp_refreshtoken (persistence_object_identifier VARCHAR(40) NOT NULL, tokenid VARCHAR(80) NOT NULL, accountidentifier VARCHAR(255) NOT NULL, clientid TEXT NOT NULL, scopes JSON NOT NULL, accesstokenid VARCHAR(80) NOT NULL, expiresat TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, revokedat TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY(persistence_object_identifier))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5B3A722D225A4421 ON upassist_neos_mcp_refreshtoken (tokenid)');
        $this->addSql('CREATE INDEX upassist_neos_mcp_refreshtoken_account ON upassist_neos_mcp_refreshtoken (accountidentifier)');
        $this->addSql('COMMENT ON COLUMN upassist_neos_mcp_refreshtoken.expiresat IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN upassist_neos_mcp_refreshtoken.revokedat IS \'(DC2Type:datetime_immutable)\'');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform
                || $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSqlPlatform),
            "Migration can only be executed safely on PostgreSQL."
        );

        $this->addSql('DROP TABLE upassist_neos_mcp_accesstoken');
        $this->addSql('DROP TABLE upassist_neos_mcp_authcode');
        $this->addSql('DROP TABLE upassist_neos_mcp_refreshtoken');
    }
}
