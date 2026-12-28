<?php
declare(strict_types=1);
namespace App\Command;

use App\Entity\{StartingEquipment, StartingEquipmentTrinketGrant, StartingTrinketTable};
use App\Enum\{ReferenceOrigin, StartingTrinketMode};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:seed-starting-trinkets', description: 'Importe les tables de babioles et leurs règles d’équipement initial (2014)')]
final class SeedStartingTrinketsCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Vérifie sans écriture');
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'Fichier JSON des tables', dirname(__DIR__, 2).'/data/starting-trinket-tables-2014.json');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $rows = $this->read((string) $input->getOption('file'));
            if ($rows === []) throw new \DomainException('Aucune table à importer.');
            $requirements = $this->read(dirname(__DIR__, 2).'/data/starting-equipment-background-deferred-2014.json');
            $dry = (bool) $input->getOption('dry-run');
            $counts = $this->em->wrapInTransaction(function () use ($rows, $requirements, $dry): array {
                $db = $this->em->getConnection();
                $db->executeStatement('LOCK TABLE character_background IN SHARE MODE');
                $db->executeStatement('LOCK TABLE starting_equipment IN SHARE MODE');
                $db->executeStatement('LOCK TABLE starting_trinket_table, starting_equipment_trinket_grant IN SHARE ROW EXCLUSIVE MODE');
                $scope = ['origin'=>ReferenceOrigin::Official, 'owner'=>null, 'campaign'=>null];
                $tables = $this->em->getRepository(StartingTrinketTable::class);
                $grants = $this->em->getRepository(StartingEquipmentTrinketGrant::class);
                $existing = $effective = [];
                foreach ($tables->findBy($scope) as $table) {
                    if (isset($existing[$table->getImportKey()])) throw new \DomainException('Table officielle ambiguë.');
                    $existing[$table->getImportKey()] = $effective[$table->getImportKey()] = $table;
                }
                $counts = ['tablesCreated'=>0, 'tablesFilled'=>0, 'tablesUnchanged'=>0, 'grantsCreated'=>0, 'grantsUnchanged'=>0];
                $seen = $plan = [];
                foreach ($rows as $row) {
                    if (!is_array($row) || array_diff(array_keys($row), ['importKey','name','dieSides','sourceReference','entries']) !== []
                        || !is_string($row['importKey'] ?? null) || !is_string($row['name'] ?? null)
                        || !is_int($row['dieSides'] ?? null) || !is_array($row['entries'] ?? null)
                        || (array_key_exists('sourceReference', $row) && $row['sourceReference'] !== null && !is_string($row['sourceReference']))) {
                        throw new \DomainException('Définition de table invalide.');
                    }
                    $key = $row['importKey'];
                    if (isset($seen[$key])) throw new \DomainException('Table dupliquée : '.$key);
                    $seen[$key] = true;
                    $candidate = new StartingTrinketTable($key, $row['name'], $row['dieSides'], $row['sourceReference'] ?? null, entries: $row['entries']);
                    $current = $existing[$key] ?? null;
                    if ($current === null) {
                        ++$counts['tablesCreated'];
                        $effective[$key] = $candidate;
                        $plan[] = [$candidate, null];
                        continue;
                    }
                    $current->validate();
                    if ($current->getName() !== $candidate->getName() || $current->getDieSides() !== $candidate->getDieSides()
                        || $current->getSourceReference() !== $candidate->getSourceReference()) {
                        throw new \DomainException('Métadonnées de table existantes différentes : '.$key);
                    }
                    if (!$candidate->isReady() || $candidate->getEntries() === $current->getEntries()) {
                        // An empty default definition never clears an already populated table.
                        ++$counts['tablesUnchanged'];
                        continue;
                    }
                    if ($current->isReady()) throw new \DomainException('Table existante différente : '.$key);
                    // All linked grants, including custom ones, must still be valid after filling the draft.
                    foreach ($grants->findBy(['trinketTable'=>$current]) as $grant) {
                        new StartingEquipmentTrinketGrant($grant->getConfiguration(), $candidate, $grant->getKey(),
                            $grant->getMode(), $grant->getSelectionCount(), $grant->allowsDuplicates());
                    }
                    ++$counts['tablesFilled'];
                    $effective[$key] = $candidate;
                    $plan[] = [$candidate, $current];
                }

                $backgrounds = [];
                foreach ($this->em->getRepository(StartingEquipment::class)->findBy($scope) as $config) {
                    if ($config->getCharacterBackground() === null) continue;
                    $slug = $config->getCharacterBackground()->getSlug();
                    if (isset($backgrounds[$slug])) throw new \DomainException('Configuration officielle ambiguë : '.$slug);
                    $backgrounds[$slug] = $config;
                }
                $newGrants = $seenGrants = [];
                foreach ($requirements as $row) {
                    if (!is_array($row) || !is_string($row['kind'] ?? null)) throw new \DomainException('Exigence différée invalide.');
                    if (in_array($row['kind'], ['companion','gm-defined-item','item-or-narrative-mark'], true)) continue;
                    if (!in_array($row['kind'], ['trinket','trinket-or-personal-item'], true)
                        || !is_string($row['sourceSlug'] ?? null) || !is_string($row['key'] ?? null)
                        || !is_string($row['tableKey'] ?? null) || !is_string($row['mode'] ?? null)
                        || !is_int($row['selectionCount'] ?? null) || !is_bool($row['allowDuplicates'] ?? null)) {
                        throw new \DomainException('Règle de babiole invalide.');
                    }
                    $slug = $row['sourceSlug'];
                    $key = $row['key'];
                    $tableKey = 'phb2014-trinkets-'.$row['tableKey'];
                    $mode = StartingTrinketMode::tryFrom($row['mode']);
                    if ($mode === null || ($row['kind'] === 'trinket-or-personal-item') !== $mode->allowsPersonalChoice()) {
                        throw new \DomainException('Mode de babiole incompatible : '.$slug);
                    }
                    if (!isset($backgrounds[$slug], $effective[$tableKey]) || isset($seenGrants[$slug.':'.$key])) {
                        throw new \DomainException('Source, table ou règle de babiole absente/dupliquée : '.$slug.' / '.$tableKey);
                    }
                    $seenGrants[$slug.':'.$key] = true;
                    $config = $backgrounds[$slug];
                    $table = $effective[$tableKey];
                    // Validate using the prospective content, even during dry-run.
                    new StartingEquipmentTrinketGrant($config, $table, $key, $mode, $row['selectionCount'], $row['allowDuplicates']);
                    $actual = $existing[$tableKey] ?? $table;
                    $matches = $grants->findBy(['configuration'=>$config, 'key'=>$key]);
                    if (count($matches) > 1) throw new \DomainException('Règle de babiole ambiguë : '.$slug);
                    if ($matches !== []) {
                        $grant = $matches[0];
                        if ($grant->getTrinketTable() !== $actual || $grant->getMode() !== $mode
                            || $grant->getSelectionCount() !== $row['selectionCount'] || $grant->allowsDuplicates() !== $row['allowDuplicates']) {
                            throw new \DomainException('Règle de babiole existante différente : '.$slug);
                        }
                        ++$counts['grantsUnchanged'];
                        continue;
                    }
                    ++$counts['grantsCreated'];
                    $newGrants[] = [$config, $actual, $key, $mode, $row['selectionCount'], $row['allowDuplicates']];
                }

                // No mutation before every table and every rule has been validated.
                if (!$dry) {
                    foreach ($plan as [$candidate, $current]) {
                        if ($current === null) $this->em->persist($candidate);
                        else $current->fill($candidate->getEntries());
                    }
                    foreach ($newGrants as $args) $this->em->persist(new StartingEquipmentTrinketGrant(...$args));
                }
                return $counts;
            });
            $output->writeln(sprintf('%sTables créées : %d ; complétées : %d ; inchangées : %d. Règles créées : %d ; inchangées : %d.',
                $dry ? '[Simulation] ' : '', ...array_values($counts)));
            return Command::SUCCESS;
        } catch (\Exception $exception) {
            $output->writeln('<error>Import annulé : '.$exception->getMessage().'</error>');
            return Command::FAILURE;
        }
    }

    private function read(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) throw new \DomainException('Fichier JSON inaccessible : '.$path);
        $rows = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($rows) || !array_is_list($rows)) throw new \DomainException('Liste JSON invalide : '.$path);
        return $rows;
    }
}
