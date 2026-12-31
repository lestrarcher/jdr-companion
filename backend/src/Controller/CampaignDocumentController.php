<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Campaign;
use App\Entity\Character;
use App\Entity\CharacterDocument;
use App\Entity\Document;
use App\Security\Voter\CampaignVoter;
use App\Service\CharacterDocumentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/campaigns/{campaignId}/documents', requirements: ['campaignId' => '\d+'])]
final class CampaignDocumentController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CharacterDocumentService $documents,
    ) {}

    #[Route('', name: 'api_campaign_document_list', methods: ['GET'])]
    public function list(int $campaignId): JsonResponse
    {
        $campaign = $this->campaign($campaignId);
        return $this->json(array_map(fn (Document $d) => $this->serialize($d), $this->documents->listForCampaign($campaign)));
    }

    #[Route('/{id}', name: 'api_campaign_document_read', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function read(int $campaignId, int $id): JsonResponse
    {
        return $this->json($this->serialize($this->document($this->campaign($campaignId), $id), true));
    }

    #[Route('', name: 'api_campaign_document_create', methods: ['POST'])]
    public function create(int $campaignId, Request $request): JsonResponse
    {
        $campaign = $this->campaign($campaignId);
        [$title, $type, $content] = $this->fields($request);
        try {
            $document = $this->documents->createForCampaign($campaign, $title, $type, $content);
        } catch (\InvalidArgumentException $e) {
            throw new UnprocessableEntityHttpException($e->getMessage(), $e);
        }
        return $this->json($this->serialize($document, true), 201);
    }

    #[Route('/{id}', name: 'api_campaign_document_update', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function update(int $campaignId, int $id, Request $request): JsonResponse
    {
        $campaign = $this->campaign($campaignId);
        $document = $this->document($campaign, $id);
        [$title, $type, $content] = $this->fields($request, $document);
        try {
            $this->documents->reviseForCampaign($campaign, $document, $title, $type, $content);
        } catch (\InvalidArgumentException $e) {
            throw new UnprocessableEntityHttpException($e->getMessage(), $e);
        }
        return $this->json($this->serialize($document, true));
    }

    #[Route('/{id}', name: 'api_campaign_document_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $campaignId, int $id): JsonResponse
    {
        $campaign = $this->campaign($campaignId);
        $this->documents->deleteForCampaign($campaign, $this->document($campaign, $id));
        return new JsonResponse(null, 204);
    }

    #[Route('/{id}/assignments/{characterId}', name: 'api_campaign_document_assign', requirements: ['id' => '\d+', 'characterId' => '\d+'], methods: ['PUT'])]
    public function assign(int $campaignId, int $id, int $characterId, Request $request): JsonResponse
    {
        $campaign = $this->campaign($campaignId);
        $document = $this->document($campaign, $id);
        $character = $this->character($campaign, $characterId);
        $payload = $this->payload($request, ['canEdit']);
        if (!is_bool($payload['canEdit'] ?? null)) {
            throw new UnprocessableEntityHttpException('canEdit doit être un booléen.');
        }
        try {
            $assignment = $this->documents->assign($campaign, $document, $character, $payload['canEdit']);
        } catch (\InvalidArgumentException $e) {
            throw new UnprocessableEntityHttpException($e->getMessage(), $e);
        }
        return $this->json($this->serializeAssignment($assignment));
    }

    #[Route('/{id}/assignments/{characterId}', name: 'api_campaign_document_revoke', requirements: ['id' => '\d+', 'characterId' => '\d+'], methods: ['DELETE'])]
    public function revoke(int $campaignId, int $id, int $characterId): JsonResponse
    {
        $campaign = $this->campaign($campaignId);
        try {
            $this->documents->revoke($campaign, $this->document($campaign, $id), $this->character($campaign, $characterId));
        } catch (\InvalidArgumentException $e) {
            throw new UnprocessableEntityHttpException($e->getMessage(), $e);
        }
        return new JsonResponse(null, 204);
    }

    private function campaign(int $id): Campaign
    {
        $campaign = $this->em->find(Campaign::class, $id);
        if (!$campaign instanceof Campaign) {
            throw $this->createNotFoundException('Campagne introuvable.');
        }
        $this->denyAccessUnlessGranted(CampaignVoter::MANAGE, $campaign);
        return $campaign;
    }

    private function document(Campaign $campaign, int $id): Document
    {
        $document = $this->em->getRepository(Document::class)->findOneBy(['id' => $id, 'campaign' => $campaign]);
        if (!$document instanceof Document) {
            throw $this->createNotFoundException('Document introuvable.');
        }
        return $document;
    }

    private function character(Campaign $campaign, int $id): Character
    {
        $character = $this->em->getRepository(Character::class)->findOneBy(['id' => $id, 'campaign' => $campaign]);
        if (!$character instanceof Character) {
            throw $this->createNotFoundException('Personnage introuvable.');
        }
        return $character;
    }

    private function payload(Request $request, array $allowed): array
    {
        try {
            $payload = $request->toArray();
        } catch (JsonException $e) {
            throw new BadRequestHttpException('Le corps JSON est invalide.', $e);
        }
        if (array_diff(array_keys($payload), $allowed)) {
            throw new UnprocessableEntityHttpException('Champ non autorisé.');
        }
        return $payload;
    }

    private function fields(Request $request, ?Document $document = null): array
    {
        $payload = $this->payload($request, ['title', 'type', 'content']);
        $title = array_key_exists('title', $payload) ? $payload['title'] : $document?->getTitle();
        $type = array_key_exists('type', $payload) ? $payload['type'] : $document?->getType();
        $content = array_key_exists('content', $payload) ? $payload['content'] : ($document?->getContent() ?? '');
        if (!is_string($title) || !is_string($type) || !is_string($content)) {
            throw new UnprocessableEntityHttpException('Titre, type ou contenu invalide.');
        }
        return [$title, $type, $content];
    }

    private function serialize(Document $document, bool $detail = false): array
    {
        $result = [
            'id' => $document->getId(),
            'title' => $document->getTitle(),
            'type' => $document->getType(),
            'createdByCharacterId' => $document->getCreatedByCharacter()?->getId(),
            'createdAt' => $document->getCreatedAt()->format(DATE_ATOM),
            'updatedAt' => $document->getUpdatedAt()->format(DATE_ATOM),
            'recipientCount' => $this->em->getRepository(CharacterDocument::class)->count(['document' => $document]),
        ];
        if ($detail) {
            $result['content'] = $document->getContent();
            $assignments = $this->em->createQueryBuilder()->select('a', 'c')
                ->from(CharacterDocument::class, 'a')->join('a.character', 'c')
                ->where('a.document = :document')->andWhere('c.campaign = :campaign')
                ->setParameter('document', $document)->setParameter('campaign', $document->getCampaign())
                ->orderBy('c.name', 'ASC')->addOrderBy('c.id', 'ASC')->getQuery()->getResult();
            $result['assignments'] = array_map(fn (CharacterDocument $a) => $this->serializeAssignment($a), $assignments);
        }
        return $result;
    }

    private function serializeAssignment(CharacterDocument $assignment): array
    {
        return [
            'characterId' => $assignment->getCharacter()->getId(),
            'characterName' => $assignment->getCharacter()->getName(),
            'canEdit' => $assignment->canEdit(),
            'assignedAt' => $assignment->getAssignedAt()->format(DATE_ATOM),
        ];
    }
}
