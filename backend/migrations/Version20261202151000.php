<?php

declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261202151000 extends AbstractMigration
{
    public function up(Schema $schema): void { $this->addSql('ALTER TABLE character_progression ADD player_notes TEXT DEFAULT NULL'); }
    public function down(Schema $schema): void { $this->addSql('ALTER TABLE character_progression DROP player_notes'); }
}
