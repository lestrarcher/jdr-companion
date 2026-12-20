<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Beast;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Declarative summon templates. Base statistics and damage expressions are entered at the
 * configured minimum spell level. Only explicit numeric increments are evaluated.
 */
final class SpiritScaling
{
    /** No executable formula strings or client-provided combat values. */
    public static function normalize(mixed $value, ?array $block): ?array
    {
        if ($value === null) return null;
        $keys = ['baseLevel','hitPointsPerLevel','armorClassPerLevel','multiattack','useCasterAttackBonus','useCasterSaveDc'];
        if (!is_array($value) || array_diff($keys,array_keys($value)) || array_diff(array_keys($value),$keys)
            || $block === null) self::invalid('Configuration de l’esprit incomplète.');
        $base = self::integer($value['baseLevel'],1,9);
        $hp = self::integer($value['hitPointsPerLevel'],0,10000);
        $ac = self::integer($value['armorClassPerLevel'],0,10);
        if (!is_int($block['hitPoints'] ?? null) || $block['hitPoints'] < 1
            || $block['hitPoints'] + (9-$base)*$hp > 100000
            || !is_int($block['armorClass'] ?? null) || $block['armorClass'] < 1
            || $block['armorClass'] + (9-$base)*$ac > 50) self::invalid('PV ou CA hors limites à un niveau d’incantation.');
        if (!in_array($value['multiattack'], ['none','half-level'], true)
            || ($value['multiattack'] === 'half-level' && $base < 2)
            || !is_bool($value['useCasterAttackBonus']) || !is_bool($value['useCasterSaveDc'])) self::invalid('Options de progression de l’esprit invalides.');
        return array_intersect_key($value,array_flip($keys));
    }

    /** The profile's baseline must match the configured spell; missing caster stats are never invented. */
    public static function usable(Beast $reference, array $option): bool
    {
        try {
            $scaling = self::normalize($reference->getSpiritScaling(), $reference->getStatBlock());
        } catch (UnprocessableEntityHttpException) {
            return false;
        }
        if ($scaling === null || $scaling['baseLevel'] !== ($option['baseLevel'] ?? null)
            || ($option['castingLevel'] ?? 0) < $scaling['baseLevel'] || ($option['castingLevel'] ?? 10) > 9) return false;
        $stats = $option['spellStatistics'] ?? [];
        return (!$scaling['useCasterAttackBonus'] || is_int($stats['spellAttackBonus'] ?? null))
            && (!$scaling['useCasterSaveDc'] || is_int($stats['spellSaveDc'] ?? null));
    }

    /** Derived combat values are included in both the picker and the persisted occurrence. */
    public static function combat(array $scaling, int $level, array $statistics): array
    {
        if ($level < $scaling['baseLevel'] || $level > 9) self::invalid('Niveau d’incantation incompatible avec cet esprit.');
        $attack = $scaling['useCasterAttackBonus'] ? ($statistics['spellAttackBonus'] ?? null) : null;
        $dc = $scaling['useCasterSaveDc'] ? ($statistics['spellSaveDc'] ?? null) : null;
        if (($scaling['useCasterAttackBonus'] && !is_int($attack)) || ($scaling['useCasterSaveDc'] && !is_int($dc))) {
            self::invalid('Statistiques d’incantation indisponibles pour cet esprit.');
        }
        return ['castingLevel'=>$level,'attackCount'=>$scaling['multiattack'] === 'half-level' ? intdiv($level,2) : null,
            'spellAttackBonus'=>$attack,'spellSaveDc'=>$dc];
    }

    public static function statBlock(array $block, array $scaling, int $level): array
    {
        if ($level < $scaling['baseLevel'] || $level > 9) self::invalid('Niveau d’incantation incompatible avec cet esprit.');
        $extra = $level-$scaling['baseLevel'];
        $block['hitPoints'] += $extra*$scaling['hitPointsPerLevel'];
        $block['armorClass'] += $extra*$scaling['armorClassPerLevel'];
        // Summoned spirit HP are determined by the spell, not physical hit dice.
        $block['hitDice'] = null;
        return $block;
    }

    /** Returns a new snapshot; the original creature, weapons and features are not mutated. */
    public static function snapshot(array $profile, array $scaling, int $level, array $statistics): array
    {
        $combat = self::combat($scaling,$level,$statistics);
        $profile['statBlock'] = self::statBlock($profile['statBlock'],$scaling,$level);
        $profile['challengeRating'] = null;
        $profile['spirit'] = $combat;
        foreach ($profile['naturalWeapons'] as &$weapon) {
            // A special action with no attack roll remains a special action.
            if ($combat['spellAttackBonus'] !== null && $weapon['attackBonus'] !== null) {
                $weapon['attackBonus'] = $combat['spellAttackBonus'];
            }
            foreach ($weapon['damageComponents'] as &$part) {
                $increment = $part['perLevel'] ?? 0;
                if ($increment !== 0) $part['dice'] = self::scaleDamage($part['dice'],$increment*($level-$scaling['baseLevel']));
                unset($part['perLevel']);
            }
            unset($part);
        }
        unset($weapon);
        return $profile;
    }

    /** Add to the flat modifier, irrespective of how many damage dice there are. */
    public static function scaleDamage(string $dice, int $extra): string
    {
        if (preg_match('/\A([1-9][0-9]{0,2}d[1-9][0-9]{0,3})([+-][0-9]{1,6})?\z/', $dice,$parts)) {
            $modifier = (int)($parts[2] ?? 0)+$extra;
            return $parts[1].($modifier > 0 ? '+'.$modifier : ($modifier < 0 ? (string)$modifier : ''));
        }
        if (preg_match('/\A[0-9]{1,6}\z/',$dice)) return (string)((int)$dice+$extra);
        self::invalid('Expression de dégâts de l’esprit invalide.');
    }

    private static function integer(mixed $value,int $min,int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) self::invalid('Progression numérique de l’esprit invalide.');
        return $value;
    }

    private static function invalid(string $message): never { throw new UnprocessableEntityHttpException($message); }
}
