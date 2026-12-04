<?php
declare(strict_types=1);
namespace App\Service;

/** Common projection boundary. Future providers pass resolved, explicitly sourced contributions here. */
final class CharacterRollModifierCollector
{
    public static function fromEquipment(\App\Entity\Character $character): array
    {
        $contributions = [];
        foreach ($character->getMagicItems() as $owned) {
            // Physical armor restriction: no attunement or inferred armor category/name.
            if (!$owned->isEquipped() || $owned->getMagicItem()?->getArmorStealthDisadvantage() !== true) continue;
            $contributions[] = [
                'key' => 'armor-stealth', 'type' => 'skill-disadvantage', 'scope' => 'stealth',
                'identity' => 'equipment:'.($owned->getId() ?? spl_object_id($owned)),
                'source' => $owned->getDisplayName(),
            ];
        }
        return self::collect($contributions);
    }

    /** @param iterable<\App\Entity\CharacterFeatureRule> $rules Already resolved with explicit progression context. */
    public static function fromFeatures(iterable $rules, array $abilityModifiers): array
    {
        $contributions = [];
        foreach ($rules as $rule) {
            $feature = $rule->getFeatureDefinition();
            foreach ($feature->getRollModifiers() as $modifier) {
                $contributions[] = RollModifierSchema::resolve($modifier, $abilityModifiers) + [
                    'identity' => 'feature:'.($feature->getId() ?? $feature->getSlug()),
                    'source' => $feature->getName(),
                ];
            }
        }
        return self::collect($contributions);
    }

    public static function collect(array ...$sources): array
    {
        $collected = [];
        foreach ($sources as $source) foreach ($source as $row) {
            if (!RollModifierSchema::isRollType($row['type'] ?? '')) continue;
            $identity = isset($row['identity']) ? json_encode([$row['identity'], $row['key'], $row['type'], $row['scope']])
                : json_encode([$row['effectId'] ?? null, $row['key'], $row['type'], $row['scope'], $row['source'] ?? null, $row['value'] ?? null, $row['ability'] ?? null]);
            $collected[$identity] ??= $row;
        }
        return array_values($collected);
    }
}
