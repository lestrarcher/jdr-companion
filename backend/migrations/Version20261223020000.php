<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Assign feats and ASIs to the default build, retaining IDs and acquisition history; other adjustments remain shared.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('LOCK TABLE character, character_build, character_feat, character_ability_adjustment IN SHARE ROW EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (SELECT 1 FROM character c LEFT JOIN character_build b ON b.id = c.default_build_id
                    WHERE b.id IS NULL OR b.character_id <> c.id) THEN
                    RAISE EXCEPTION 'Every character must have an owned default build';
                END IF;
            END $$
            SQL);
        $this->addSql('ALTER TABLE character_feat ADD build_id INT DEFAULT NULL');
        $this->addSql('UPDATE character_feat f SET build_id = c.default_build_id FROM character c WHERE c.id = f.character_id');
        $this->addSql('ALTER TABLE character_feat ALTER build_id SET NOT NULL');
        $this->addSql('ALTER TABLE character_feat ADD CONSTRAINT FK_FEAT_BUILD FOREIGN KEY (build_id) REFERENCES character_build(id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_4D67855317C13F8B ON character_feat(build_id)');
        $this->addSql('ALTER TABLE character_feat DROP COLUMN character_id');

        $this->addSql('ALTER TABLE character_ability_adjustment ADD build_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE character_ability_adjustment ALTER character_id DROP NOT NULL');
        $this->addSql("UPDATE character_ability_adjustment a SET build_id = c.default_build_id, character_id = NULL FROM character c WHERE c.id = a.character_id AND a.source = 'ability-score-improvement'");
        $this->addSql('ALTER TABLE character_ability_adjustment ADD CONSTRAINT FK_ADJUSTMENT_BUILD FOREIGN KEY (build_id) REFERENCES character_build(id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_2FD68EDE17C13F8B ON character_ability_adjustment(build_id)');
        $this->addSql("ALTER TABLE character_ability_adjustment ADD CONSTRAINT check_adjustment_owner CHECK ((source = 'ability-score-improvement' AND build_id IS NOT NULL AND character_id IS NULL) OR (source <> 'ability-score-improvement' AND character_id IS NOT NULL AND build_id IS NULL))");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Independent build acquisitions cannot be merged without losing their ownership.');
    }
}
