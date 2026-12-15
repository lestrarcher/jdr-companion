<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add character-wide post-long-rest choice windows and renewable proficiency rules.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE proficiency_grant_rule ADD renewable_after_long_rest BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('CREATE TABLE post_rest_choice_definition (choice_key VARCHAR(100) NOT NULL PRIMARY KEY, feature_id INT NOT NULL REFERENCES character_feature_definition(id) ON DELETE CASCADE, label VARCHAR(120) NOT NULL, options JSON NOT NULL)');
        $this->addSql('CREATE INDEX idx_post_rest_choice_feature ON post_rest_choice_definition(feature_id)');
        $this->addSql('CREATE TABLE character_post_rest_choice_state (character_id INT NOT NULL PRIMARY KEY REFERENCES character(id) ON DELETE CASCADE, pending_token VARCHAR(64) DEFAULT NULL, selections JSON NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve renewable choices and their acquisition mode.');
    }
}
