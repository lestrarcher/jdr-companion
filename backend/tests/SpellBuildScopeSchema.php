<?php
declare(strict_types=1);
namespace App\Tests;

use Doctrine\DBAL\Connection;

/** Upgrade the mixed ORM/DBAL fixture schema, exclusively inside pg_temp. */
final class SpellBuildScopeSchema
{
    public static function install(Connection $db): void
    {
        if ($db->fetchOne('SELECT current_database()') !== 'jdr_companion_test' || !$db->isTransactionActive()) throw new \LogicException('Isolated test transaction required.');
        foreach (['character_spell_acquisition','character_spell_revision','character_spell_substitution','character_feature_spell','character','character_build'] as $table) {
            if ($db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)',[$table]) !== 't') throw new \LogicException('Temporary fixture required: '.$table);
        }
        if (!$db->fetchOne("SELECT 1 FROM pg_class WHERE oid=to_regclass('pg_temp.character_spell_grant_ability_choice')")) {
            $db->executeStatement('CREATE TEMP TABLE character_spell_grant_ability_choice (character_id INT NOT NULL REFERENCES character(id), grant_id INT NOT NULL REFERENCES feature_spell_grant(id), ability VARCHAR(20) NOT NULL, PRIMARY KEY(character_id,grant_id))');
        }
        foreach (['character_spell_acquisition','character_spell_revision','character_spell_substitution'] as $table) $db->executeStatement("ALTER TABLE $table DROP COLUMN build_id CASCADE");
        self::migrate($db);
    }

    public static function migrate(Connection $db): void
    {
        require_once dirname(__DIR__).'/migrations/Version20261231020000.php';
        $migration = new \DoctrineMigrations\Version20261231020000($db,new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        $db->executeStatement('DROP TABLE spell_scope_migration');
    }
}
