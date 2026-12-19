<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Generalize the beast reference catalogue with typed creature classifications; preserve all existing IDs and profiles.';
    }

    public function up(Schema $schema): void
    {
        // The pre-existing catalogue was exclusively reserved for beasts, including incomplete profiles.
        $this->addSql("ALTER TABLE beast ADD creature_type VARCHAR(24) DEFAULT 'beast' NOT NULL");
        $this->addSql("ALTER TABLE beast ADD creature_subtypes JSON DEFAULT '[]' NOT NULL");
        $this->addSql("ALTER TABLE beast ADD CONSTRAINT chk_beast_creature_type CHECK (creature_type IN ('aberration','beast','celestial','construct','dragon','elemental','fey','fiend','giant','humanoid','monstrosity','ooze','plant','undead'))");
        $this->addSql("ALTER TABLE beast ADD CONSTRAINT chk_beast_creature_subtypes CHECK (json_typeof(creature_subtypes) = 'array')");
        $this->addSql('CREATE INDEX idx_beast_creature_type ON beast (creature_type)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Do not silently reclassify non-beast creatures as beasts or lose subtype information.');
    }
}
