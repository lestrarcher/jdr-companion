<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Configure conditional reference icons for named post-rest choices.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE post_rest_choice_icon (choice_key VARCHAR(100) NOT NULL REFERENCES post_rest_choice_definition(choice_key) ON DELETE CASCADE, option_key VARCHAR(100) NOT NULL, icon_id INT NOT NULL REFERENCES reference_icon(id) ON DELETE RESTRICT, PRIMARY KEY (choice_key, option_key))');
        $this->addSql('CREATE INDEX idx_post_rest_choice_icon ON post_rest_choice_icon(icon_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Preserve configured post-rest icons.');
    }
}
