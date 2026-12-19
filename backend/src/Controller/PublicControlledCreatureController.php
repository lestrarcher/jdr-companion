<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{ControlledCreatureService, MediaStorageService, PlayerCharacterAccess};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{BinaryFileResponse, JsonResponse, Request};
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/public/characters/{accessToken}/controlled-creatures', requirements: ['accessToken'=>'[a-f0-9]{64}'])]
final class PublicControlledCreatureController extends AbstractController
{
    public function __construct(private readonly PlayerCharacterAccess $access, private readonly ControlledCreatureService $service) {}

    #[Route('', methods: ['GET'])]
    public function list(string $accessToken): JsonResponse
    {
        return $this->json(['groups'=>$this->service->listForPlayer($this->access->requireParticipating($accessToken))]);
    }

    // No player creation endpoint: a manual group must be explicitly attributed by the MJ.
    #[Route('/{groupId}/creatures/{creatureId}/actions', requirements: ['groupId'=>'\d+', 'creatureId'=>'\d+'], methods: ['POST'])]
    public function act(string $accessToken, int $groupId, int $creatureId, Request $request): JsonResponse
    {
        $state = $this->access->requireParticipating($accessToken);
        return $this->json(['group'=>$this->service->actForPlayer($state, $groupId, $creatureId, $this->payload($request))]);
    }

    #[Route('/{groupId}/end', requirements: ['groupId'=>'\d+'], methods: ['POST'])]
    public function end(string $accessToken, int $groupId, Request $request): JsonResponse
    {
        $state = $this->access->requireParticipating($accessToken);
        return $this->json(['group'=>$this->service->endForPlayer($state, $groupId, $this->payload($request))]);
    }

    #[Route('/{groupId}/images/{referenceId}/thumbnail', requirements: ['groupId'=>'\d+', 'referenceId'=>'\d+'], methods: ['GET'])]
    public function image(string $accessToken, int $groupId, int $referenceId, MediaStorageService $storage): BinaryFileResponse
    {
        $filename = $this->service->playerImage($this->access->requireParticipating($accessToken), $groupId, $referenceId);
        try { $path = $storage->beastThumbnail($filename); }
        catch (\InvalidArgumentException|\RuntimeException) { throw $this->createNotFoundException('Illustration indisponible.'); }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type','image/webp');
        $response->headers->set('Cache-Control','private, no-store');
        $response->headers->set('X-Content-Type-Options','nosniff');
        return $response;
    }

    private function payload(Request $request): array
    {
        try { $data = $request->toArray(); }
        catch (JsonException) { throw new BadRequestHttpException('JSON invalide.'); }
        if (array_is_list($data)) throw new BadRequestHttpException('Objet JSON attendu.');
        return $data;
    }
}
