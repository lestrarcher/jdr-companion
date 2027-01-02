<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CharacterSessionState;
use App\Repository\CharacterActiveEffectRepository;
use App\Repository\ControlledCreatureGroupRepository;

final readonly class CharacterSessionStateSerializer
{
    public function __construct(
        private CharacterProfileSerializer $profileSerializer,
        private CharacterHitPointStateService $hitPointStateService,
        private CharacterActiveEffectRepository $activeEffectRepository,
        private CharacterSpellSlotStateService $spellSlotStateService,
        private PlayerSpellDirectory $spellDirectory,
        private CharacterActiveEffectSerializer $effectSerializer,
        private CharacterAbilityCalculator $abilityCalculator,
        private CharacterTemporaryEffectActivation $effectActivation,
        private CharacterFeatureResolver $featureResolver,
        private CharacterPostRestChoices $postRestChoices,
        private ControlledCreatureGroupRepository $controlledCreatureGroups,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(CharacterSessionState $state, bool $includeAccessToken = false): array
    {
        return $this->serializeProjection($state, $includeAccessToken, false);
    }

    /** Authenticated MJ read model; the player and mutation contracts remain complete. */
    public function serializeForDashboard(CharacterSessionState $state): array
    {
        return $this->serializeProjection($state, true, true);
    }

    private function serializeProjection(CharacterSessionState $state, bool $includeAccessToken, bool $dashboard): array
    {
        $character = $state->getCharacter();
        $gameSession = $state->getGameSession();
        $sessionState = $state->getState();
        unset($sessionState[SpellCastReceipts::STATE_KEY]);
        $sessionState['exhaustionLevel'] = $sessionState['exhaustionLevel'] ?? 0;
        $progressions = $this->extractProgressionValues($sessionState);
        $activeEffects = $this->activeEffectRepository->findBy(['targetCharacter' => $character]);
        $modifiers = [];
        if (array_filter($activeEffects, static fn ($effect) => $effect->getDefinitionVersion() !== null)) {
            foreach (\App\Enum\Ability::cases() as $ability) {
                $modifiers[$ability->value] = $this->abilityCalculator->calculate($character, $ability, progressionValues: $progressions)->modifier();
            }
        }
        $effectProjection = $this->effectSerializer->serialize($activeEffects,
            \App\Dto\TemporaryEffectContext::fromEquipment($character, $modifiers, $activeEffects === [] ? [] : array_keys($this->featureResolver->resolve($character, $progressions))));
        $temporaryArmorEffects = [];
        foreach ($effectProjection['activeEffectModifiers']['contributions'] as $contribution) {
            if (!in_array($contribution['type'], ['armor-class-formula', 'armor-class-bonus'], true)) continue;
            $temporaryArmorEffects[] = ['identity' => $contribution['identity'], 'source' => $contribution['source'],
                'effects' => [$contribution['formula'] ?? ['key' => $contribution['key'], 'label' => $contribution['source'],
                    'type' => 'bonus', 'value' => $contribution['value'], 'stackingKey' => $contribution['definitionKey']]]];
        }
        $profile = $dashboard
            ? $this->profileSerializer->serializeForDashboard($character, $progressions)
            : $this->profileSerializer->serialize($character, $progressions, $temporaryArmorEffects,
                $effectProjection['activeEffectModifiers']['contributions']);
        if (!$dashboard) {
            $activations = $this->effectActivation->available($state);
            foreach ($profile['features'] as &$feature) {
                if (isset($activations[$feature['slug']])) $feature['temporaryEffect'] = $activations[$feature['slug']];
            }
            unset($feature);
        }
        $maximums = $this->spellSlotStateService->effectiveMaximums($character, $sessionState);
        $resources = [];
        $spellSlots = [];

        foreach ($profile['resources'] as $resource) {
            if (preg_match('/\Aspell-slot-([1-9])\z/', $resource['slug'], $matches) === 1) {
                $spellSlots[(int) $matches[1]] = $resource;
            } else {
                $resources[] = $resource;
            }
        }

        foreach ($maximums as $level => $maximum) {
            $resource = $spellSlots[$level] ?? [
                'slug' => sprintf('spell-slot-%d', $level),
                'name' => sprintf('Emplacements de sorts de niveau %d', $level),
                'rechargeType' => 'long-rest',
            ];
            $resource['maximum'] = $maximum;
            $resources[] = $resource;
        }
        $profile['resources'] = $resources;

        // The bonus is server-owned; only the response copy is filtered.
        foreach ($sessionState['resources'] ?? [] as $index => $resource) {
            unset($sessionState['resources'][$index]['flexibleCastingBonus']);
        }

        $sessionState['hitPoints']['effectiveMaximum'] = $this->hitPointStateService->effectiveMaximum($character, $sessionState);

        $postRest = $dashboard ? null : $this->postRestChoices->summary($character, $progressions);
        $data = [
            'id' => $state->getId(),
            'revision' => $state->getRevision(),
            'campaign' => [
                'id' => $gameSession->getCampaign()->getId(),
                'configurationKey' => $gameSession->getCampaign()->getConfigurationKey(),
            ],
            'session' => [
                'id' => $gameSession->getId(),
                'name' => $gameSession->getName(),
                'status' => $gameSession->getStatus(),
            ],
            'character' => $profile,
            ...($dashboard ? [] : [
                'spells' => $this->spellDirectory->forCharacter($character, $sessionState),
                'hasControlledCreatures' => $this->controlledCreatureGroups->hasPlayerControlledFor($character),
            ]),
            ...$effectProjection,
            'concentration' => CharacterConcentration::summary($character),
            ...($postRest === null ? [] : ['postRestChoicesPending' => $postRest['pending'], 'postRestStates' => $postRest['states']]),
            'participating' => $state->isParticipating(),
            'levelUpAllowed' => $state->isLevelUpAllowed(),
            'state' => ResourceReserveState::publicState(SpellPreparationState::project($character, $sessionState)),
            'updatedAt' => $state->getUpdatedAt()->format(DATE_ATOM),
        ];

        if ($includeAccessToken) {
            $data['accessToken'] = $state->getAccessToken();
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $state
     *
     * @return array<string, int>
     */
    private function extractProgressionValues(array $state): array
    {
        $progressions = $state['progressions'] ?? [];

        if (!is_array($progressions)) {
            return [];
        }

        $values = [];

        foreach ($progressions as $progression) {
            if (!is_array($progression) || !is_string($progression['id'] ?? null) || $progression['id'] === '' || !is_int($progression['currentValue'] ?? null)) {
                continue;
            }

            $values[$progression['id']] = $progression['currentValue'];
        }

        return $values;
    }
}
