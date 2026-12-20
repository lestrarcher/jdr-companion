<?php

declare(strict_types=1);

namespace App\Enum;

enum ControlledCreatureKind: string
{
    case Companion = 'companion';
    case Familiar = 'familiar';
    case Mount = 'mount';
    case Summon = 'summon';
    case Controlled = 'controlled';
}
