<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206233000 extends AbstractMigration
{
    public function getDescription(): string { return 'Explicit allowed spell IDs for feature spell choices.'; }
    public function up(Schema $schema): void { $this->addSql("ALTER TABLE feature_spell_grant ADD allowed_spell_ids JSONB DEFAULT NULL CHECK (allowed_spell_ids IS NULL OR (mode='choice' AND jsonb_typeof(allowed_spell_ids)='array' AND jsonb_array_length(allowed_spell_ids)>0))"); }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Removing explicit spell restrictions would broaden existing choices.'); }
}
