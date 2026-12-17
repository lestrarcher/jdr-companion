<?php
declare(strict_types=1);
namespace App\Service;

/** Common projection boundary. Future providers pass resolved, explicitly sourced contributions here. */
final class CharacterRollModifierCollector
{
    public static function fromEquipment(\App\Entity\Character $character, array $abilityModifiers = []): array
    {
        $contributions = [];
        foreach ($character->getMagicItems() as $owned) {
            $definition = $owned->getMagicItem();
            if ($definition === null) continue;
            $identity = $owned->getId() ?? spl_object_id($owned);
            // Physical armor restriction: no attunement or inferred armor category/name.
            if ($owned->isEquipped() && $definition->getArmorStealthDisadvantage() === true) {
                $contributions[] = [
                    'key' => 'armor-stealth', 'type' => 'skill-disadvantage', 'scope' => 'stealth',
                    'identity' => 'equipment:'.$identity, 'source' => $owned->getDisplayName(),
                ];
            }
            if (!$owned->isEffectActive()) continue;
            foreach ($definition->getRollModifiers() as $modifier) {
                $contributions[] = RollModifierSchema::resolve($modifier, $abilityModifiers) + [
                    'identity' => 'item:'.$identity, 'source' => $owned->getDisplayName(),
                ];
            }
        }
        return self::collect($contributions);
    }

    /** @param iterable<\App\Entity\CharacterFeatureRule> $rules Already resolved with explicit progression context. */
    public static function fromFeatures(iterable $rules, array $abilityModifiers, int $proficiencyBonus = 0): array
    {
        $contributions = [];
        foreach ($rules as $rule) {
            $feature = $rule->getFeatureDefinition();
            // Eligibility belongs to CharacterFeatureResolver; the bonus uses global proficiency.
            $scopes = match ($feature->getSlug()) {
                'jack-of-all-trades' => array_column(\App\Enum\Ability::cases(), 'value'),
                'remarkable-athlete' => ['strength', 'dexterity', 'constitution'],
                default => [],
            };
            if ($scopes !== [] && $feature->getActivationType() === \App\Enum\FeatureActivationType::Passive) {
                $value = $feature->getSlug() === 'remarkable-athlete' ? (int) ceil($proficiencyBonus / 2) : intdiv($proficiencyBonus, 2);
                foreach ([...$scopes, 'initiative'] as $scope) {
                    $contributions[] = [
                        'key' => 'partial-proficiency', 'type' => 'ability-check-bonus', 'scope' => $scope,
                        'value' => $value, 'proficiencyContribution' => true,
                        'identity' => 'feature:'.($feature->getId() ?? $feature->getSlug()), 'source' => $feature->getName(),
                    ];
                }
            }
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
