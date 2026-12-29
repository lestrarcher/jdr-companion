<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Character, CharacterBackground, CharacterClass};

/** Read-only projection for the authorized first-level builder, not a grant. */
final readonly class StartingEquipmentPreview
{
    public function __construct(
        private StartingEquipmentResolver $resolver,
        private StartingEquipmentMasteryResolver $masteries,
        private CharacterFeatureResolver $features,
        private FeatureChoiceReader $featureChoices,
    ) {}

    /**
     * Resolve proposed feature options with the existing fixed-point evaluator,
     * rather than trusting feature IDs submitted by the browser.
     */
    public function describe(Character $character, CharacterClass $class, array $selections = []): array
    {
        if ($character->getId() !== null || $character->getTotalLevel() !== 1 || $character->getLevelInClass($class) !== 1) {
            throw new \DomainException('Aperçu réservé à la création au niveau 1.');
        }
        $selections = CharacterFeatureChoices::selections($selections);
        $proposed = [];
        $slots = [];
        foreach ($selections as $selection) {
            $slot = $selection['grantKey'].':'.$selection['slot'];
            if (isset($slots[$slot]) || isset($selection['replacesKey'])) {
                throw new \DomainException('Choix de capacité initial invalide.');
            }
            $slots[$slot] = true;
            $proposed[] = ['grant_key' => $selection['grantKey'], 'option_key' => $selection['optionKey'], 'slot' => $selection['slot']];
        }
        $base = $this->features->applicableRules($character, [], false);
        $evaluated = $this->featureChoices->evaluate($character, $base, $proposed);
        if (count($evaluated['valid']) !== count($proposed)) {
            throw new \DomainException('Un choix de capacité est indisponible.');
        }
        // The builder's final feature-choice application still validates slot
        // counts and uniqueness. Preview never creates any feature assignment.
        $featureIds = array_values(array_unique(array_map(static fn ($option) => (int) $option['feature_id'], $evaluated['valid'])));
        $masteries = $this->masteries->resolve($character, $featureIds);
        return [
            'classConfigurations' => $this->configurations($character, $class, $masteries),
            'backgroundConfigurations' => $character->getBackground() === null ? [] : $this->configurations($character, $character->getBackground(), $masteries),
        ];
    }

    private function configurations(Character $character, CharacterClass|CharacterBackground $source, StartingEquipmentMasteries $masteries): array
    {
        $campaign = $character->getCampaign();
        $result = [];
        foreach ($this->resolver->availableConfigurations($campaign, $source) as $configuration) {
            try {
                $view = $this->resolver->describe($campaign, $source, $configuration['id'], $masteries, true);
                $result[] = $configuration + ['view' => $view, 'error' => null];
            } catch (\DomainException $exception) {
                // A stale or incomplete definition must not block other scopes
                // or the manual creation path.
                $result[] = $configuration + ['view' => null, 'error' => $exception->getMessage()];
            }
        }
        return $result;
    }
}
