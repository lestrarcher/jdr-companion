<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{CharacterBuild, CharacterResourceReserve};

/** Natural maximum and eligibility of one member; no active-build mutation or session lookup. */
interface CharacterReserveMaximumCalculator
{
    public function naturalMaximum(CharacterResourceReserve $reserve, CharacterBuild $build, array $progressionValues): ?int;
}
