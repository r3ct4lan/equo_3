<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219000300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow owner-managed guests with no sign-in methods and a single-use account claim.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL is required.');
        $this->addSql(<<<'SQL'
            ALTER TABLE app_user
              ADD guest_owner_id UUID DEFAULT NULL,
              ADD CONSTRAINT fk_app_user_guest_owner FOREIGN KEY (guest_owner_id) REFERENCES app_user(id) ON DELETE RESTRICT,
              DROP CONSTRAINT chk_app_user_login_method
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE app_user ADD CONSTRAINT chk_app_user_login_method CHECK (
                (guest_owner_id IS NULL AND merged_into_id IS NULL AND (email IS NOT NULL OR telegram_id IS NOT NULL))
                OR (guest_owner_id IS NOT NULL AND guest_owner_id <> id AND merged_into_id IS NULL AND is_active
                    AND email IS NULL AND password_hash IS NULL AND telegram_id IS NULL AND pending_invitation_id IS NULL)
                OR (merged_into_id IS NOT NULL AND merged_into_id <> id AND NOT is_active AND email IS NULL
                    AND password_hash IS NULL AND telegram_id IS NULL AND pending_invitation_id IS NULL)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_app_user_guest_owner ON app_user (guest_owner_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE guest_invitation (
                id UUID PRIMARY KEY,
                guest_id UUID NOT NULL,
                owner_id UUID NOT NULL,
                claimant_id UUID DEFAULT NULL,
                token_hash TEXT NOT NULL,
                verification_hash TEXT DEFAULT NULL,
                failed_attempts SMALLINT DEFAULT 0 NOT NULL,
                created_at TIMESTAMPTZ(0) NOT NULL,
                expires_at TIMESTAMPTZ(0) NOT NULL,
                claimed_at TIMESTAMPTZ(0) DEFAULT NULL,
                revoked_at TIMESTAMPTZ(0) DEFAULT NULL,
                confirmed_at TIMESTAMPTZ(0) DEFAULT NULL,
                CONSTRAINT fk_guest_invitation_guest FOREIGN KEY (guest_id) REFERENCES app_user(id) ON DELETE RESTRICT,
                CONSTRAINT fk_guest_invitation_owner FOREIGN KEY (owner_id) REFERENCES app_user(id) ON DELETE RESTRICT,
                CONSTRAINT fk_guest_invitation_claimant FOREIGN KEY (claimant_id) REFERENCES app_user(id) ON DELETE RESTRICT,
                CHECK (guest_id <> owner_id AND claimant_id NOT IN (owner_id, guest_id)),
                CHECK (expires_at > created_at),
                CHECK ((claimed_at IS NULL) = (claimant_id IS NULL)),
                CHECK ((verification_hash IS NOT NULL) = (claimed_at IS NOT NULL AND confirmed_at IS NULL AND revoked_at IS NULL)),
                CHECK (confirmed_at IS NULL OR (claimed_at IS NOT NULL AND revoked_at IS NULL)),
                CHECK (failed_attempts BETWEEN 0 AND 5 AND (failed_attempts < 5 OR revoked_at IS NOT NULL))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_guest_invitation_token ON guest_invitation (token_hash)');
        $this->addSql('CREATE UNIQUE INDEX uniq_guest_invitation_open ON guest_invitation (guest_id) WHERE revoked_at IS NULL AND confirmed_at IS NULL');
        $this->addSql('CREATE INDEX idx_guest_invitation_owner ON guest_invitation (owner_id)');
        $this->addSql('CREATE INDEX idx_guest_invitation_claimant ON guest_invitation (claimant_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Guest identities and financial history must be preserved.');
    }
}
