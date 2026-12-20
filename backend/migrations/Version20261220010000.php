<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tag familiar profiles and enable permanent, unique familiar invocations.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE beast ADD familiar_eligibility VARCHAR(16) DEFAULT 'none' NOT NULL");
        $this->addSql("ALTER TABLE beast ADD CONSTRAINT chk_beast_familiar_eligibility CHECK (familiar_eligibility IN ('none','standard','chain'))");
        // Only classify the known official reference profiles; do not touch their stats or owner data.
        $this->addSql("UPDATE beast SET familiar_eligibility = 'standard'
            WHERE origin = 'OFFICIAL' AND owner_id IS NULL AND creature_type = 'beast'
              AND slug IN ('araignee','belette','chat','chauve-souris','chouette','corbeau','crabe','faucon','grenouille','hippocampe','lezard','pieuvre','piranha','rat','serpent-venimeux')");
        $this->addSql("UPDATE beast SET familiar_eligibility = 'chain'
            WHERE origin = 'OFFICIAL' AND owner_id IS NULL AND slug IN ('quasit','esprit-follet','diablotin','pseudodragon')");
        $this->addSql("ALTER TABLE controlled_creature_group DROP CONSTRAINT chk_controlled_group_kind");
        $this->addSql("ALTER TABLE controlled_creature_group ADD CONSTRAINT chk_controlled_group_kind CHECK (kind IN ('companion','summon','controlled','familiar'))");
        $this->addSql("CREATE UNIQUE INDEX uniq_active_familiar_per_character ON controlled_creature_group (character_id) WHERE kind = 'familiar' AND ended_at IS NULL");
        // Never overwrite a rule already configured by the administrator.
        $this->addSql(<<<'SQL'
            UPDATE spell_definition SET invocation_rule = '{
              "kind":"familiar","selectionMode":"player","durationMinutes":null,"concentrationEnd":"none",
              "zeroHp":"end","quantityTiers":[],
              "options":[{"key":"familiar","label":"Un familier","quantity":1,"maximumChallengeRating":null,
                "challengeRatingPerLevel":0,"creatureTypes":["aberration","beast","celestial","construct","dragon","elemental","fey","fiend","giant","humanoid","monstrosity","ooze","plant","undead"],
                "requiredSubtypes":[],"referenceSlugs":[]}]
            }'::json
            WHERE slug = 'find-familiar' AND edition = '2014' AND origin = 'OFFICIAL'
              AND owner_id IS NULL AND concentration = FALSE AND level = 1 AND invocation_rule IS NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Do not silently remove familiar eligibility or persistent familiars.');
    }
}
