<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CommonActionIconCatalogue;
use App\Service\MediaStorageService;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

#[AsCommand(name: 'app:icons:import-actions', description: 'Enregistre les icônes locales des actions dans la bibliothèque (simulation par défaut).')]
final class ImportActionIconsCommand extends Command
{
    /** Reviewed static assets. Keep the existing labels/categories of identical images. */
    private const ASSETS = [
        'attack.webp' => ['Attaquer', ['action-attack', 'bonus-attack']],
        'dash.webp' => ['Foncer', ['action-dash']],
        'disengage.webp' => ['Se désengager', ['action-disengage']],
        'dodge.png' => ['Esquiver', ['action-dodge', 'bonus-dodge']],
        'help.webp' => ['Aider', ['action-help', 'bonus-help']],
        'hide.webp' => ['Se cacher', ['action-hide', 'bonus-hide']],
        'search.webp' => ['Chercher', ['action-search', 'bonus-search']],
        'off-hand-attack.webp' => ['Combat à deux armes', ['bonus-two-weapons']],
        'jump.webp' => ['Sauter', ['movement-jump']],
        'difficult-terrain.webp' => ['Terrain difficile', ['movement-difficult']],
        'stand.webp' => ['Se relever', ['movement-stand']],
        'shove.webp' => ['Bousculer', ['attack-shove', 'bonus-shove']],
        'unarmed-strike.webp' => ['Attaque à mains nues', ['attack-unarmed']],
        'improvised-weapon.webp' => ['Attaque à l’arme improvisée', ['attack-improvised']],
        'action.webp' => ['Action', ['section-action']],
        'bonus-action.webp' => ['Action bonus', ['section-bonus']],
        'reaction.webp' => ['Réaction', ['section-reaction']],
        'movement.webp' => ['Déplacement', ['section-movement']],
        'bonus-dash.webp' => ['Foncer — Action bonus', ['bonus-dash']],
        'bonus-disengage.webp' => ['Se désengager — Action bonus', ['bonus-disengage']],
        'opportunity-attack.webp' => ['Attaque d’opportunité', ['reaction-opportunity']],
        // An older version of the importer copied the backpack. Keep it selectable, not assigned.
        'object.webp' => ['Objet — Sac à dos', []],
    ];

    private const OPTIONAL = ['stand.webp', 'bonus-dash.webp', 'bonus-disengage.webp', 'opportunity-attack.webp', 'object.webp'];

