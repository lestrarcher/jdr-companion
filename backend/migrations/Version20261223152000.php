<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223152000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Normalize missing import keys for PHB 2014 adventuring equipment';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE magic_item
            SET import_key = CASE
                WHEN english_name = 'Perfum'
                    THEN 'phb2014-gear-perfume'
                ELSE 'phb2014-gear-' ||
                    TRIM(BOTH '-' FROM REGEXP_REPLACE(
                        LOWER(REPLACE(REPLACE(english_name, '’', ''), CHR(39), '')),
                        '[^a-z0-9]+', '-', 'g'
                    ))
                END
            WHERE magical = false
              AND category = 'gear'
              AND (import_key IS NULL OR import_key = '')
              AND english_name IS NOT NULL
              AND TRIM(english_name) <> ''
              AND origin = 'OFFICIAL'
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
