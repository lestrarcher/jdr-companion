<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Attribute background abilities through the existing character feature catalogue.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('LOCK TABLE character_feature_definition, character_feature_rule, character_background IN ACCESS EXCLUSIVE MODE');
        $this->addSql('ALTER TABLE character_feature_rule ADD character_background_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE character_feature_rule ADD CONSTRAINT fk_feature_rule_background FOREIGN KEY (character_background_id) REFERENCES character_background (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX idx_feature_rule_background ON character_feature_rule (character_background_id)');
        $this->addSql('ALTER TABLE character_feature_rule DROP CONSTRAINT chk_feature_rule_one_source');
        $this->addSql('ALTER TABLE character_feature_rule ADD CONSTRAINT chk_feature_rule_one_source CHECK (num_nonnulls(character_class_id, character_subclass_id, character_race_id, feat_id, progression_definition_id, character_background_id) = 1)');
        $this->addSql('ALTER TABLE character_feature_rule ADD CONSTRAINT chk_feature_rule_background_level CHECK (character_background_id IS NULL OR unlock_level = 1)');
        $this->addSql("CREATE UNIQUE INDEX uniq_background_feature_level_off ON character_feature_rule (character_background_id, feature_definition_id, unlock_level) WHERE origin = 'OFFICIAL' AND character_background_id IS NOT NULL");
        $this->addSql("CREATE UNIQUE INDEX uniq_background_feature_level_own ON character_feature_rule (owner_id, character_background_id, feature_definition_id, unlock_level) WHERE origin = 'CUSTOM' AND character_background_id IS NOT NULL");
        $this->addSql(self::legacyBackfillSql());
    }

    /** Keep the legacy text as a snapshot; do not overwrite any existing definition. */
    public static function legacyBackfillSql(): string
    {
        return <<<'SQL'
WITH migrated AS (
    INSERT INTO character_feature_definition
        (slug, name, description, activation_type, visible, custom, created_at, updated_at, origin, owner_id)
    SELECT 'background-aptitude-' || slug,
           CASE WHEN NULLIF(BTRIM(feature_name), '') IS NULL THEN 'Aptitude — ' || name ELSE feature_name END,
           feature_description, 'passive', true, origin = 'CUSTOM', NOW(), NOW(), origin, owner_id
    FROM character_background
    WHERE NULLIF(BTRIM(feature_name), '') IS NOT NULL OR NULLIF(BTRIM(feature_description), '') IS NOT NULL
    RETURNING id, slug
)
INSERT INTO character_feature_rule
    (feature_definition_id, character_background_id, unlock_level, display_order, origin, owner_id)
SELECT m.id, b.id, 1, 0, b.origin, b.owner_id
FROM migrated m JOIN character_background b ON m.slug = 'background-aptitude-' || b.slug
SQL;
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve migrated definitions, icons and later attributions.');
    }
}
