<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205010000 extends AbstractMigration
{
    public function getDescription(): string { return 'Add permanent feature roll modifiers with an empty collection for existing definitions.'; }
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE character_feature_definition ADD roll_modifiers JSON NOT NULL DEFAULT '[]'");
    }
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE character_feature_definition DROP roll_modifiers');
    }
}
