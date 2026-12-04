<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{CharacterActiveEffectService, CharacterSessionStateSerializer, PlayerCharacterAccess};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class PublicCharacterActiveEffectController extends AbstractController
{
    #[Route('/public/characters/{accessToken}/active-effects/{effectId}', name: 'api_public_character_active_effect_remove',
        requirements: ['accessToken' => '[a-f0-9]{64}', 'effectId' => '\d+'], methods: ['DELETE'])]
    public function remove(string $accessToken, int $effectId, PlayerCharacterAccess $access,
        CharacterActiveEffectService $effects, CharacterSessionStateSerializer $serializer, EntityManagerInterface $em): JsonResponse
    {
        $state = $access->requireParticipating($accessToken);
        return $em->wrapInTransaction(function () use ($em, $state, $effectId, $effects, $serializer): JsonResponse {
            PlayerCharacterAccess::lockForMutation($em, $state);
            try {
                $effects->remove($state, $effectId);
            } catch (\DomainException $error) {
                throw new UnprocessableEntityHttpException($error->getMessage(), $error);
            }
            $em->flush();
            return $this->json($serializer->serialize($state));
        });
    }
}
