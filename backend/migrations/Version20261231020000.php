<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231020000 extends AbstractMigration
{
    public function getDescription(): string { return 'Scope spell acquisitions and choices to builds while preserving their decision history.'; }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $$ BEGIN
 IF EXISTS (SELECT 1 FROM character c LEFT JOIN character_build b ON b.id=c.default_build_id WHERE b.id IS NULL OR b.character_id<>c.id)
 THEN RAISE EXCEPTION 'Missing or foreign default build'; END IF;
 IF EXISTS (SELECT 1 FROM character_spell_acquisition a
 LEFT JOIN character_class_level l ON l.id=a.class_level_id
 LEFT JOIN spellcasting_policy_definition p ON p.id=a.policy_definition_id
 LEFT JOIN character_subclass s ON s.id=p.subclass_id
 LEFT JOIN character_spell_acquisition old ON old.id=a.replaces_id
 WHERE l.id IS NULL OR p.id IS NULL OR num_nonnulls(p.character_class_id,p.subclass_id)<>1
 OR l.character_id<>a.character_id OR l.character_class_id<>coalesce(p.character_class_id,s.character_class_id)
 OR (a.replaces_id IS NOT NULL AND (old.id IS NULL OR old.character_id<>a.character_id)))
 THEN RAISE EXCEPTION 'Invalid spell acquisition provenance'; END IF;
 IF EXISTS (SELECT 1 FROM character_spell_choice c JOIN character_spell_acquisition a ON a.id=c.acquisition_id
 LEFT JOIN character_class_level l ON l.id=c.opportunity_level_id
 LEFT JOIN spell_policy_choice_rule r ON r.id=c.rule_id
 JOIN spellcasting_policy_definition p ON p.id=a.policy_definition_id
 WHERE (c.opportunity_level_id IS NOT NULL AND (l.id IS NULL OR l.character_id<>a.character_id))
 OR r.id IS NULL OR r.policy_id NOT IN (p.id,coalesce(p.base_policy_id,p.id)))
 THEN RAISE EXCEPTION 'Invalid spell choice provenance'; END IF;
 IF EXISTS (SELECT 1 FROM character_spell_revision r
 JOIN spellcasting_policy_definition p ON p.id=r.source_policy_id LEFT JOIN character_subclass s ON s.id=p.subclass_id
 JOIN spellcasting_policy_definition q ON q.id=r.target_policy_id LEFT JOIN character_subclass t ON t.id=q.subclass_id
 WHERE coalesce(p.character_class_id,s.character_class_id)<>coalesce(q.character_class_id,t.character_class_id))
 THEN RAISE EXCEPTION 'Invalid spell revision provenance'; END IF;
 IF EXISTS (SELECT 1 FROM character_spell_acquisition a JOIN character_spell_revision r ON r.id IN (a.revision_id,a.retirement_id) WHERE r.character_id<>a.character_id)
 THEN RAISE EXCEPTION 'Foreign spell revision'; END IF;
 IF EXISTS (SELECT 1 FROM character_spell_substitution a
 JOIN character_class_level l ON l.id=a.class_level_id
 JOIN spell_grant_substitution_rule r ON r.id=a.rule_id JOIN spell_subclass_grant g ON g.id=r.grant_id JOIN character_subclass s ON s.id=g.subclass_id
 LEFT JOIN character_spell_substitution old ON old.id=a.previous_id
 WHERE l.character_id<>a.character_id OR l.character_class_id<>s.character_class_id
 OR (a.previous_id IS NOT NULL AND (old.id IS NULL OR old.character_id<>a.character_id)))
 THEN RAISE EXCEPTION 'Invalid spell substitution provenance'; END IF;
END $$
SQL);
        // Existing choices have no build attribution. Check all builds for mixed
        // provenance before assigning proven build-owned history to default.
        $this->addSql(<<<'SQL'
CREATE TEMP TABLE spell_scope_migration ON COMMIT DROP AS
WITH RECURSIVE ancestry AS (
 SELECT c.id AS character_id,c.race_id FROM character c WHERE c.race_id IS NOT NULL
 UNION SELECT a.character_id,r.parent_race_id FROM ancestry a JOIN character_race r ON r.id=a.race_id WHERE r.parent_race_id IS NOT NULL
), sources AS (
 SELECT c.id AS character_id,r.feature_definition_id AS feature_id,
 (num_nonnulls(r.character_class_id,r.character_subclass_id,r.character_background_id,r.feat_id)>0)::int AS scoped
 FROM character c JOIN campaign ca ON ca.id=c.campaign_id JOIN character_build b ON b.character_id=c.id CROSS JOIN character_feature_rule r
 WHERE num_nonnulls(r.character_class_id,r.character_subclass_id,r.character_background_id,r.feat_id,r.character_race_id,r.progression_definition_id)=1
 AND (r.owner_id IS NULL OR r.owner_id=ca.owner_id)
 AND (r.character_background_id=b.background_id
 OR EXISTS (SELECT 1 FROM character_class_level l WHERE l.character_id=c.id AND l.character_class_id=r.character_class_id GROUP BY l.character_class_id HAVING count(*)>=r.unlock_level)
 OR EXISTS (SELECT 1 FROM character_class_level l WHERE l.character_id=c.id AND l.subclass_id=r.character_subclass_id)
 OR EXISTS (SELECT 1 FROM character_feat f WHERE f.build_id=b.id AND f.feat_id=r.feat_id)
 OR EXISTS (SELECT 1 FROM ancestry a WHERE a.character_id=c.id AND a.race_id=r.character_race_id)
 OR EXISTS (SELECT 1 FROM character_progression p WHERE p.character_id=c.id AND p.progression_definition_id=r.progression_definition_id))
 AND NOT EXISTS (SELECT 1 FROM feature_choice_rule_gate g WHERE g.rule_id=r.id AND NOT EXISTS
 (SELECT 1 FROM feature_choice_legacy_rule l WHERE l.character_id=c.id AND l.rule_id=r.id AND (l.build_id IS NULL OR l.build_id=b.id)))
 UNION ALL
 SELECT a.character_id,o.feature_id,(a.build_id IS NOT NULL)::int FROM character_feature_choice a JOIN feature_choice_option o ON o.key=a.option_key
 UNION ALL
 SELECT character_id,feature_definition_id,0 FROM character_feature_assignment
), scopes AS (
 SELECT character_id,feature_id,CASE WHEN min(scoped)=max(scoped) THEN min(scoped) ELSE 2 END AS scoped FROM sources GROUP BY character_id,feature_id
), acquisitions AS (
 SELECT character_id,grant_id FROM character_feature_spell
 UNION SELECT character_id,grant_id FROM character_spell_grant_ability_choice
)
SELECT a.character_id,a.grant_id,coalesce(s.scoped,2) AS scoped FROM acquisitions a
LEFT JOIN feature_spell_grant g ON g.id=a.grant_id LEFT JOIN scopes s ON s.character_id=a.character_id AND s.feature_id=g.feature_id
SQL);
        $this->addSql(<<<'SQL'
DO $$ DECLARE invalid text; BEGIN
 SELECT string_agg(character_id||':'||grant_id,', ') INTO invalid FROM spell_scope_migration WHERE scoped=2;
 IF invalid IS NOT NULL THEN RAISE EXCEPTION 'Ambiguous spell provenance (character:grant): %',invalid; END IF;
END $$
SQL);
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_build_character ON character_build(id,character_id)');
        foreach (['character_spell_revision','character_spell_acquisition','character_spell_substitution'] as $table) {
            $this->addSql("ALTER TABLE $table ADD build_id INT");
            $this->addSql("UPDATE $table a SET build_id=c.default_build_id FROM character c WHERE c.id=a.character_id");
            $this->addSql("ALTER TABLE $table ALTER build_id SET NOT NULL");
            $this->addSql("ALTER TABLE $table ADD CONSTRAINT fk_{$table}_build_owner FOREIGN KEY(build_id,character_id) REFERENCES character_build(id,character_id) ON DELETE RESTRICT");
            $this->addSql("CREATE UNIQUE INDEX uniq_{$table}_build_owner ON $table(id,build_id,character_id)");
        }
        foreach (['replaces_id'=>'character_spell_acquisition','revision_id'=>'character_spell_revision','retirement_id'=>'character_spell_revision'] as $column=>$target) {
            $this->addSql("ALTER TABLE character_spell_acquisition ADD CONSTRAINT fk_spell_{$column}_build FOREIGN KEY($column,build_id,character_id) REFERENCES $target(id,build_id,character_id) ON DELETE RESTRICT");
        }
        $this->addSql('ALTER TABLE character_spell_substitution ADD CONSTRAINT fk_spell_previous_build FOREIGN KEY(previous_id,build_id,character_id) REFERENCES character_spell_substitution(id,build_id,character_id) ON DELETE RESTRICT');
        foreach (['character_feature_spell','character_spell_grant_ability_choice'] as $table) {
            $this->addSql("ALTER TABLE $table ADD build_id INT DEFAULT NULL");
            $this->addSql("UPDATE $table a SET build_id=c.default_build_id FROM character c,spell_scope_migration s WHERE c.id=a.character_id AND s.character_id=a.character_id AND s.grant_id=a.grant_id AND s.scoped=1");
            $this->addSql("ALTER TABLE $table ADD CONSTRAINT fk_{$table}_build_owner FOREIGN KEY(build_id,character_id) REFERENCES character_build(id,character_id) ON DELETE CASCADE");
            // The ability-choice table used a composite primary key, the spell table a UNIQUE constraint.
            $this->addSql(<<<SQL
DO \$\$ DECLARE i record; BEGIN
 FOR i IN SELECT ix.indexrelid::regclass AS idx,con.conname FROM pg_index ix LEFT JOIN pg_constraint con ON con.conindid=ix.indexrelid
 WHERE ix.indrelid='$table'::regclass AND ix.indisunique
 AND (SELECT array_agg(a.attname::text ORDER BY k.ordinality) FROM unnest(ix.indkey) WITH ORDINALITY k(n,ordinality) JOIN pg_attribute a ON a.attrelid=ix.indrelid AND a.attnum=k.n)=ARRAY['character_id','grant_id']
 LOOP
 IF i.conname IS NOT NULL THEN EXECUTE format('ALTER TABLE $table DROP CONSTRAINT %I',i.conname);
 ELSE EXECUTE format('DROP INDEX %s',i.idx); END IF;
 END LOOP;
END \$\$
SQL);
            $this->addSql("CREATE UNIQUE INDEX uniq_{$table}_shared ON $table(character_id,grant_id) WHERE build_id IS NULL");
            $this->addSql("CREATE UNIQUE INDEX uniq_{$table}_build ON $table(build_id,grant_id) WHERE build_id IS NOT NULL");
        }
    }

    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Independent spell histories cannot be merged without losing ownership.'); }
}
