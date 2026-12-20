<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Character, ControlledCreature};
use App\Enum\ControlledCreaturePresence;
use App\Repository\ControlledCreatureGroupRepository;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** Renewal can only prolong already-controlled, present creatures of the same original spell. */
final readonly class SpellInvocationRenewal
{
    public function __construct(private ControlledCreatureGroupRepository $groups) {}

    /** @return array<int,ControlledCreature> */
    public function candidates(Character $character,int $spellId): array
    {
        $result = [];
        foreach ($this->groups->renewableFor($character,$spellId) as $group) foreach ($group->getCreatures() as $creature) {
            if ($creature->getPresence() !== ControlledCreaturePresence::Present || $creature->getCurrentHitPoints() < 1
                || !ControlledCreatureSerializer::playerCanSee($creature)) continue;
            $result[$creature->getId()] = $creature;
        }
        return $result;
    }

    /** Filter by immutable creation snapshot, rather than a subsequently edited bestiary sheet. */
    public static function allows(array $option,ControlledCreature $creature): bool
    {
        $profile = $creature->getCreatureGroup()->profileFor($creature->getReference()->getId());
        return in_array($profile['slug'] ?? null,$option['referenceSlugs'],true)
            && in_array($profile['creatureType'] ?? null,$option['creatureTypes'],true)
            && !array_diff($option['requiredSubtypes'],$profile['creatureSubtypes'] ?? []);
    }

    /** @return list<ControlledCreature> */
    public static function validate(array $option,array $selection,array $candidates): array
    {
        $ids = $selection['creatureIds'] ?? [];
        if (($option['action'] ?? 'create') !== 'renew' || $ids === [] || count($ids) > $option['quantity']) {
            throw new UnprocessableEntityHttpException('Nombre de morts-vivants à renouveler invalide.');
        }
        $result = [];
        foreach ($ids as $id) {
            $creature = $candidates[$id] ?? null;
            if (!$creature || !self::allows($option,$creature)) throw new UnprocessableEntityHttpException('Un mort-vivant n’est plus admissible au renouvellement.');
            $result[] = $creature;
        }
        return $result;
    }
}
