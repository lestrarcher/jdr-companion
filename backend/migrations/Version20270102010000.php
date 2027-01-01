<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102010000 extends AbstractMigration
{
    public function getDescription(): string { return 'Preserve infusion history and bind its creator provenance to the default build.'; }
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $$ BEGIN
 IF EXISTS (SELECT 1 FROM character_item_infusion i
 LEFT JOIN character c ON c.id=i.creator_id
 LEFT JOIN character_build b ON b.id=c.default_build_id
 LEFT JOIN character_feature_choice q ON q.key=i.choice_key
 LEFT JOIN feature_choice_option o ON o.key=q.option_key
 WHERE b.id IS NULL OR b.character_id<>i.creator_id OR q.key IS NULL
 OR q.character_id<>i.creator_id OR q.build_id IS DISTINCT FROM b.id
 OR o.group_key IS DISTINCT FROM 'artificer-infusions')
 THEN RAISE EXCEPTION 'Ambiguous or foreign infusion provenance'; END IF;
END $$
SQL);
        $this->addSql('ALTER TABLE character_item_infusion ADD build_id INT');
        $this->addSql('UPDATE character_item_infusion i SET build_id=c.default_build_id FROM character c WHERE c.id=i.creator_id');
        $this->addSql('ALTER TABLE character_item_infusion ALTER build_id SET NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_build_character ON character_build(id,character_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_infusion_choice_scope ON character_feature_choice(key,build_id,character_id)');
        $this->addSql('ALTER TABLE character_item_infusion ADD CONSTRAINT fk_infusion_build_owner FOREIGN KEY(build_id,creator_id) REFERENCES character_build(id,character_id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE character_item_infusion ADD CONSTRAINT fk_infusion_choice_scope FOREIGN KEY(choice_key,build_id,creator_id) REFERENCES character_feature_choice(key,build_id,character_id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX idx_infusion_build ON character_item_infusion(build_id,created_at)');
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Independent infusion provenance must be preserved.'); }
}
