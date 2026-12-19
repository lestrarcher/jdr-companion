<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Character;
use App\Repository\CharacterRepository;
use App\Security\Voter\CampaignVoter;
use App\Service\ControlledCreatureService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/characters/{characterId}/controlled-creatures', requirements: ['characterId'=>'\d+'])]
final class ControlledCreatureAdminController extends AbstractController
{
    public function __construct(private readonly CharacterRepository $characters, private readonly ControlledCreatureService $service) {}

    #[Route('', methods: ['GET'])]
    public function list(int $characterId): JsonResponse
    {
        return $this->json(['groups'=>$this->service->listForGm($this->character($characterId))]);
    }

    #[Route('/references', methods: ['GET'])]
    public function references(int $characterId): JsonResponse
    {
        return $this->json(['references'=>$this->service->referenceOptions($this->character($characterId))]);
    }

    #[Route('', methods: ['POST'])]
    public function create(int $characterId, Request $request): JsonResponse
    {
        $character = $this->character($characterId);
        $result = $this->service->createManual($character, $this->payload($request));
        return $this->json($result, $result['replayed'] ? 200 : 201);
    }

    #[Route('/{groupId}/creatures/{creatureId}/actions', requirements: ['groupId'=>'\d+', 'creatureId'=>'\d+'], methods: ['POST'])]
    public function act(int $characterId, int $groupId, int $creatureId, Request $request): JsonResponse
    {
        $character = $this->character($characterId);
        return $this->json(['group'=>$this->service->actForGm($character, $groupId, $creatureId, $this->payload($request))]);
    }

    #[Route('/{groupId}/end', requirements: ['groupId'=>'\d+'], methods: ['POST'])]
    public function end(int $characterId, int $groupId, Request $request): JsonResponse
    {
        $character = $this->character($characterId);
        return $this->json(['group'=>$this->service->endForGm($character, $groupId, $this->payload($request))]);
    }

    private function character(int $id): Character
    {
        $character = $this->characters->find($id) ?? throw $this->createNotFoundException('Personnage indisponible.');
        $this->denyAccessUnlessGranted(CampaignVoter::MANAGE, $character->getCampaign());
        return $character;
    }

    private function payload(Request $request): array
    {
        try { $data = $request->toArray(); }
        catch (JsonException) { throw new BadRequestHttpException('JSON invalide.'); }
        if (array_is_list($data)) throw new BadRequestHttpException('Objet JSON attendu.');
        return $data;
    }
}
