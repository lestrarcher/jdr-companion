<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\PlayerCharacterAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;

final class PublicResourceSlotController extends AbstractController
{
    #[Route('/public/characters/{accessToken}/resource-slot', requirements: ['accessToken' => '[a-f0-9]{64}'], methods: ['POST'])]
    public function spend(string $accessToken, Request $request, PlayerCharacterAccess $access, EntityManagerInterface $em, \App\Service\CharacterResourceResolver $resolver, \App\Service\CharacterSessionStateSerializer $serializer, \App\Service\CharacterSpellSlotStateService $slots): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        $id = is_array($payload) ? ($payload['slotId'] ?? null) : null;
        $power = is_array($payload) ? ($payload['resourceId'] ?? null) : null;
        if (!is_string($power) || !is_string($id) || !preg_match('/^spell-slot-[1-9]$/D', $id)) {
            return $this->json(['message' => 'Emplacement invalide.'], 400);
        }
        $session = $access->requireParticipating($accessToken);
        try {
            $em->wrapInTransaction(function () use ($em, $session, $id, $power, $resolver, $slots, $payload): void {
                PlayerCharacterAccess::lockForMutation($em, $session);
                if (($payload['revision'] ?? null) !== $session->getRevision()) {
                    throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException('État du personnage modifié.');
                }
                $resources = $resolver->resolve($session->getCharacter(), \App\Service\CharacterSessionStateSynchronizer::extractProgressionValues($session->getState()));
                if (!isset($resources[$power]) || $resources[$power]->getDefinition()->getConsumptionType() !== 'spell-slot') {
                    throw new \DomainException('Pouvoir indisponible.');
                }
                $state = $session->getState();
                if (($slots->effectiveMaximums($session->getCharacter(), $state)[(int) substr($id, -1)] ?? 0) < 1) {
                    throw new \DomainException('Emplacement indisponible.');
                }
                $indices = [];
                foreach ($state['resources'] ?? [] as $index => $resource) {
                    if (is_array($resource) && ($resource['id'] ?? null) === $id) $indices[] = $index;
                }
                if (count($indices) !== 1) throw new \DomainException('Emplacement indisponible.');
                $index = $indices[0];
                $remaining = $state['resources'][$index]['currentValue'] ?? null;
                if (!is_int($remaining) || $remaining < 1) throw new \DomainException('Aucun emplacement restant.');
                $state['resources'][$index]['currentValue'] = $remaining - 1;
                $session->setState($state);
                $em->flush();
            });
        } catch (\DomainException $e) {
            return $this->json(['message' => $e->getMessage()], 422);
        }
        return $this->json($serializer->serialize($session));
    }
}
