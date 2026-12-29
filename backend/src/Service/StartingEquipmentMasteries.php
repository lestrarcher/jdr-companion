<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MagicItem;

/**
 * Trusted server-side snapshot of effective equipment masteries.
 * The creation flow must expand weapon/armor group masteries and map tool
 * proficiencies to catalogue IDs before constructing this value.
 * Never deserialize it from the player's request.
 */
final readonly class StartingEquipmentMasteries
{
    /** @param list<int> $itemIds */
    public function __construct(private array $itemIds = [])
    {
        if (!array_is_list($itemIds)) {
            throw new \InvalidArgumentException('Liste de maîtrises invalide.');
        }
        foreach ($itemIds as $id) {
            if (!is_int($id) || $id < 1) {
                throw new \InvalidArgumentException('Identifiant de maîtrise invalide.');
            }
        }
    }

    public function allows(MagicItem $item): bool
    {
        return in_array($item->getId(), $this->itemIds, true);
    }
}
