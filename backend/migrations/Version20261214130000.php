<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214130000 extends AbstractMigration
{
    public function getDescription(): string { return 'Associate feature definitions with the shared reference icon library.'; }
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE character_feature_definition ADD icon_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_feature_icon ON character_feature_definition (icon_id)');
        $this->addSql('ALTER TABLE character_feature_definition ADD CONSTRAINT fk_feature_icon FOREIGN KEY (icon_id) REFERENCES reference_icon (id) ON DELETE RESTRICT');
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preserve feature icon associations.'); }
}
