<?php
declare(strict_types=1);
namespace App\Tests;

/** Upgrade DBAL-managed choice tables in isolated integration fixtures. */
final class FeatureChoiceScopeSchema
{
    public static function install(\Doctrine\DBAL\Connection $db): void
    {
        require_once dirname(__DIR__).'/migrations/Version20261223040000.php';
        $migration = new \DoctrineMigrations\Version20261223040000($db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $db->executeStatement($query->getStatement());
    }
}
