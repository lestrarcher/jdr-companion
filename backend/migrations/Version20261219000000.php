<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Optional, configurable rules for spell-based creature selections.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE spell_definition ADD invocation_rule JSON DEFAULT NULL');
        $this->addSql("ALTER TABLE spell_definition ADD CONSTRAINT chk_spell_invocation_rule CHECK (invocation_rule IS NULL OR json_typeof(invocation_rule) = 'object')");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Do not silently remove configured invocation rules.');
    }
}
