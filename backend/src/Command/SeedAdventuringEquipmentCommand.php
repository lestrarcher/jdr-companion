<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\MagicItem;
use App\Enum\MagicItemRarity;
use App\Enum\ReferenceOrigin;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:seed-adventuring-equipment', description: 'Importe les équipements d’aventurier D&D 2014 dans le référentiel officiel')]
final class SeedAdventuringEquipmentCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Vérifie les correspondances sans écriture');
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'Fichier JSON d’équipement à importer', dirname(__DIR__, 2).'/data/adventuring-equipment-2014.json');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $path = (string) $input->getOption('file');
            if (!is_file($path) || !is_readable($path)) throw new \RuntimeException('Fichier JSON inaccessible : '.$path);
            $rows = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($rows) || !array_is_list($rows) || $rows === []) throw new \RuntimeException('Liste d’équipements invalide.');
            $counts = $this->em->wrapInTransaction(function () use ($rows, $input, $output): array {
                // Serialize catalogue writers, including concurrent imports without a unique import-key index.
                $this->em->getConnection()->executeStatement('LOCK TABLE magic_item IN SHARE ROW EXCLUSIVE MODE');
                $catalogue = $this->em->getRepository(MagicItem::class)->findBy([
                    'origin'=>ReferenceOrigin::Official, 'campaign'=>null, 'owner'=>null,
                ]);
                $plan = $seenKeys = $seenItems = [];
                foreach ($rows as $row) {
                    if (!is_array($row)) throw new \RuntimeException('Entrée d’équipement invalide.');
                    if (array_key_exists('sourceReference', $row)
                        && (!is_string($row['sourceReference']) || trim($row['sourceReference']) === '' || mb_strlen($row['sourceReference']) > 255)) {
                        throw new \RuntimeException('Source de référence invalide.');
                    }
                    $key = $this->importKey($row);
                    if (isset($seenKeys[$key])) throw new \RuntimeException('Clé dupliquée dans le fichier : '.$key);
                    $seenKeys[$key] = true;
                    $names = [$row['englishName']];
                    // Historical catalogue uses individual arrows. Do not create a second pack definition.
                    if ($row['englishName'] === 'Arrows') $names[] = 'Arrow';
                    $byKey = $byName = [];
                    foreach ($catalogue as $item) {
                        if ($item->getImportKey() === $key) $byKey[] = $item;
                        if ($item->getCategory() === $row['category']
                            && in_array($item->getEdition(), [null, '2014'], true)
                            && in_array($item->getEnglishName(), $names, true)) $byName[] = $item;
                    }
                    if (count($byKey) > 1 || count($byName) > 1
                        || ($byKey !== [] && $byName !== [] && $byKey[0] !== $byName[0])) {
                        throw new \RuntimeException('Correspondance ambiguë pour '.$key.' (ids : '.implode(', ', array_unique(array_map(static fn (MagicItem $i) => $i->getId(), [...$byKey, ...$byName]))).').');
                    }
                    $item = $byKey[0] ?? $byName[0] ?? null;
                    $rarity = $row['rarity'] === null ? null : MagicItemRarity::tryFrom($row['rarity']);
                    if ($row['rarity'] !== null && $rarity === null) throw new \RuntimeException('Rareté inconnue : '.$row['rarity']);
                    if ($item !== null) {
                        if (isset($seenItems[$item->getId()]) || $item->getCategory() !== $row['category']
                            || $item->isMagical() !== $row['magical'] || $item->getRarity() !== $rarity
                            || !in_array($item->getEdition(), [null, '2014'], true)) {
                            throw new \RuntimeException('Correspondance incompatible pour '.$key.' : '.$item->getId());
                        }
                        $seenItems[$item->getId()] = true;
                    }
                    $price = $this->parsePrice($row['price']);
                    $weight = $this->parseWeight($row['weight']);
                    // Units and curated values may differ from the PHB packs. Never overwrite them.
                    $differentUnitsOrValues = $item !== null && (($item->getPriceCopper() !== null && $item->getPriceCopper() !== $price)
                        || ($item->getWeightGrams() !== null && $item->getWeightGrams() !== $weight));
                    if ($differentUnitsOrValues) {
                        $output->writeln('Valeurs existantes conservées : '.$item->getId().' / '.$row['englishName']);
                    }
                    // A known unit-price mismatch also forbids filling an unknown unit-weight with a pack-weight.
                    $details = [$item?->getEnglishName() ?: $row['englishName'],
                        $differentUnitsOrValues ? $item->getPriceCopper() : ($item?->getPriceCopper() ?? $price),
                        $differentUnitsOrValues ? $item->getWeightGrams() : ($item?->getWeightGrams() ?? $weight)];
                    $metadataMissing = $item === null || in_array($item->getImportKey(), [null, ''], true);
                    $detailsChanged = $item === null || $details !== [$item->getEnglishName(), $item->getPriceCopper(), $item->getWeightGrams()];
                    $plan[] = [$row, $key, $item, $rarity, $details, $metadataMissing, $detailsChanged];
                }
                $counts = ['created'=>0, 'updated'=>0, 'unchanged'=>0];
                // All matches and values have been checked before any entity is mutated.
                foreach ($plan as [$row, $key, $item, $rarity, $details, $metadataMissing, $detailsChanged]) {
                    $action = $item === null ? 'created' : (($metadataMissing || $detailsChanged) ? 'updated' : 'unchanged');
                    ++$counts[$action];
                    if ($action !== 'unchanged') $output->writeln($action.' : '.$key);
                    if ($input->getOption('dry-run')) continue;
                    if ($item === null) {
                        $item = new MagicItem(null, $row['name'], $rarity, null, ReferenceOrigin::Official);
                        $item->classify($row['category'], $row['magical'], $row['equippable']);
                        $item->setDescription($row['description']);
                        $this->em->persist($item);
                    }
                    if ($metadataMissing) $item->setImportMetadata($key, $item->getSourceReference() ?? $row['sourceReference'] ?? ($row['category'] === 'potion' ? 'SRD 5.1 (CC BY 4.0)' : 'PHB 2014 — Adventuring gear'));
                    if ($detailsChanged) $item->setReferenceDetails(...$details);
                }
                return $counts;
            });
        } catch (\RuntimeException|\JsonException $exception) {
            $output->writeln('<error>Import annulé : '.$exception->getMessage().'</error>');
            return Command::FAILURE;
        }
        $output->writeln(sprintf('%sObjets créés : %d ; mis à jour : %d ; inchangés : %d.', $input->getOption('dry-run') ? '[Simulation] ' : '', ...array_values($counts)));
        return Command::SUCCESS;
    }

    private function importKey(array $row): string
    {
        if ($row['category'] === 'potion' && $row['englishName'] === 'Potion of Healing' && $row['magical'] === true && $row['rarity'] === 'common') {
            return 'srd-5.1:magic-item:potion-of-healing-common';
        }
        if ($row['category'] !== 'gear' || $row['magical'] !== false || trim($row['englishName']) === '') {
            throw new \RuntimeException('Entrée hors périmètre du catalogue 2014.');
        }
        // Same convention as Version20261223152000, including its historical spelling exception.
        $slug = $row['englishName'] === 'Perfum' ? 'perfume' : trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(str_replace(["'", '’'], '', $row['englishName']))), '-');
        if ($slug === '') throw new \RuntimeException('Nom anglais sans clé exploitable.');
        return 'phb2014-gear-'.$slug;
    }
    private function parsePrice(string $raw): ?int
    {
        if (trim($raw) === '-' || trim($raw) === '') return null;
        if (!preg_match('/^(\\d+)\\s+(po|pa|pc)$/u', trim($raw), $m)) {
            throw new \RuntimeException('Prix non reconnu : '.$raw);
        }
        return (int) $m[1] * match ($m[2]) { 'po' => 100, 'pa' => 10, 'pc' => 1 };
    }

    private function parseWeight(string $raw): ?int
    {
        if (trim($raw) === '-' || trim($raw) === '') return null;
        if (!preg_match('/^(\\d+(?:[,.]\\d+)?)\\s*(g|kg)$/u', trim($raw), $m)) {
            throw new \RuntimeException('Poids non reconnu : '.$raw);
        }
        return (int) round((float) str_replace(',', '.', $m[1]) * ($m[2] === 'kg' ? 1000 : 1));
    }

}
