<?php

declare(strict_types=1);

namespace App\Enum;

/** A creature at zero HP has not necessarily ceased to exist. */
enum ControlledCreaturePresence: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Ended = 'ended';
}
