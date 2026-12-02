<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\CharacterProgression;
use App\Entity\GameSession;
use App\Security\Voter\CampaignVoter;
use App\Service\PlayerCharacterAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class ProgressionNotesController extends AbstractController
{
    #[Route('/public/characters/{accessToken}/progressions/{definitionId}/notes', requirements: ['accessToken' => '[a-f0-9]{64}', 'definitionId' => '\d+'], methods: ['PATCH'])]
    public function player(string $accessToken, int $definitionId, Request $request, PlayerCharacterAccess $access, EntityManagerInterface $em): JsonResponse
    {
        $state = $access->requireParticipating($accessToken);
        if ($state->getGameSession()->getStatus() !== GameSession::STATUS_LIVE) {
            return $this->json(['message' => 'Cette session n’est pas ouverte.'], 409);
        }
        foreach ($state->getCharacter()->getProgressions() as $progression) {
            if ($progression->getProgressionDefinition()->getId() === $definitionId) {
                return $this->save($progression, $request, $em);
            }
        }
        throw $this->createNotFoundException('Progression introuvable.');
    }

    #[Route('/character-progressions/{id}/notes', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function manager(CharacterProgression $progression, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->denyAccessUnlessGranted(CampaignVoter::MANAGE, $progression->getCharacter()->getCampaign());
        return $this->save($progression, $request, $em);
    }

    private function save(CharacterProgression $progression, Request $request, EntityManagerInterface $em): JsonResponse
    {
        try { $payload = $request->toArray(); }
        catch (\JsonException) { return $this->json(['message' => 'JSON invalide.'], 400); }
        if (!is_string($payload['playerNotes'] ?? null)) {
            return $this->json(['message' => 'Notes invalides.'], 400);
        }
        $progression->setPlayerNotes($payload['playerNotes']);
        $em->flush();
        return $this->json(['playerNotes' => $progression->getPlayerNotes()]);
    }
}
