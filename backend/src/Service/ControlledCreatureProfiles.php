<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Beast, ControlledCreature};
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** Catalogue data needed to create an independently tracked creature; no invented stats or rolls. */
final readonly class ControlledCreatureProfiles
{
    public function __construct(private BeastSerializer $serializer, private ControlledCreatureSpellProfiles $spells) {}

    public static function isComplete(Beast $reference): bool
    {
        $block = $reference->getStatBlock();
        if (!is_array($block) || !is_int($block['hitPoints'] ?? null)
            || $block['hitPoints'] < 1 || $block['hitPoints'] > ControlledCreature::MAX_HIT_POINTS
            || !is_int($block['armorClass'] ?? null) || $block['armorClass'] < 1 || $block['armorClass'] > 50
            || !is_array($block['abilities'] ?? null) || !is_array($block['speed'] ?? null)) return false;
        foreach (['str','dex','con','int','wis','cha'] as $ability) {
            $value = $block['abilities'][$ability] ?? null;
            if (!is_int($value) || $value < 1 || $value > 30) return false;
        }
        foreach ($block['speed'] as $mode => $value) {
            if (!in_array($mode, ['walk','swim','fly','climb','burrow'], true)
                || !(is_int($value) || is_float($value)) || !is_finite((float) $value) || $value < 0 || $value > 10000) return false;
        }
        return true;
    }

    /** Snapshot only fields that belong to the creature; no user IDs or player URLs. */
    public function capture(Beast $reference): array
    {
        if (!self::isComplete($reference)) throw new UnprocessableEntityHttpException('Fiche de créature incomplète.');
        $data = $this->serializer->catalogue($reference);
        $profile = array_intersect_key($data, array_flip([
            'id','slug','name','creatureType','creatureSubtypes','challengeRating',
            'sourceUrl','statBlock','naturalWeapons','features','habitats',
        ]));
        return $profile + ['spells'=>$this->spells->forReference($reference, $profile['features'])];
    }

    /** The submitted total is the sum of physical dice, before the printed modifier. */
    public static function maximum(array $profile, ?int $roll): int
    {
        $block = $profile['statBlock'];
        if ($roll === null) return $block['hitPoints'];
        $dice = $block['hitDice'] ?? null;
        if (!is_string($dice) || !preg_match('/^(\d+)d(\d+)(?:([+-])(\d+))?$/D', $dice, $m)) throw new UnprocessableEntityHttpException('Dés de vie indisponibles.');
        $count = (int) $m[1]; $faces = (int) $m[2];
        $modifier = isset($m[4]) ? (int) $m[4] * ($m[3] === '-' ? -1 : 1) : 0;
        if ($count < 1 || $count > 100 || $faces < 2 || $faces > 1000 || abs($modifier) > ControlledCreature::MAX_HIT_POINTS
            || $roll < $count || $roll > $count * $faces) throw new UnprocessableEntityHttpException('Total de dés de vie invalide.');
        $maximum = max(1, $roll + $modifier);
        if ($maximum > ControlledCreature::MAX_HIT_POINTS) throw new UnprocessableEntityHttpException('PV maximaux invalides.');
        return $maximum;
    }
}
