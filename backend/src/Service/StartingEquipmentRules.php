<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{EquipmentPack, MagicItem, StartingEquipment, StartingEquipmentEntry, StartingTrinketTable};
use App\Enum\{ReferenceOrigin, StartingEquipmentEntryType};

/** Local invariants also used by Doctrine lifecycle validation. */
final class StartingEquipmentRules
{
    public static function key(string $key): void
    {
        if (strlen($key) > 120 || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $key)) throw new \DomainException('Clé stable invalide.');
    }
    public static function label(string $label, int $order): void
    {
        if (trim($label) === '' || mb_strlen($label) > 150 || $order < 0) throw new \DomainException('Libellé ou ordre invalide.');
    }
    public static function uniqueKeys(array $children): void
    {
        $keys = array_map(static fn ($child) => $child->getKey(), $children);
        if (count($keys) !== count(array_unique($keys))) throw new \DomainException('Clé enfant dupliquée.');
    }
    public static function reference(StartingEquipment|EquipmentPack $scope, MagicItem|EquipmentPack|StartingTrinketTable $reference): void
    {
        if ($reference->getOrigin() === ReferenceOrigin::Official) {
            if ($reference->getOwner() !== null || $reference->getCampaign() !== null || $reference->getEdition() !== '2014') throw new \DomainException('Référence officielle hors édition 2014.');
        } elseif ($scope->getOrigin() === ReferenceOrigin::Official || $reference->getOwner() === null
            || $reference->getOwner() !== $scope->getOwner()
            || ($reference->getCampaign() !== null && $reference->getCampaign() !== $scope->getCampaign())
            || !in_array($reference->getEdition(), [null, '2014'], true)) {
            throw new \DomainException('Référence privée ou de campagne hors portée.');
        }
        if ($reference instanceof MagicItem && $reference->getArchivedAt() !== null) throw new \DomainException('Objet archivé.');
    }
    public static function criteria(StartingEquipmentEntry $entry): void
    {
        $category = $entry->getCategory();
        $group = $entry->getWeaponGroup();
        $mode = $entry->getWeaponMode();
        $armor = $entry->getArmorType();
        if ($entry->getType() !== StartingEquipmentEntryType::CatalogueChoice) {
            if (array_filter([$category, $group, $mode, $armor, $entry->getMagical()], static fn ($value) => $value !== null) !== []) throw new \DomainException('Critères hors sélection dynamique.');
            return;
        }
        if (!in_array($category, ['gear','weapon','armor','shield','potion','scroll','spellbook','other'], true)
            || ($group !== null && ($category !== 'weapon' || !in_array($group, ['simple-weapons','martial-weapons'], true)))
            || ($mode !== null && ($category !== 'weapon' || !in_array($mode, ['melee','ranged'], true)))
            || ($armor !== null && !(($category === 'armor' && in_array($armor, ['light','medium','heavy'], true)) || ($category === 'shield' && $armor === 'shield')))) {
            throw new \DomainException('Critères de catalogue incompatibles ou inconnus.');
        }
    }
    public static function matches(StartingEquipmentEntry $entry, MagicItem $item): bool
    {
        return $item->getCategory() === $entry->getCategory()
            && ($entry->getMagical() === null || $item->isMagical() === $entry->getMagical())
            && ($entry->getWeaponGroup() === null || ($item->getWeaponProfile()['group'] ?? null) === $entry->getWeaponGroup())
            && ($entry->getWeaponMode() === null || ($item->getWeaponProfile()['mode'] ?? null) === $entry->getWeaponMode())
            && ($entry->getArmorType() === null || $item->getArmorType() === $entry->getArmorType());
    }
}
