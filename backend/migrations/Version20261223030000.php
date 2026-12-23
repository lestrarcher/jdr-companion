<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow shared or build-scoped non-ASI adjustments, preserving every existing owner; ASIs remain build-scoped.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE character_ability_adjustment DROP CONSTRAINT check_adjustment_owner');
        $this->addSql("ALTER TABLE character_ability_adjustment ADD CONSTRAINT check_adjustment_owner CHECK ((character_id IS NOT NULL AND build_id IS NULL AND source <> 'ability-score-improvement') OR (character_id IS NULL AND build_id IS NOT NULL))");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Build-scoped narrative adjustments cannot be made shared without changing their meaning.');
    }
}
