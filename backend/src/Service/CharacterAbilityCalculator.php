<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\EffectiveAbilityScore;
use App\Dto\CharacterFeatureReadContext;
use App\Dto\LevelAdvancementSelection;
use App\Entity\Character;
use App\Entity\CharacterBuild;
use App\Entity\MagicItemAbilityEffect;
use App\Enum\Ability;
use App\Enum\AbilityAdjustmentOperation;
use App\Enum\AbilityEffectOperation;

final class CharacterAbilityCalculator
{
    private const ABSOLUTE_MINIMUM = 1;
    private const ABSOLUTE_MAXIMUM = 30;

    public function __construct(private ?CharacterFeatureResolver $featureResolver = null) {}

    /** Statistics for a spell's own casting ability, independent of class policy. */
    public function spellStatistics(Character $character, Ability $ability, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        // Avoid getAbilityScore() when missing: its legacy fallback creates a score.
        foreach ($build->getAbilityScores() as $score) {
            if ($score->getAbility() !== $ability) continue;
            $attack = $character->getProficiencyBonus()
                + $this->calculate($character, $ability, build: $build)->modifier();
            return ['spellSaveDc' => 8 + $attack, 'spellAttackBonus' => $attack];
        }
        return ['spellSaveDc' => null, 'spellAttackBonus' => null];
    }

    /**
     * @return array<string, EffectiveAbilityScore>
     */
    public function calculateAll(Character $character, array $progressionValues = [], ?CharacterBuild $build = null): array
    {
        $results = [];

        foreach (Ability::cases() as $ability) {
            $results[$ability->value] = $this->calculate($character, $ability, progressionValues: $progressionValues, build: $build);
        }

        return $results;
    }

    /** @param array<string, int> $progressionValues Explicit session context. */
    public function calculate(Character $character, Ability $ability, ?LevelAdvancementSelection $advancement = null, array $progressionValues = [], ?CharacterFeatureReadContext $featureContext = null, ?CharacterBuild $build = null): EffectiveAbilityScore
    {
        $build ??= $character->getActiveBuild();
        if ($build === null || $build->getCharacter() !== $character) throw new \InvalidArgumentException('Invalid build.');
        $abilityScore = $build->getAbilityScore($ability);

        $baseValue = $abilityScore->getBaseValue();

        $effectiveValue = $this->calculatePermanentValue($character, $ability, $advancement, $build);
        $effectiveValue = $this->applyFeatureEffects($character, $ability, $effectiveValue, $progressionValues, $advancement === null ? $featureContext : null, $build);
        $minimumValue = null;

        foreach ($character->getMagicItems() as $ownedItem) {
            if (!$ownedItem->isEffectActive()) {
                continue;
            }

            foreach ($ownedItem->getMagicItem()->getAbilityEffects() as $effect) {
                if ($effect->getAbility() !== $ability) {
                    continue;
                }

                if ($effect->getOperation() === AbilityEffectOperation::Bonus) {
                    $effectiveValue = $this->applyBonus($effectiveValue, $effect);
                    continue;
                }

                if ($effect->getOperation() === AbilityEffectOperation::Minimum) {
                    $minimumValue = max($minimumValue ?? 0, $effect->getValue());
                }

                /*
                 * PermanentIncrease n’est pas appliqué ici.
                 *
                 * Un tome ou un manuel modifiera
                 * directement la valeur de base et son
                 * maximum lorsqu’il sera consommé.
                 */
            }
        }

        if ($minimumValue !== null) {
            $effectiveValue = max(
                $effectiveValue,
                $minimumValue,
            );
        }

        $effectiveValue = max(
            self::ABSOLUTE_MINIMUM,
            min(
                self::ABSOLUTE_MAXIMUM,
                $effectiveValue,
            ),
        );

        return new EffectiveAbilityScore(
            ability: $ability,
            baseValue: $baseValue,
            effectiveValue:
                $effectiveValue,
            maximumValue:
                $abilityScore
                    ->getMaximumValue(),
        );
    }