    public function __construct(private readonly Connection $db, private readonly MediaStorageService $storage)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('directory', InputArgument::REQUIRED, 'Dossier frontend/public/assets/icons/actions (ou une copie).');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Enregistrer les images dans la bibliothèque.');
        $this->addOption('associate', null, InputOption::VALUE_NONE, 'Associer les visuels proposés aux emplacements sans association.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = realpath($input->getArgument('directory'));
        if ($root === false || !is_dir($root)) throw new \InvalidArgumentException('Dossier d’icônes introuvable.');
        $root = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        // Validate every input before any database or media writes.
        $plan = [];
        foreach (self::ASSETS as $file => [$name, $keys]) {
            $source = $root.$file;
            if (!file_exists($source) && !is_link($source) && in_array($file, self::OPTIONAL, true)) {
                $output->writeln('Facultative absente : '.$file);
                continue;
            }

            if (!is_file($source) || is_link($source)) throw new \InvalidArgumentException('Image absente ou invalide : '.$file);
            $size = filesize($source);
            if ($size === false || $size > 2 * 1024 * 1024) throw new \InvalidArgumentException('Image supérieure à 2 Mo ou illisible : '.$file);
            $dimensions = @getimagesize($source);
            $expectedMime = str_ends_with($file, '.png') ? 'image/png' : 'image/webp';
            if (!$dimensions || max($dimensions[0], $dimensions[1]) > 1024 || $dimensions['mime'] !== $expectedMime) {
                throw new \InvalidArgumentException('Image invalide : '.$file);
            }
            $data = file_get_contents($source);
            if ($data === false) throw new \RuntimeException('Lecture impossible : '.$file);
            $decoded = @imagecreatefromstring($data);
            if ($decoded === false) throw new \InvalidArgumentException('Image illisible : '.$file);
            imagedestroy($decoded);
            $hash = hash('sha256', $data);

            foreach ($keys as $key) {
                if (CommonActionIconCatalogue::definition($key) === null) throw new \LogicException('Emplacement inconnu : '.$key);
            }
            $plan[] = ['name'=>$name, 'file'=>$file, 'path'=>$source, 'hash'=>$hash, 'keys'=>$keys];
        }

        $apply = $input->getOption('apply');
        $associate = $input->getOption('associate');

        $this->db->transactional(function (Connection $db) use ($plan, $apply, $associate, $output): void {
            $inserted = 0;
            $reused = 0;
            $linked = 0;
            $proposed = [];
            foreach ($plan as $entry) {
                $row = $db->fetchAssociative('SELECT id,name,category FROM reference_icon WHERE sha256=?', [$entry['hash']]);
                if (!$apply && !$row && isset($proposed[$entry['hash']])) $row = $proposed[$entry['hash']];
                $created = false;
                if ($apply) {
                    // The validated media store moves its input; never move the original frontend asset.
                    $copy = tempnam(sys_get_temp_dir(), 'action-icon-');
                    if ($copy === false) throw new \RuntimeException('Copie temporaire impossible.');
                    try {
                        if (!copy($entry['path'], $copy) || hash_file('sha256', $copy) !== $entry['hash']) {
                            throw new \RuntimeException('Image modifiée pendant l’import : '.$entry['file']);
                        }
                        $filename = $this->storage->storeIcon(new UploadedFile($copy, $entry['file'], test: true));
                        if (explode('.', $filename)[0] !== $entry['hash']) throw new \RuntimeException('Empreinte inattendue.');
                        $created = $db->executeStatement(
                            'INSERT INTO reference_icon (name,category,filename,sha256) VALUES (?,?,?,?) ON CONFLICT (sha256) DO NOTHING',
                            [$entry['name'], 'action', $filename, $entry['hash']],
                        ) > 0;
                        $row = $db->fetchAssociative('SELECT id,name,category FROM reference_icon WHERE sha256=? FOR SHARE', [$entry['hash']]);
                        if (!$row) throw new \RuntimeException('Icône introuvable après import.');
                    } finally {
                        if (is_file($copy)) unlink($copy);
                    }
                }

                if ($created || !$row) {
                    ++$inserted;
                    $proposed[$entry['hash']] = ['name'=>$entry['name'], 'category'=>'action'];
                    $output->writeln(($apply ? 'Importée : ' : 'À importer : ').$entry['name']);
                } else {
                    ++$reused;
                    $output->writeln('Réutilisée : '.$entry['name'].' — '.$row['name'].' ('.$row['category'].')');
                }
                if (!$associate) continue;

                foreach ($entry['keys'] as $key) {
                    $available = $apply
                        ? $db->executeStatement(
                            'INSERT INTO common_action_icon (action_key,icon_id) VALUES (?,?) ON CONFLICT (action_key) DO NOTHING',
                            [$key, $row['id']],
                        ) > 0
                        : !$db->fetchOne('SELECT 1 FROM common_action_icon WHERE action_key=?', [$key]);
                    if ($available) ++$linked;
                    $output->writeln('  '.($available ? ($apply ? 'Associée : ' : 'À associer : ') : 'Association préservée : ').$key);
                }
            }

            $output->writeln(sprintf('%d %s, %d réutilisée(s), %d %s.', $inserted, $apply ? 'importée(s)' : 'à importer', $reused, $linked, $apply ? 'association(s) créée(s)' : 'association(s) proposée(s)'));
        });

        if (!$apply) $output->writeln('Simulation : aucune écriture. Ajouter --apply pour enregistrer.');
        return Command::SUCCESS;
    }
}
