<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Use the full horror trinket table for the official Haunted One grant; preserve grant identity and all possessions.';
    }

    public function up(Schema $schema): void
    {
        // Fresh installations run migrations before the seed: no matching row
        // is then present. Existing seeded installations retain the same grant ID.
        // Never modify private/campaign grants or historical attribution receipts.
        $this->addSql(<<<'SQL'
UPDATE starting_equipment_trinket_grant AS grant_row
SET trinket_table_id = (
    SELECT id FROM starting_trinket_table
    WHERE import_key = 'phb2014-trinkets-horror'
      AND origin = 'OFFICIAL' AND owner_id IS NULL AND campaign_id IS NULL AND edition = '2014'
)
FROM starting_equipment AS config, starting_trinket_table AS old_table, character_background AS background
WHERE grant_row.configuration_id = config.id
  AND config.character_background_id = background.id
  AND config.import_key = 'phb2014-start-haunted-one-cos'
  AND background.slug = 'haunted-one-cos'
  AND config.origin = 'OFFICIAL' AND config.owner_id IS NULL AND config.campaign_id IS NULL AND config.edition = '2014'
  AND grant_row.key = 'gothic-trinket'
  AND grant_row.mode = 'choose-or-roll' AND grant_row.selection_count = 1 AND NOT grant_row.allow_duplicates
  AND grant_row.trinket_table_id = old_table.id
  AND old_table.import_key = 'phb2014-trinkets-gothic'
  AND old_table.origin = 'OFFICIAL' AND old_table.owner_id IS NULL AND old_table.campaign_id IS NULL AND old_table.edition = '2014'
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve the current official grant and any attribution receipts.');
    }
}
