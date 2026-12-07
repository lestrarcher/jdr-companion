<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207030000 extends AbstractMigration
{
    public function getDescription(): string { return 'Optional fixed save DC for magic item spell grants'; }
    public function up(Schema $schema): void { $this->addSql('ALTER TABLE magic_item_spell_grant ADD fixed_save_dc INT DEFAULT NULL'); }
    public function down(Schema $schema): void { $this->addSql('ALTER TABLE magic_item_spell_grant DROP fixed_save_dc'); }
}
