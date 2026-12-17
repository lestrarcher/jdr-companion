<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\MagicItem;
use App\Enum\ReferenceOrigin;
use App\Repository\CampaignRepository;
use App\Security\Voter\CampaignVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;

/** Configuration API only: never invoked by imports or migrations. */
final class MagicItemRollModifierController extends AbstractController
{
    #[Route('/campaigns/{campaignId}/magic-items/{itemId}/roll-modifiers', name: 'api_campaign_item_roll_modifiers', requirements: ['campaignId' => '\d+', 'itemId' => '\d+'], methods: ['PUT'])]
    public function campaign(int $campaignId, int $itemId, Request $request, CampaignRepository $campaigns, EntityManagerInterface $em): JsonResponse
    {
        $campaign = $campaigns->find($campaignId) ?? throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted(CampaignVoter::MANAGE, $campaign);
        $item = $em->find(MagicItem::class, $itemId);
        if (!$item || $item->getOrigin() !== ReferenceOrigin::Custom || $item->getOwner()?->getId() !== $campaign->getOwner()->getId() || $item->getCampaign()?->getId() !== $campaign->getId()) throw $this->createNotFoundException();
        return $this->configure($item, $request, $em);
    }

    #[Route('/dnd/items/{itemId}/roll-modifiers', name: 'api_reference_item_roll_modifiers', requirements: ['itemId' => '\d+'], methods: ['PUT'])]
    public function reference(int $itemId, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_REFERENCE_ADMIN');
        $item = $em->find(MagicItem::class, $itemId);
        if (!$item || $item->getOrigin() !== ReferenceOrigin::Official || $item->getOwner() !== null || $item->getCampaign() !== null) {
            throw $this->createNotFoundException();
        }
        return $this->configure($item, $request, $em);
    }

    private function configure(MagicItem $item, Request $request, EntityManagerInterface $em): JsonResponse
    {
        try { $payload = $request->toArray(); } catch (\Symfony\Component\HttpFoundation\Exception\JsonException) {
            return $this->json(['message' => 'Objet JSON requis.'], 400);
        }
        if (array_keys($payload) !== ['rollModifiers'] || !is_array($payload['rollModifiers'])) {
            return $this->json(['message' => 'Seul rollModifiers (liste) est accepté.'], 422);
        }
        try { $item->configureRollModifiers($payload['rollModifiers']); } catch (\InvalidArgumentException $error) {
            return $this->json(['message' => $error->getMessage()], 422);
        }
        $em->flush();
        return $this->json(['id' => $item->getId(), 'rollModifiers' => $item->getRollModifiers()]);
    }
}
