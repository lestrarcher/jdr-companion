<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{Character, CharacterBuild};

/** Session-local preparation; API projections never become a second stored source. */
final class SpellPreparationState
{
    public const KEY = 'spellPreparations';

    public static function read(Character $character, array $state, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        if (isset($state[self::KEY][$build->getId()])) return $state[self::KEY][$build->getId()];
        // Compatibility with old snapshots: only the default build inherits them.
        return $build === $character->getDefaultBuild()
            ? ['preparedSpells'=>$state['preparedSpells'] ?? [], 'spellPreparationAllowed'=>$state['spellPreparationAllowed'] ?? true]
            : ['preparedSpells'=>[], 'spellPreparationAllowed'=>true];
    }

    public static function write(Character $character, array $state, array $preparation, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $defaultId = $character->getDefaultBuild()->getId();
        if ($build->getId() === null || $defaultId === null) throw new \LogicException('Un build enregistré est requis pour préparer des sorts.');
        if (array_key_exists('preparedSpells', $state) || array_key_exists('spellPreparationAllowed', $state)) {
            if (isset($state[self::KEY][$defaultId])) throw new \DomainException('Deux sources de préparation concurrentes : migration requise.');
            $state[self::KEY][$defaultId] = self::read($character, $state, $character->getDefaultBuild());
        }
        unset($state['preparedSpells'], $state['spellPreparationAllowed']);
        $state[self::KEY][$build->getId()] = $preparation;
        return $state;
    }

    public static function reopen(Character $character, array $state, ?CharacterBuild $build = null): array
    {
        $preparation = self::read($character, $state, $build);
        $preparation['spellPreparationAllowed'] = true;
        return self::write($character, $state, $preparation, $build);
    }

    public static function project(Character $character, array $state, ?CharacterBuild $build = null): array
    {
        $preparation = self::read($character, $state, $build);
        unset($state[self::KEY], $state['preparedSpells'], $state['spellPreparationAllowed']);
        return array_replace($state, $preparation);
    }
}
