<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move base ability scores and background ownership to the default character build, preserving existing score IDs and values.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('LOCK TABLE character, character_build, character_ability_score IN SHARE ROW EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF EXISTS (
                    SELECT 1 FROM character c LEFT JOIN character_build b ON b.id = c.default_build_id
                    WHERE b.id IS NULL OR b.character_id <> c.id
                ) THEN
                    RAISE EXCEPTION 'Every character must have an owned default build before migrating scores and backgrounds';
                END IF;
            END $$
            SQL);
        $this->addSql('ALTER TABLE character_build ADD background_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_436315B9C93D69EA ON character_build (background_id)');
        $this->addSql('ALTER TABLE character_build ADD CONSTRAINT FK_BUILD_BACKGROUND FOREIGN KEY (background_id) REFERENCES character_background (id) ON DELETE RESTRICT');
        $this->addSql('UPDATE character_build b SET background_id = c.background_id FROM character c WHERE b.id = c.default_build_id');

        $this->addSql('ALTER TABLE character_ability_score ADD build_id INT DEFAULT NULL');
        $this->addSql('UPDATE character_ability_score s SET build_id = c.default_build_id FROM character c WHERE c.id = s.character_id');
        $this->addSql('ALTER TABLE character_ability_score ALTER build_id SET NOT NULL');
        $this->addSql('ALTER TABLE character_ability_score ADD CONSTRAINT FK_SCORE_BUILD FOREIGN KEY (build_id) REFERENCES character_build (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_64C201F717C13F8B ON character_ability_score (build_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_build_ability ON character_ability_score (build_id, ability)');

        // Drop the former ownership columns only after all existing values have been transferred.
        $this->addSql('ALTER TABLE character_ability_score DROP COLUMN character_id');
        $this->addSql('ALTER TABLE character DROP COLUMN background_id');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Independent build scores and backgrounds cannot be merged without losing data.');
    }
}
