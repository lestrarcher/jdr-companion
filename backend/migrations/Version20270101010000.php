<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101010000 extends AbstractMigration
{
    public function getDescription(): string { return 'Move session spell preparations and their confirmation window to the default build.'; }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $$ BEGIN
 IF EXISTS (SELECT 1 FROM character_session_state s JOIN character c ON c.id=s.character_id
 LEFT JOIN character_build b ON b.id=c.default_build_id
 WHERE (s.state::jsonb ? 'preparedSpells' OR s.state::jsonb ? 'spellPreparationAllowed')
 AND (b.id IS NULL OR b.character_id<>c.id)) THEN RAISE EXCEPTION 'Missing or foreign default build for spell preparation'; END IF;
 IF EXISTS (SELECT 1 FROM character_session_state WHERE
 (state::jsonb ? 'preparedSpells' AND jsonb_typeof(state::jsonb->'preparedSpells')<>'object' AND state::jsonb->'preparedSpells'<>'[]'::jsonb)
 OR (state::jsonb ? 'spellPreparationAllowed' AND jsonb_typeof(state::jsonb->'spellPreparationAllowed')<>'boolean')
 OR (state::jsonb ? 'spellPreparations' AND jsonb_typeof(state::jsonb->'spellPreparations')<>'object' AND state::jsonb->'spellPreparations'<>'[]'::jsonb))
 THEN RAISE EXCEPTION 'Malformed spell preparation state'; END IF;
 IF EXISTS (SELECT 1 FROM character_session_state s JOIN character c ON c.id=s.character_id
 WHERE (s.state::jsonb ? 'preparedSpells' OR s.state::jsonb ? 'spellPreparationAllowed')
 AND (s.state::jsonb->'spellPreparations') ? c.default_build_id::text)
 THEN RAISE EXCEPTION 'Conflicting legacy and build spell preparations'; END IF;
 IF EXISTS (SELECT 1 FROM character_session_state s,
 LATERAL jsonb_each(CASE WHEN jsonb_typeof(s.state::jsonb->'spellPreparations')='object' THEN s.state::jsonb->'spellPreparations' ELSE '{}'::jsonb END) p
 WHERE NOT EXISTS (SELECT 1 FROM character_build b WHERE b.id::text=p.key AND b.character_id=s.character_id))
 THEN RAISE EXCEPTION 'Foreign build in spell preparations'; END IF;
END $$
SQL);
        $this->addSql(<<<'SQL'
UPDATE character_session_state s SET state =
 (s.state::jsonb - 'preparedSpells' - 'spellPreparationAllowed') || jsonb_build_object('spellPreparations',
 (CASE WHEN jsonb_typeof(s.state::jsonb->'spellPreparations')='object' THEN s.state::jsonb->'spellPreparations' ELSE '{}'::jsonb END)
 || jsonb_build_object(c.default_build_id::text, jsonb_build_object(
 'preparedSpells',coalesce(s.state::jsonb->'preparedSpells','{}'::jsonb),
 'spellPreparationAllowed',coalesce(s.state::jsonb->'spellPreparationAllowed','true'::jsonb)))),
 revision = s.revision + 1
FROM character c WHERE c.id=s.character_id AND (s.state::jsonb ? 'preparedSpells' OR s.state::jsonb ? 'spellPreparationAllowed')
SQL);
    }

    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Independent build preparations cannot be merged without losing data.'); }
}
