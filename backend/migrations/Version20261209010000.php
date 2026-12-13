<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow inactive standalone temporary effect definitions with optional ownership.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE temporary_effect_definition ADD owner_id INT DEFAULT NULL');
        // Reuse the actual user table referenced by the existing feature owner FK.
        $this->addSql(<<<'SQL'
DO $$
DECLARE owner_table regclass;
BEGIN
    SELECT c.confrelid::regclass INTO STRICT owner_table
    FROM pg_constraint c
    JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
    WHERE c.conrelid = 'character_feature_definition'::regclass
      AND c.contype = 'f' AND cardinality(c.conkey) = 1 AND a.attname = 'owner_id';
    EXECUTE format('ALTER TABLE temporary_effect_definition ADD CONSTRAINT fk_temporary_effect_owner FOREIGN KEY (owner_id) REFERENCES %s (id) ON DELETE RESTRICT', owner_table);
END $$
SQL);
        $this->addSql('CREATE INDEX idx_temporary_effect_owner ON temporary_effect_definition (owner_id)');
        $this->addSql('ALTER TABLE temporary_effect_definition DROP CONSTRAINT chk_temporary_effect_source');
        $this->addSql(<<<'SQL'
ALTER TABLE temporary_effect_definition ADD CONSTRAINT chk_temporary_effect_source CHECK (
    (num_nonnulls(spell_id, feature_id) = 1 AND owner_id IS NULL AND (payload->>'sourceType') IS DISTINCT FROM 'standalone')
    OR (num_nonnulls(spell_id, feature_id) = 0 AND NOT enabled AND (payload->>'sourceType') IS NOT DISTINCT FROM 'standalone' AND (payload->>'sourceKey') IS NOT DISTINCT FROM effect_key)
)
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM temporary_effect_definition WHERE spell_id IS NULL AND feature_id IS NULL') > 0, 'Standalone effects exist; rollback would invalidate them.');
        $this->addSql('ALTER TABLE temporary_effect_definition DROP CONSTRAINT chk_temporary_effect_source');
        $this->addSql('ALTER TABLE temporary_effect_definition ADD CONSTRAINT chk_temporary_effect_source CHECK (num_nonnulls(spell_id, feature_id) = 1)');
        $this->addSql('ALTER TABLE temporary_effect_definition DROP COLUMN owner_id');
    }
}
