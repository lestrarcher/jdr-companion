<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{CharacterBuild, CharacterResourceReserve};

final readonly class CharacterReserveNaturalMaximum implements CharacterReserveMaximumCalculator
{
    public function __construct(private CharacterResourceResolver $resources, private CharacterSpellSlotCalculator $slots) {}

    public function naturalMaximum(CharacterResourceReserve $reserve, CharacterBuild $build, array $progressionValues): ?int
    {
        $character = $reserve->getCharacter();
        TrainingAcquisitionScope::build($character, $build);
        if (!$reserve->hasMember($build)) throw new \InvalidArgumentException('Build non membre de la réserve.');
        if (($level = $reserve->getSpellLevel()) !== null) return $this->slots->calculate($character, $build)[$level] ?? 0;
        if (($definition = $reserve->getDefinition()) !== null) {
            foreach ($this->resources->resolve($character, $progressionValues, build: $build, naturalOnly: true) as $resource) {
                if ($resource->getDefinition() === $definition) return $resource->getMaximum();
            }
            return 0;
        }
        foreach ($character->getDefinition()['resources'] ?? [] as $legacy) {
            if (($legacy['id'] ?? null) === $reserve->getResourceKey() && is_int($legacy['maximumValue'] ?? null)) return $legacy['maximumValue'];
        }
        // Unknown historical/manual counters have no invented maximum.
        return null;
    }
}
