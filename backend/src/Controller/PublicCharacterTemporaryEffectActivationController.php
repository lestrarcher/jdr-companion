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
        $data = $request->toArray();
        $revision = $data['revision'] ?? null;
        if (!is_int($revision) || $revision < 1) return $this->json(['message' => 'Révision positive requise.'], 422);
        if (array_diff(array_keys($data), ['revision', 'targetCharacterId', 'checksConfirmed'])
            || (array_key_exists('targetCharacterId', $data) && (!is_int($data['targetCharacterId']) || $data['targetCharacterId'] < 1))
            || (array_key_exists('checksConfirmed', $data) && !is_bool($data['checksConfirmed']))) return $this->json(['message'=>'Paramètres d’attribution invalides.'], 422);
        $target = null;
        if (isset($data['targetCharacterId'])) {
            $target = $em->getRepository(\App\Entity\CharacterSessionState::class)->findOneBy(['gameSession'=>$session->getGameSession(), 'character'=>$data['targetCharacterId']]);
            if ($target === null || !$target->isParticipating()) return $this->json(['message'=>'Bénéficiaire indisponible dans cette session.'], 422);
        }
        try {
            return $em->wrapInTransaction(function () use ($session, $target, $data, $revision, $key, $em, $activation, $serializer): JsonResponse {
                // Same global character order as spell casts: protects crossed grants and non-stacking.
                if ($target !== null) $em->getConnection()->executeQuery('SELECT id FROM character WHERE id IN (?) ORDER BY id FOR UPDATE',
                    [array_unique([$session->getCharacter()->getId(), $target->getCharacter()->getId()])], [\Doctrine\DBAL\ArrayParameterType::INTEGER])->fetchFirstColumn();
                PlayerCharacterAccess::lockForMutation($em, $session);
                if ($target !== null && $target !== $session) {
                    $em->refresh($target->getCharacter());
                    $em->lock($target, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE); $em->refresh($target);
                }
                // Also rejects retries after removal: an old request can never spend another use.
                if ($session->getRevision() !== $revision) throw new ConflictHttpException('Le personnage a été modifié. Rechargez son état.');
                $activation->activate($session, $key, $target, $data['checksConfirmed'] ?? false);
                $em->flush();
                return $this->json($serializer->serialize($session));
            });
        } catch (\DomainException $exception) {
            return $this->json(['message' => $exception->getMessage()], 422);
        }
    }
}
