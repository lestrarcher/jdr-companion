<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\CharacterRace;
use App\Enum\DamageType;

final class CharacterDamageAffinityCollector
{
    public static function collect(?CharacterRace $race, iterable $rules, array $temporary = [], iterable $items = []): array
    {
        $rows = [];
        $add = static function (array $row, string $identity, string $source) use (&$rows): void {
            $key = json_encode([$row['kind'], $row['damageType'], $row['condition'], $row['replacementGroup'] ?? null, $row['rank'] ?? null, $identity], JSON_THROW_ON_ERROR);
            $rows[$key] = $row + ['identity' => $identity, 'source' => $source];
        };
        for ($current = $race; $current !== null; $current = $current->getParentRace()) {
            foreach (['resistance' => $current->getDamageResistances(), 'immunity' => $current->getDamageImmunities()] as $kind => $types) {
                foreach ($types ?? [] as $type) $add(['kind' => $kind, 'damageType' => $type, 'condition' => null], 'race:'.$current->getSlug(), $current->getName());
            }
        }
        foreach ($rules as $rule) {
            $feature = $rule->getFeatureDefinition();
            foreach ($feature->getDamageAffinities() as $row) $add($row, 'feature:'.($feature->getId() ?? $feature->getSlug()), $feature->getName());
        }
        foreach ($items as $owned) {
            $item = $owned->getMagicItem();
            if ($item === null || ($item->requiresAttunement() && !$owned->isAttuned())) continue;
            foreach ($item->getDamageAffinities() as $row) {
                $active = match ($row['activation']) {
                    'possession' => true,
                    'equipped' => $owned->isEquipped(),
                    'attuned' => $owned->isAttuned(),
                    default => false,
                };
                if (!$active) continue;
                unset($row['activation']);
                $add($row, 'item:'.($owned->getId() ?? spl_object_id($owned)), $owned->getDisplayName());
            }
        }
        foreach ($temporary as $row) {
            $kind = match ($row['type'] ?? null) {
                'damage-resistance' => 'resistance',
                'damage-vulnerability' => 'vulnerability',
                'damage-immunity' => 'immunity',
                default => null,
            };
            if ($kind === null || !is_string($row['scope'] ?? null) || DamageType::tryFrom($row['scope']) === null) continue;
            $add(['kind' => $kind, 'damageType' => $row['scope'], 'condition' => null], 'effect:'.($row['effectId'] ?? $row['source'] ?? ''), $row['source'] ?? 'Effet temporaire');
        }
        $groups = [];
        $independent = [];
        foreach ($rows as $row) {
            if (!isset($row['replacementGroup'], $row['rank'])) {
                if ($row['kind'] !== 'normal') $independent[] = $row;
                continue;
            }
            $key = $row['damageType'].':'.$row['replacementGroup'];
            $previous = $groups[$key] ?? null;
            // Stable tie-break independent of rule iteration order.
            if ($previous === null || $row['rank'] > $previous['rank'] || ($row['rank'] === $previous['rank'] && strcmp(json_encode($row), json_encode($previous)) < 0)) $groups[$key] = $row;
        }
        foreach ($groups as $row) if ($row['kind'] !== 'normal') $independent[] = $row;
        return $independent;
    }
}
