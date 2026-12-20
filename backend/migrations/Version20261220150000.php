<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220150000 extends AbstractMigration
{
    public function getDescription(): string { return 'Persist a unique steed bond shared by the two steed spells.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE controlled_creature_group ADD mount_spell_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE controlled_creature_group DROP CONSTRAINT chk_controlled_group_kind');
        $this->addSql("ALTER TABLE controlled_creature_group ADD CONSTRAINT chk_controlled_group_kind CHECK (kind IN ('companion','summon','controlled','familiar','mount'))");
        $this->addSql("ALTER TABLE controlled_creature_group ADD CONSTRAINT chk_mount_spell CHECK ((kind = 'mount') = (mount_spell_id IS NOT NULL))");
        $this->addSql("CREATE UNIQUE INDEX uniq_active_mount_per_character ON controlled_creature_group (character_id) WHERE kind = 'mount' AND ended_at IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Do not silently remove established mount bonds.');
    }
}
