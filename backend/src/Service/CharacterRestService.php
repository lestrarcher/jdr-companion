<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Character;
use App\Entity\CharacterMagicItemSpellUsage;
use App\Enum\MagicItemRechargeType;
use App\Entity\CharacterSessionState;
use App\Entity\RestRequest;
use App\Entity\TrackableResourceDefinition;
use App\Enum\ResourceMaximumType;
use Doctrine\ORM\EntityManagerInterface;
use App\Repository\TrackableResourceDefinitionRepository;

final readonly class CharacterRestService
{
    public function __construct(
        private CharacterHitPointCalculator $hitPointCalculator,
        private CharacterHitPointStateService $hitPointStateService,
        private CharacterResourceResolver $resourceResolver,
        private CharacterSessionStateSynchronizer $stateSynchronizer,
        private CharacterSpellSlotCalculator $spellSlotCalculator,
        private TrackableResourceDefinitionRepository $resourceDefinitionRepository,
        private CharacterAbilityCalculator $abilityCalculator,
        private CharacterActiveEffectService $activeEffectService,
        private EntityManagerInterface $entityManager,
        private MagicItemRechargeService $itemRechargeService,
        private ItemInfusions $infusions,
        private WildShapeSessionService $wildShape,
        private CharacterConcentration $concentration,
        private CharacterPostRestChoices $postRestChoices,
    ) {
    }

    public function apply(
        CharacterSessionState $sessionState,
        string $restType,
        ?\App\Entity\CharacterBuild $build = null,
    ): void {
        $character = $sessionState->getCharacter();
        $build = TrainingAcquisitionScope::build($character, $build);

        $state = $this->stateSynchronizer->synchronizeResources(
            $character,
            $sessionState->getState(),
        );

        if ($restType === RestRequest::TYPE_SHORT_REST) {
            $sessionState->setState($state);
            $this->activeEffectService->removeOnEvent($sessionState, 'short-rest');
            $state = $sessionState->getState();
            $state = $this->applyShortRest($character, $state);
        } elseif ($restType === RestRequest::TYPE_LONG_REST) {
            $sessionState->setState($state);
            $this->activeEffectService->removeOnEvent($sessionState, 'long-rest');
            $state = $this->applyLongRest($character, $sessionState->getState());
            $state = SpellPreparationState::reopen($character, $state, $build);
            $state = $this->infusions->afterLongRest($character, $state);
        } else {
            throw new \InvalidArgumentException(sprintf('Type de repos invalide : "%s".', $restType));
        }

        $state = $this->wildShape->afterRest($state);
        $this->concentration->end($sessionState);
        $this->itemRechargeService->apply($character, $restType);
        $sessionState->setState($state);
        if ($restType === RestRequest::TYPE_LONG_REST) {
            $this->postRestChoices->afterLongRest($character, $this->stateSynchronizer->extractProgressionValues($state));
        }
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function applyShortRest(
        Character $character,
        array $state,
    ): array {
        $state['resources'] = $this->resetResources(
            $character,
            $state['resources'] ?? [],
            [RestRequest::TYPE_SHORT_REST],
            $this->stateSynchronizer->extractProgressionValues($state),
        );

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function applyLongRest(Character $character,  array $state): array
    {
        $state['hitPoints']['current'] = $this->hitPointStateService->effectiveMaximum($character, $state);

        $state['hitPoints']['temporary'] = 0;

        $state['hitDice'] = $this->restoreHitDice(
            $character,
            $state['hitDice'] ?? [],
        );

        $state['resources'] = $this->resetResources(
            $character,
            $state['resources'] ?? [],
            [
                RestRequest::TYPE_SHORT_REST,
                RestRequest::TYPE_LONG_REST,
            ],
            $this->stateSynchronizer->extractProgressionValues($state),
        );

        $state['resources'] = $this->restoreSpellSlots(
            $character,
            $state['resources'],
        );

        $characterActions = $state['characterActions'] ?? [];

        if (!is_array($characterActions)) {
            $characterActions = [];
        }

        $characterActions['prepared'] = [];
        $characterActions['preparationPending'] = true;

        $state['characterActions'] = $characterActions;

        return $state;
    }

    /**
     * @param array<int, array<string, mixed>> $states
     * @param list<string>                     $resetPeriods
     * @param array<string, int>               $progressionValues
     *
     * @return array<int, array<string, mixed>>
     */
    private function resetResources(
        Character $character,
        array $states,
        array $resetPeriods,
        array $progressionValues,
    ): array {
        $resolvedResources = $this->resourceResolver->resolve($character, $progressionValues);
        $historicalSlugs = [];

        foreach ($states as $resourceState) {
            $id = $resourceState['id'] ?? null;

            if (is_string($id) && !isset($resolvedResources[$id])) {
                $historicalSlugs[$id] = $id;
            }
        }

        $historicalDefinitions = [];

        if ($historicalSlugs !== []) {
            foreach ($this->resourceDefinitionRepository->findVisibleBySlugs(
                array_values($historicalSlugs),
                $character->getCampaign()->getOwner(),
            ) as $definition) {
                $historicalDefinitions[$definition->getSlug()] = $definition;
            }
        }

        return array_map(
            function (array $resourceState) use (
                $character,
                $resolvedResources,
                $historicalDefinitions,
                $resetPeriods,
            ): array {
                $id = $resourceState['id'] ?? null;

                if (!is_string($id)) {
                    return $resourceState;
                }

                $resource = $resolvedResources[$id] ?? null;
                $definition = $resource?->getDefinition()
                    ?? $historicalDefinitions[$id] ?? null;

                if ($definition === null || $definition->getConsumptionType() !== 'counter') {
                    // Unknown or foreign historical slug: preserve the complete entry.
                    return $resourceState;
                }

                if (!in_array(
                    ($resource?->getRechargeType() ?? $definition->getRechargeType())->value,
                    $resetPeriods,
                    true,
                )) {
                    return $resourceState;
                }

                $resourceState['currentValue'] = $resource?->getMaximum()
                    ?? $this->historicalResourceMaximum($character, $definition);

                if ($id === PortentResourceConfiguration::RESOURCE_SLUG
                    && in_array(RestRequest::TYPE_LONG_REST, $resetPeriods, true)) {
                    // Absent means a new series is pending; [] means exhausted.
                    unset($resourceState['storedValues']);
                }

                return $resourceState;
            },
            $states,
        );
    }

    private function historicalResourceMaximum(
        Character $character,
        TrackableResourceDefinition $definition,
    ): int {
        $scalingValue = match ($definition->getMaximumType()) {
            ResourceMaximumType::Fixed => 0,
            ResourceMaximumType::ProficiencyBonus => $character->getProficiencyBonus(),
            ResourceMaximumType::AbilityModifier => $this->abilityCalculator->calculate(
                $character,
                $definition->getScalingAbility()
                    ?? throw new \LogicException(sprintf(
                        'La ressource "%s" ne possède aucune caractéristique de calcul.',
                        $definition->getName(),
                    )),
            )->modifier(),
        };

        return max(
            $definition->getMinimumMaximum(),
            $definition->getBaseMaximum() + $scalingValue * $definition->getMultiplier(),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $states
     *
     * @return array<int, array<string, mixed>>
     */
    private function restoreHitDice(
        Character $character,
        array $states,
    ): array {
        $maximums = [];

        foreach ($character->getClassLevels() as $level) {
            $id = sprintf(
                'd%d',
                $level->getCharacterClass()->getHitDie(),
            );

            $maximums[$id] = ($maximums[$id] ?? 0) + 1;
        }

        // One allowance for the character, allocated largest die first.
        // Sort maxima only: retain the stored pool order and metadata.
        $remaining = max(1, intdiv($character->getTotalLevel(), 2));
        uksort($maximums, static fn (string $a, string $b): int =>
            (int) substr($b, 1) <=> (int) substr($a, 1));

        foreach ($maximums as $id => $maximum) {
            foreach ($states as $index => $hitDiceState) {
                if (($hitDiceState['id'] ?? null) !== $id) {
                    continue;
                }
                $current = $hitDiceState['current'] ?? null;

                if (!is_int($current)) {
                    continue;
                }

                $recovered = min($remaining, max(0, $maximum - $current));
                $states[$index]['current'] = min($maximum, $current + $recovered);
                $remaining -= $recovered;
                break;
            }
        }

        return $states;
    }

    /**
     * @param array<int, array<string, mixed>> $states
     *
     * @return array<int, array<string, mixed>>
     */
    private function restoreSpellSlots(
        Character $character,
        array $states,
    ): array {
        $maximums = $this->spellSlotCalculator->availableMaximums($character);

        foreach ($states as $index => $state) {
            $id = (string) ($state['id'] ?? '');

            if (preg_match('/\Aspell-slot-([1-9])\z/', $id, $matches) !== 1) {
                continue;
            }

            $maximum = $maximums[(int) $matches[1]] ?? 0;
            $bonus = $state['flexibleCastingBonus'] ?? 0;

            if ($maximum === 0 && is_int($bonus) && $bonus > 0) {
                unset($states[$index]);
                continue;
            }

            unset($states[$index]['flexibleCastingBonus']);
            if ($maximum > 0) {
                $states[$index]['currentValue'] = $maximum;
            }
        }

        return array_values($states);
    }

}
