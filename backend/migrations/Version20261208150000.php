<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Configure temporary effect stacking policies.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE temporary_effect_definition SET payload = jsonb_set(payload, '{stackingPolicy}', to_jsonb(CASE effect_key WHEN 'mage-armor' THEN 'replace' WHEN 'bless' THEN 'coexist' ELSE 'reject' END::text)) WHERE (effect_key, version) IN (('mage-armor',1), ('bless',1), ('bladesong',1), ('rage',1), ('rage',2))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE temporary_effect_definition SET payload = payload - 'stackingPolicy' WHERE (effect_key, version) IN (('mage-armor',1), ('bless',1), ('bladesong',1), ('rage',1), ('rage',2))");
    }
}
