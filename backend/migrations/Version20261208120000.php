<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist the ordinary expense split method and original assignment values.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE debt ADD split JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE debt DROP split');
    }
}
