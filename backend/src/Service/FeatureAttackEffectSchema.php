<?php

declare(strict_types=1);

namespace App\Service;

/** Permanent, declarative attacks. Conditional activation remains descriptive, not a combat state. */
final class FeatureAttackEffectSchema
{
    public const DAMAGE_TYPES = ['acid', 'bludgeoning', 'cold', 'fire', 'force', 'lightning', 'necrotic', 'piercing', 'poison', 'psychic', 'radiant', 'slashing', 'thunder'];

    public static function validate(mixed $effects): array
    {
        if (!is_array($effects) || !array_is_list($effects) || count($effects) > 20) {
            throw new \InvalidArgumentException('Les effets d’attaque doivent être une liste de 20 éléments maximum.');
        }
        $keys = [];
        foreach ($effects as $index => $effect) {
            if ($effect instanceof \stdClass) {
                $effect = get_object_vars($effect);
            }

            $effects[$index] = $effect;

            if (!is_array($effect) || array_diff(array_keys($effect), ['key', 'type', 'name', 'dice', 'damageType', 'ability', 'proficient', 'attackBonus', 'damageBonus', 'conditions', 'notes', 'unarmed', 'profileKey', 'rank', 'additionalDamage'])
                || !is_string($effect['key'] ?? null) || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $effect['key'])
                || isset($keys[$effect['key']])
                || !in_array($effect['type'] ?? null, ['natural-attack', 'unarmed-damage', 'improvised-proficiency', 'melee-weapon-extra-damage'], true)) {
                throw new \InvalidArgumentException('Effet d’attaque invalide ou clé dupliquée.');
            }
            $keys[$effect['key']] = true;
            if ($effect['type'] === 'melee-weapon-extra-damage') {
                if (array_diff(array_keys($effect), ['key', 'type', 'dice', 'damageType'])
                    || !is_string($effect['dice'] ?? null) || !preg_match('/^[1-9][0-9]?d(?:4|6|8|10|12|20)$/D', $effect['dice'])
                    || !in_array($effect['damageType'] ?? null, self::DAMAGE_TYPES, true)) {
                    throw new \InvalidArgumentException('Dégâts supplémentaires d’arme de corps à corps invalides.');
                }
                continue;
            }
            if (!is_array($effect['conditions'] ?? []) || !array_is_list($effect['conditions'] ?? [])
                || array_filter($effect['conditions'] ?? [], static fn ($condition) => !is_string($condition))
                || array_diff($effect['conditions'] ?? [], ['no-armor', 'no-shield', 'free-hand'])
                || !is_array($effect['notes'] ?? []) || !array_is_list($effect['notes'] ?? [])
                || array_filter($effect['notes'] ?? [], static fn ($note) => !is_string($note) || strlen($note) > 2000)) {
                throw new \InvalidArgumentException('Conditions ou notes d’attaque invalides.');
            }
            if ($effect['type'] === 'improvised-proficiency') {
                if (array_diff(array_keys($effect), ['key', 'type', 'conditions', 'notes'])) throw new \InvalidArgumentException('Champs incompatibles avec une maîtrise.');
                continue;
            }
            if (!is_string($effect['dice'] ?? null) || !preg_match('/^(?:[1-9][0-9]?d(?:4|6|8|10|12|20)|[1-9][0-9]?)$/D', $effect['dice'])
                || !in_array($effect['damageType'] ?? null, self::DAMAGE_TYPES, true)
                || !in_array($effect['ability'] ?? 'strength', ['strength', 'dexterity', 'best-strength-dexterity'], true)
                || (isset($effect['unarmed']) && !is_bool($effect['unarmed']))
                || (isset($effect['proficient']) && !is_bool($effect['proficient']))) {
                throw new \InvalidArgumentException('Profil d’attaque invalide.');
            }
            if (array_intersect(array_keys($effect), ['profileKey', 'rank', 'additionalDamage'])) {
                if ($effect['type'] !== 'natural-attack'
                    || (array_key_exists('profileKey', $effect) && (!is_string($effect['profileKey']) || strlen($effect['profileKey']) > 100 || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $effect['profileKey'])))
                    || (array_key_exists('rank', $effect) && (!isset($effect['profileKey']) || !is_int($effect['rank']) || $effect['rank'] < 1 || $effect['rank'] > 100))
                    || !is_array($effect['additionalDamage'] ?? []) || !array_is_list($effect['additionalDamage'] ?? []) || count($effect['additionalDamage'] ?? []) > 10) {
                    throw new \InvalidArgumentException('Profil évolutif ou dégâts supplémentaires invalides.');
                }
                foreach ($effect['additionalDamage'] ?? [] as $extraIndex => $extra) {
                    if ($extra instanceof \stdClass) {
                        $extra = get_object_vars($extra);
                    }

                    $effect['additionalDamage'][$extraIndex] = $extra;
                    $effects[$index] = $effect;
                    if (!is_array($extra) || array_diff(array_keys($extra), ['dice', 'damageType'])
                        || !is_string($extra['dice'] ?? null) || !preg_match('/^(?:[1-9][0-9]?d(?:4|6|8|10|12|20)|[1-9][0-9]?)$/D', $extra['dice'])
                        || !in_array($extra['damageType'] ?? null, self::DAMAGE_TYPES, true)) {
                        throw new \InvalidArgumentException('Dégâts supplémentaires invalides.');
                    }
                }
            }
            foreach (['attackBonus', 'damageBonus'] as $bonus) {
                if (isset($effect[$bonus]) && (!is_int($effect[$bonus]) || abs($effect[$bonus]) > 20)) throw new \InvalidArgumentException('Bonus d’attaque invalide.');
            }
            if ($effect['type'] === 'natural-attack' && (!is_string($effect['name'] ?? null) || trim($effect['name']) === '' || mb_strlen($effect['name']) > 150)) {
                throw new \InvalidArgumentException('Nom d’attaque naturelle requis.');
            }
        }
        return $effects;
    }
}
