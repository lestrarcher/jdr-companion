<?php

declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261213133000 extends AbstractMigration
{
    public function getDescription(): string { return 'Shared icon library'; }
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE reference_icon (id SERIAL PRIMARY KEY, name VARCHAR(150) NOT NULL, category VARCHAR(30) NOT NULL, filename VARCHAR(80) NOT NULL UNIQUE, sha256 VARCHAR(64) NOT NULL UNIQUE)');
    }
    public function down(Schema $schema): void { $this->addSql('DROP TABLE reference_icon'); }
}
