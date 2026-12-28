<?php
declare(strict_types=1);
namespace App\Enum;

enum StartingTrinketMode: string
{
    case Roll = 'roll';
    case Choose = 'choose';
    case ChooseOrRoll = 'choose-or-roll';
    case ChoosePersonalOrRoll = 'choose-personal-or-roll';

    public function allowsRoll(): bool { return $this !== self::Choose; }
    public function allowsTableChoice(): bool { return $this === self::Choose || $this === self::ChooseOrRoll; }
    public function allowsPersonalChoice(): bool { return $this === self::ChoosePersonalOrRoll; }
}
