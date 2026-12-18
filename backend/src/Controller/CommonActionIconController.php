<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{CommonActionIconCatalogue, SpellCatalogue};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;

final class CommonActionIconController extends AbstractController
{
    // Public player links need only presentation metadata, no account data.
    #[Route('/public/reference/common-action-icons', methods: ['GET'])]
    public function list(CommonActionIconCatalogue $catalogue): JsonResponse
    {
        return $this->json(['items'=>$catalogue->all()]);
    }

    #[Route('/reference/common-action-icons/{key}', requirements: ['key'=>'[a-z0-9-]+'], methods: ['PATCH'])]
    public function update(string $key, Request $request, CommonActionIconCatalogue $catalogue): JsonResponse
    {
        $this->denyAccessUnlessGranted(SpellCatalogue::ADMIN_ROLE);
        $data = $request->toArray();
        if (array_keys($data) !== ['iconId']) return $this->json(['message'=>'Seule l’icône peut être modifiée.'], 422);
        return $this->json(['item'=>$catalogue->set($key, $data['iconId'])]);
    }
}