    /** Permanent score before conditional equipment effects, used to validate ASIs. */
    public function calculatePermanentValue(Character $character, Ability $ability, ?LevelAdvancementSelection $advancement = null, ?CharacterBuild $build = null): int
    {
        $build ??= $character->getActiveBuild();
        if ($build === null || $build->getCharacter() !== $character) throw new \InvalidArgumentException('Invalid build.');
        $baseValue = $build->getAbilityScore($ability)->getBaseValue();
        $effectiveValue = $baseValue;

        $race = $character->getRace();

        if ($race !== null) {
            foreach ($race->getInheritedAbilityModifiers() as $modifier) {
                if ($modifier->requiresChoice()) {
                    continue;
                }

                if ($modifier->getAbility() === $ability) {
                    $effectiveValue += $modifier->getValue();
                }
            }
        }

        foreach ($character->getRaceAbilityChoices() as $choice) {
            if ($choice->getAbility() === $ability) {
                $effectiveValue += $choice->getValue();
            }
        }

        /*
        * Les dons sont des améliorations permanentes
        * du personnage. Ils sont appliqués avant les
        * effets temporaires ou conditionnels des objets.
        */
        foreach ($build->getFeats() as $characterFeat) {
            if ($characterFeat->getChosenAbility() !== $ability) {
                continue;
            }

            $effectiveValue += $characterFeat->getAbilityIncrease();
        }

        // Project a level-up without attaching a feat or adjustment to the character.
        if ($advancement?->getFeatAbility() === $ability) {
            $effectiveValue += $advancement->getFeat()?->getChosenAbilityIncrease() ?? 0;
        }
        $effectiveValue = $this->applyPermanentAdjustments($character, $ability, $effectiveValue, $build);
        foreach ($advancement?->getAbilityIncreases() ?? [] as $increase) {
            if ($increase['ability'] === $ability) $effectiveValue += $increase['value'];
        }

        return $effectiveValue;
    }

    private function applyFeatureEffects(Character $character, Ability $ability, int $value, array $progressionValues, ?CharacterFeatureReadContext $featureContext, CharacterBuild $build): int
    {
        $bonuses = [];
        $penalty = 0;
        $maximum = min(self::ABSOLUTE_MAXIMUM, $build->getAbilityScore($ability)->getMaximumValue());
        foreach ($featureContext?->rulesFor($character, $progressionValues, $build) ?? $this->featureResolver?->resolve($character, $progressionValues, $build) ?? [] as $rule) {
            $feature = $rule->getFeatureDefinition();
            if ($feature->getActivationType() !== \App\Enum\FeatureActivationType::Passive) continue;
            foreach ($feature->getAbilityScoreEffects() ?? [] as $effect) {
                if ($effect['ability'] !== $ability->value) continue;
                if ($effect['value'] < 0) {
                    $penalty += $effect['value'];
                } else {
                    $cap = min($maximum, $effect['scoreCap'] ?? $maximum);
                    $bonuses[$cap] = ($bonuses[$cap] ?? 0) + $effect['value'];
                }
            }
        }
        $value += $penalty;
        // Lowest caps first: results must not depend on feature display order.
        ksort($bonuses);
        foreach ($bonuses as $cap => $bonus) {
            $value += min($bonus, max(0, $cap - $value));
        }
        return $value;
    }

    private function applyBonus(
        int $currentValue,
        MagicItemAbilityEffect $effect,
    ): int {
        $newValue =
            $currentValue
            + $effect->getValue();

        $scoreCap =
            $effect->getScoreCap();

        if (
            $scoreCap !== null
            && $effect->getValue() > 0
        ) {
            $newValue = min(
                $newValue,
                $scoreCap,
            );
        }

        return $newValue;
    }

    private function applyPermanentAdjustments(Character $character, Ability $ability, int $currentValue, CharacterBuild $build): int
    {
        foreach ($character->getAbilityAdjustments($build) as $adjustment) {
            if ($adjustment->getAbility() === $ability) {
                $currentValue = $adjustment->apply($currentValue);
            }
        }

        return $currentValue;
    }
}
