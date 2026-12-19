<?php

declare(strict_types=1);

namespace App\Enum;

enum ControlledCreatureControl: string
{
    case Player = 'player';
    case Gm = 'gm';
    case Independent = 'independent';
}
