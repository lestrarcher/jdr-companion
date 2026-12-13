<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(__DIR__.'/../.env');
if (count($argv) !== 2 || !in_array($argv[1], ['--dry-run', '--apply'], true)) {
    fwrite(STDERR, "Usage: php tools/import-official-spell-effects.php --dry-run|--apply\n");
    exit(1);
}
try {
    $kernel = new App\Kernel($_SERVER['APP_ENV'] ?? 'dev', false);
    $kernel->boot();
    $db = $kernel->getContainer()->get('doctrine')->getConnection();
    $catalogue = new App\Service\TemporaryEffectCatalogue($db);
    $release = new App\Service\OfficialSpellEffectsRelease($db, new App\Service\SpellEffect2014Importer($db, $catalogue), $catalogue);
    echo json_encode($release->run(__DIR__.'/../data/reference', $argv[1] === '--apply'), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
