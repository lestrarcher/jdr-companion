<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\Character;
use Doctrine\DBAL\{ArrayParameterType, Connection};

/** Read-only presentation projection. Never changes definitions, mechanics, resources or selections. */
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
        // A post-rest selection remains active until the next successful confirmation.
        // Match only the currently applicable feature and a still-defined option.
        $postRest = $ids === [] || $character->getId() === null ? [] : $this->db->fetchAllAssociative(
            "SELECT d.feature_id, c.icon_id, o.value AS selected_option
             FROM character_post_rest_choice_state s
             JOIN post_rest_choice_definition d ON d.feature_id IN (?)
             JOIN LATERAL json_array_elements(d.options) o(value) ON o.value->>'key' = (s.selections->>d.choice_key)
             LEFT JOIN post_rest_choice_icon c ON c.choice_key=d.choice_key AND c.option_key=o.value->>'key'
             WHERE s.character_id=?
             ORDER BY d.choice_key",
            [$ids, $character->getId()], [ArrayParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER]);
        $appendices = [];
        foreach ($postRest as $mapping) {
            $id = $mapping['feature_id'];
            if ($mapping['icon_id'] !== null) $conditional[$id][(int)$mapping['icon_id']] = true;
            $option = json_decode($mapping['selected_option'], true, 512, JSON_THROW_ON_ERROR);
            // Presentation is independent of the icon. The selected season may exist at level 1,
            // while its mechanical description is only unlocked at a later total character level.
            if (!is_string($option['description'] ?? null) || !is_int($option['minimumCharacterLevel'] ?? null)) continue;
            $appendices[$id] ??= [];
            if (trim($option['description']) !== '' && $character->getTotalLevel() >= $option['minimumCharacterLevel']) {
                $appendices[$id][] = $option['label']." — ".$option['description'];
            }
        }
        $icons = $this->icons->many([...array_column($mappings, 'icon_id'), ...array_column($postRest, 'icon_id'), ...array_map(static fn ($r) => $r->getFeatureDefinition()->getIcon()?->getId(), $rules)]);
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
                ...(array_key_exists($feature->getId(), $appendices) ? [
                    'descriptionAppendix' => implode("\n\n", $appendices[$feature->getId()]),
                ] : []),
            ];
        }
        return $result;
    }
}
