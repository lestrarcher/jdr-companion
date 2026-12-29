<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Character, MagicItem};
use App\Enum\{ProficiencyType, ReferenceOrigin};
use Doctrine\ORM\EntityManagerInterface;

/** Translates effective, permanent proficiency definitions into catalogue IDs. */
final readonly class StartingEquipmentMasteryResolver
{
    /** Exact catalogue keys and proficiency slugs from the 2014 reference. */
    private const TOOL_SLUGS = [
        'alchemist' => 'alchemists-supplies',
        'brewer' => 'brewers-supplies',
        'calligrapher' => 'calligraphers-supplies',
        'carpenter' => 'carpenters-tools',
        'cartographer' => 'cartographers-tools',
        'cobbler' => 'cobblers-tools',
        'cook' => 'cooks-utensils',
        'glassblower' => 'glassblowers-tools',
        'jeweler' => 'jewelers-tools',
        'leatherworker' => 'leatherworkers-tools',
        'mason' => 'masons-tools',
        'painter' => 'painters-supplies',
        'potter' => 'potters-tools',
        'smith' => 'smiths-tools',
        'tinker' => 'tinkers-tools',
        'weaver' => 'weavers-tools',
        'woodcarver' => 'woodcarvers-tools',
        'disguise' => 'disguise-kit',
        'herbalism' => 'herbalism-kit',
        'thieves' => 'thieves-tools',
        'bagpipes' => 'bagpipes',
        'drum' => 'drum',
        'dulcimer' => 'dulcimer',
        'flute' => 'flute',
        'horn' => 'horn',
        'lute' => 'lute',
        'lyre' => 'lyre',
        'pan-flute' => 'pan-flute',
        'shawm' => 'shawm',
        'viol' => 'viol',
        'dice' => 'dice-set',
        'cards' => 'playing-card-set',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private CharacterProficiencyResolver $proficiencies,
    ) {}

    public function resolve(Character $character, ?array $previewFeatureIds = null): StartingEquipmentMasteries
    {
        $known = [];
        foreach ($this->proficiencies->resolve($character, includeRenewable: false, previewFeatureIds: $previewFeatureIds) as $entry) {
            $definition = $entry['definition'];
            $known[$definition->getType()->value][$definition->getSlug()] = true;
        }

        $ids = [];
        // Conditional official equipment selections refer to official catalogue
        // definitions. Never infer proficiency by the displayed name of a custom item.
        foreach ($this->em->getRepository(MagicItem::class)->findBy(['origin' => ReferenceOrigin::Official, 'edition' => '2014', 'archivedAt' => null]) as $item) {
            if ($item->getOwner() !== null || $item->getCampaign() !== null) continue;
            $mastered = false;
            if ($item->getCategory() === 'weapon') {
                $profile = $item->getWeaponProfile() ?? [];
                $mastered = isset($known[ProficiencyType::Weapon->value][$profile['proficiency'] ?? ''])
                    || isset($known[ProficiencyType::WeaponGroup->value][$profile['group'] ?? '']);
            } elseif (in_array($item->getCategory(), ['armor', 'shield'], true)) {
                $slug = $item->getCategory() === 'shield' ? 'shields' : match ($item->getArmorType()) {
                    'light' => 'light-armor', 'medium' => 'medium-armor', 'heavy' => 'heavy-armor',
                    default => '',
                };
                $mastered = isset($known[ProficiencyType::Armor->value][$slug]);
            } elseif (str_starts_with($item->getImportKey() ?? '', 'phb2014-tool-')) {
                $slug = self::TOOL_SLUGS[substr($item->getImportKey(), strlen('phb2014-tool-'))] ?? '';
                $mastered = isset($known[ProficiencyType::Tool->value][$slug]);
            }
            if ($mastered && $item->getId() !== null) $ids[] = $item->getId();
        }

        return new StartingEquipmentMasteries($ids);
    }
}
