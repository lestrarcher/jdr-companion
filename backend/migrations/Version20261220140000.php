<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persistent spell identity and individual manual control renewal for necromancy.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE controlled_creature_group ADD renewal_spell_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE controlled_creature ADD control_renewal_count INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Renewal history must not be discarded silently.');
    }
}
