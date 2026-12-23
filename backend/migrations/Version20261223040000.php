<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223040000 extends AbstractMigration
{
    public function getDescription(): string { return 'Scope generic feature choices and legacy rights by their explicit source, preserving acquisition keys and replacement history.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('LOCK TABLE character, character_build, character_feature_choice, feature_choice_legacy_rule, feature_choice_grant, character_feature_rule IN SHARE ROW EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
DO $$ DECLARE ambiguous TEXT; BEGIN
    SELECT string_agg(key, ', ' ORDER BY key) INTO ambiguous FROM (
        SELECT c.key FROM character_feature_choice c
        JOIN feature_choice_grant g ON g.key=c.grant_key
        JOIN character_feature_rule r ON r.id=g.rule_id
        JOIN character_feature_definition f ON f.id=r.feature_definition_id
        LEFT JOIN character_subclass sc ON sc.id=r.character_subclass_id
        LEFT JOIN character_class cl ON cl.id=COALESCE(r.character_class_id, sc.character_class_id)
        WHERE num_nonnulls(r.character_class_id,r.character_subclass_id,r.feat_id,r.character_race_id,r.progression_definition_id) <> 1
           OR (c.provenance->>'grantKey' IS NOT NULL AND c.provenance->>'grantKey' <> g.key)
           OR (c.provenance->>'groupKey' IS NOT NULL AND c.provenance->>'groupKey' <> g.group_key)
           OR (c.provenance->>'sourceFeature' IS NOT NULL AND c.provenance->>'sourceFeature' <> f.slug)
           OR (c.provenance->>'classKey' IS NOT NULL AND c.provenance->>'classKey' IS DISTINCT FROM cl.slug)
        UNION ALL
        SELECT 'legacy:' || l.character_id || ':' || l.rule_id FROM feature_choice_legacy_rule l
        JOIN character_feature_rule r ON r.id=l.rule_id
        WHERE num_nonnulls(r.character_class_id,r.character_subclass_id,r.feat_id,r.character_race_id,r.progression_definition_id) <> 1
    ) cases;
    IF ambiguous IS NOT NULL THEN RAISE EXCEPTION 'Ambiguous choice provenance; explicit decision required: %', ambiguous; END IF;
    IF EXISTS (SELECT 1 FROM character c LEFT JOIN character_build b ON b.id=c.default_build_id WHERE b.id IS NULL OR b.character_id<>c.id)
    THEN RAISE EXCEPTION 'Every character must have an owned default build'; END IF;
END $$
SQL);
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_build_character ON character_build(id,character_id)');
        foreach (['character_feature_choice', 'feature_choice_legacy_rule'] as $table) {
            $this->addSql("ALTER TABLE $table ADD build_id INT DEFAULT NULL");
            $this->addSql("ALTER TABLE $table ADD CONSTRAINT fk_{$table}_build FOREIGN KEY(build_id,character_id) REFERENCES character_build(id,character_id) ON DELETE CASCADE");
        }
        $this->addSql('UPDATE character_feature_choice c SET build_id=ch.default_build_id FROM character ch, feature_choice_grant g, character_feature_rule r WHERE c.character_id=ch.id AND g.key=c.grant_key AND r.id=g.rule_id AND num_nonnulls(r.character_class_id,r.character_subclass_id,r.feat_id)=1');
        $this->addSql('UPDATE feature_choice_legacy_rule l SET build_id=ch.default_build_id FROM character ch, character_feature_rule r WHERE l.character_id=ch.id AND r.id=l.rule_id AND num_nonnulls(r.character_class_id,r.character_subclass_id,r.feat_id)=1');
        $this->addSql('DROP INDEX uniq_feature_choice_slot');
        $this->addSql('DROP INDEX uniq_feature_choice_event');
        $this->addSql('CREATE UNIQUE INDEX uniq_feature_choice_slot ON character_feature_choice(character_id,grant_key,slot) WHERE active AND build_id IS NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_build_choice_slot ON character_feature_choice(build_id,grant_key,slot) WHERE active AND build_id IS NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_feature_choice_event ON character_feature_choice(character_id,event_key) WHERE event_key IS NOT NULL AND build_id IS NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_build_choice_event ON character_feature_choice(build_id,event_key) WHERE event_key IS NOT NULL AND build_id IS NOT NULL');
        $this->addSql('CREATE INDEX idx_build_choice_history ON character_feature_choice(build_id,created_at,key)');
        $this->addSql('ALTER TABLE feature_choice_legacy_rule DROP CONSTRAINT feature_choice_legacy_rule_pkey');
        $this->addSql('CREATE UNIQUE INDEX uniq_shared_legacy_choice ON feature_choice_legacy_rule(character_id,rule_id) WHERE build_id IS NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_build_legacy_choice ON feature_choice_legacy_rule(build_id,rule_id) WHERE build_id IS NOT NULL');
        $this->addSql(<<<'SQL'
DO $$ BEGIN
    IF EXISTS (SELECT 1 FROM character_feature_choice c JOIN character_feature_choice old ON old.key=c.replaces_key
        WHERE c.character_id<>old.character_id OR c.build_id IS DISTINCT FROM old.build_id)
    THEN RAISE EXCEPTION 'Replacement history crosses choice scopes; explicit decision required'; END IF;
END $$
SQL);
    }

    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Independent build histories cannot be merged without losing their ownership.'); }
}
