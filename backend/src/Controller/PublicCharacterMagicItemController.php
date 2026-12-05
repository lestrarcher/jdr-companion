<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\PlayerCharacterAccess;
use App\Service\SpellbookLibrary;
use App\Service\PactTomeLibrary;

use App\Entity\Character;
use App\Entity\CharacterMagicItem;
use App\Entity\CharacterSessionState;
use App\Entity\GameSession;
use App\Repository\CharacterMagicItemRepository;
use App\Service\CharacterAbilityCalculator;
use App\Service\CharacterInventory;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PublicCharacterMagicItemController extends AbstractController
{
    private const ATTUNEMENT_LIMIT = 3;

    public function __construct(private readonly SpellbookLibrary $spellbookLibrary, private readonly PactTomeLibrary $pactTomes, private readonly \App\Service\CharacterEquipmentService $equipment, private readonly \App\Service\ItemInfusionArmorEffects $infusionEffects, private readonly \App\Service\CharacterSessionStateSynchronizer $states,
        private readonly \App\Service\CharacterActiveEffectService $activeEffects) {}

    #[Route(
        '/public/characters/{accessToken}/magic-items',
        name: 'api_public_character_magic_item_list',
        requirements: [
            'accessToken' => '[a-f0-9]{64}',
        ],
        methods: ['GET'],
    )]
    public function list(
        string $accessToken,
        PlayerCharacterAccess $playerAccess,
        CharacterAbilityCalculator $abilityCalculator,
    ): JsonResponse {
        $sessionState = $playerAccess->requireParticipating($accessToken);

        return $this->json(
            $this->serializeCharacterInventory(
                $sessionState->getCharacter(),
                $abilityCalculator,
            ),
        );
    }

    #[Route(
        '/public/characters/{accessToken}/magic-items',
        name: 'api_public_character_magic_item_acquire',
        requirements: ['accessToken' => '[a-f0-9]{64}'],
        methods: ['POST'],
    )]
    public function acquire(
        string $accessToken,
        Request $request,
        PlayerCharacterAccess $playerAccess,
        CharacterInventory $inventory,
        CharacterAbilityCalculator $abilityCalculator,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $sessionState = $playerAccess->requireParticipating($accessToken);

        try {
            $payload = $request->toArray();
        } catch (JsonException) {
            return $this->json(
                ['message' => 'Le corps JSON est invalide.'],
                Response::HTTP_BAD_REQUEST
            );
        }

        $definitionId = filter_var($payload['magicItemId'] ?? null, FILTER_VALIDATE_INT);
        $quantity = $payload['quantity'] ?? 1;
        $notes = $payload['notes'] ?? null;
        $inscribedSpellId = $payload['inscribedSpellId'] ?? null;
        // Les parchemins sont préparés par le MJ, jamais définis par le joueur.
        if ($inscribedSpellId !== null) {
            return $this->json(['message' => 'Le sort d’un parchemin doit être défini par le MJ.'], Response::HTTP_FORBIDDEN);
        }

        if ($definitionId === false || $definitionId === null || $definitionId <= 0) {
            return $this->json(
                ['message' => 'L’identifiant de l’objet est invalide.'],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if (!is_int($quantity) || ($notes !== null && !is_string($notes))) {
            return $this->json(
                ['message' => 'Quantité ou notes invalides.'],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        return $entityManager->wrapInTransaction(function () use (
            $sessionState,
            $playerAccess,
            $inventory,
            $abilityCalculator,
            $entityManager,
            $definitionId,
            $quantity,
            $notes,
            $inscribedSpellId
        ): JsonResponse {
            PlayerCharacterAccess::lockForMutation($entityManager, $sessionState);

            $character = $sessionState->getCharacter();

            try {
                $ownedItems = $inventory->acquire(
                    $character,
                    $definitionId,
                    $quantity,
                    true,
                    $notes,
                    $inscribedSpellId
                );
            } catch (\InvalidArgumentException $exception) {
                throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException(
                    $exception->getMessage(),
                    $exception
                );
            }

            return $this->json([
                'acquiredItems' => array_map(
                    fn (CharacterMagicItem $item): array => $this->serializeOwnedItem($item),
                    $ownedItems
                ),
                ...$this->serializeCharacterInventory($character, $abilityCalculator),
            ], Response::HTTP_CREATED);
        });
    }

    #[Route('/public/characters/{accessToken}/magic-items/custom', name: 'api_public_character_custom_item_create', requirements: ['accessToken' => '[a-f0-9]{64}'], methods: ['POST'])]
    public function createCustom(
        string $accessToken,
        Request $request,
        PlayerCharacterAccess $playerAccess,
        CharacterInventory $inventory,
        CharacterAbilityCalculator $abilityCalculator,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $state = $playerAccess->requireParticipating($accessToken);
        try {
            $payload = $request->toArray();
        } catch (JsonException) {
            return $this->json(['message' => 'Le corps JSON est invalide.'], Response::HTTP_BAD_REQUEST);
        }
        $name = $payload['name'] ?? null;
        $description = $payload['description'] ?? null;
        $quantity = array_key_exists('quantity', $payload) ? $payload['quantity'] : 1;
        if (array_diff(array_keys($payload), ['name', 'description', 'quantity'])
            || !is_string($name) || ($description !== null && !is_string($description)) || !is_int($quantity)) {
            return $this->json(['message' => 'Nom, description ou quantité invalides.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $entityManager->wrapInTransaction(function () use ($state, $inventory, $abilityCalculator, $entityManager, $name, $description, $quantity): JsonResponse {
            PlayerCharacterAccess::lockForMutation($entityManager, $state);
            try {
                $inventory->createCustom($state->getCharacter(), $name, $description, $quantity);
            } catch (\InvalidArgumentException $exception) {
                throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException($exception->getMessage(), $exception);
            }

            return $this->json($this->serializeCharacterInventory($state->getCharacter(), $abilityCalculator), Response::HTTP_CREATED);
        });
    }

    #[Route(
        '/public/characters/{accessToken}/magic-items/{ownedItemId}',
        name: 'api_public_character_magic_item_update',
        requirements: [
            'accessToken' => '[a-f0-9]{64}',
            'ownedItemId' => '\d+',
        ],
        methods: ['PATCH'],
    )]
    public function update(
        string $accessToken,
        int $ownedItemId,
        Request $request,
        PlayerCharacterAccess $playerAccess,
        CharacterMagicItemRepository $ownedItemRepository,
        CharacterAbilityCalculator $abilityCalculator,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $sessionState = $playerAccess->requireParticipating($accessToken);

        if (
            $sessionState->getGameSession()->getStatus()
            !== GameSession::STATUS_LIVE
        ) {
            return $this->json(
                ['message' => 'Cette session n’est pas ouverte.'],
                Response::HTTP_CONFLICT,
            );
        }

        return $entityManager->wrapInTransaction(function () use ($accessToken, $ownedItemId, $request, $playerAccess, $ownedItemRepository, $abilityCalculator, $entityManager, $sessionState): JsonResponse {
            PlayerCharacterAccess::lockForMutation($entityManager, $sessionState);

            $character = $sessionState->getCharacter();
            $ownedItem = $ownedItemRepository->find($ownedItemId);

            if (
                !$ownedItem instanceof CharacterMagicItem
                || $ownedItem->getCharacter()?->getId() !== $character->getId()
            ) {
                return $this->json(
                    ['message' => 'Objet magique introuvable.'],
                    Response::HTTP_NOT_FOUND,
                );
            }

            try {
                $payload = $request->toArray();
            } catch (JsonException) {
                return $this->json(
                    ['message' => 'Le corps JSON est invalide.'],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            foreach ($character->getMagicItems() as $item) {
                $entityManager->lock($item, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                $entityManager->refresh($item);
            }

            if (array_key_exists('quantityChange', $payload)) {
                $change = $payload['quantityChange'];
                if (count($payload) !== 1 || !is_int($change) || $change === 0
                    || $change < -9999 || $change > 9999 || !$ownedItem->isStackableCustom()
                    || $ownedItem->getQuantity() + $change < 0 || $ownedItem->getQuantity() + $change > 9999) {
                    return $this->json(['message' => 'Variation de quantité invalide pour cet objet.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                if ($change > 0) {
                    $ownedItem->setQuantity($ownedItem->getQuantity() + $change);
                    $entityManager->flush();
                    return $this->json([
                        'ownedItem' => $this->serializeOwnedItem($ownedItem),
                        ...$this->serializeCharacterInventory($character, $abilityCalculator),
                    ]);
                }
                // Reuse the existing removal path, including deletion at zero.
                $payload = ['discardQuantity' => -$change];
            }

            if (array_key_exists('discardQuantity', $payload)) {
                if (count($payload) !== 1 || !is_int($payload['discardQuantity'])
                    || $payload['discardQuantity'] < 1 || $payload['discardQuantity'] > $ownedItem->getQuantity()) {
                    return $this->json(['message' => 'Quantité à retirer invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $remaining = $ownedItem->getQuantity() - $payload['discardQuantity'];
                if ($remaining > 0) {
                    $ownedItem->setQuantity($remaining);
                } else {
                    $character->removeMagicItem($ownedItem);
                    if ($ownedItem->getMagicItem()?->getCategory() === 'spellbook') {
                        $ownedItem->transferTo(null);
                    } else {
                        $entityManager->remove($ownedItem);
                    }
                }
                $this->states->synchronizeHitPointsForCharacter($character);
                $entityManager->flush();
                return $this->json([
                    'ownedItem' => null,
                    ...$this->serializeCharacterInventory($character, $abilityCalculator),
                ]);
            }

            if (array_key_exists('consume', $payload)) {
                if (count($payload) !== 1 || $payload['consume'] !== true) {
                    return $this->json(['message' => 'Action de consommation invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                if ($ownedItem->getMagicItem()?->getCategory() !== 'potion') {
                    return $this->json(['message' => 'Seules les potions peuvent être consommées.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                if ($ownedItem->getQuantity() > 1) {
                    $ownedItem->setQuantity($ownedItem->getQuantity() - 1);
                } else {
                    $character->removeMagicItem($ownedItem);
                    $entityManager->remove($ownedItem);
                }
                $this->states->synchronizeHitPointsForCharacter($character);
                $entityManager->flush();
                return $this->json([
                    'ownedItem' => null,
                    ...$this->serializeCharacterInventory($character, $abilityCalculator),
                ]);
            }

            try {
                $this->applyUpdate(
                    $ownedItem,
                    $character,
                    $payload,
                );
            } catch (\InvalidArgumentException $exception) {
                throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException($exception->getMessage(), $exception);
            }

            $this->states->synchronizeHitPointsForCharacter($character);
            $entityManager->flush();

            return $this->json([
                'ownedItem' => $this->serializeOwnedItem($ownedItem),
                ...$this->serializeCharacterInventory(
                    $character,
                    $abilityCalculator,
                ),
            ]);
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyUpdate(
        CharacterMagicItem $ownedItem,
        Character $character,
        array $payload,
    ): void {
        if (
    $payload === []
    || array_diff(
        array_keys($payload),
        ['equipped', 'attuned', 'chargeChange'],
    )
) {
    throw new \InvalidArgumentException(
        'Propriétés de modification invalides.',
    );
}

        if (array_key_exists('equipped', $payload)) {
            if (!is_bool($payload['equipped'])) {
                throw new \InvalidArgumentException(
                    'La propriété "equipped" doit être un booléen.',
                );
            }

            $this->equipment->equip($character, $ownedItem, $payload['equipped']);
            $this->activeEffects->onEquipmentChanged($character);
        }

        if (array_key_exists('attuned', $payload)) {
            if (!is_bool($payload['attuned'])) {
                throw new \InvalidArgumentException(
                    'La propriété "attuned" doit être un booléen.',
                );
            }

            $shouldBeAttuned = $payload['attuned'];

            if (
                $shouldBeAttuned
                && !$ownedItem->isAttuned()
                && $character->getAttunedMagicItemCount()
                    >= self::ATTUNEMENT_LIMIT
            ) {
                throw new \InvalidArgumentException(
                    'Un personnage ne peut pas être harmonisé avec plus de trois objets.',
                );
            }

            $infusion = $this->infusionEffects->itemProperties($character)[$ownedItem->getId()] ?? null;
            $ownedItem->setAttuned($shouldBeAttuned, $infusion['requiresAttunement'] ?? false);
        }

        if (array_key_exists('chargeChange', $payload)) {
            $chargeChange = filter_var(
                $payload['chargeChange'],
                FILTER_VALIDATE_INT,
            );

            if ($chargeChange === false || $chargeChange === 0) {
                throw new \InvalidArgumentException(
                    'La variation de charges doit être un entier différent de zéro.',
                );
            }

            $maximumCharges = $ownedItem
                ->getMagicItem()
                ?->getMaximumCharges();

            if ($maximumCharges === null) {
                throw new \InvalidArgumentException(
                    'Cet objet ne possède pas de charges.',
                );
            }

            $newCharges = $ownedItem->getCurrentCharges() + $chargeChange;

            if ($newCharges < 0 || $newCharges > $maximumCharges) {
                throw new \InvalidArgumentException(
                    sprintf(
                        'Le nombre de charges doit rester compris entre 0 et %d.',
                        $maximumCharges,
                    ),
                );
            }

            $ownedItem->setCurrentCharges($newCharges);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeCharacterInventory(
        Character $character,
        CharacterAbilityCalculator $abilityCalculator,
    ): array {
        $infusions = $this->infusionEffects->itemProperties($character);
        return [
            'characterId' => $character->getId(),
            'attunedCount' => $character->getAttunedMagicItemCount(),
            'attunementLimit' => self::ATTUNEMENT_LIMIT,
            'ownedItems' => array_map(
                fn (CharacterMagicItem $ownedItem): array =>
                    $this->serializeInfusedItem($ownedItem, $infusions[$ownedItem->getId()] ?? null),
                $character->getMagicItems()->toArray(),
            ),
            'effectiveAbilities' => array_map(
                static fn ($abilityScore): array => $abilityScore->toArray(),
                $abilityCalculator->calculateAll($character),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeInfusedItem(CharacterMagicItem $item, ?array $infusion): array
    {
        $row = $this->serializeOwnedItem($item);
        $row['infusion'] = $infusion;
        $row['magicItem']['requiresAttunement'] = $row['magicItem']['requiresAttunement'] || ($infusion['requiresAttunement'] ?? false);
        return $row;
    }

    private function serializeOwnedItem(
        CharacterMagicItem $ownedItem,
    ): array {
        $magicItem = $ownedItem->getMagicItem();

        return [
            'id' => $ownedItem->getId(),
            'custom' => $magicItem === null,
            'quantityAdjustable' => $ownedItem->isStackableCustom(),
            'quantity' => $ownedItem->getQuantity(),
            'currentCharges' => $ownedItem->getCurrentCharges(),
            'baseWeaponKey' => $ownedItem->getBaseWeaponKey(),
            'attuned' => $ownedItem->isAttuned(),
            'equipped' => $ownedItem->isEquipped(),
            'effectActive' => $ownedItem->isEffectActive(),
            'notes' => $ownedItem->getNotes(),
            'inscribedSpellId' => $ownedItem->getInscribedSpell()?->getId(),
            'inscribedSpellName' => $ownedItem->getInscribedSpell()?->getName(),
            'pactTome' => $ownedItem->getPactOwner() !== null,
            'pactTomeOwnerId' => $ownedItem->getPactOwner()?->getId(),
            'spellbookSpells' => $magicItem?->getCategory() === 'spellbook'
                ? array_merge($this->spellbookLibrary->contents($ownedItem), $this->pactTomes->entries($ownedItem)) : null,
            // Keep the existing inventory view shape; a null ID is not a catalogue entry.
            'magicItem' => [
                'id' => $magicItem?->getId(),
                'name' => $ownedItem->getDisplayName(),
                'description' => $magicItem?->getDescription() ?? $ownedItem->getCustomDescription(),
                'rarity' => $magicItem?->getRarity()?->value,
                'category' => $magicItem?->getCategory() ?? 'other',
                'equippable' => $magicItem?->isEquippable() ?? false,
                'priceCopper' => $magicItem?->getPriceCopper(),
                'weightGrams' => $magicItem?->getWeightGrams(),
                'requiresAttunement' =>
                    $magicItem?->requiresAttunement() ?? false,
                'maximumCharges' =>
                    $magicItem?->getMaximumCharges(),
                'rechargeType' =>
                    $magicItem?->getRechargeType()->value ?? 'none',
                'rechargeFormula' =>
                    $magicItem?->getRechargeFormula(),
                'abilityEffects' => array_map(
                    static fn ($effect): array => [
                        'ability' => $effect->getAbility()->value,
                        'operation' => $effect->getOperation()->value,
                        'value' => $effect->getValue(),
                        'scoreCap' => $effect->getScoreCap(),
                        'maximumIncrease' =>
                            $effect->getMaximumIncrease(),
                    ],
                    $magicItem?->getAbilityEffects()->toArray() ?? [],
                ),
            ],
        ];
    }
}
