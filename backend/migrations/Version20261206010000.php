<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206010000 extends AbstractMigration
{
    public function getDescription(): string { return 'Persist one server-owned concentration per caster, including its maintained effect occurrences.'; }
    public function up(Schema $schema): void { $this->addSql('ALTER TABLE character ADD concentration JSON DEFAULT NULL'); }
    public function down(Schema $schema): void { $this->addSql('ALTER TABLE character DROP concentration'); }
}
