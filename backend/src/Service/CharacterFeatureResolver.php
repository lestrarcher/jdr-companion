<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Character;
use App\Entity\CharacterBuild;
use App\Entity\CharacterFeatureRule;
use App\Entity\CharacterFeatureAssignment;
use Doctrine\ORM\EntityManagerInterface;
use App\Entity\CharacterRace;
use App\Repository\CharacterFeatureRuleRepository;

final readonly class CharacterFeatureResolver
{
    public function __construct(
        private CharacterFeatureRuleRepository $ruleRepository,
        private EntityManagerInterface $entityManager,
        private ?FeatureChoiceReader $choices = null,
    ) {
    }

    /**
     * Retourne une seule règle applicable par capacité.
     *
     * Les règles historiques conservent leur sélection par niveau.
     * Pour une même progression, le plus grand seuil applicable est conservé.
     * Entre une progression et une autre source, la première règle est conservée.
     *
     * @param array<string, int> $progressionValues Valeurs courantes par slug.
     *
     * @return array<string, CharacterFeatureRule>
     */
    public function resolve(
        Character $character,
        array $progressionValues = [],
        ?CharacterBuild $build = null,
    ): array {
        $resolvedRules = [];

        foreach ($this->applicableRules($character, $progressionValues, build: $build) as $rule) {
            $slug = $rule->getFeatureDefinition()->getSlug();
            $currentRule = $resolvedRules[$slug] ?? null;

            if (
                !$currentRule instanceof CharacterFeatureRule
                || $this->shouldReplaceRule($currentRule, $rule)
            ) {
                $resolvedRules[$slug] = $rule;
            }
        }

        uasort(
            $resolvedRules,
            static function (
                CharacterFeatureRule $first,
                CharacterFeatureRule $second,
            ): int {
                $orderComparison = $first->getDisplayOrder()
                    <=> $second->getDisplayOrder();

                if ($orderComparison !== 0) {
                    return $orderComparison;
                }

                return $first
                    ->getFeatureDefinition()
                    ->getName()
                    <=> $second
                        ->getFeatureDefinition()
                        ->getName();
            },
        );

        return $resolvedRules;
    }

    /** All applicable attributions, before the historical one-rule-per-feature reduction.
     * @param array<string,int> $progressionValues
     * @return list<CharacterFeatureRule>
     */
    public function applicableRules(Character $character, array $progressionValues = [], bool $includeChoices = true, ?CharacterBuild $build = null): array
    {
        $build ??= $character->getActiveBuild();
        if ($build === null || $build->getCharacter() !== $character) throw new \InvalidArgumentException('Invalid build.');
        $owner = $character->getCampaign()->getOwner();
        $rules = array_values(array_filter($this->ruleRepository->findVisibleForOwner($owner),
            fn(CharacterFeatureRule $rule): bool => ReferenceVisibility::allows($rule, $owner)
                && $this->isRuleApplicable($character, $rule, $progressionValues, $build)));
        $rules = $this->choices?->filterBaseRules($character, $rules, $build) ?? $rules;
        foreach ($character->getId() === null ? [] : $this->entityManager->getRepository(CharacterFeatureAssignment::class)->findBy(['character' => $character]) as $assignment) {
            $definition = $assignment->getFeatureDefinition();
            if (ReferenceVisibility::allows($definition, $owner)
                && !array_filter($rules, static fn (CharacterFeatureRule $rule): bool => $rule->getFeatureDefinition()->getId() === $definition->getId())) {
                $rules[] = CharacterFeatureRule::forCharacter($definition, $character);
            }
        }
        return $includeChoices && $this->choices !== null ? $this->choices->selectedRules($character, $rules, $build) : $rules;
    }

    /** Source ownership for persisted acquisitions, never runtime permission. */
    public function acquisitionRules(Character $character, bool $includeChoices = true, ?CharacterBuild $build = null): array
    {
        $build ??= $character->getActiveBuild();
        if ($build === null || $build->getCharacter() !== $character) throw new \InvalidArgumentException('Invalid build.');
        $owner = $character->getCampaign()->getOwner();
        $rules = array_values(array_filter($this->ruleRepository->findVisibleForOwner($owner),
            fn(CharacterFeatureRule $rule): bool => ReferenceVisibility::allows($rule, $owner)
                && ($rule->getProgressionDefinition() !== null
                    ? ($rule->getProgressionDefinition()->isIrreversible()
                        ? $this->isRuleApplicable($character, $rule, [], $build)
                        : $character->hasProgression($rule->getProgressionDefinition()))
                    : $this->isRuleApplicable($character, $rule, [], $build))));
        $rules = $this->choices?->filterBaseRules($character, $rules, $build) ?? $rules;
        foreach ($character->getId() === null ? [] : $this->entityManager->getRepository(CharacterFeatureAssignment::class)->findBy(['character' => $character]) as $assignment) {
            if (ReferenceVisibility::allows($assignment->getFeatureDefinition(), $owner)
                && !array_filter($rules, static fn (CharacterFeatureRule $rule): bool => $rule->getFeatureDefinition()->getId() === $assignment->getFeatureDefinition()->getId())) {
                $rules[] = CharacterFeatureRule::forCharacter($assignment->getFeatureDefinition(), $character);
            }
        }
        return $includeChoices && $this->choices !== null ? $this->choices->selectedRules($character, $rules, $build) : $rules;
    }

    private function shouldReplaceRule(
        CharacterFeatureRule $currentRule,
        CharacterFeatureRule $rule,
    ): bool {
        $progression = $rule->getProgressionDefinition();
        $currentProgression = $currentRule->getProgressionDefinition();

        if ($progression !== null || $currentProgression !== null) {
            return $progression !== null
                && $progression === $currentProgression
                && $rule->getProgressionThreshold()
                    > $currentRule->getProgressionThreshold();
        }

        return $rule->getUnlockLevel() > $currentRule->getUnlockLevel();
    }

    /**
     * @param array<string, int> $progressionValues
     */
    private function isRuleApplicable(
        Character $character,
        CharacterFeatureRule $rule,
        array $progressionValues,
        CharacterBuild $build,
    ): bool {
        $progression = $rule->getProgressionDefinition();

        if ($progression !== null) {
            $slug = $progression->getSlug();
            $threshold = $rule->getProgressionThreshold();

            if ($progression->isIrreversible()) {
                foreach ($character->getProgressions() as $assignment) {
                    if ($assignment->getProgressionDefinition() === $progression) {
                        $maximum = $assignment->getMaximumReached();
                        return $threshold !== null && $maximum !== null && $maximum >= $threshold;
                    }
                }
                return false;
            }

            return $character->hasProgression($progression)
                && $threshold !== null
                && array_key_exists($slug, $progressionValues)
                && $progressionValues[$slug] >= $threshold;
        }

        $characterClass = $rule->getCharacterClass();

        if ($characterClass !== null) {
            return $character->getLevelInClass($characterClass)
                >= $rule->getUnlockLevel();
        }

        $subclass = $rule->getCharacterSubclass();

        if ($subclass !== null) {
            $characterClass = $subclass->getCharacterClass();

            return $character->getLevelInClass($characterClass)
                >= $rule->getUnlockLevel()
                && $character->getSubclassFor($characterClass) === $subclass;
        }

        $race = $rule->getCharacterRace();

        if ($race !== null) {
            return $character->getTotalLevel() >= $rule->getUnlockLevel()
                && $this->hasRaceOrParent($character->getRace(), $race);
        }

        $background = $rule->getCharacterBackground();

        if ($background !== null) {
            return $character->getBackground() === $background;
        }

        $feat = $rule->getFeat();

        return $feat !== null
            && $character->getTotalLevel() >= $rule->getUnlockLevel()
            && $build->hasFeat($feat);
    }

    private function hasRaceOrParent(
        ?CharacterRace $characterRace,
        CharacterRace $expectedRace,
    ): bool {
        while ($characterRace !== null) {
            if ($characterRace === $expectedRace) {
                return true;
            }

            $characterRace = $characterRace->getParentRace();
        }

        return false;
    }
}
