<?php

declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261201140000 extends AbstractMigration
{
    public function getDescription(): string { return 'Grant Resilient saving throw proficiency from the chosen feat ability'; }
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE proficiency_grant_rule ADD match_feat_chosen_ability BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql("INSERT INTO proficiency_grant_rule (id, label, unlock_level, choice_count, origin, feat_id, acquisition_mode, import_key, match_feat_chosen_ability)
            SELECT nextval('proficiency_grant_rule_id_seq'), 'Résilient — Sauvegarde choisie', 1, 0, 'OFFICIAL', id, 'ANY', 'phb-2014-feat-resilient-saving-throw', TRUE
            FROM feat WHERE slug = 'resilient' AND origin = 'OFFICIAL'");
        $this->addSql("INSERT INTO proficiency_grant_rule_option (proficiency_grant_rule_id, proficiency_definition_id)
            SELECT r.id, p.id FROM proficiency_grant_rule r CROSS JOIN proficiency_definition p
            WHERE r.import_key = 'phb-2014-feat-resilient-saving-throw' AND p.origin = 'OFFICIAL' AND p.type = 'SAVING_THROW'
            AND p.ability IN ('strength', 'dexterity', 'constitution', 'intelligence', 'wisdom', 'charisma')");
    }
    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM proficiency_grant_rule_option WHERE proficiency_grant_rule_id IN (SELECT id FROM proficiency_grant_rule WHERE import_key = 'phb-2014-feat-resilient-saving-throw')");
        $this->addSql("DELETE FROM proficiency_grant_rule WHERE import_key = 'phb-2014-feat-resilient-saving-throw'");
        $this->addSql('ALTER TABLE proficiency_grant_rule DROP match_feat_chosen_ability');
    }
}
