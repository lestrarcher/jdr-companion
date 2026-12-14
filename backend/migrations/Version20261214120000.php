<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214120000 extends AbstractMigration
{
    public function getDescription(): string { return 'Configure the passive 2014 Improved Divine Smite weapon damage.'; }
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
UPDATE character_feature_definition
SET attack_effects = (COALESCE(attack_effects::jsonb, '[]'::jsonb) || '[{"key":"improved-divine-smite","type":"melee-weapon-extra-damage","dice":"1d8","damageType":"radiant"}]'::jsonb)::json, updated_at = NOW()
WHERE slug = 'improved-divine-smite' AND origin = 'OFFICIAL' AND owner_id IS NULL AND activation_type = 'passive'
AND NOT EXISTS (SELECT 1 FROM jsonb_array_elements(COALESCE(attack_effects::jsonb, '[]'::jsonb)) e WHERE e->>'key' = 'improved-divine-smite')
SQL);
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preserve configured feature effects.'); }
}
