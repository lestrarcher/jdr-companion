<?php

declare(strict_types=1);

namespace App\Enum;

enum TemporaryEffectModifierType: string
{
    case ReachBonus = 'reach-bonus';
    case MinimumSize = 'minimum-size';
    case WeaponDamageBonus = 'weapon-damage-bonus';
    case DamageResistance = 'damage-resistance';
    case DamageVulnerability = 'damage-vulnerability';
    case DamageImmunity = 'damage-immunity';
    case Restriction = 'restriction';
    case ArmorClassFormula = 'armor-class-formula';
    case ArmorClassBonus = 'armor-class-bonus';
    case WalkingSpeedBonus = 'walking-speed-bonus';
    case SkillAdvantage = 'skill-advantage';
    case SkillDisadvantage = 'skill-disadvantage';
    case SkillBonus = 'skill-bonus';
    case AbilityCheckAdvantage = 'ability-check-advantage';
    case AbilityCheckDisadvantage = 'ability-check-disadvantage';
    case AbilityCheckBonus = 'ability-check-bonus';
    case SavingThrowAdvantage = 'saving-throw-advantage';
    case SavingThrowDisadvantage = 'saving-throw-disadvantage';
    case SavingThrowBonus = 'saving-throw-bonus';
}
