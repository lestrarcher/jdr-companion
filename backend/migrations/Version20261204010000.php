<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Versioned character effects and origin session; preserve historical HP effect uniqueness.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE character_active_effect ADD definition_version INT DEFAULT NULL, ADD origin_session_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_active_effect_origin_session ON character_active_effect (origin_session_id)');
        $this->addSql('ALTER TABLE character_active_effect ADD CONSTRAINT fk_active_effect_origin_session FOREIGN KEY (origin_session_id) REFERENCES game_session (id) ON DELETE SET NULL');
        $this->addSql('DROP INDEX uniq_character_active_effect_target_type');
        $this->addSql('CREATE UNIQUE INDEX uniq_character_active_effect_target_type ON character_active_effect (target_character_id, effect_type) WHERE definition_version IS NULL');
    }

    public function down(Schema $schema): void
    {
        // Restoring the old uniqueness would lose valid independent occurrences.
        $this->throwIrreversibleMigrationException('Les occurrences versionnées doivent être traitées explicitement avant tout retour arrière.');
    }
}
