<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215010000 extends AbstractMigration
{
    public function getDescription(): string { return 'Add conditional feature icons without changing choices or character state.'; }
    public static function statements(): array
    {
        return [
            'CREATE TABLE feature_choice_icon (feature_id INT NOT NULL REFERENCES character_feature_definition(id) ON DELETE CASCADE, option_key VARCHAR(100) NOT NULL REFERENCES feature_choice_option(key) ON DELETE CASCADE, icon_id INT NOT NULL REFERENCES reference_icon(id) ON DELETE RESTRICT, PRIMARY KEY(feature_id, option_key))',
            'CREATE INDEX idx_feature_choice_icon_icon ON feature_choice_icon(icon_id)',
        ];
    }
    public function up(Schema $schema): void { foreach (self::statements() as $sql) $this->addSql($sql); }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Preserve icon configuration.'); }
}
