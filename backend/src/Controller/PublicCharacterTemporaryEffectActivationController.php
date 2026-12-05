<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{CharacterSessionStateSerializer, CharacterTemporaryEffectActivation, PlayerCharacterAccess};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PublicCharacterTemporaryEffectActivationController extends AbstractController
{
    #[Route('/public/characters/{accessToken}/temporary-effects/{key}', requirements: ['accessToken' => '[a-f0-9]{64}', 'key' => '[a-z][a-z0-9-]+'], methods: ['POST'])]
    public function activate(string $accessToken, string $key, Request $request, PlayerCharacterAccess $access,
        EntityManagerInterface $em, CharacterTemporaryEffectActivation $activation, CharacterSessionStateSerializer $serializer): JsonResponse
    {
        $session = $access->requireParticipating($accessToken);
        $revision = $request->toArray()['revision'] ?? null;
        if (!is_int($revision) || $revision < 1) return $this->json(['message' => 'Révision positive requise.'], 422);
        try {
            return $em->wrapInTransaction(function () use ($session, $revision, $key, $em, $activation, $serializer): JsonResponse {
                PlayerCharacterAccess::lockForMutation($em, $session);
                // Also rejects retries after removal: an old request can never spend another use.
                if ($session->getRevision() !== $revision) throw new ConflictHttpException('Le personnage a été modifié. Rechargez son état.');
                $activation->activate($session, $key);
                $em->flush();
                return $this->json($serializer->serialize($session));
            });
        } catch (\DomainException $exception) {
            return $this->json(['message' => $exception->getMessage()], 422);
        }
    }
}
