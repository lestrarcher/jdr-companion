<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207020000 extends AbstractMigration
{
    public function getDescription(): string { return 'Add magic item damage affinities'; }
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE magic_item ADD damage_affinities JSON DEFAULT '[]' NOT NULL");
    }
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE magic_item DROP damage_affinities');
    }
}
