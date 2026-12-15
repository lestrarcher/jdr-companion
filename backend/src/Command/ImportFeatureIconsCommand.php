<?php
declare(strict_types=1);
namespace App\Command;

use App\Service\MediaStorageService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

#[AsCommand(name: 'app:icons:import-features', description: 'Importe les icônes de capacités par manifeste explicite (simulation par défaut).')]
final class ImportFeatureIconsCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly MediaStorageService $storage) { parent::__construct(); }
    protected function configure(): void
    {
        $this->addArgument('manifest', InputArgument::REQUIRED, 'JSON : [{featureSlug, file, sha256}] ; fichiers relatifs au manifeste.');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Importer et associer les capacités officielles sans icône.');
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $manifest = realpath($input->getArgument('manifest'));
        if ($manifest === false || !is_file($manifest)) throw new \InvalidArgumentException('Manifeste introuvable.');
        $rows = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 5000) throw new \InvalidArgumentException('Liste de 5000 associations maximum attendue.');
        $plan = []; $seen = []; $root = dirname($manifest).DIRECTORY_SEPARATOR;
        foreach ($rows as $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['featureSlug','file','sha256'])
                || !is_string($row['featureSlug'] ?? null) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $row['featureSlug'])
                || isset($seen[$row['featureSlug']]) || !is_string($row['file'] ?? null)
                || !is_string($row['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $row['sha256'])) throw new \InvalidArgumentException('Association invalide ou capacité répétée.');
            $seen[$row['featureSlug']] = true;
            $path = realpath($root.$row['file']);
            if ($path === false || !str_starts_with($path, $root) || !is_file($path)
                || filesize($path) > 2 * 1024 * 1024 || hash_file('sha256', $path) !== $row['sha256']) throw new \InvalidArgumentException('Fichier absent, extérieur au dossier ou empreinte incorrecte.');
            $dimensions = @getimagesize($path);
            if (!$dimensions || max($dimensions[0], $dimensions[1]) > 1024 || !in_array($dimensions['mime'], ['image/png','image/webp','image/jpeg'], true)) throw new \InvalidArgumentException('Image PNG/WebP/JPEG de 1024 pixels maximum requise.');
            $feature = $this->db->fetchAssociative("SELECT id,name,icon_id FROM character_feature_definition WHERE slug=? AND origin='OFFICIAL' AND owner_id IS NULL", [$row['featureSlug']]);
            if (!$feature) throw new \InvalidArgumentException('Capacité officielle inconnue : '.$row['featureSlug']);
            $plan[] = $row + ['path'=>$path,'feature'=>$feature];
        }
        $this->db->transactional(function () use ($plan, $input, $output): void {
            foreach ($plan as $row) {
                $feature = $row['feature'];
                if ($feature['icon_id'] !== null) { $output->writeln('Préservée : '.$row['featureSlug']); continue; }
                if (!$input->getOption('apply')) { $output->writeln('À associer : '.$row['featureSlug']); continue; }
                $copy = tempnam(sys_get_temp_dir(), 'feature-icon-');
                if ($copy === false || !copy($row['path'], $copy)) throw new \RuntimeException('Copie temporaire impossible.');
                try { $filename = $this->storage->storeIcon(new UploadedFile($copy, basename($row['path']), test: true)); }
                finally { if (is_file($copy)) unlink($copy); }
                if (explode('.', $filename)[0] !== $row['sha256']) throw new \RuntimeException('Le fichier a changé pendant l’import.');
                $this->db->executeStatement('INSERT INTO reference_icon (name,category,filename,sha256) VALUES (?, ?, ?, ?) ON CONFLICT (sha256) DO NOTHING', [$feature['name'],'feature',$filename,$row['sha256']]);
                $id = $this->db->fetchOne('SELECT id FROM reference_icon WHERE sha256=? FOR SHARE', [$row['sha256']]);
                $updated = $this->db->executeStatement('UPDATE character_feature_definition SET icon_id=?,updated_at=NOW() WHERE id=? AND icon_id IS NULL', [$id,$feature['id']]);
                $output->writeln(($updated ? 'Associée : ' : 'Préservée : ').$row['featureSlug']);
            }
        });
        return Command::SUCCESS;
    }
}
