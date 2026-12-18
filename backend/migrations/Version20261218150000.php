<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218150000 extends AbstractMigration
{
    public function getDescription(): string { return 'Configure shared icons for common actions without modifying combat rules.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE common_action_icon (action_key VARCHAR(80) PRIMARY KEY, icon_id INT NOT NULL REFERENCES reference_icon(id) ON DELETE RESTRICT)');
        $this->addSql('CREATE INDEX idx_common_action_icon_icon ON common_action_icon(icon_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve configured action icons.');
    }
}
