<?php

declare(strict_types=1);
namespace App\Service;

final class SpellEffectTargeting
{
    public static function validate(array $spell, int $maximum, int $extra): void
    {
        if ($spell['target_type'] === 'self') {
            if ($maximum !== 1 || $extra !== 0) throw new \InvalidArgumentException('Un sort personnel cible uniquement son lanceur.');
            return;
        }
        if ($spell['target_type'] !== 'creature') throw new \InvalidArgumentException('Seuls les sorts personnels ou ciblant des créatures sont pris en charge.');
        if ($maximum < 1 || $extra < 0 || $maximum + (9 - (int)$spell['level']) * $extra > 12) throw new \InvalidArgumentException('Nombre de cibles invalide : 12 au maximum au niveau 9.');
        if ((int)$spell['has_multiple_targets'] === 1) return;
        if ($maximum !== 1) throw new \InvalidArgumentException('Ce sort ne cible qu’une créature au niveau de base. Configurez les cibles multiples dans Incantation.');
        if ($extra > 0 && ($spell['multiple_targets_progression'] !== 'slot' || $spell['multiple_targets_threshold'] === null || (int)$spell['multiple_targets_threshold'] > (int)$spell['level'] + 1)) {
            throw new \InvalidArgumentException('Configurez dans Incantation les cibles multiples par emplacement dès le niveau suivant pour ajouter des cibles en surincantation.');
        }
    }
}
