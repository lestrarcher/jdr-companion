<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Snapshot spell invocation lifecycle policies on each occurrence; existing manual groups stay manual.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE controlled_creature_group ADD concentration_end_policy VARCHAR(16) DEFAULT 'manual' NOT NULL, ADD zero_hp_policy VARCHAR(16) DEFAULT 'manual' NOT NULL");
        $this->addSql("ALTER TABLE controlled_creature_group ADD CONSTRAINT chk_controlled_group_concentration_policy CHECK (concentration_end_policy IN ('none','manual','end','release')), ADD CONSTRAINT chk_controlled_group_zero_hp_policy CHECK (zero_hp_policy IN ('manual','end'))");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Do not discard the lifecycle policies of persisted spell occurrences.');
    }
}
