<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Support one automatic share per creditor and participant and repayments linked to an expense.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL is required.');
        $this->addSql('DROP INDEX uniq_transfer_debt_share');
        $this->addSql("CREATE UNIQUE INDEX uniq_transfer_debt_share ON transfer (debt_participant_id, sender_id) WHERE type = 'DEBT_SHARE' AND NOT hidden_by_merge");
        $this->addSql(<<<'SQL'
            ALTER TABLE transfer
                ADD related_debt_id UUID,
                ADD CONSTRAINT fk_transfer_related_debt FOREIGN KEY (related_debt_id) REFERENCES debt(id) ON DELETE RESTRICT,
                ADD CONSTRAINT chk_transfer_related_debt CHECK (
                    related_debt_id IS NULL OR (type = 'MANUAL' AND related_transfer_id IS NULL AND settlement_rate IS NOT NULL)
                )
            SQL);
        $this->addSql('CREATE INDEX idx_transfer_related_debt ON transfer (related_debt_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Multiple creditor shares and recorded repayments must be preserved.');
    }
}
