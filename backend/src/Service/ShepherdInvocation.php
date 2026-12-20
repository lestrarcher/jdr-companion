<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Beast, Character, ControlledCreature};
use App\Enum\ReferenceOrigin;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** 2014 Circle of the Shepherd benefits, applied to each new spell-created occurrence. */
final class ShepherdInvocation
{
    /** Count druid levels, not total character levels or the level of the spell slot. */
    public static function druidLevel(Character $character): int
    {
        foreach ($character->getClassLevels() as $entry) {
            $class = $entry->getCharacterClass();
            if ($class->getSlug() !== 'druid' || $class->getOrigin() !== ReferenceOrigin::Official) continue;
            $subclass = $character->getSubclassFor($class);
            if ($subclass === null || $subclass->getOrigin() !== ReferenceOrigin::Official) return 0;
            if (in_array($subclass->getSlug(), ['shepherd','circle-of-the-shepherd','circle-of-shepherd','druid-circle-of-the-shepherd','cercle-du-berger'], true)
                || in_array(mb_strtolower(trim($subclass->getName())), ['cercle du berger','circle of the shepherd'], true)) {
                return $character->getLevelInClass($class);
            }
            return 0;
        }
        return 0;
    }

    /** The resolved option is internal server data, never accepted in the client selection. */
    public static function benefits(array $option, Beast $reference, array $block): ?array
    {
        $level = $option['shepherdLevel'] ?? 0;
        // Familiar forms do not currently encode the actual celestial/fey/fiend nature.
        if ($level < 6 || ($option['familiarEligibility'] ?? null) !== null) return null;
        $type = $option['mountType'] ?? $reference->getCreatureType()->value;
        if (!in_array($type, ['beast','fey'], true)) return null;

        $dice = $block['hitDice'] ?? null;
        $count = 0;
        if (is_string($dice) && preg_match('/^(\d+)d(\d+)(?:[+-]\d+)?$/D', $dice, $m)
            && (int)$m[1] >= 1 && (int)$m[1] <= 100 && (int)$m[2] >= 2 && (int)$m[2] <= 1000) {
            $count = (int)$m[1];
        }
        return [
            'bonusHitPoints'=>2*$count,
            'guardianHealing'=>$level >= 10 ? intdiv($level,2) : null,
        ];
    }

    public static function maximum(int $base, ?array $benefits): int
    {
        $maximum = $base + ($benefits['bonusHitPoints'] ?? 0);
        if ($maximum > ControlledCreature::MAX_HIT_POINTS) {
            throw new UnprocessableEntityHttpException('PV maximaux invalides après le bonus du Berger.');
        }
        return $maximum;
    }

    public static function snapshot(array $profile, array $option, Beast $reference): array
    {
        $benefits = self::benefits($option,$reference,$profile['statBlock']);
        if ($benefits === null) return $profile;
        $profile['statBlock']['hitPoints'] = self::maximum($profile['statBlock']['hitPoints'],$benefits);
        $profile['shepherd'] = $benefits;
        return $profile;
    }
}
