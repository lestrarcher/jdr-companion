<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Optional spell-level progression for explicit spirit templates; existing profiles remain static.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE beast ADD spirit_scaling JSON DEFAULT NULL');
        $this->addSql("ALTER TABLE beast ADD CONSTRAINT chk_beast_spirit_scaling CHECK (spirit_scaling IS NULL OR (json_typeof(spirit_scaling) = 'object' AND challenge_rating IS NULL AND familiar_eligibility = 'none'))");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Spirit progression configurations must not be discarded silently.');
    }
}
