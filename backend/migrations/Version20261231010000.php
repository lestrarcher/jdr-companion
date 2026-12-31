<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231010000 extends AbstractMigration
{
    public function getDescription(): string { return 'Scope language choices without recreating acquisitions.'; }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $$ BEGIN
 IF EXISTS (SELECT 1 FROM character c LEFT JOIN character_build b ON b.id=c.default_build_id WHERE b.id IS NULL OR b.character_id<>c.id)
 THEN RAISE EXCEPTION 'Missing or foreign default build'; END IF;
END $$
SQL);
        // Freeze the proven scope before changing any acquisition. Missing and
        // mixed feature provenance must not silently become shared ownership.
        // Legacy languages have no build attribution: consider every build when
        // detecting mixed feature sources, then move only proven build scope to default.
        $this->addSql(<<<'SQL'
CREATE TEMP TABLE language_scope_migration ON COMMIT DROP AS
WITH RECURSIVE ancestry AS (
 SELECT c.id AS character_id, c.race_id FROM character c WHERE c.race_id IS NOT NULL
 UNION
 SELECT a.character_id,r.parent_race_id FROM ancestry a JOIN character_race r ON r.id=a.race_id WHERE r.parent_race_id IS NOT NULL
), feature_sources AS (
 SELECT c.id AS character_id,r.feature_definition_id AS feature_id,
   (num_nonnulls(r.character_class_id,r.character_subclass_id,r.character_background_id,r.feat_id)>0)::int AS scoped
 FROM character c JOIN campaign campaign ON campaign.id=c.campaign_id
 JOIN character_build b ON b.character_id=c.id CROSS JOIN character_feature_rule r
 WHERE num_nonnulls(r.character_class_id,r.character_subclass_id,r.character_background_id,r.feat_id,r.character_race_id,r.progression_definition_id)=1
 AND (r.owner_id IS NULL OR r.owner_id=campaign.owner_id)
 AND (
   r.character_background_id=b.background_id
   OR EXISTS (SELECT 1 FROM character_class_level l WHERE l.character_id=c.id AND l.character_class_id=r.character_class_id GROUP BY l.character_class_id HAVING count(*)>=r.unlock_level)
   OR EXISTS (SELECT 1 FROM character_class_level l WHERE l.character_id=c.id AND l.subclass_id=r.character_subclass_id)
   OR (EXISTS (SELECT 1 FROM character_feat f WHERE f.build_id=b.id AND f.feat_id=r.feat_id)
       AND (SELECT count(*) FROM character_class_level l WHERE l.character_id=c.id)>=r.unlock_level)
   OR (EXISTS (SELECT 1 FROM ancestry a WHERE a.character_id=c.id AND a.race_id=r.character_race_id)
       AND (SELECT count(*) FROM character_class_level l WHERE l.character_id=c.id)>=r.unlock_level)
   OR EXISTS (SELECT 1 FROM character_progression p WHERE p.character_id=c.id AND p.progression_definition_id=r.progression_definition_id)
 )
 AND NOT EXISTS (SELECT 1 FROM feature_choice_rule_gate g WHERE g.rule_id=r.id AND NOT EXISTS (
   SELECT 1 FROM feature_choice_legacy_rule l WHERE l.character_id=c.id AND l.rule_id=r.id AND (l.build_id IS NULL OR l.build_id=b.id)))
 UNION ALL
 SELECT a.character_id,o.feature_id,(a.build_id IS NOT NULL)::int
 FROM character_feature_choice a JOIN feature_choice_option o ON o.key=a.option_key
 JOIN character c ON c.id=a.character_id
 WHERE a.active
 UNION ALL
 SELECT a.character_id,a.feature_definition_id,2 FROM character_feature_assignment a
), feature_scope AS (
 SELECT character_id,feature_id,CASE WHEN min(scoped)=max(scoped) AND max(scoped)<2 THEN min(scoped) ELSE 2 END AS scoped
 FROM feature_sources GROUP BY character_id,feature_id
)
SELECT a.id,a.character_id,CASE
 WHEN race.id IS NOT NULL AND r.id IS NULL THEN 0
 WHEN race.id IS NOT NULL OR r.id IS NULL THEN 2
 WHEN num_nonnulls(r.character_class_id,r.character_background_id,r.character_feature_definition_id)<>1 THEN 2
 WHEN r.character_feature_definition_id IS NOT NULL THEN coalesce(f.scoped,2)
 ELSE 1 END AS scoped
FROM character_language_choice a
LEFT JOIN character_race race ON a.source_key='race:'||race.slug
LEFT JOIN language_grant_rule r ON r.import_key=a.source_key
LEFT JOIN feature_scope f ON f.character_id=a.character_id AND f.feature_id=r.character_feature_definition_id
SQL);
        $this->addSql(<<<'SQL'
DO $$ DECLARE invalid text; BEGIN
 IF (SELECT count(*) FROM language_scope_migration) <> (SELECT count(*) FROM character_language_choice)
 THEN RAISE EXCEPTION 'Language acquisition has an invalid source reference'; END IF;
 SELECT string_agg(id::text,', ') INTO invalid FROM language_scope_migration WHERE scoped=2;
 IF invalid IS NOT NULL THEN RAISE EXCEPTION 'Ambiguous language provenance: %',invalid; END IF;
END $$
SQL);
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_build_character ON character_build(id,character_id)');
        $this->addSql('ALTER TABLE character_language_choice ADD build_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE character_language_choice ADD CONSTRAINT fk_language_choice_build_owner FOREIGN KEY(build_id,character_id) REFERENCES character_build(id,character_id) ON DELETE CASCADE');
        $this->addSql('UPDATE character_language_choice a SET build_id=c.default_build_id FROM character c,language_scope_migration s WHERE s.id=a.id AND s.scoped=1 AND c.id=a.character_id');
        // ORM versions may have emitted either a UNIQUE constraint or an index.
        $this->addSql(<<<'SQL'
DO $$ DECLARE i record; BEGIN
 FOR i IN SELECT ix.indexrelid::regclass AS idx, con.conname
 FROM pg_index ix LEFT JOIN pg_constraint con ON con.conindid=ix.indexrelid
 WHERE ix.indrelid='character_language_choice'::regclass AND ix.indisunique AND NOT ix.indisprimary
 AND (SELECT array_agg(a.attname::text ORDER BY k.ordinality) FROM unnest(ix.indkey) WITH ORDINALITY k(n,ordinality) JOIN pg_attribute a ON a.attrelid=ix.indrelid AND a.attnum=k.n)
 =ARRAY['character_id','source_key','language_id']
 LOOP
 IF i.conname IS NOT NULL THEN EXECUTE format('ALTER TABLE character_language_choice DROP CONSTRAINT %I',i.conname);
 ELSE EXECUTE format('DROP INDEX %s',i.idx); END IF;
 END LOOP;
END $$
SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_shared_language_choice ON character_language_choice(character_id,source_key,language_id) WHERE build_id IS NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_build_language_choice ON character_language_choice(build_id,source_key,language_id) WHERE build_id IS NOT NULL');
    }

    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Independent language acquisitions cannot be merged without losing ownership.'); }
}
