<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{Character, CharacterBuild, CharacterResourceReserve};

/** Compatibility projection only. Persisted counters have exactly one canonical owner. */
final class ResourceReserveState
{
    public const KEY = 'resourceReserves';
    public const BUILD = '_resourceReserveBuild';
    public const MEMBERS = '_resourceReserveMembers';

    private static function bindings(Character $character, CharacterBuild $build): array
    {
        $bindings = [];
        foreach ($character->getResourceReserves() as $reserve) {
            if ($reserve->hasMember($build)) $bindings[$reserve->getResourceKey()] = $reserve->getId();
        }
        ksort($bindings);
        return $bindings;
    }

    public static function find(Character $character, CharacterBuild $build, string $key): ?CharacterResourceReserve
    {
        foreach ($character->getResourceReserves() as $reserve) {
            if ($reserve->getResourceKey() === $key && $reserve->hasMember($build)) return $reserve;
        }
        return null;
    }

    public static function project(Character $character, array $state, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        if (!array_key_exists(self::KEY, $state)) return $state;
        $state['resources'] = [];
        foreach ($character->getResourceReserves() as $reserve) {
            if (!$reserve->hasMember($build) || !isset($state[self::KEY][$reserve->getId()])) continue;
            $value = $state[self::KEY][$reserve->getId()]['value'];
            $value['id'] = $reserve->getResourceKey();
            $state['resources'][] = $value;
        }
        $state[self::BUILD] = $build->getId() ?? 'new:'.spl_object_id($build);
        $state[self::MEMBERS] = self::bindings($character, $build);
        return $state;
    }

    /** Fold writes to the compatibility projection into their original counters. */
    public static function capture(Character $character, array $state, ?CharacterBuild $build = null): array
    {
        $canonical = array_key_exists(self::KEY, $state);
        $build = TrainingAcquisitionScope::build($character, $canonical ? $build
            : ($build ?? $character->getDefaultBuild() ?? throw new \DomainException('Build par défaut absent.')));
        $identity = $build->getId() ?? 'new:'.spl_object_id($build);
        if (isset($state[self::BUILD]) && $state[self::BUILD] !== $identity) {
            throw new \DomainException('Le build a changé depuis la lecture des réserves.');
        }
        if (isset($state[self::MEMBERS]) && $state[self::MEMBERS] !== self::bindings($character, $build)) {
            throw new \DomainException('Les associations de réserves ont changé depuis la lecture.');
        }
        $state[self::KEY] ??= [];
        $identities = [];
        foreach ($character->getResourceReserves() as $reserve) $identities[$reserve->getId()] = $reserve;
        foreach ($state[self::KEY] as $id => $entry) {
            if (!isset($identities[$id]) || !is_array($entry)
                || ($entry['value']['id'] ?? null) !== $identities[$id]->getResourceKey()
                || !is_int($entry['value']['currentValue'] ?? null)
                || (isset($entry['naturalMaximum']) && (!is_int($entry['naturalMaximum']) || $entry['naturalMaximum'] < 0))) {
                throw new \DomainException('Réserve canonique étrangère ou invalide.');
            }
        }
        $seen = [];
        foreach ($state['resources'] ?? [] as $value) {
            $key = $value['id'] ?? null;
            if (!is_string($key) || $key === '' || isset($seen[$key]) || !is_int($value['currentValue'] ?? null)) {
                throw new \DomainException('Compteur de réserve ambigu ou invalide.');
            }
            $seen[$key] = true;
            $reserve = self::find($character, $build, $key);
            if ($reserve === null) {
                // Legacy/manual counters and temporarily created spell slots remain individual.
                $slot = preg_match('/\Aspell-slot-([1-9])\z/', $key, $matches) === 1 ? (int) $matches[1] : null;
                $reserve = new CharacterResourceReserve($build, $key, spellLevel: $slot);
            }
            $entry = $state[self::KEY][$reserve->getId()] ?? ['naturalMaximum' => null];
            $entry['value'] = $value;
            $state[self::KEY][$reserve->getId()] = $entry;
        }
        if (isset($state[self::BUILD])) {
            foreach ($character->getResourceReserves() as $reserve) {
                $entry = $state[self::KEY][$reserve->getId()] ?? [];
                if ($reserve->hasMember($build) && !isset($seen[$reserve->getResourceKey()])
                    && $reserve->getSpellLevel() !== null && ($entry['naturalMaximum'] ?? 0) === 0
                    && isset($entry['value']['flexibleCastingBonus'])) {
                    unset($state[self::KEY][$reserve->getId()]);
                }
            }
        }
        unset($state['resources'], $state[self::BUILD], $state[self::MEMBERS]);
        return $state;
    }

    public static function publicState(array $state): array
    {
        unset($state[self::KEY], $state[self::BUILD], $state[self::MEMBERS]);
        return $state;
    }
}
