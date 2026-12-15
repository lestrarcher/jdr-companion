<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\Character;
use Doctrine\DBAL\{ArrayParameterType, Connection};

/** Read-only visual projection. Never changes definitions, resources or selections. */
final readonly class CharacterFeatureIcons
{
    public function __construct(
        private Connection $db,
        private ReferenceIconLibrary $icons,
        private CharacterFeatureResolver $features,
        private FeatureChoiceReader $choices,
    ) {}

    public function resolve(Character $character, array $rules, array $progressionValues = []): array
    {
        $ids = array_values(array_filter(array_map(static fn ($r) => $r->getFeatureDefinition()->getId(), $rules)));
        $mappings = $ids === [] ? [] : $this->db->fetchAllAssociative(
            'SELECT feature_id, option_key, icon_id FROM feature_choice_icon WHERE feature_id IN (?) ORDER BY option_key',
            [$ids], [ArrayParameterType::INTEGER]);
        $selected = [];
        if ($mappings !== []) {
            $selected = array_fill_keys($this->choices->selectedOptionKeys($character, $this->features->applicableRules($character, $progressionValues, false)), true);
        }
        $conditional = [];
        foreach ($mappings as $mapping) {
            if (isset($selected[$mapping['option_key']])) $conditional[$mapping['feature_id']][(int)$mapping['icon_id']] = true;
        }
        $icons = $this->icons->many([...array_column($mappings, 'icon_id'), ...array_map(static fn ($r) => $r->getFeatureDefinition()->getIcon()?->getId(), $rules)]);
        $result = [];
        foreach ($rules as $rule) {
            $feature = $rule->getFeatureDefinition();
            $candidates = $conditional[$feature->getId()] ?? [];
            // Conflicting active mappings have no implicit priority: fall back to the static icon.
            $conditionalId = count($candidates) === 1 ? array_key_first($candidates) : null;
            $icon = $icons[$conditionalId] ?? $icons[$feature->getIcon()?->getId()] ?? null;
            $result[$feature->getSlug()] = [
                'iconId' => $icon['id'] ?? null,
                'iconUrl' => $icon['url'] ?? ReferenceIconLibrary::GENERIC_URL,
                'iconSource' => $icon === null ? 'generic' : ($conditionalId === $icon['id'] ? 'choice' : 'feature'),
            ];
        }
        return $result;
    }
}
