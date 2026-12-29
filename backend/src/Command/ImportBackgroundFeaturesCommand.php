<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:dnd:import-background-features', description: 'Complète les aptitudes manquantes des historiques D&D 2014')]
final class ImportBackgroundFeaturesCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'Fichier JSON à importer', dirname(__DIR__, 2).'/data/background-features-2014.json')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simuler (comportement par défaut)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Appliquer les ajouts dans une transaction');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = (bool) $input->getOption('apply');
        if ($apply && $input->getOption('dry-run')) {
            $output->writeln('<error>Choisir --dry-run ou --apply, pas les deux.</error>');
            return Command::INVALID;
        }

        try {
            $entries = $this->readCatalogue((string) $input->getOption('file'));
            if ($apply) {
                $plan = $this->db->transactional(function () use ($entries): array {
                    // Same tables as the background migration. Serialize changes to the catalogue.
                    $this->db->executeStatement('LOCK TABLE character_feature_definition, character_feature_rule, character_background IN SHARE ROW EXCLUSIVE MODE');
                    $plan = $this->plan($entries);
                    $this->applyPlan($plan['additions']);
                    return $plan;
                });
            } else {
                $plan = $this->plan($entries);
            }
        } catch (\Exception $e) {
            $output->writeln('<error>Import refusé : '.OutputFormatter::escape($e->getMessage()).'</error>');
            return Command::FAILURE;
        }

        foreach ($plan['messages'] as $message) {
            $output->writeln(OutputFormatter::escape($message));
        }
        $output->writeln(sprintf(
            '%sDéfinitions %s : %d ; attributions %s : %d ; historiques conservés : %d ; différés : %d ; ignorés : %d.',
            $apply ? '' : '[Simulation] ',
            $apply ? 'créées' : 'à créer',
            $plan['definitions'],
            $apply ? 'créées' : 'à créer',
            count($plan['additions']),
            $plan['preserved'],
            $plan['deferred'],
            $plan['skipped'],
        ));

        return Command::SUCCESS;
    }

    /** @return array<string, array> Entries indexed by unique background slug. */
    private function readCatalogue(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Fichier introuvable : '.$path);
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Lecture impossible : '.$path);
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['schemaVersion'] ?? null) !== 1
            || !is_array($data['entries'] ?? null) || !array_is_list($data['entries'])
            || count($data['entries']) === 0 || count($data['entries']) > 1000) {
            throw new \RuntimeException('Catalogue invalide (schemaVersion 1 attendu).');
        }

        $entries = [];
        foreach ($data['entries'] as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Entrée invalide.');
            }
            $type = $row['type'] ?? null;
            $slug = $row['backgroundSlug'] ?? null;
            if (!is_string($slug) || strlen($slug) > 80 || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug)) {
                throw new \RuntimeException('Slug historique invalide.');
            }
            if (isset($entries[$slug])) {
                throw new \RuntimeException('Historique répété : '.$slug);
            }
            $fields = match ($type) {
                'feature' => ['name' => 150, 'description' => 10000, 'source' => 255],
                'alias' => ['sourceBackgroundSlug' => 80, 'source' => 255],
                'preserve', 'deferred' => ['reason' => 1000, 'source' => 255],
                default => throw new \RuntimeException('Type inconnu : '.$slug),
            };
            foreach ($fields as $field => $max) {
                $value = $row[$field] ?? null;
                if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
                    throw new \RuntimeException('Champ '.$field.' invalide : '.$slug);
                }
            }
            if (array_diff(array_keys($row), ['type', 'backgroundSlug', ...array_keys($fields)])) {
                throw new \RuntimeException('Champ inconnu : '.$slug);
            }
            $entries[$slug] = $row;
        }

        foreach ($entries as $slug => $row) {
            if ($row['type'] === 'alias' && ($entries[$row['sourceBackgroundSlug']]['type'] ?? null) !== 'feature') {
                throw new \RuntimeException('Source officielle de l’alias invalide : '.$slug);
            }
        }
        return $entries;
    }

    private function background(string $slug): array|false
    {
        return $this->db->fetchAssociative('SELECT id, origin, owner_id FROM character_background WHERE slug = ?', [$slug]);
    }

    private function scopedRules(int $backgroundId, string $origin, ?int $ownerId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT f.slug, f.origin AS feature_origin, f.owner_id AS feature_owner_id, r.unlock_level
             FROM character_feature_rule r
             JOIN character_feature_definition f ON f.id = r.feature_definition_id
             WHERE r.character_background_id = ? AND r.origin = ? AND r.owner_id IS NOT DISTINCT FROM CAST(? AS INTEGER)
             ORDER BY r.id',
            [$backgroundId, $origin, $ownerId],
        );
    }

    private function plan(array $entries): array
    {
        $plan = ['additions' => [], 'messages' => [], 'definitions' => 0, 'preserved' => 0, 'deferred' => 0, 'skipped' => 0];
        $sources = [];
        foreach ($entries as $slug => $row) {
            if ($row['type'] === 'alias') {
                continue;
            }
            $background = $this->background($slug);
            if ($background === false || $background['origin'] !== 'OFFICIAL' || $background['owner_id'] !== null) {
                ++$plan['skipped'];
                $plan['messages'][] = 'ignoré : '.$slug.' — historique officiel absent';
                continue;
            }

            $backgroundId = (int) $background['id'];
            $rules = $this->scopedRules($backgroundId, 'OFFICIAL', null);
            if ($rules !== []) {
                ++$plan['preserved'];
                $plan['messages'][] = 'conservé : '.$slug.' — '.count($rules).' attribution(s) officielle(s) existante(s)';
                // An alias may reuse a manually created definition, but only an unambiguous official rule.
                if (count($rules) === 1 && $rules[0]['feature_origin'] === 'OFFICIAL'
                    && $rules[0]['feature_owner_id'] === null && (int) $rules[0]['unlock_level'] === 1) {
                    $sources[$slug] = $rules[0]['slug'];
                }
                continue;
            }
            if ($row['type'] !== 'feature') {
                ++$plan['deferred'];
                $plan['messages'][] = 'différé : '.$slug.' — '.$row['reason'];
                continue;
            }

            $featureSlug = 'background-aptitude-'.$slug;
            $definition = $this->db->fetchAssociative(
                'SELECT origin, owner_id, name, description, activation_type FROM character_feature_definition WHERE slug = ?',
                [$featureSlug],
            );
            if ($definition !== false && (
                $definition['origin'] !== 'OFFICIAL' || $definition['owner_id'] !== null
                || $definition['name'] !== $row['name'] || $definition['description'] !== $row['description']
                || $definition['activation_type'] !== 'passive'
            )) {
                throw new \RuntimeException('Collision de définition : '.$featureSlug.' (aucune modification automatique)');
            }

            $create = $definition === false;
            $plan['definitions'] += (int) $create;
            $plan['additions'][] = [
                'backgroundId' => $backgroundId,
                'featureSlug' => $featureSlug,
                'createDefinition' => $create,
                'name' => $row['name'],
                'description' => $row['description'],
                'origin' => 'OFFICIAL',
                'ownerId' => null,
            ];
            $sources[$slug] = $featureSlug;
            $plan['messages'][] = ($create ? 'création' : 'réutilisation').' : '.$slug.' — '.$row['name'];
        }

        foreach ($entries as $slug => $row) {
            if ($row['type'] !== 'alias') {
                continue;
            }
            $background = $this->background($slug);
            if ($background === false || $background['origin'] !== 'CUSTOM' || $background['owner_id'] === null) {
                ++$plan['skipped'];
                $plan['messages'][] = 'ignoré : '.$slug.' — historique personnalisé absent';
                continue;
            }
            $featureSlug = $sources[$row['sourceBackgroundSlug']] ?? null;
            $backgroundId = (int) $background['id'];
            $ownerId = (int) $background['owner_id'];
            $rules = $this->scopedRules($backgroundId, 'CUSTOM', $ownerId);
            if ($rules !== []) {
                ++$plan['preserved'];
                $matches = $featureSlug !== null && in_array($featureSlug, array_column($rules, 'slug'), true);
                $plan['messages'][] = 'conservé : '.$slug.($matches ? ' — aptitude officielle déjà partagée' : ' — attribution privée existante différente, contrôle manuel requis');
                continue;
            }
            if ($featureSlug === null) {
                ++$plan['deferred'];
                $plan['messages'][] = 'différé : '.$slug.' — aptitude source absente ou ambiguë';
                continue;
            }
            $plan['additions'][] = [
                'backgroundId' => $backgroundId,
                'featureSlug' => $featureSlug,
                'createDefinition' => false,
                'origin' => 'CUSTOM',
                'ownerId' => $ownerId,
            ];
            $plan['messages'][] = 'partage : '.$slug.' → '.$featureSlug.' (attribution privée)';
        }

        return $plan;
    }

    private function applyPlan(array $additions): void
    {
        foreach ($additions as $addition) {
            if ($addition['createDefinition']) {
                $id = $this->db->fetchOne(
                    "INSERT INTO character_feature_definition
                    (slug, name, description, activation_type, visible, custom, created_at, updated_at, origin, owner_id)
                    VALUES (?, ?, ?, 'passive', true, false, NOW(), NOW(), 'OFFICIAL', NULL)
                    RETURNING id",
                    [$addition['featureSlug'], $addition['name'], $addition['description']],
                );
            } else {
                $id = $this->db->fetchOne(
                    "SELECT id FROM character_feature_definition WHERE slug = ? AND origin = 'OFFICIAL' AND owner_id IS NULL",
                    [$addition['featureSlug']],
                );
            }
            if ($id === false) {
                throw new \RuntimeException('Définition non résolue : '.$addition['featureSlug']);
            }
            $this->db->insert('character_feature_rule', [
                'feature_definition_id' => (int) $id,
                'character_background_id' => $addition['backgroundId'],
                'unlock_level' => 1,
                'display_order' => 0,
                'origin' => $addition['origin'],
                'owner_id' => $addition['ownerId'],
            ]);
        }
    }
}
