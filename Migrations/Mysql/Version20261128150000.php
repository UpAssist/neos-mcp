<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Editor access (Neos 9): bind each AI workspace record to the WorkspaceWasCreated event of the workspace it was
 * written for (instance binding).
 */
final class Version20261128150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Editor access: creationeventid and creationsequencenumber on upassist_neos_mcp_aiworkspace';
    }

    public function up(Schema $schema): void
    {
        $this->guard();

        // Existing records get '' / 0: unbound, never adopted (409) until the workspace is created again.
        $this->addSql("ALTER TABLE upassist_neos_mcp_aiworkspace ADD creationeventid VARCHAR(36) DEFAULT '' NOT NULL, ADD creationsequencenumber BIGINT DEFAULT 0 NOT NULL");
        $this->addSql('ALTER TABLE upassist_neos_mcp_aiworkspace ALTER creationeventid DROP DEFAULT, ALTER creationsequencenumber DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->guard();

        $this->addSql('ALTER TABLE upassist_neos_mcp_aiworkspace DROP creationeventid, DROP creationsequencenumber');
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
