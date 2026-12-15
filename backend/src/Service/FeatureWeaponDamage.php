<?php
declare(strict_types=1);
namespace App\Service;

use App\Enum\FeatureActivationType;

/** Passive weapon-category bonuses. Eligibility is resolved upstream with explicit context. */
final class FeatureWeaponDamage
{
    public static function resolve(array $features, string $weaponMode): array
    {
        $parts = []; $notes = []; $seen = [];
        if ($weaponMode !== 'melee') return ['suffix' => '', 'notes' => []];
        foreach ($features as $rule) {
            $feature = $rule->getFeatureDefinition();
            if ($feature->getActivationType() !== FeatureActivationType::Passive) continue;
            foreach ($feature->getAttackEffects() ?? [] as $effect) {
                if ($effect['type'] !== 'melee-weapon-extra-damage') continue;
                $identity = $feature->getSlug().':'.$effect['key'];
                if (isset($seen[$identity])) continue;
                $seen[$identity] = true;
                $type = match ($effect['damageType']) {
                    'acid' => 'acide', 'bludgeoning' => 'contondant', 'cold' => 'froid', 'fire' => 'feu',
                    'lightning' => 'foudre', 'necrotic' => 'nécrotique', 'piercing' => 'perforant',
                    'psychic' => 'psychique', 'slashing' => 'tranchant', 'thunder' => 'tonnerre',
                    default => $effect['damageType'],
                };
                [$count, $faces] = explode('d', $effect['dice']);
                $parts[] = $effect['dice'].' '.$type;
                $notes[] = $feature->getName().' : +'.$effect['dice'].' '.$type.' (critique : +'.(2 * (int) $count).'d'.$faces.' '.$type.'). Sans coût ; cumulable avec les autres dégâts. S’applique aussi lorsque cette arme de corps à corps est lancée.';
            }
        }
        return ['suffix' => $parts === [] ? '' : ' + '.implode(' + ', $parts), 'notes' => $notes];
    }
}
