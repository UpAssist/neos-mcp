<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Editor access (Neos 9): provenance of the AI workspaces this package created, one per content repository and
 * workspace name (AiWorkspaceRecord), bound to the WorkspaceWasCreated event that created the workspace.
 *
 * The token tables come from the migrations shared with 1.x (Version20261126133231, Version20261127172119 and
 * Version20261127174500, same versions and SQL), so a Neos 8 site that upgrades keeps them as they are.
 */
final class Version20261127180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Editor access: table upassist_neos_mcp_aiworkspace';
    }

    public function up(Schema $schema): void
    {
        $this->guard();

        $this->addSql('CREATE TABLE upassist_neos_mcp_aiworkspace (persistence_object_identifier VARCHAR(40) NOT NULL, contentrepositoryid VARCHAR(16) NOT NULL, workspacename VARCHAR(36) NOT NULL, userid VARCHAR(40) NOT NULL, createdat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', creationeventid VARCHAR(36) NOT NULL, creationsequencenumber BIGINT NOT NULL, UNIQUE INDEX UNIQ_8D72C40B39F54E82F516D690 (contentrepositoryid, workspacename), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->guard();

        $this->addSql('DROP TABLE upassist_neos_mcp_aiworkspace');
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
