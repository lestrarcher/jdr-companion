<?php
declare(strict_types=1);
namespace App\Controller;

use App\Entity\CharacterSessionState;
use App\Repository\{CharacterSessionStateRepository, GameSessionRepository};
use App\Security\Voter\CampaignVoter;
use App\Service\{CharacterConcentration, CharacterSessionStateSerializer, PlayerCharacterAccess};
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class CharacterConcentrationController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em,
        private readonly CharacterConcentration $concentration, private readonly CharacterSessionStateSerializer $serializer) {}

    #[Route('/public/characters/{accessToken}/concentration/{concentrationId}', requirements: ['accessToken'=>'[a-f0-9]{64}', 'concentrationId'=>'[a-f0-9-]{36}'], methods: ['DELETE'])]
    public function player(string $accessToken, string $concentrationId, PlayerCharacterAccess $access): JsonResponse
    {
        return $this->terminate($access->requireParticipating($accessToken), $concentrationId, false);
    }

    #[Route('/sessions/{sessionId}/characters/{characterId}/concentration/{concentrationId}', requirements: ['sessionId'=>'\d+', 'characterId'=>'\d+', 'concentrationId'=>'[a-f0-9-]{36}'], methods: ['DELETE'])]
    public function gm(int $sessionId, int $characterId, string $concentrationId,
        GameSessionRepository $sessions, CharacterSessionStateRepository $states): JsonResponse
    {
        $session = $sessions->find($sessionId);
        if ($session === null) throw $this->createNotFoundException('Session introuvable.');
        $this->denyAccessUnlessGranted(CampaignVoter::MANAGE, $session->getCampaign());
        $state = $states->findOneBy(['gameSession'=>$session, 'character'=>$characterId]);
        if ($state === null || $state->getCharacter()->getCampaign()->getId() !== $session->getCampaign()->getId()) {
            throw $this->createNotFoundException('Personnage absent de cette session.');
        }
        return $this->terminate($state, $concentrationId, true);
    }

    private function terminate(CharacterSessionState $state, string $id, bool $gm): JsonResponse
    {
        return $this->em->wrapInTransaction(function () use ($state, $id, $gm): JsonResponse {
            if ($gm) {
                $this->em->lock($state->getCharacter(), LockMode::PESSIMISTIC_WRITE);
                $this->em->refresh($state->getCharacter());
                $this->em->lock($state, LockMode::PESSIMISTIC_WRITE);
                $this->em->refresh($state);
            } else {
                PlayerCharacterAccess::lockForMutation($this->em, $state);
            }
            $this->concentration->end($state, $id);
            $this->em->flush();
            return $this->json($this->serializer->serialize($state, $gm));
        });
    }
}
