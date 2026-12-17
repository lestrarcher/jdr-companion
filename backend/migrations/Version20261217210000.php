<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217210000 extends AbstractMigration
{
    public function getDescription(): string { return 'Associate feats with shared reference icons.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feat ADD icon_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_feat_icon ON feat (icon_id)');
        $this->addSql('ALTER TABLE feat ADD CONSTRAINT fk_feat_icon FOREIGN KEY (icon_id) REFERENCES reference_icon (id) ON DELETE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve feat icon associations.');
    }
}
