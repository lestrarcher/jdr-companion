<?php

declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207040000 extends AbstractMigration
{
    public function getDescription(): string { return 'Configure audited official item damage affinities'; }
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
DO $migration$
DECLARE r record; item record;
BEGIN
  LOCK TABLE magic_item, character_magic_item IN SHARE ROW EXCLUSIVE MODE;
  FOR r IN SELECT * FROM (VALUES
    ('srd-5.1:magic-item:periapt-of-proof-against-poison','free',NULL,'[{"kind":"immunity","damageType":"poison","condition":null,"activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:ring-of-warmth','free',NULL,'[{"kind":"resistance","damageType":"cold","condition":null,"activation":"equipped"}]'::jsonb,'[{"kind":"resistance","damageType":"cold","condition":null,"activation":"attuned"}]'::jsonb),
    ('srd-5.1:magic-item:ring-of-resistance-poison','free',NULL,'[{"kind":"resistance","damageType":"poison","condition":null,"activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:boots-of-the-winterlands','free',NULL,'[{"kind":"resistance","damageType":"cold","condition":null,"activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:brooch-of-shielding','free',NULL,'[{"kind":"resistance","damageType":"force","condition":null,"activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:staff-of-fire','hand','one','[{"kind":"resistance","damageType":"fire","condition":null,"activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:staff-of-frost','hand','one','[{"kind":"resistance","damageType":"cold","condition":null,"activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:cloak-of-arachnida','free',NULL,'[{"kind":"resistance","damageType":"poison","condition":null,"activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:belt-of-dwarvenkind','free',NULL,'[{"kind":"resistance","damageType":"poison","condition":"Porteur non nain","activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:frost-brand','hand','one','[{"kind":"resistance","damageType":"fire","condition":null,"activation":"equipped"}]'::jsonb,'[]'::jsonb),
    ('srd-5.1:magic-item:helm-of-brilliance','free',NULL,'[{"kind":"resistance","damageType":"fire","condition":"Au moins un rubis restant","activation":"equipped"}]'::jsonb,'[]'::jsonb)
  ) AS v(import_key, slot, hands, affinities, previous_affinities)
  LOOP
    SELECT * INTO STRICT item FROM magic_item m WHERE m.import_key = r.import_key AND m.origin = 'OFFICIAL';
    IF item.damage_affinities::jsonb NOT IN (r.previous_affinities, '[]'::jsonb, r.affinities) THEN
      RAISE EXCEPTION 'Existing custom affinity configuration: %', r.import_key;
    END IF;
    IF EXISTS (SELECT 1 FROM character_magic_item c WHERE c.magic_item_id = item.id AND (c.quantity <> 1 OR c.legacy_stack IS TRUE OR (c.equipped IS TRUE AND (item.equipment_slot IS DISTINCT FROM r.slot OR item.hand_usage IS DISTINCT FROM r.hands)))) THEN
      RAISE EXCEPTION 'Incompatible inventory: %', r.import_key;
    END IF;
    UPDATE magic_item SET equippable = true, quantity_mode = 'individual', equipment_slot = r.slot, hand_usage = r.hands, damage_affinities = r.affinities::json, updated_at = CURRENT_TIMESTAMP WHERE id = item.id;
  END LOOP;
END $migration$;
SQL);
    }
    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Catalogue data may have been edited after migration.');
    }
}
