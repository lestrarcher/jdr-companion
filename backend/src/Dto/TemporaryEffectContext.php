<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\Character;
use App\Enum\Ability;

/** Explicit read context. No repository, implicit session or permanent-stat mutation. */
final readonly class TemporaryEffectContext
{
    public function __construct(
        public Character $target,
        public array $abilityModifiers = [],
        public ?string $armorType = null,
        public bool $shield = false,
        public array $featureSlugs = [],
    ) {
        if (!in_array($armorType, [null, 'light', 'medium', 'heavy', 'unknown'], true)) {
            throw new \InvalidArgumentException('Type d’armure invalide.');
        }
        foreach ($abilityModifiers as $ability => $modifier) {
            if (!is_string($ability) || Ability::tryFrom($ability) === null || !is_int($modifier)) {
                throw new \InvalidArgumentException('Contexte de caractéristiques invalide.');
            }
        }
    }

    /** The caller supplies already calculated ability modifiers (including explicit progression context). */
    public static function fromEquipment(Character $character, array $abilityModifiers = [], array $featureSlugs = []): self
    {
        $armor = null;
        $shield = false;
        foreach ($character->getMagicItems() as $owned) {
            if (!$owned->isEquipped()) continue;
            $item = $owned->getMagicItem();
            if ($item?->getCategory() === 'shield') $shield = true;
            if ($item?->getCategory() === 'armor') {
                $type = $item->getArmorType() ?? 'unknown';
                $armor = $armor === null ? $type : 'unknown';
            }
        }
        return new self($character, $abilityModifiers, $armor, $shield, $featureSlugs);
    }

    public function classLevel(string $slug): int
    {
        return count(array_filter($this->target->getClassLevels()->toArray(), static fn ($level) => $level->getCharacterClass()->getSlug() === $slug));
    }

    public static function sameCharacter(Character $a, Character $b): bool
    {
        return $a === $b || ($a->getId() !== null && $a->getId() === $b->getId());
    }
}
