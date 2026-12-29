<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\CharacterBackground;
use App\Entity\CharacterClass;
use App\Entity\EquipmentPack;
use App\Entity\MagicItem;
use App\Entity\StartingEquipment;
use App\Entity\StartingEquipmentEntry;
use App\Entity\StartingEquipmentGroup;
use App\Entity\StartingEquipmentOption;
use App\Enum\ReferenceOrigin;
use App\Service\StartingEquipmentValidator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:seed-starting-equipment',
    description: 'Importe les configurations officielles d’équipement de départ D&D 2014'
)]
final class SeedStartingEquipmentCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StartingEquipmentValidator $validator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Vérifie les configurations sans écriture');
        $this->addOption(
            'file', null, InputOption::VALUE_REQUIRED,
            'Fichier JSON de configurations officielles',
            dirname(__DIR__, 2).'/data/starting-equipment-classes-2014.json'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $path = (string) $input->getOption('file');
            if (!is_file($path) || !is_readable($path)) {
                throw new \RuntimeException('Fichier JSON inaccessible : '.$path);
            }
            $rows = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $rows = $this->list($rows, 'configurations');
            if ($rows === []) {
                throw new \DomainException('Aucune configuration à importer.');
            }

            $counts = $this->em->wrapInTransaction(function () use ($rows, $dryRun, $output): array {
                $db = $this->em->getConnection();

                // Same catalogue/pack lock order as SeedEquipmentPacksCommand.
                $db->executeStatement('LOCK TABLE magic_item IN SHARE MODE');
                $db->executeStatement('LOCK TABLE equipment_pack, equipment_pack_item IN SHARE MODE');
                $db->executeStatement('LOCK TABLE character_class, character_background IN SHARE MODE');
                $db->executeStatement('LOCK TABLE starting_equipment, starting_equipment_group, starting_equipment_option, starting_equipment_entry, starting_equipment_entry_candidate IN SHARE ROW EXCLUSIVE MODE');

                $official = ['origin' => ReferenceOrigin::Official, 'owner' => null];
                $global = $official + ['campaign' => null];
                $items = $this->index($this->em->getRepository(MagicItem::class)->findBy($global), 'getImportKey');
                $packs = $this->index($this->em->getRepository(EquipmentPack::class)->findBy($global), 'getImportKey');
                $sources = [
                    'class' => $this->index($this->em->getRepository(CharacterClass::class)->findBy($official), 'getSlug'),
                    'background' => $this->index($this->em->getRepository(CharacterBackground::class)->findBy($official), 'getSlug'),
                ];

                $existing = $this->em->getRepository(StartingEquipment::class)->findBy($global);
                $byKey = $this->index($existing, 'getImportKey');
                $bySource = [];
                foreach ($existing as $configuration) {
                    $bySource[$this->sourceKey($configuration)][] = $configuration;
                }

                $seenKeys = $seenSources = $plan = [];
                foreach ($rows as $row) {
                    $this->fields($row, ['importKey', 'sourceType', 'sourceSlug', 'entries', 'groups']);
                    $key = $this->string($row['importKey'], 'importKey');
                    $sourceType = $this->string($row['sourceType'], 'sourceType');
                    $slug = $this->string($row['sourceSlug'], 'sourceSlug');
                    if (!isset($sources[$sourceType])) {
                        throw new \DomainException('Type de source inconnu : '.$sourceType);
                    }
                    $sourceKey = $sourceType.':'.$slug;
                    if (isset($seenKeys[$key]) || isset($seenSources[$sourceKey])) {
                        throw new \DomainException('Configuration ou source dupliquée : '.$key.' / '.$sourceKey);
                    }
                    $seenKeys[$key] = $seenSources[$sourceKey] = true;

                    $source = $this->reference($sources[$sourceType], $slug, $sourceType);
                    $candidate = new StartingEquipment($key, $source);
                    $this->populate($candidate, $row, $items, $packs);
                    // Includes real dynamic catalogue pools and persisted reference checks.
                    $this->validator->validate($candidate);

                    $keyMatches = $byKey[$key] ?? [];
                    $sourceMatches = $bySource[$sourceKey] ?? [];
                    if (count($keyMatches) > 1 || count($sourceMatches) > 1
                        || ($keyMatches[0] ?? null) !== ($sourceMatches[0] ?? null)) {
                        throw new \DomainException('Conflit entre clé et source existantes : '.$key.' / '.$sourceKey);
                    }
                    $current = $keyMatches[0] ?? null;
                    if ($current !== null) {
                        $this->validator->validate($current);
                        if ($this->signature($current) !== $this->signature($candidate)) {
                            throw new \DomainException('Configuration existante différente : '.$key);
                        }
                    }
                    $plan[] = [$candidate, $current];
                }

                // No persistence until the entire input has passed validation.
                $counts = ['created' => 0, 'unchanged' => 0];
                foreach ($plan as [$candidate, $current]) {
                    if ($current !== null) {
                        ++$counts['unchanged'];
                        continue;
                    }
                    ++$counts['created'];
                    $output->writeln('created : '.$candidate->getImportKey());
                    if (!$dryRun) {
                        $this->em->persist($candidate);
                    }
                }

                return $counts;
            });
        } catch (\Exception $exception) {
            $output->writeln('<error>Import annulé : '.$exception->getMessage().'</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '%sConfigurations créées : %d ; inchangées : %d.',
            $dryRun ? '[Simulation] ' : '',
            $counts['created'],
            $counts['unchanged']
        ));

        return Command::SUCCESS;
    }

    private function populate(StartingEquipment $configuration, array $row, array $items, array $packs): void
    {
        foreach ($this->list($row['entries'], 'entries') as $order => $entry) {
            $configuration->addEntry($this->entry($entry, $order, $items, $packs));
        }
        foreach ($this->list($row['groups'], 'groups') as $order => $definition) {
            $this->fields($definition, ['key', 'label', 'selectionCount', 'options']);
            $group = new StartingEquipmentGroup(
                $configuration,
                $this->string($definition['key'], 'group.key'),
                $this->string($definition['label'], 'group.label'),
                $this->positive($definition['selectionCount'], 'group.selectionCount'),
                $order
            );
            foreach ($this->list($definition['options'], 'options') as $optionOrder => $alternative) {
                $this->fields($alternative, ['key', 'label', 'entries']);
                $option = new StartingEquipmentOption(
                    $group,
                    $this->string($alternative['key'], 'option.key'),
                    $this->string($alternative['label'], 'option.label'),
                    $optionOrder
                );
                foreach ($this->list($alternative['entries'], 'option.entries') as $entryOrder => $entry) {
                    $option->addEntry($this->entry($entry, $entryOrder, $items, $packs));
                }
            }
        }
    }

    private function entry(mixed $row, int $order, array $items, array $packs): StartingEquipmentEntry
    {
        if (!is_array($row) || !is_string($row['type'] ?? null)) {
            throw new \DomainException('Type d’entrée manquant ou invalide.');
        }
        $base = ['key', 'type'];
        $required = match ($row['type']) {
            'item' => ['item', 'quantity'],
            'pack' => ['pack', 'quantity'],
            'currency' => ['amountCopper'],
            'item-choice' => ['candidates', 'selectionCount', 'quantity', 'allowDuplicates'],
            'catalogue-choice' => ['category', 'selectionCount', 'quantity', 'allowDuplicates', 'magical'],
            default => throw new \DomainException('Type d’entrée inconnu : '.$row['type']),
        };
        $optional = $row['type'] === 'catalogue-choice' ? ['weaponGroup', 'weaponMode', 'armorType'] : [];
        $this->fields($row, [...$base, ...$required], $optional);
        $key = $this->string($row['key'], 'entry.key');

        if ($row['type'] === 'currency') {
            return StartingEquipmentEntry::currency(
                $key, $this->positive($row['amountCopper'], 'amountCopper', 2147483647), $order
            );
        }

        $quantity = $this->positive($row['quantity'], 'quantity');

        return match ($row['type']) {
            'item' => StartingEquipmentEntry::item(
                $key, $this->reference($items, $this->string($row['item'], 'item'), 'objet'), $quantity, $order
            ),
            'pack' => StartingEquipmentEntry::pack(
                $key, $this->reference($packs, $this->string($row['pack'], 'pack'), 'pack'), $quantity, $order
            ),
            'item-choice' => StartingEquipmentEntry::choice(
                $key,
                array_map(fn ($ref) => $this->reference($items, $this->string($ref, 'candidates'), 'objet'), $this->list($row['candidates'], 'candidates')),
                $this->positive($row['selectionCount'], 'selectionCount'),
                $quantity,
                $this->boolean($row['allowDuplicates'], 'allowDuplicates'),
                $order
            ),
            'catalogue-choice' => StartingEquipmentEntry::catalogue(
                $key,
                $this->string($row['category'], 'category'),
                $this->positive($row['selectionCount'], 'selectionCount'),
                $quantity,
                $this->boolean($row['allowDuplicates'], 'allowDuplicates'),
                $row['magical'] === null ? null : $this->boolean($row['magical'], 'magical'),
                $this->optionalString($row, 'weaponGroup'),
                $this->optionalString($row, 'weaponMode'),
                $this->optionalString($row, 'armorType'),
                $order
            ),
        };
    }

    private function index(array $entities, string $getter): array
    {
        $index = [];
        foreach ($entities as $entity) {
            $key = $entity->$getter();
            if ($key !== null && $key !== '') {
                $index[$key][] = $entity;
            }
        }

        return $index;
    }

    private function reference(array $index, string $key, string $type): object
    {
        $matches = $index[$key] ?? [];
        if (count($matches) !== 1) {
            throw new \DomainException('Référence absente ou ambiguë ('.$type.') : '.$key);
        }

        return $matches[0];
    }

    private function sourceKey(StartingEquipment $configuration): string
    {
        if ($configuration->getCharacterClass() !== null) {
            return 'class:'.$configuration->getCharacterClass()->getSlug();
        }

        return 'background:'.$configuration->getCharacterBackground()->getSlug();
    }

    private function fields(mixed $row, array $required, array $optional = []): void
    {
        if (!is_array($row) || array_is_list($row)
            || array_diff($required, array_keys($row)) !== []
            || array_diff(array_keys($row), [...$required, ...$optional]) !== []) {
            throw new \DomainException('Champs JSON invalides ; champs requis : '.implode(', ', $required));
        }
    }

    private function list(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \DomainException('Liste JSON invalide : '.$field);
        }

        return $value;
    }

    private function string(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \DomainException('Texte invalide : '.$field);
        }

        return $value;
    }

    private function optionalString(array $row, string $field): ?string
    {
        return ($row[$field] ?? null) === null ? null : $this->string($row[$field], $field);
    }

    private function positive(mixed $value, string $field, int $max = 9999): int
    {
        if (!is_int($value) || $value < 1 || $value > $max) {
            throw new \DomainException('Entier positif invalide : '.$field);
        }

        return $value;
    }

    private function boolean(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            throw new \DomainException('Booléen invalide : '.$field);
        }

        return $value;
    }

    private function signature(StartingEquipment $configuration): array
    {
        return [
            'source' => $this->sourceKey($configuration),
            'entries' => array_map($this->entrySignature(...), $configuration->getEntries()),
            'groups' => array_map(fn (StartingEquipmentGroup $group): array => [
                $group->getKey(), $group->getLabel(), $group->getSelectionCount(), $group->getDisplayOrder(),
                array_map(fn (StartingEquipmentOption $option): array => [
                    $option->getKey(), $option->getLabel(), $option->getDisplayOrder(),
                    array_map($this->entrySignature(...), $option->getEntries()),
                ], $group->getOptions()),
            ], $configuration->getGroups()),
        ];
    }

    private function entrySignature(StartingEquipmentEntry $entry): array
    {
        // Many-to-many candidates are a set, not an ordered list.
        $candidates = array_map(static fn (MagicItem $item) => $item->getId(), $entry->getCandidates());
        sort($candidates, SORT_NUMERIC);

        return [
            $entry->getKey(), $entry->getType()->value, $entry->getDisplayOrder(),
            $entry->getItem()?->getId(), $entry->getPack()?->getId(), $entry->getQuantity(),
            $entry->getSelectionCount(), $entry->allowsDuplicates(), $entry->getAmountCopper(),
            $entry->getCategory(), $entry->getMagical(), $entry->getWeaponGroup(),
            $entry->getWeaponMode(), $entry->getArmorType(), $candidates,
        ];
    }
}
