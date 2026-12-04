<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Campaign, Character, CharacterAbilityAdjustment};
use App\Enum\{Ability, AbilityAdjustmentOperation, AbilityAdjustmentSource};
use App\Repository\{CharacterRepository, CharacterSessionStateRepository};
use App\Security\Voter\CampaignVoter;
use App\Service\{CharacterProfileSerializer, CharacterSessionStateSynchronizer};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;

#[Route('/campaigns/{campaignId}/characters/{characterId}/ability-adjustments', requirements: ['campaignId' => '\d+', 'characterId' => '\d+'])]
final class CharacterAbilityAdjustmentController extends AbstractController
{
    #[Route('', name: 'api_character_ability_adjustment_create', methods: ['POST'])]
    #[Route('/{adjustmentId}', name: 'api_character_ability_adjustment_update', requirements: ['adjustmentId' => '\d+'], methods: ['PUT', 'DELETE'])]
    public function mutate(
        #[MapEntity(id: 'campaignId')] Campaign $campaign,
        int $characterId,
        Request $request,
        CharacterRepository $characters,
        CharacterSessionStateRepository $sessions,
        CharacterSessionStateSynchronizer $synchronizer,
        CharacterProfileSerializer $serializer,
        EntityManagerInterface $em,
        ?int $adjustmentId = null,
    ): JsonResponse {
        $this->denyAccessUnlessGranted(CampaignVoter::MANAGE, $campaign);
        $character = $characters->findOneBy(['id' => $characterId, 'campaign' => $campaign]);
        if (!$character instanceof Character) {
            return $this->json(['message' => 'Personnage introuvable dans cette campagne.'], 404);
        }
        $adjustment = null;
        if ($adjustmentId !== null) {
            foreach ($character->getAbilityAdjustments() as $candidate) {
                if ($candidate->getId() === $adjustmentId) $adjustment = $candidate;
            }
            if ($adjustment === null) return $this->json(['message' => 'Ajustement introuvable.'], 404);
            if (!$adjustment->isNarrativeIncrease()) {
                return $this->json(['message' => 'Cet ajustement ne peut pas être modifié ou supprimé ici.'], 422);
            }
        }
        try {
            if (!$request->isMethod('DELETE')) {
                $payload = $request->toArray();
                $ability = is_string($payload['ability'] ?? null) ? Ability::tryFrom($payload['ability']) : null;
                if ($ability === null || !is_int($payload['value'] ?? null)
                    || !is_string($payload['label'] ?? null)
                    || (isset($payload['description']) && !is_string($payload['description']))) {
                    return $this->json(['message' => 'Caractéristique, valeur entière et motif requis.'], 422);
                }
                if ($adjustment === null) {
                    // Append after existing adjustments, also after a Doctrine reload.
                    $displayOrder = 0;
                    foreach ($character->getAbilityAdjustments() as $existing) {
                        $displayOrder = max($displayOrder, $existing->getDisplayOrder());
                    }
                    $adjustment = new CharacterAbilityAdjustment($character, $ability, AbilityAdjustmentOperation::Increase,
                        $payload['value'], AbilityAdjustmentSource::Narrative, $payload['label'], displayOrder: $displayOrder);
                }
                $adjustment->updateNarrative($ability, $payload['value'], $payload['label'], $payload['description'] ?? null);
            }
        } catch (\Symfony\Component\HttpFoundation\Exception\JsonException $exception) {
            return $this->json(['message' => 'Le corps JSON est invalide.'], 400);
        } catch (\LogicException $exception) {
            return $this->json(['message' => $exception->getMessage()], 422);
        }

        $em->wrapInTransaction(function () use ($request, $adjustment, $character, $sessions, $synchronizer, $em): void {
            if ($request->isMethod('DELETE')) {
                $character->removeAbilityAdjustment($adjustment);
                $em->remove($adjustment);
            } else {
                $character->addAbilityAdjustment($adjustment);
                $em->persist($adjustment);
            }
            foreach ($sessions->findBy(['character' => $character]) as $session) {
                $em->lock($session, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                $em->refresh($session);
                $state = $session->getState();
                $updated = $synchronizer->synchronizeResources($character, $state);
                if ($updated !== $state) $session->setState($updated);
            }
            $em->flush();
        });
        return $this->json(['character' => $serializer->serialize($character)], $request->isMethod('POST') ? 201 : 200);
    }
}
