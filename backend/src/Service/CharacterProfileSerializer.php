<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\CharacterFeatureReadContext;

use App\Entity\Character;
use App\Entity\CharacterClassLevel;
use App\Entity\CharacterFeatureRule;
use App\Entity\CharacterFeat;
use App\Enum\CharacterActionHandlerType;
use App\Enum\Ability;

final readonly class CharacterProfileSerializer
{
    public function __construct(
        private CharacterAbilityCalculator $abilityCalculator,
        private CharacterFeatureResolver $featureResolver,
        private CharacterResourceResolver $resourceResolver,
        private CharacterHitPointCalculator $hitPointCalculator,
        private CharacterSpellSlotCalculator $spellSlotCalculator,
        private CharacterActionResolver $actionResolver,
        private CharacterTrainingPresenter $trainingPresenter,
        private CharacterArmorClassCalculator $armorClassCalculator,
        private ItemInfusionArmorEffects $infusionArmorEffects,
        private CharacterWeaponCalculator $weaponCalculator,
        private CharacterRaceMetadataResolver $raceMetadataResolver,
        private CharacterMovementCalculator $movementCalculator,
        private ?ReferenceIconLibrary $icons = null,
        private ?CharacterFeatureIcons $conditionalIcons = null,
    ) {
    }

    /**
     * @param array<string, int> $progressionValues Valeurs courantes par slug.
     *
     * @return array<string, mixed>
     */
    public function serialize(
        Character $character,
        array $progressionValues = [],
        array $temporaryArmorEffects = [],
        array $temporaryContributions = [],
    ): array {
        return CharacterFeatureReadContext::read($character, $progressionValues, $this->featureResolver,
            fn (CharacterFeatureReadContext $context): array => $this->serializeInContext($character, $progressionValues, $context, $temporaryArmorEffects, $temporaryContributions));
    }

    /** Dedicated MJ projection: no spell directory, attacks, training or action catalogue. */
    public function serializeForDashboard(Character $character, array $progressionValues = []): array
    {
        return CharacterFeatureReadContext::read($character, $progressionValues, $this->featureResolver,
            fn (CharacterFeatureReadContext $context): array => [
                'id' => $character->getId(),
                'name' => $character->getName(),
                'hitPoints' => $this->hitPointCalculator->calculate($character, $progressionValues, $context)->toArray(),
                'resources' => $this->serializeResources($character, $progressionValues, $context),
                'progressions' => $this->serializeProgressions($character),
            ]);
    }

    private function serializeProgressions(Character $character): array
    {
        return array_map(
            static function ($characterProgression): array {
                $definition =
                    $characterProgression->getProgressionDefinition();

                return [
                    'id' => $characterProgression->getId(),
            'playerNotes' => $characterProgression->getPlayerNotes(),
                    'definitionId' => $definition->getId(),
                    'slug' => $definition->getSlug(),
                    'name' => $definition->getName(),
                    'description' =>$definition->getDescription(),
                    'minimumValue' =>$definition->getMinimumValue(),
                    'maximumValue' =>$definition->getMaximumValue(),
                    'accentColor' =>$definition->getAccentColor(),
                    'gainLabel' =>$definition->getGainLabel(),
                    'spendLabel' =>$definition->getSpendLabel(),
                    'bulkAdjustmentEnabled' => $definition->isBulkAdjustmentEnabled(),
                    'irreversible' => $definition->isIrreversible(),
                    'maximumReached' => $characterProgression->getMaximumReached(),
                    'adjustmentRules' => array_values(array_map(
                        static fn ($rule): array => [
                            'id' => $rule->getId(),
                            'direction' => $rule->getDirection()->value,
                            'triggerType' => $rule->getTriggerType(),
                            'description' => $rule->getDescription(),
                            'adjustmentLabel' => $rule->getAdjustmentLabel(),
                            'displayOrder' => $rule->getDisplayOrder(),
                        ],
                        $definition->getAdjustmentRules()->filter(static fn ($rule): bool => $rule->isVisibleToPlayer())->toArray(),
                    )),
                    'stages' => array_map(
                        static fn ($stage): array => [
                            'id' => $stage->getId(),
                            'label' => $stage->getLabel(),
                            'description' => $stage->getDescription(),
                            'minimumValue' => $stage->getMinimumValue(),
                            'maximumValue' => $stage->getMaximumValue(),
                            'iconUrl' => $stage->getIconUrl(),
                            'displayOrder' => $stage->getDisplayOrder(),
                        ],
                        $definition->getStages()->toArray(),
                    ),
                ];
            },
            $character->getProgressions()->toArray(),
        );
    }

    private function serializeInContext(Character $character, array $progressionValues, CharacterFeatureReadContext $featureContext, array $temporaryArmorEffects = [], array $temporaryContributions = []): array
    {
        $features = $featureContext->rulesFor($character, $progressionValues);
        $featureIcons = $this->conditionalIcons === null ? ($this->icons?->many(array_map(static fn ($rule) => $rule->getFeatureDefinition()->getIcon()?->getId(), $features)) ?? []) : [];
        $effectiveIcons = $this->conditionalIcons?->resolve($character, $features, $progressionValues) ?? [];
        $resources = $this->serializeResources($character, $progressionValues, $featureContext, $effectiveIcons);
        $rollAbilities = [];
        $rollDefinitions = [];
        foreach ($features as $rule) {
            $rollDefinitions = [...$rollDefinitions, ...$rule->getFeatureDefinition()->getRollModifiers()];
        }
        foreach ($character->getMagicItems() as $owned) {
            if ($owned->isEffectActive()) {
                $rollDefinitions = [...$rollDefinitions, ...$owned->getMagicItem()->getRollModifiers()];
            }
        }
        foreach ($rollDefinitions as $modifier) {
            if (isset($modifier['ability']) && !isset($rollAbilities[$modifier['ability']])) {
                $rollAbilities[$modifier['ability']] = $this->abilityCalculator->calculate($character, Ability::from($modifier['ability']), progressionValues: $progressionValues, featureContext: $featureContext)->modifier();
            }
        }
        $armorEffects = [...$this->infusionArmorEffects->resolve($character), ...$temporaryArmorEffects];
        foreach ($features as $rule) {
            $feature = $rule->getFeatureDefinition();
            if ($feature->getActivationType() !== \App\Enum\FeatureActivationType::Passive || $feature->getArmorClassEffects() === null) continue;
            $armorEffects[] = ['identity' => 'feature:'.$feature->getSlug(), 'source' => $feature->getName(), 'effects' => $feature->getArmorClassEffects()];
        }

        $characterFeats = $character->getFeats()->toArray();
        $featIcons = $this->icons?->many(array_map(static fn (CharacterFeat $owned) => $owned->getFeat()->getIcon()?->getId(), $characterFeats));
        $training = $this->trainingPresenter->resolved($character, includeManualGrantDetails: false, progressionValues: $progressionValues, featureContext: $featureContext);
        return [
            'id' => $character->getId(),
            'campaignId' => $character->getCampaign()->getId(),
            'slug' => $character->getSlug(),
            'name' => $character->getName(),
            'playerName' => $character->getPlayerName(),
            'type' => $character->getType(),
            'race' => $character->getRace() !== null
                ? [
                    'id' => $character->getRace()->getId(),
                    'slug' => $character->getRace()->getSlug(),
                    'name' => $character->getRace()->getName(),
                ]
                : null,
            'totalLevel' => $character->getTotalLevel(),
            'proficiencyBonus' => $character->getProficiencyBonus(),
            'movement' => $this->movementCalculator->calculate($character, array_map(
                static fn (CharacterFeatureRule $rule): string => $rule->getFeatureDefinition()->getSlug(),
                $features,
            ), $temporaryContributions),
            'armorClass' => $this->armorClassCalculator->calculate($character, $armorEffects),
            'conditionalModifiers' => CharacterRollModifierCollector::collect(CharacterRollModifierCollector::fromFeatures($features, $rollAbilities, $character->getProficiencyBonus()), CharacterRollModifierCollector::fromEquipment($character, $rollAbilities), $temporaryContributions),
            'training' => $training,
            'weapons' => $this->weaponCalculator->calculate($character, $training, $this->infusionArmorEffects->itemProperties($character, true), $features, $temporaryContributions),
            'damageAffinities' => CharacterDamageAffinityCollector::collect($character->getRace(), $features, $temporaryContributions, $character->getMagicItems()),
            'damageResistances' => array_values(array_filter($temporaryContributions, static fn ($row) => $row['type'] === 'damage-resistance')),
            'temporaryRestrictions' => array_values(array_filter($temporaryContributions, static fn ($row) => $row['type'] === 'restriction')),
            'hitPoints' => $this->hitPointCalculator->calculate($character, $progressionValues, $featureContext)->toArray(),
            'classLevels' => array_map(
                $this->serializeClassLevel(...),
                $character->getClassLevels()->toArray(),
            ),
            'classSummary' => $this->serializeClassSummary($character),
            'abilityAdjustments' => array_values(array_map(
                static fn ($adjustment): array => $adjustment->toArray(),
                $character->getAbilityAdjustments()->toArray(),
            )),
            'abilities' => array_map(
                fn (Ability $ability): array =>
                    $this->abilityCalculator->calculate($character, $ability, progressionValues: $progressionValues, featureContext: $featureContext)->toArray() + [
                        'permanentAdjustments' => array_values(array_map(
                            static fn ($adjustment): array => $adjustment->toArray(),
                            $character->getAbilityAdjustments()->filter(static fn ($adjustment): bool => $adjustment->getAbility() === $ability)->toArray(),
                        )),
                    ],
                Ability::cases(),
            ),
            'feats' => array_map(
                fn (CharacterFeat $feat) => $this->serializeFeat($feat, $featIcons),
                $characterFeats,
            ),
            'progressions' => $this->serializeProgressions($character),
            'features' => array_values(array_map(
                fn ($rule) => $this->serializeFeature($rule, $featureIcons, $effectiveIcons),
                $features,
            )),
            'actions' => array_values(array_map(
                fn ($action): array => [
                    'slug' => $action->getSlug(),
                    'name' => $action->getName(),
                    'description' => $action->getDescription(),
                    'handlerType' => $action->getHandlerType()->value,
                    'requiresPreparation' => $action->requiresPreparation(),
                    'budget' => $action->getHandlerType() === CharacterActionHandlerType::ArcaneRecovery ? (int) ceil($this->wizardLevel($character) / 2) : null,
                ],
                $this->actionResolver->resolve($character),
            )),
            'resources' => $resources,
            'definition' => MagicalTinkeringResourceConfiguration::apply(PortentResourceConfiguration::apply(
                $character->getDefinition(),
                array_column($resources, 'maximum', 'slug'),
            ), array_column($resources, 'maximum', 'slug')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeClassLevel(CharacterClassLevel $level): array
    {
        $method = $level->getHitPointGainMethod();

        return [
            'position' => $level->getPosition(),
            'classId' => $level->getCharacterClass()->getId(),
            'classSlug' => $level->getCharacterClass()->getSlug(),
            'className' => $level->getCharacterClass()->getName(),
            'hitDie' => $level->getCharacterClass()->getHitDie(),
            'subclassId' => $level->getSubclass()?->getId(),
            'subclassSlug' => $level->getSubclass()?->getSlug(),
            'subclassName' => $level->getSubclass()?->getName(),
            'hitPointGain' => $level->getHitPointGain(),
            'hitPointGainMethod' => $method?->value,
            'hitPointGainMethodLabel' => $method?->label(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeClassSummary(Character $character): array
    {
        $classes = [];

        foreach ($character->getClassLevels() as $level) {
            $characterClass = $level->getCharacterClass();
            $classId = $characterClass->getId();

            if ($classId === null) {
                continue;
            }

            if (!isset($classes[$classId])) {
                $subclass = $character->getSubclassFor($characterClass);

                $classes[$classId] = [
                    'classId' => $classId,
                    'classSlug' => $characterClass->getSlug(),
                    'className' => $characterClass->getName(),
                    'level' => 0,
                    'hitDie' => $characterClass->getHitDie(),
                    'subclassId' => $subclass?->getId(),
                    'subclassSlug' => $subclass?->getSlug(),
                    'subclassName' => $subclass?->getName(),
                ];
            }

            ++$classes[$classId]['level'];
        }

        return array_values($classes);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeFeat(CharacterFeat $characterFeat, ?array $icons = null): array
    {
        $feat = $characterFeat->getFeat();

        return [
            'id' => $characterFeat->getId(),
            'featId' => $feat->getId(),
            'commonActionGrants' => $feat->getCommonActionGrants(),
            'slug' => $feat->getSlug(),
            'name' => $feat->getName(),
            'description' => $feat->getDescription(),
            'chosenAbility' => $characterFeat->getChosenAbility()?->value,
            'abilityIncrease' => $characterFeat->getAbilityIncrease(),
            'acquiredAtLevel' => $characterFeat->getAcquiredAtLevel(),
        ] + ReferenceIconLibrary::visual($feat->getIcon(), $icons);
    }

    private static function appendDescription(?string $base, string $appendix): ?string
    {
        if ($appendix === '') return $base;
        return trim($base ?? '') === '' ? $appendix : rtrim($base)."\n\n".$appendix;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeFeature(CharacterFeatureRule $rule, array $icons = [], array $effectiveIcons = []): array
    {
        $feature = $rule->getFeatureDefinition();
        $resource = $feature->getResourceDefinition();
        $presentation = $effectiveIcons[$feature->getSlug()] ?? [
            'iconId' => $feature->getIcon()?->getId(),
            'iconUrl' => $icons[$feature->getIcon()?->getId()]['url'] ?? ReferenceIconLibrary::GENERIC_URL,
        ];

        return [
            'id' => $feature->getId(),
            ...array_diff_key($presentation, ['descriptionAppendix'=>true]),
            'slug' => $feature->getSlug(),
            'name' => $feature->getName(),
            'description' => self::appendDescription($feature->getDescription(), $presentation['descriptionAppendix'] ?? ''),
            'activationType' => $feature->getActivationType()->value,
            'commonActionGrants' => $feature->getCommonActionGrants(),
            'visible' => $feature->isVisible(),
            'custom' => $feature->isCustom(),
            'sourceType' => $rule->sourceType(),
            'sourceId' => $rule->sourceId(),
            'ruleId' => $rule->getId(),
            'progressionThreshold' => $rule->getProgressionThreshold(),
            'sourceName' => $rule->sourceName(),
            'choiceProvenance' => $rule->getChoiceProvenance(),
            'unlockLevel' => $rule->getUnlockLevel(),
            'displayOrder' => $rule->getDisplayOrder(),
            'resource' => $resource !== null
                ? [
                    'id' => $resource->getId(),
                    'slug' => $resource->getSlug(),
                    'name' => $resource->getName(),
                ]
                : null,
        ];
    }

    /**
     * @param array<string, int> $progressionValues
     *
     * @return list<array{
     *     slug: string,
     *     name: string,
     *     maximum: int,
     *     rechargeType: string,
     *     slotLevel?: int|null
     * }>
     */
    private function serializeResources(
        Character $character,
        array $progressionValues,
        CharacterFeatureReadContext $featureContext,
        ?array $effectiveIcons = null,
    ): array {
        $resources = [];
        $features = $featureContext->rulesFor($character, $progressionValues) ?? [];
        $effectiveIcons ??= $this->conditionalIcons?->resolve($character, $features, $progressionValues) ?? [];
        $resourceIcons = [];
        $resourceFeatures = [];
        foreach ($features as $rule) {
            $feature = $rule->getFeatureDefinition();
            $slug = $feature->getResourceDefinition()?->getSlug();
            $icon = $effectiveIcons[$feature->getSlug()] ?? null;
            if (!$feature->isVisible() || $slug === null) continue;
            $resourceFeatures[$slug][$feature->getSlug()] = $feature;
            if (($icon['iconId'] ?? null) !== null) {
                $resourceIcons[$slug][$icon['iconId']] = array_diff_key($icon, ['descriptionAppendix'=>true]);
            }
        }

        foreach ($this->resourceResolver->resolve($character, $progressionValues, $featureContext) as $resource) {
            $description = $resource->getDefinition()->getDescription();
            $linkedFeatures = $resourceFeatures[$resource->getSlug()] ?? [];
            // A shared pool has its own description; do not arbitrarily pick the effect of one of its powers.
            if (count($linkedFeatures) === 1) {
                $feature = reset($linkedFeatures);
                $presentation = $effectiveIcons[$feature->getSlug()] ?? [];
                if (array_key_exists('descriptionAppendix', $presentation)) {
                    $base = trim($description ?? '') !== '' ? $description : $feature->getDescription();
                    $description = self::appendDescription($base, $presentation['descriptionAppendix']);
                }
            }
            $resources[$resource->getSlug()] = [
                ...(count($resourceIcons[$resource->getSlug()] ?? []) === 1 ? reset($resourceIcons[$resource->getSlug()]) : ['iconId'=>null, 'iconUrl'=>ReferenceIconLibrary::GENERIC_URL]),
                'slug' => $resource->getSlug(),
                'name' => $resource->getName(),
                'maximum' => $resource->getMaximum(),
                'rechargeType' => $resource->getRechargeType()->value,
                'hiddenFromTracker' => $resource->getDefinition()->isHiddenFromTracker(),
                'description' => $description,
                'consumptionType' => $resource->getDefinition()->getConsumptionType(),
                'presentationType' => $resource->getDefinition()->getPresentationType(),
            ];
            if ($resource->getSlug() === 'warlock-pact-slots') {
                $resources[$resource->getSlug()]['slotLevel'] = $this->spellSlotCalculator->pactSlotLevel($character);
            }
        }

        foreach ($this->spellSlotCalculator->availableMaximums($character) as $level => $maximum) {
            $slug = sprintf('spell-slot-%d', $level);

            $resources[$slug] = [
                'slug' => $slug,
                'name' => sprintf(
                    'Emplacements de sorts de niveau %d',
                    $level,
                ),
                'maximum' => $maximum,
                'rechargeType' => 'long-rest',
            ];
        }

        return array_values($resources);
    }

    private function wizardLevel(Character $character): int
    {
        foreach ($character->getClassLevels() as $classLevel) {
            $characterClass = $classLevel->getCharacterClass();
            if ($characterClass->getSlug() === 'wizard') return $character->getLevelInClass($characterClass);
        }

        return 0;
    }
}
