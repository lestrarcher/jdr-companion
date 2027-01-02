<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ResolvedCharacterResource;
use App\Dto\CharacterFeatureReadContext;
use App\Entity\Character;
use App\Entity\CharacterBuild;
use App\Entity\CharacterRace;
use App\Entity\TrackableResourceDefinition;
use App\Entity\TrackableResourceRule;
use App\Enum\ResourceMaximumType;
use App\Repository\TrackableResourceRuleRepository;

final readonly class CharacterResourceResolver
{
    public function __construct(
        private TrackableResourceRuleRepository $ruleRepository,
        private CharacterAbilityCalculator $abilityCalculator,
        private CharacterFeatureResolver $featureResolver,
        private ?\Doctrine\ORM\EntityManagerInterface $entityManager = null,
    ) {
    }

    /**
     * @param array<string, int> $progressionValues Valeurs courantes par slug.
     *
     * @return array<string, ResolvedCharacterResource>
     */
    public function resolve(
        Character $character,
        array $progressionValues = [],
        ?CharacterFeatureReadContext $featureContext = null,
        ?CharacterBuild $build = null,
        bool $naturalOnly = false,
    ): array {
        $build = TrainingAcquisitionScope::build($character, $build);
        $features = $featureContext?->rulesFor($character, $progressionValues, $build)
            ?? $this->featureResolver->resolve($character, $progressionValues, $build);
        /** @var array<string, TrackableResourceDefinition> $definitions */
        $definitions = [];

        /** @var array<string, TrackableResourceRule> $progressionRules */
        $progressionRules = [];

        /** @var array<string, int> $maximumBonuses */
        $maximumBonuses = [];
        $rechargeRules = [];

        /*
         * Une capacité débloquée peut donner accès directement
         * à une ressource, sans règle de progression supplémentaire.
         *
         * Exemple : Conscience magique, dont le maximum est égal
         * au bonus de maîtrise.
         */
        foreach ($features as $featureRule) {
            $definition = $featureRule
                ->getFeatureDefinition()
                ->getResourceDefinition();

            if ($definition === null) {
                continue;
            }

            $definitions[$definition->getSlug()] = $definition;
        }

        $owner = $character->getCampaign()->getOwner();
        foreach ($this->ruleRepository->findVisibleForOwner($owner) as $rule) {
            if (!ReferenceVisibility::allows($rule, $owner)) {
                continue;
            }
            if (!$this->isRuleApplicable($character, $rule, $build)) {
                continue;
            }

            $definition = $rule->getResourceDefinition();
            $slug = $definition->getSlug();
            $currentRule = $progressionRules[$slug] ?? null;

            $definitions[$slug] = $definition;
            $maximumBonuses[$slug] = ($maximumBonuses[$slug] ?? 0) + $rule->getMaximumBonus();
            if ($rule->getRechargeTypeOverride() !== null
                && (!isset($rechargeRules[$slug]) || $rule->getUnlockLevel() > $rechargeRules[$slug]->getUnlockLevel())) {
                $rechargeRules[$slug] = $rule;
            }

            if ($rule->getMaximumOverride() !== null && (!$currentRule instanceof TrackableResourceRule || $rule->getUnlockLevel() > $currentRule->getUnlockLevel())) {
                $progressionRules[$slug] = $rule;
            }
        }

        $resources = [];

        // Grant-owned pools are additional resources of the applicable feature.
        // Existing external pools keep their original attribution rules.
        if ($this->entityManager !== null) {
            $featureIds = array_map(static fn($rule) => $rule->getFeatureDefinition()->getId(),
                array_values($features));
            if ($featureIds !== []) {
                $ids = $this->entityManager->getConnection()->fetchFirstColumn(
                    'SELECT g.managed_resource_id FROM feature_spell_grant g JOIN character_feature_spell a ON a.grant_id=g.id WHERE a.character_id=? AND (a.build_id IS NULL OR a.build_id=?) AND a.active=true AND g.enabled=true AND g.unlock_level<=? AND g.resource_definition_id=g.managed_resource_id AND g.feature_id IN ('.implode(',', array_fill(0, count($featureIds), '?')).')',
                    [$character->getId(), $build->getId(), $character->getTotalLevel(), ...$featureIds]);
                foreach ($ids as $id) {
                    $definition = $this->entityManager->find(TrackableResourceDefinition::class, (int)$id);
                    if ($definition !== null && ReferenceVisibility::allows($definition, $character->getCampaign()->getOwner())) {
                        $definitions[$definition->getSlug()] = $definition;
                    }
                }
            }
        }

        foreach ($definitions as $slug => $definition) {
            $reserve = ResourceReserveState::find($character, $build, $slug);
            if (!$naturalOnly && $definition->getConsumptionType() === 'counter'
                && $build !== $character->getDefaultBuild() && $reserve === null) continue;
            $resources[$slug] = new ResolvedCharacterResource(
                definition: $definition,
                maximum: $definition->getConsumptionType() !== 'counter' ? null : $this->resolveMaximum($character, $definition, $progressionRules[$slug] ?? null, $build, $progressionValues) + ($maximumBonuses[$slug] ?? 0),
                rechargeType: ($rechargeRules[$slug] ?? null)?->getRechargeTypeOverride(),
            );
            if (!$naturalOnly && $reserve?->isShared() && $reserve->getDefinition() === $definition) {
                $maximum = $resources[$slug]->getMaximum();
                foreach ($reserve->getMembers() as $member) {
                    $candidate = $this->resolve($character, $progressionValues, build: $member->getBuild(), naturalOnly: true)[$slug] ?? null;
                    if ($candidate?->getDefinition() === $definition && $candidate->getMaximum() !== null) {
                        $maximum = max($maximum ?? 0, $candidate->getMaximum());
                    }
                }
                $resources[$slug] = new ResolvedCharacterResource($definition, $maximum, $resources[$slug]->getRechargeType());
            }
        }

        uasort(
            $resources,
            static fn (
                ResolvedCharacterResource $first,
                ResolvedCharacterResource $second,
            ): int => $first
                ->getDefinition()
                ->getName()
                <=> $second
                    ->getDefinition()
                    ->getName(),
        );

        return $resources;
    }

    private function isRuleApplicable(
        Character $character,
        TrackableResourceRule $rule,
        CharacterBuild $build,
    ): bool {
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

        $feat = $rule->getFeat();

        return $feat !== null
            && $character->getTotalLevel() >= $rule->getUnlockLevel()
            && $build->hasFeat($feat);
    }

    private function resolveMaximum(
        Character $character,
        TrackableResourceDefinition $definition,
        ?TrackableResourceRule $progressionRule,
        CharacterBuild $build,
        array $progressionValues,
    ): int {
        if ($progressionRule?->getMaximumOverride() !== null) {
            return $progressionRule->getMaximumOverride();
        }

        $maximum = match ($definition->getMaximumType()) {
            ResourceMaximumType::Fixed => $definition->getBaseMaximum(),

            ResourceMaximumType::ProficiencyBonus =>
                $definition->getBaseMaximum()
                + ($character->getProficiencyBonus() * $definition->getMultiplier()),

            ResourceMaximumType::AbilityModifier =>
                $this->resolveAbilityMaximum($character, $definition, $build, $progressionValues),
        };

        return max($definition->getMinimumMaximum(), $maximum);
    }

    private function resolveAbilityMaximum(
        Character $character,
        TrackableResourceDefinition $definition,
        CharacterBuild $build,
        array $progressionValues,
    ): int {
        $ability = $definition->getScalingAbility();

        if ($ability === null) {
            throw new \LogicException(sprintf(
                'La ressource "%s" ne possède aucune caractéristique de calcul.',
                $definition->getName(),
            ));
        }

        $modifier = $this->abilityCalculator
            ->calculate($character, $ability, progressionValues: $progressionValues, build: $build)
            ->modifier();

        return $definition->getBaseMaximum()
            + ($modifier * $definition->getMultiplier());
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
