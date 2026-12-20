<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class InvocationCasterBonus
{
    public static function snapshot(array $profile,int $modifier): array
    {
        if ($modifier < -5 || $modifier > 10) throw new UnprocessableEntityHttpException('Modificateur d’incantation invalide.');
        $profile['casterAttackDamageBonus'] = $modifier;
        foreach ($profile['naturalWeapons'] as &$weapon) {
            if ($weapon['attackBonus'] === null) continue;
            $weapon['attackBonus'] += $modifier;
            if (isset($weapon['damageComponents'][0])) {
                $part = &$weapon['damageComponents'][0];
                // Apply the flat bonus once to the damage roll of the attack.
                $part['dice'] = preg_match('/\A[0-9]{1,6}\z/',$part['dice']) ? (string)max(0,(int)$part['dice']+$modifier) : SpiritScaling::scaleDamage($part['dice'],$modifier);
                unset($part);
            }
        }
        unset($weapon);
        return $profile;
    }
}
