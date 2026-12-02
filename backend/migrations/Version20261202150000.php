<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep progression adjustment rules hidden until revealed by the GM';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE progression_adjustment_rule ADD visible_to_player BOOLEAN DEFAULT FALSE NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE progression_adjustment_rule DROP visible_to_player');
    }
}
