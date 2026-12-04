<?php

declare(strict_types=1);

namespace App\Enum;

enum TemporaryEffectModifierType: string
{
    case ArmorClassFormula = 'armor-class-formula';
    case ArmorClassBonus = 'armor-class-bonus';
    case WalkingSpeedBonus = 'walking-speed-bonus';
    case SkillAdvantage = 'skill-advantage';
    case SavingThrowBonus = 'saving-throw-bonus';
}
