<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Data only. Existing session counters are preserved by the normal synchronizer. */
final class Version20261204020000 extends AbstractMigration
{
    public function getDescription(): string { return 'Chant de lame Tasha : activation bonus et ressource maîtrise/repos long.'; }
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $$
DECLARE resource_id INTEGER;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM character_feature_definition WHERE slug='bladesinging-bladesong' AND origin='OFFICIAL' AND owner_id IS NULL AND custom=false) THEN
        RAISE EXCEPTION 'Chant de lame : capacité officielle absente';
    END IF;
    INSERT INTO trackable_resource_definition
        (slug, name, recharge_type, maximum_type, base_maximum, multiplier, minimum_maximum, scaling_ability, custom, created_at, updated_at, origin, owner_id)
    VALUES ('bladesong', 'Chant de lame', 'long-rest', 'proficiency-bonus', 0, 1, 0, NULL, false, NOW(), NOW(), 'OFFICIAL', NULL)
    ON CONFLICT (slug) DO NOTHING;
    SELECT id INTO resource_id FROM trackable_resource_definition WHERE slug='bladesong'
        AND origin='OFFICIAL' AND owner_id IS NULL AND custom=false AND recharge_type='long-rest'
        AND maximum_type='proficiency-bonus' AND base_maximum=0 AND multiplier=1 AND minimum_maximum=0
        AND scaling_ability IS NULL AND consumption_type='counter';
    IF resource_id IS NULL THEN RAISE EXCEPTION 'Chant de lame : ressource existante incompatible'; END IF;
    IF EXISTS (SELECT 1 FROM character_feature_definition WHERE slug='bladesinging-bladesong'
        AND resource_definition_id IS NOT NULL AND resource_definition_id<>resource_id) THEN
        RAISE EXCEPTION 'Chant de lame : liaison de ressource existante incompatible';
    END IF;
    UPDATE character_feature_definition SET resource_definition_id=resource_id, activation_type='bonus_action',
        name='Chant de lame', description='Action bonus, 1 minute : CA +INT (minimum +1), marche +3 m, avantage aux tests de Dextérité (Acrobaties), JS de Constitution pour maintenir la concentration +INT (minimum +1). Sans armure intermédiaire ou lourde ni bouclier. Fin si neutralisé ou attaque avec une arme à deux mains (retrait manuel). Utilisations égales au bonus de maîtrise, récupérées au repos long.'
        WHERE slug='bladesinging-bladesong' AND origin='OFFICIAL' AND owner_id IS NULL AND custom=false;
END $$
SQL);
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Préserver les consommations et la liaison de ressource.'); }
}
