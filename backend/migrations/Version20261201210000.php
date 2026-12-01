<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add resource consumption and presentation metadata with backward-compatible defaults';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE trackable_resource_definition ADD consumption_type VARCHAR(16) DEFAULT 'counter' NOT NULL");
        $this->addSql("ALTER TABLE trackable_resource_definition ADD presentation_type VARCHAR(16) DEFAULT 'reserve' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE trackable_resource_definition DROP consumption_type, DROP presentation_type');
    }
}
