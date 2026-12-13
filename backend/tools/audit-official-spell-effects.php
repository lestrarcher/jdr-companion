<?php

declare(strict_types=1);

// Read-only snapshot. Hashes prove that catalogue imports leave player data untouched.
require __DIR__.'/../vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(__DIR__.'/../.env');
$kernel = new App\Kernel($_SERVER['APP_ENV'] ?? 'dev', false);
$kernel->boot();
$db = $kernel->getContainer()->get('doctrine')->getConnection();
$db->beginTransaction();
$db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
$result = ['characters'=>[]];
foreach (['character', 'character_session_state', 'character_active_effect'] as $table) {
    $result['characters'][$table] = $db->fetchAssociative('SELECT count(*) AS count, md5(COALESCE(string_agg(to_jsonb(t)::text, \'\' ORDER BY id), \'\')) AS hash FROM '.$db->quoteIdentifier($table).' t');
}
$result['spells'] = $db->fetchAllAssociative("SELECT import_key, level, target_type, multiple_targets, multiple_targets_progression, multiple_targets_threshold, duration, concentration FROM spell_definition WHERE origin='OFFICIAL' AND edition='2014' AND owner_id IS NULL ORDER BY import_key");
$result['effects'] = $db->fetchAllAssociative('SELECT effect_key, version, spell_id, feature_id, enabled, payload FROM temporary_effect_definition ORDER BY effect_key, version');
foreach ($result['effects'] as &$row) $row['payload'] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
unset($row);
$db->rollBack();
echo json_encode($result, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
