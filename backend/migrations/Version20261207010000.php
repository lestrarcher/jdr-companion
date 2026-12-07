<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207010000 extends AbstractMigration
{
    public function getDescription(): string { return 'Add permanent feature damage affinities'; }
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE character_feature_definition ADD damage_affinities JSON DEFAULT '[]' NOT NULL");
    }
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE character_feature_definition DROP damage_affinities');
    }
}
