<?php

declare(strict_types=1);

namespace App\Enum;

/** Stable D&D 2014 catalogue identifiers, independent of display language. */
enum CreatureType: string
{
    case Aberration = 'aberration';
    case Beast = 'beast';
    case Celestial = 'celestial';
    case Construct = 'construct';
    case Dragon = 'dragon';
    case Elemental = 'elemental';
    case Fey = 'fey';
    case Fiend = 'fiend';
    case Giant = 'giant';
    case Humanoid = 'humanoid';
    case Monstrosity = 'monstrosity';
    case Ooze = 'ooze';
    case Plant = 'plant';
    case Undead = 'undead';
}
