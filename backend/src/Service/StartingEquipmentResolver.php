<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Campaign, CharacterBackground, CharacterClass, MagicItem, StartingEquipment, StartingEquipmentEntry, StartingEquipmentTrinketGrant};
use App\Enum\{ReferenceOrigin, StartingEquipmentEntryType as Type};
use Doctrine\ORM\EntityManagerInterface;

/**
 * Read-only equipment preview and selection validation.
 * The campaign, sources and masteries must come from an authorized server-side
 * creation context, not directly from an unverified request.
 */
final readonly class StartingEquipmentResolver
{
    private const MAX_QUANTITY = 9999;
    private const MAX_COPPER = 2147483647;

    public function __construct(
        private EntityManagerInterface $em,
        private StartingEquipmentValidator $validator,
    ) {}

    /** No implicit precedence: the caller must explicitly select a visible configuration. */
    public function availableConfigurations(Campaign $campaign, CharacterClass|CharacterBackground $source): array
    {
        $this->requireContext($campaign, $source);
        $field = $source instanceof CharacterClass ? 'characterClass' : 'characterBackground';
        $definitions = $this->em->getRepository(StartingEquipment::class)->findBy([$field => $source], ['id' => 'ASC']);
        $result = [];
        foreach ($definitions as $definition) {
            if (!$this->visible($definition, $campaign)) continue;
            $result[] = [
                'id' => $definition->getId(),
                'importKey' => $definition->getImportKey(),
                'scope' => $definition->getOrigin() === ReferenceOrigin::Official ? 'official' : ($definition->getCampaign() === null ? 'private' : 'campaign'),
            ];
        }
        return $result;
    }

    public function describe(Campaign $campaign, CharacterClass|CharacterBackground $source, int $configurationId, StartingEquipmentMasteries $masteries, bool $includeTrinketTables = false): array
    {
        $definition = $this->definition($campaign, $source, $configurationId);
        $this->validator->validate($definition);
        $fixed = [];
        foreach ($definition->getEntries() as $entry) {
            $fixed[] = $this->describeEntry($entry, 'fixed/'.$entry->getKey(), $masteries);
        }
        $groups = [];
        foreach ($definition->getGroups() as $group) {
            $options = [];
            foreach ($group->getOptions() as $option) {
                $entries = [];
                foreach ($option->getEntries() as $entry) {
                    $entries[] = $this->describeEntry($entry, 'groups/'.$group->getKey().'/'.$option->getKey().'/'.$entry->getKey(), $masteries);
                }
                $available = !in_array(false, array_column($entries, 'available'), true);
                $reason = $available ? null : 'Sélection d’objets insuffisante.';
                // These two official 2014 cleric options are conditional.
                if ($definition->getOrigin() === ReferenceOrigin::Official
                    && $definition->getCharacterClass()?->getSlug() === 'cleric'
                    && in_array($group->getKey().'/'.$option->getKey(), ['weapon/warhammer', 'armor/chain-mail'], true)) {
                    $requiredKey = $option->getKey() === 'warhammer' ? 'phb2014-weapon-warhammer' : 'phb2014-armor-chain-mail';
                    $mastered = false;
                    foreach ($option->getEntries() as $entry) {
                        $item = $entry->getItem();
                        if ($item !== null && $item->getImportKey() === $requiredKey && $masteries->allows($item)) $mastered = true;
                    }
                    if (!$mastered) {
                        $available = false;
                        $reason = 'Maîtrise requise.';
                    }
                }
                $options[] = ['key' => $option->getKey(), 'label' => $option->getLabel(), 'available' => $available, 'unavailableReason' => $reason, 'entries' => $entries];
            }
            $groups[] = ['key' => $group->getKey(), 'label' => $group->getLabel(), 'selectionCount' => $group->getSelectionCount(), 'options' => $options];
        }
        return [
            'id' => $definition->getId(),
            'importKey' => $definition->getImportKey(),
            'sourceType' => $source instanceof CharacterClass ? 'class' : 'background',
            'sourceSlug' => $source->getSlug(),
            'entries' => $fixed,
            'groups' => $groups,
            'deferredRequirements' => $this->deferred($definition, $includeTrinketTables),
        ];
    }

    /**
     * Selection shape per source:
     * groups: group key => list of option keys
     * entries: selected entry path => list of integer catalogue IDs
     * All quantities and currency are obtained from the server definitions.
     *
     * @return array{items:list<array>,amountCopper:int,deferredRequirements:list<array>,hasUnresolvedRequirements:bool}
     */
    public function resolve(
        Campaign $campaign,
        CharacterClass $class,
        ?CharacterBackground $background,
        int $classConfigurationId,
        ?int $backgroundConfigurationId,
        array $classChoices,
        array $backgroundChoices,
        StartingEquipmentMasteries $masteries,
    ): array {
        $items = [];
        $copper = 0;
        $deferred = [];
        if ($backgroundConfigurationId !== null && $background === null) {
            throw new \DomainException('Configuration d’historique sans historique.');
        }
        if ($backgroundConfigurationId === null && $backgroundChoices !== []) {
            throw new \DomainException('Choix d’historique sans configuration.');
        }
        $sources = [[$class, $classConfigurationId, $classChoices]];
        if ($backgroundConfigurationId !== null) {
            $sources[] = [$background, $backgroundConfigurationId, $backgroundChoices];
        }
        foreach ($sources as [$source, $id, $choices]) {
            $view = $this->describe($campaign, $source, $id, $masteries);
            $this->resolveConfiguration($view, $choices, $items, $copper);
            foreach ($view['deferredRequirements'] as $requirement) {
                $deferred[] = ['configurationId' => $id, 'sourceSlug' => $view['sourceSlug'], ...$requirement];
            }
        }
        ksort($items, SORT_NUMERIC);
        return ['items' => array_values($items), 'amountCopper' => $copper, 'deferredRequirements' => $deferred, 'hasUnresolvedRequirements' => $deferred !== []];
    }

    private function requireContext(Campaign $campaign, CharacterClass|CharacterBackground $source): void
    {
        if ($campaign->getId() === null || !$this->em->contains($campaign)
            || $source->getId() === null || !$this->em->contains($source)
            || !ReferenceVisibility::allows($source, $campaign->getOwner())) {
            throw new \DomainException('Source d’équipement indisponible.');
        }
    }

    private function visible(StartingEquipment $definition, Campaign $campaign): bool
    {
        if ($definition->getEdition() !== '2014') return false;
        if ($definition->getOrigin() === ReferenceOrigin::Official) {
            return $definition->getOwner() === null && $definition->getCampaign() === null;
        }
        return $definition->getOwner() === $campaign->getOwner()
            && ($definition->getCampaign() === null || $definition->getCampaign() === $campaign);
    }

    private function definition(Campaign $campaign, CharacterClass|CharacterBackground $source, int $id): StartingEquipment
    {
        $this->requireContext($campaign, $source);
        $definition = $id > 0 ? $this->em->find(StartingEquipment::class, $id) : null;
        if (!$definition instanceof StartingEquipment || !$this->visible($definition, $campaign)
            || ($definition->getCharacterClass() ?? $definition->getCharacterBackground()) !== $source) {
            throw new \DomainException('Configuration d’équipement indisponible pour cette source.');
        }
        return $definition;
    }

    private function describeEntry(StartingEquipmentEntry $entry, string $path, StartingEquipmentMasteries $masteries): array
    {
        $type = $entry->getType();
        $result = ['key' => $entry->getKey(), 'path' => $path, 'type' => $type->value, 'available' => true];
        switch ($type) {
            case Type::Item:
                return $result + ['items' => [$this->line($entry->getItem(), $entry->getQuantity())]];
            case Type::Pack:
                $pack = $entry->getPack();
                $items = [];
                foreach ($pack->getItems() as $line) {
                    $items[] = $this->line($line->getItem(), $this->multiply($line->getQuantity(), $entry->getQuantity()));
                }
                return $result + ['pack' => ['id' => $pack->getId(), 'name' => $pack->getName(), 'quantity' => $entry->getQuantity()], 'items' => $items];
            case Type::Currency:
                return $result + ['amountCopper' => $entry->getAmountCopper()];
            case Type::ItemChoice:
            case Type::CatalogueChoice:
                $candidates = $type === Type::ItemChoice ? $entry->getCandidates() : $this->validator->catalogueCandidates($entry);
                $definition = $entry->getConfiguration();
                $backgroundSlug = $definition->getCharacterBackground()?->getSlug();
                $requiresMastery = $definition->getOrigin() === ReferenceOrigin::Official && (
                    ($backgroundSlug === 'clan-crafter-scag' && $entry->getKey() === 'proficient-artisan-tools')
                    || ($backgroundSlug === 'far-traveler-scag' && $entry->getKey() === 'proficient-instrument-or-game')
                );
                if ($requiresMastery) {
                    $candidates = array_values(array_filter($candidates, $masteries->allows(...)));
                }
                $result['available'] = $candidates !== [] && ($entry->allowsDuplicates() || count($candidates) >= $entry->getSelectionCount());
                return $result + [
                    'quantity' => $entry->getQuantity(),
                    'selectionCount' => $entry->getSelectionCount(),
                    'allowDuplicates' => $entry->allowsDuplicates(),
                    'requiresMastery' => $requiresMastery,
                    'candidates' => array_map(fn (MagicItem $item) => $this->line($item, $entry->getQuantity()), $candidates),
                ];
        }
    }

    private function line(MagicItem $item, int $quantity): array
    {
        if ($item->getId() === null || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new \DomainException('Quantité ou référence d’objet invalide.');
        }
        return ['itemId' => $item->getId(), 'importKey' => $item->getImportKey(), 'name' => $item->getName(), 'quantity' => $quantity];
    }

    private function multiply(int $a, int $b): int
    {
        if ($a < 1 || $b < 1 || $a > intdiv(self::MAX_QUANTITY, $b)) {
            throw new \DomainException('Quantité de pack excessive.');
        }
        return $a * $b;
    }

    private function resolveConfiguration(array $view, array $choices, array &$items, int &$copper): void
    {
        if (array_diff(array_keys($choices), ['groups', 'entries']) !== []
            || (array_key_exists('groups', $choices) && !is_array($choices['groups']))
            || (array_key_exists('entries', $choices) && !is_array($choices['entries']))) {
            throw new \DomainException('Format de sélection invalide.');
        }
        $groups = $choices['groups'] ?? [];
        $entries = $choices['entries'] ?? [];
        foreach ($view['entries'] as $entry) $this->resolveEntry($entry, $entries, $items, $copper);
        foreach ($view['groups'] as $group) {
            $key = $group['key'];
            $selected = $this->take($groups, $key, $group['selectionCount'], false, 'string');
            $options = array_column($group['options'], null, 'key');
            foreach ($selected as $optionKey) {
                if (!isset($options[$optionKey]) || !$options[$optionKey]['available']) {
                    throw new \DomainException('Alternative indisponible : '.$key.'.');
                }
                foreach ($options[$optionKey]['entries'] as $entry) $this->resolveEntry($entry, $entries, $items, $copper);
            }
        }
        if ($groups !== [] || $entries !== []) throw new \DomainException('Choix inconnus ou non applicables.');
    }

    private function resolveEntry(array $entry, array &$choices, array &$items, int &$copper): void
    {
        if (!$entry['available']) throw new \DomainException('Sélection indisponible : '.$entry['path'].'.');
        if (isset($entry['amountCopper'])) {
            if ($entry['amountCopper'] > self::MAX_COPPER - $copper) throw new \DomainException('Monnaie initiale excessive.');
            $copper += $entry['amountCopper'];
            return;
        }
        if (isset($entry['candidates'])) {
            $selected = $this->take($choices, $entry['path'], $entry['selectionCount'], $entry['allowDuplicates'], 'integer');
            $candidates = array_column($entry['candidates'], null, 'itemId');
            foreach ($selected as $itemId) {
                if (!isset($candidates[$itemId])) throw new \DomainException('Objet non autorisé : '.$entry['path'].'.');
                $this->addLine($items, $candidates[$itemId]);
            }
            return;
        }
        foreach ($entry['items'] as $line) $this->addLine($items, $line);
    }

    private function take(array &$map, string $key, int $count, bool $duplicates, string $type): array
    {
        $selected = $map[$key] ?? null;
        if (!is_array($selected) || !array_is_list($selected) || count($selected) !== $count) {
            throw new \DomainException('Nombre de choix incorrect : '.$key.'.');
        }
        $seen = [];
        foreach ($selected as $value) {
            if (gettype($value) !== $type || ($type === 'integer' ? $value < 1 : $value === '')
                || (!$duplicates && isset($seen[$value]))) {
                throw new \DomainException('Choix invalide ou dupliqué : '.$key.'.');
            }
            $seen[$value] = true;
        }
        unset($map[$key]);
        return $selected;
    }

    private function addLine(array &$items, array $line): void
    {
        $id = $line['itemId'];
        $previous = $items[$id]['quantity'] ?? 0;
        if ($line['quantity'] > self::MAX_QUANTITY - $previous) throw new \DomainException('Quantité totale excessive.');
        $items[$id] = $line;
        $items[$id]['quantity'] += $previous;
    }

    /** Nothing is drawn or consumed during preview; all grants remain unresolved. */
    private function deferred(StartingEquipment $definition, bool $includeTrinketTables): array
    {
        $requirements = [];
        foreach ($this->em->getRepository(StartingEquipmentTrinketGrant::class)->findBy(['configuration' => $definition], ['id' => 'ASC']) as $grant) {
            $grant->validate();
            $table = $grant->getTrinketTable();
            $requirements[$grant->getKey()] = [
                'key' => $grant->getKey(), 'kind' => 'trinket',
                'grantId' => $grant->getId(), 'tableKey' => $table->getImportKey(),
                'selectionCount' => $grant->getSelectionCount(), 'mode' => $grant->getMode()->value,
                'allowDuplicates' => $grant->allowsDuplicates(), 'tableReady' => $grant->isReady(),
            ];
            if ($includeTrinketTables) {
                $requirements[$grant->getKey()]['table'] = [
                    'name' => $table->getName(), 'dieSides' => $table->getDieSides(),
                    'sourceReference' => $table->getSourceReference(), 'entries' => $table->getEntries(),
                ];
            }
        }
        // Keep deferred official obligations visible even before the trinket seed
        // has been executed. Custom definitions never inherit the official sidecar.
        if ($definition->getOrigin() === ReferenceOrigin::Official && $definition->getCharacterBackground() !== null) {
            $path = dirname(__DIR__, 2).'/data/starting-equipment-background-deferred-2014.json';
            $content = file_get_contents($path);
            if ($content === false) throw new \RuntimeException('Données d’équipement différé indisponibles.');
            $rows = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            foreach ($rows as $row) {
                if ($row['sourceSlug'] === $definition->getCharacterBackground()->getSlug()) {
                    if (isset($requirements[$row['key']])) {
                        $requirements[$row['key']]['kind'] = $row['kind'];
                    } else {
                        $requirements[$row['key']] = $row + ['grantId' => null, 'tableReady' => false];
                    }
                }
            }
        }
        return array_values($requirements);
    }
}
