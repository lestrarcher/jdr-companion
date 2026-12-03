<?php

declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203223000 extends AbstractMigration
{
    public function getDescription(): string { return 'Allow language grants from character features'; }
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE language_grant_rule ADD character_feature_definition_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_C45904B1'.strtoupper(hash('crc32b', 'character_feature_definition_id')).' ON language_grant_rule (character_feature_definition_id)');
        $this->addSql('ALTER TABLE language_grant_rule ADD CONSTRAINT FK_C45904B1'.strtoupper(hash('crc32b', 'character_feature_definition_id')).' FOREIGN KEY (character_feature_definition_id) REFERENCES character_feature_definition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE language_grant_rule DROP CONSTRAINT chk_language_rule_source');
        $this->addSql('ALTER TABLE language_grant_rule ADD CONSTRAINT chk_language_rule_source CHECK (num_nonnulls(character_class_id, character_background_id, character_feature_definition_id) = 1)');
    }
    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT 1 FROM language_grant_rule WHERE character_feature_definition_id IS NOT NULL LIMIT 1'), 'Remove feature language rules before rollback.');
        $this->addSql('ALTER TABLE language_grant_rule DROP CONSTRAINT chk_language_rule_source');
        $this->addSql('ALTER TABLE language_grant_rule DROP character_feature_definition_id');
        $this->addSql('ALTER TABLE language_grant_rule ADD CONSTRAINT chk_language_rule_source CHECK (num_nonnulls(character_class_id, character_background_id) = 1)');
    }
}
