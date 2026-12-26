<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve the order of invitations issued within the same second.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE connect_invitation ADD issued_order INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE connect_invitation DROP issued_order');
    }
}
