<?php

declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214140000 extends AbstractMigration
{
    public function getDescription(): string { return 'Expose lunar healing as an independently configurable Moon Druid feature.'; }
    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO character_feature_definition (slug,name,description,activation_type,visible,custom,created_at,updated_at,origin)
            VALUES ('circle-of-the-moon-lunar-healing','Guérison lunaire',?, 'bonus_action',true,false,NOW(),NOW(),'OFFICIAL') ON CONFLICT (slug) DO NOTHING", ['Sous forme sauvage, vous pouvez utiliser une action bonus pour dépenser un emplacement de sort et récupérer 1d8 points de vie par niveau de cet emplacement.']);
        $this->addSql("INSERT INTO character_feature_rule (feature_definition_id,character_subclass_id,unlock_level,display_order,origin)
            SELECT f.id,s.id,2,2,'OFFICIAL' FROM character_feature_definition f CROSS JOIN character_subclass s JOIN character_class c ON c.id=s.character_class_id
            WHERE f.slug='circle-of-the-moon-lunar-healing' AND f.origin='OFFICIAL' AND s.slug='circle-of-the-moon' AND s.origin='OFFICIAL' AND c.slug='druid' AND c.origin='OFFICIAL'
            ON CONFLICT (character_subclass_id,feature_definition_id,unlock_level) WHERE origin='OFFICIAL' AND character_subclass_id IS NOT NULL DO NOTHING");
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preserve configured feature and icon associations.'); }
}
