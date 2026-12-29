<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{
    Campaign, CharacterBackground, CharacterClass, EquipmentPack, MagicItem, StartingEquipment,
    StartingEquipmentEntry as Entry, StartingEquipmentGroup as Group, StartingEquipmentOption as Option,
    StartingEquipmentTrinketGrant as TrinketGrant, StartingTrinketTable, User
};
use App\Enum\{ReferenceOrigin, StartingEquipmentEntryType as Type, StartingTrinketMode};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException};

/** Edits reference definitions only. No character, inventory or wallet writes. */
final readonly class StartingEquipmentEditor
{
    public function __construct(private EntityManagerInterface $em, private StartingEquipmentValidator $validator) {}

    public function catalogue(User $actor, bool $official, ?int $campaignId = null): array
    {
        if ($official && $campaignId !== null) throw new \DomainException('Portée officielle sans campagne.');
        $campaign = $this->campaign($actor, $campaignId);
        $owner = $official ? null : $actor;
        $sources = [];
        foreach (['class' => CharacterClass::class, 'background' => CharacterBackground::class] as $type => $entity) {
            foreach (ReferenceVisibility::choices($this->em, $entity, $owner) as $source) {
                $sources[] = ['type' => $type, 'id' => $source->getId(), 'name' => $source->getName(), 'origin' => $source->getOrigin()->value];
            }
        }
        $scope = ['origin' => $official ? ReferenceOrigin::Official : ReferenceOrigin::Custom, 'owner' => $owner, 'campaign' => $campaign];
        $configurations = [];
        foreach ($this->em->getRepository(StartingEquipment::class)->findBy($scope, ['id' => 'ASC']) as $config) {
            if (ReferenceVisibility::allows($config->getCharacterClass() ?? $config->getCharacterBackground(), $owner)) {
                $configurations[] = $this->serialize($config);
            }
        }
        $items = array_map(fn (MagicItem $item) => [
            'id' => $item->getId(), 'name' => $item->getName(), 'origin' => $item->getOrigin()->value,
            'category' => $item->getCategory(), 'englishName' => $item->getEnglishName(), 'importKey' => $item->getImportKey(),
        ], $this->references(MagicItem::class, $owner, $campaign));
        $packs = array_map(fn (EquipmentPack $pack) => [
            'id' => $pack->getId(), 'name' => $pack->getName(), 'origin' => $pack->getOrigin()->value,
            'items' => array_map(static fn ($line) => ['itemId' => $line->getItem()->getId(), 'quantity' => $line->getQuantity()], $pack->getItems()),
        ], $this->references(EquipmentPack::class, $owner, $campaign));
        $tables = array_map(static fn (StartingTrinketTable $table) => [
            'id' => $table->getId(), 'name' => $table->getName(), 'origin' => $table->getOrigin()->value,
            'dieSides' => $table->getDieSides(), 'ready' => $table->isReady(),
        ], $this->references(StartingTrinketTable::class, $owner, $campaign));
        return [
            'sources' => $sources, 'configurations' => $configurations, 'items' => $items, 'packs' => $packs, 'tables' => $tables,
            'campaigns' => $official ? [] : array_map(static fn (Campaign $c) => ['id' => $c->getId(), 'name' => $c->getName()],
                $this->em->getRepository(Campaign::class)->findBy(['owner' => $actor], ['name' => 'ASC'])),
        ];
    }

    public function save(User $actor, ?int $campaignId, array $data, bool $official = false): array
    {
        if ($official && !in_array('ROLE_REFERENCE_ADMIN', $actor->getRoles(), true)) {
            throw new AccessDeniedHttpException('Administration du référentiel requise.');
        }
        $this->fields($data, ['sourceType', 'sourceId', 'revision', 'entries', 'groups', 'trinkets']);
        return $this->em->wrapInTransaction(function () use ($actor, $campaignId, $data, $official): array {
            $this->lockDefinitions();
            [$source, $campaign, $current] = $this->context($actor, $campaignId, $data, $official);
            $key = $current?->getImportKey() ?? sprintf('%s-start-%s-%d', $official ? 'official' : 'custom', $data['sourceType'], $source->getId());

            // Construct and validate the entire replacement before changing a managed entity.
            $candidate = new StartingEquipment($key, $source, $official ? null : $actor, $campaign);
            $this->populate($candidate, $data);
            $newGrants = $this->trinkets($candidate, $data);
            $this->validator->validate($candidate);

            if ($current === null) {
                $this->em->persist($candidate);
                foreach ($newGrants as $grant) $this->em->persist($grant);
                $this->em->flush();
                return $this->serialize($candidate);
            }

            $previous = $this->serialize($current);
            $replacement = $this->body($candidate, $newGrants);
            $replaceContents = $previous['entries'] !== $replacement['entries'] || $previous['groups'] !== $replacement['groups'];
            $oldGrants = $this->grants($current);
            $expected = array_column($replacement['trinkets'], null, 'key');
            $keep = [];
            foreach ($oldGrants as $grant) {
                if (($expected[$grant->getKey()] ?? null) === $this->grantRow($grant)) {
                    $keep[$grant->getKey()] = true;
                } else {
                    $this->em->remove($grant);
                }
            }

            // Doctrine inserts before deleting. Flush orphan removals in the same transaction
            // before reusing stable child keys. The configuration ID and unchanged grants survive.
            if ($replaceContents) $current->clearCustomContents($official);
            $this->em->flush();
            if ($replaceContents) $this->populate($current, $data);
            foreach ($this->trinkets($current, $data) as $grant) {
                if (!isset($keep[$grant->getKey()])) $this->em->persist($grant);
            }
            $this->validator->validate($current);
            $this->em->flush();
            return $this->serialize($current);
        });
    }

    public function delete(User $actor, ?int $campaignId, array $data): void
    {
        $this->fields($data, ['sourceType', 'sourceId', 'revision']);
        $this->em->wrapInTransaction(function () use ($actor, $campaignId, $data): void {
            $this->lockDefinitions();
            [, , $current] = $this->context($actor, $campaignId, $data);
            if ($current === null) throw new NotFoundHttpException('Configuration introuvable.');
            $this->em->remove($current);
        });
    }

    private function lockDefinitions(): void
    {
        $db = $this->em->getConnection();
        // Same lock order as the seed commands. Also serializes concurrent editor writes.
        $db->executeStatement('LOCK TABLE magic_item IN SHARE MODE');
        $db->executeStatement('LOCK TABLE equipment_pack, equipment_pack_item IN SHARE MODE');
        $db->executeStatement('LOCK TABLE character_class, character_background IN SHARE MODE');
        $db->executeStatement('LOCK TABLE starting_equipment, starting_equipment_group, starting_equipment_option, starting_equipment_entry, starting_equipment_entry_candidate IN SHARE ROW EXCLUSIVE MODE');
        $db->executeStatement('LOCK TABLE starting_trinket_table, starting_equipment_trinket_grant IN SHARE ROW EXCLUSIVE MODE');
    }

    private function context(User $actor, ?int $campaignId, array $data, bool $official = false): array
    {
        if ($official && $campaignId !== null) throw new \DomainException('Portée officielle sans campagne.');
        $owner = $official ? null : $actor;
        $campaign = $this->campaign($actor, $campaignId);
        $type = match ($data['sourceType'] ?? null) {
            'class' => CharacterClass::class,
            'background' => CharacterBackground::class,
            default => throw new \DomainException('Type de source invalide.'),
        };
        $source = $this->em->find($type, $this->number($data, 'sourceId'));
        if ($source === null || !ReferenceVisibility::allows($source, $owner)) throw new NotFoundHttpException('Source indisponible.');
        $current = $this->em->getRepository(StartingEquipment::class)->findOneBy([
            ($type === CharacterClass::class ? 'characterClass' : 'characterBackground') => $source,
            'origin' => $official ? ReferenceOrigin::Official : ReferenceOrigin::Custom, 'owner' => $owner, 'campaign' => $campaign,
        ]);
        if (!array_key_exists('revision', $data) || $data['revision'] !== ($current === null ? null : $this->serialize($current)['revision'])) {
            throw new ConflictHttpException('Configuration modifiée depuis son chargement. Recharge avant de modifier.');
        }
        return [$source, $campaign, $current];
    }

    private function campaign(User $actor, ?int $id): ?Campaign
    {
        if ($id === null) return null;
        $campaign = $this->em->getRepository(Campaign::class)->findOneBy(['id' => $id, 'owner' => $actor]);
        if ($campaign === null) throw new NotFoundHttpException('Campagne indisponible.');
        return $campaign;
    }

    /** Query only visible roots then enforce all referenced objects. */
    private function references(string $type, ?User $owner, ?Campaign $campaign): array
    {
        $query = ReferenceVisibility::scope($this->em->createQueryBuilder()->select('r')->from($type, 'r'), 'r', $owner)
            ->orderBy('r.name', 'ASC')->addOrderBy('r.id', 'ASC');
        if ($campaign === null) {
            $query->andWhere('r.campaign IS NULL');
        } else {
            $query->andWhere('(r.campaign IS NULL OR r.campaign = :campaign)')->setParameter('campaign', $campaign);
        }
        return array_values(array_filter($query->getQuery()->getResult(), function ($reference) use ($owner, $campaign): bool {
            if (!$this->visibleReference($reference, $owner, $campaign)) return false;
            if ($reference instanceof EquipmentPack) {
                foreach ($reference->getItems() as $line) {
                    if (!$this->visibleReference($line->getItem(), $owner, $campaign)) return false;
                }
                try { $this->validator->validate($reference); }
                catch (\DomainException) { return false; }
            }
            return true;
        }));
    }

    private function visibleReference(MagicItem|EquipmentPack|StartingTrinketTable $reference, ?User $owner, ?Campaign $campaign): bool
    {
        if ($reference instanceof MagicItem && $reference->getArchivedAt() !== null) return false;
        if ($reference->getOrigin() === ReferenceOrigin::Official) {
            return $reference->getOwner() === null && $reference->getCampaign() === null && $reference->getEdition() === '2014';
        }
        return $owner !== null && $reference->getOwner() === $owner
            && ($reference->getCampaign() === null || $reference->getCampaign() === $campaign)
            && in_array($reference->getEdition(), [null, '2014'], true);
    }

    private function reference(StartingEquipment $scope, string $type, int $id): MagicItem|EquipmentPack|StartingTrinketTable
    {
        $reference = $this->em->find($type, $id);
        if ($reference === null || !$this->visibleReference($reference, $scope->getOwner(), $scope->getCampaign())) {
            throw new \DomainException('Référence d’équipement indisponible.');
        }
        StartingEquipmentRules::reference($scope, $reference);
        return $reference;
    }

    private function populate(StartingEquipment $config, array $data): void
    {
        foreach ($this->rows($data, 'entries') as $index => $row) {
            $config->addEntry($this->entry($config, $row, $index));
        }
        foreach ($this->rows($data, 'groups') as $index => $row) {
            $this->fields($row, ['key', 'label', 'selectionCount', 'options']);
            $group = new Group($config, $this->key($row), $this->label($row), $this->number($row, 'selectionCount', 100), $index);
            foreach ($this->rows($row, 'options') as $optionIndex => $optionRow) {
                $this->fields($optionRow, ['key', 'label', 'entries']);
                $option = new Option($group, $this->key($optionRow), $this->label($optionRow), $optionIndex);
                foreach ($this->rows($optionRow, 'entries') as $entryIndex => $entryRow) {
                    $option->addEntry($this->entry($config, $entryRow, $entryIndex));
                }
            }
        }
    }

    private function entry(StartingEquipment $config, array $row, int $order): Entry
    {
        $key = $this->key($row);
        $type = is_string($row['type'] ?? null) ? Type::tryFrom($row['type']) : null;
        if ($type === null) throw new \DomainException('Type d’entrée invalide.');
        $fields = match ($type) {
            Type::Item => ['itemId', 'quantity'],
            Type::Pack => ['packId', 'quantity'],
            Type::Currency => ['amountCopper'],
            Type::ItemChoice => ['candidateIds', 'selectionCount', 'quantity', 'allowDuplicates'],
            Type::CatalogueChoice => ['category', 'magical', 'weaponGroup', 'weaponMode', 'armorType', 'selectionCount', 'quantity', 'allowDuplicates'],
        };
        $this->fields($row, ['key', 'type', ...$fields]);
        if ($type === Type::Currency) return Entry::currency($key, $this->number($row, 'amountCopper'), $order);
        $quantity = $this->number($row, 'quantity', 9999);
        if ($type === Type::Item) return Entry::item($key, $this->reference($config, MagicItem::class, $this->number($row, 'itemId')), $quantity, $order);
        if ($type === Type::Pack) {
            $pack = $this->reference($config, EquipmentPack::class, $this->number($row, 'packId'));
            foreach ($pack->getItems() as $line) {
                if ($line->getQuantity() > intdiv(9999, $quantity)) throw new \DomainException('Quantité de pack excessive.');
            }
            return Entry::pack($key, $pack, $quantity, $order);
        }
        $count = $this->number($row, 'selectionCount', 100);
        $duplicates = $this->boolean($row, 'allowDuplicates');
        if ($quantity > intdiv(9999, $count)) throw new \DomainException('Quantité totale de sélection excessive.');
        if ($type === Type::ItemChoice) {
            $ids = $row['candidateIds'] ?? null;
            if (!is_array($ids) || !array_is_list($ids) || count($ids) > 500) throw new \DomainException('Liste de candidats invalide.');
            $items = [];
            foreach ($ids as $id) $items[] = $this->reference($config, MagicItem::class, $this->number(['id' => $id], 'id'));
            return Entry::choice($key, $items, $count, $quantity, $duplicates, $order);
        }
        $magical = $row['magical'] ?? null;
        if ($magical !== null && !is_bool($magical)) throw new \DomainException('Critère magique invalide.');
        return Entry::catalogue($key, $this->string($row, 'category'), $count, $quantity, $duplicates, $magical,
            $this->nullableString($row, 'weaponGroup'), $this->nullableString($row, 'weaponMode'), $this->nullableString($row, 'armorType'), $order);
    }

    private function trinkets(StartingEquipment $config, array $data): array
    {
        $grants = [];
        foreach ($this->rows($data, 'trinkets') as $row) {
            $this->fields($row, ['key', 'tableId', 'mode', 'selectionCount', 'allowDuplicates']);
            $table = $this->reference($config, StartingTrinketTable::class, $this->number($row, 'tableId'));
            $mode = StartingTrinketMode::tryFrom($this->string($row, 'mode'));
            if ($mode === null || !$table->isReady()) throw new \DomainException('Mode ou table de babioles indisponible.');
            $grants[] = new TrinketGrant($config, $table, $this->key($row), $mode, $this->number($row, 'selectionCount', 100), $this->boolean($row, 'allowDuplicates'));
        }
        StartingEquipmentRules::uniqueKeys($grants);
        return $grants;
    }

    private function grants(StartingEquipment $config): array
    {
        return $this->em->getRepository(TrinketGrant::class)->findBy(['configuration' => $config], ['key' => 'ASC']);
    }

    private function serialize(StartingEquipment $config): array
    {
        $source = $config->getCharacterClass() ?? $config->getCharacterBackground();
        $body = $this->body($config, $this->grants($config));
        return ['id' => $config->getId(), 'sourceType' => $source instanceof CharacterClass ? 'class' : 'background',
            'sourceId' => $source->getId(), 'importKey' => $config->getImportKey(),
            'revision' => hash('sha256', json_encode($body, JSON_THROW_ON_ERROR)), ...$body];
    }

    private function body(StartingEquipment $config, array $grants): array
    {
        $trinkets = array_map($this->grantRow(...), $grants);
        usort($trinkets, static fn (array $a, array $b) => strcmp($a['key'], $b['key']));
        return [
            'entries' => array_map($this->entryRow(...), $config->getEntries()),
            'groups' => array_map(fn (Group $group) => [
                'key' => $group->getKey(), 'label' => $group->getLabel(), 'selectionCount' => $group->getSelectionCount(),
                'options' => array_map(fn (Option $option) => [
                    'key' => $option->getKey(), 'label' => $option->getLabel(), 'entries' => array_map($this->entryRow(...), $option->getEntries()),
                ], $group->getOptions()),
            ], $config->getGroups()),
            'trinkets' => $trinkets,
        ];
    }

    private function entryRow(Entry $entry): array
    {
        $result = ['key' => $entry->getKey(), 'type' => $entry->getType()->value];
        $choice = ['quantity' => $entry->getQuantity(), 'selectionCount' => $entry->getSelectionCount(), 'allowDuplicates' => $entry->allowsDuplicates()];
        $ids = array_map(static fn (MagicItem $item) => $item->getId(), $entry->getCandidates());
        sort($ids, SORT_NUMERIC);
        return $result + match ($entry->getType()) {
            Type::Item => ['itemId' => $entry->getItem()->getId(), 'quantity' => $entry->getQuantity()],
            Type::Pack => ['packId' => $entry->getPack()->getId(), 'quantity' => $entry->getQuantity()],
            Type::Currency => ['amountCopper' => $entry->getAmountCopper()],
            Type::ItemChoice => $choice + ['candidateIds' => $ids],
            Type::CatalogueChoice => $choice + ['category' => $entry->getCategory(), 'magical' => $entry->getMagical(),
                'weaponGroup' => $entry->getWeaponGroup(), 'weaponMode' => $entry->getWeaponMode(), 'armorType' => $entry->getArmorType()],
        };
    }

    private function grantRow(TrinketGrant $grant): array
    {
        return ['key' => $grant->getKey(), 'tableId' => $grant->getTrinketTable()->getId(), 'mode' => $grant->getMode()->value,
            'selectionCount' => $grant->getSelectionCount(), 'allowDuplicates' => $grant->allowsDuplicates()];
    }

    private function fields(array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed) !== []) throw new \DomainException('Champ d’équipement inconnu.');
    }

    private function rows(array $data, string $key): array
    {
        $rows = $data[$key] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100) throw new \DomainException('Liste invalide : '.$key);
        foreach ($rows as $row) if (!is_array($row) || array_is_list($row)) throw new \DomainException('Entrée invalide : '.$key);
        return $rows;
    }

    private function number(array $row, string $key, int $max = 2147483647): int
    {
        $value = $row[$key] ?? null;
        if (!is_int($value) || $value < 1 || $value > $max) throw new \DomainException('Valeur numérique invalide : '.$key);
        return $value;
    }

    private function boolean(array $row, string $key): bool
    {
        if (!is_bool($row[$key] ?? null)) throw new \DomainException('Booléen invalide : '.$key);
        return $row[$key];
    }

    private function string(array $row, string $key): string
    {
        if (!is_string($row[$key] ?? null)) throw new \DomainException('Texte invalide : '.$key);
        return $row[$key];
    }

    private function nullableString(array $row, string $key): ?string
    {
        return ($row[$key] ?? null) === null ? null : $this->string($row, $key);
    }

    private function key(array $row): string
    {
        $key = $this->string($row, 'key');
        StartingEquipmentRules::key($key);
        return $key;
    }

    private function label(array $row): string
    {
        $label = trim($this->string($row, 'label'));
        StartingEquipmentRules::label($label, 0);
        return $label;
    }
}
