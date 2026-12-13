<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213020000 extends AbstractMigration
{
    public function getDescription(): string { return 'Generic resource recharge overrides by source level; correct official Bardic Inspiration recharge.'; }
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE trackable_resource_rule ADD recharge_type_override VARCHAR(255) DEFAULT NULL');
        foreach (self::configurationSql() as $sql) $this->addSql($sql);
    }
    public static function configurationSql(): array
    {
        return [
            "UPDATE trackable_resource_definition SET recharge_type='long-rest' WHERE slug='bardic-inspiration-uses' AND origin='OFFICIAL'",
            "INSERT INTO trackable_resource_rule (resource_definition_id, character_class_id, unlock_level, maximum_override, maximum_bonus, recharge_type_override, origin)
             SELECT r.id,c.id,5,NULL,0,'short-rest','OFFICIAL' FROM trackable_resource_definition r CROSS JOIN character_class c
             WHERE r.slug='bardic-inspiration-uses' AND r.origin='OFFICIAL' AND c.slug='bard' AND c.origin='OFFICIAL'
             ON CONFLICT (character_class_id,resource_definition_id,unlock_level) WHERE origin='OFFICIAL' AND character_class_id IS NOT NULL
             DO UPDATE SET recharge_type_override=EXCLUDED.recharge_type_override",
        ];
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preserve configured resource rules.'); }
}
