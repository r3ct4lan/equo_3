<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store ordered expense contributions. Legacy expenses keep their implicit single payer.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE debt_payers (
                debt_id UUID NOT NULL,
                user_id UUID NOT NULL,
                position INT NOT NULL CHECK (position >= 0),
                amount INT NOT NULL CHECK (amount > 0),
                PRIMARY KEY (debt_id, user_id),
                CONSTRAINT fk_debt_payers_debt FOREIGN KEY (debt_id) REFERENCES debt (id) ON DELETE RESTRICT,
                CONSTRAINT fk_debt_payers_user FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE RESTRICT,
                CONSTRAINT uniq_debt_payers_position UNIQUE (debt_id, position)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_debt_payers_user ON debt_payers (user_id, debt_id)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM debt_payers LIMIT 1'), 'Cannot discard recorded expense contributions.');
        $this->addSql('DROP TABLE debt_payers');
    }
}
