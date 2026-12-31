<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Character;
use App\Entity\CharacterDocument;
use App\Entity\Document;
use App\Service\CharacterDocumentService;
use App\Service\PlayerCharacterAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[Route('/public/characters/{accessToken}/documents', requirements: ['accessToken' => '[a-f0-9]{64}'])]
final class PublicCharacterDocumentController extends AbstractController
{
    public function __construct(
        private readonly PlayerCharacterAccess $access,
        private readonly CharacterDocumentService $documents,
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('', name: 'api_public_character_document_list', methods: ['GET'])]
    public function list(string $accessToken): JsonResponse
    {
        $character = $this->character($accessToken);
        return $this->json(array_map(fn (CharacterDocument $a) => $this->serialize($a), $this->documents->listForPlayer($character)));
    }

    #[Route('/{id}', name: 'api_public_character_document_read', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function read(string $accessToken, int $id): JsonResponse
    {
        return $this->json($this->serialize($this->assignment($this->character($accessToken), $id), true));
    }

    #[Route('', name: 'api_public_character_document_create', methods: ['POST'])]
    public function create(string $accessToken, Request $request): JsonResponse
    {
        $character = $this->character($accessToken);
        $payload = $this->payload($request);
        [$title, $content] = $this->fields($payload, null);
        try {
            $document = $this->documents->createNotebook($character, $title, $content);
        } catch (\InvalidArgumentException $e) {
            throw new UnprocessableEntityHttpException($e->getMessage(), $e);
        }
        return $this->json($this->serialize($this->documents->requirePlayerAssignment($character, $document), true), 201);
    }

    #[Route('/{id}', name: 'api_public_character_document_update', requirements: ['id' => '\\d+'], methods: ['PATCH'])]
    public function update(string $accessToken, int $id, Request $request): JsonResponse
    {
        $character = $this->character($accessToken);
        $assignment = $this->assignment($character, $id);
        $document = $assignment->getDocument();
        if (!$assignment->canEdit()) {
            throw new AccessDeniedHttpException('Document en lecture seule.');
        }
        [$title, $content] = $this->fields($this->payload($request), $document);
        try {
            $this->documents->reviseForPlayer($character, $document, $title, $content);
        } catch (\InvalidArgumentException $e) {
            throw new UnprocessableEntityHttpException($e->getMessage(), $e);
        }
        return $this->json($this->serialize($assignment, true));
    }

    #[Route('/{id}', name: 'api_public_character_document_delete', requirements: ['id' => '\\d+'], methods: ['DELETE'])]
    public function delete(string $accessToken, int $id): JsonResponse
    {
        $character = $this->character($accessToken);
        $document = $this->assignment($character, $id)->getDocument();
        try {
            $this->documents->deleteNotebook($character, $document);
        } catch (AccessDeniedException $e) {
            throw new AccessDeniedHttpException($e->getMessage());
        }
        return new JsonResponse(null, 204);
    }

    private function character(string $token): Character
    {
        return $this->access->requireParticipating($token)->getCharacter();
    }

    private function assignment(Character $character, int $id): CharacterDocument
    {
        $document = $this->em->find(Document::class, $id);
        if (!$document) {
            throw new NotFoundHttpException('Document inaccessible.');
        }
        try {
            return $this->documents->requirePlayerAssignment($character, $document);
        } catch (AccessDeniedException $e) {
            throw new NotFoundHttpException('Document inaccessible.');
        }
    }

    private function payload(Request $request): array
    {
        try {
            $payload = $request->toArray();
        } catch (JsonException $e) {
            throw new BadRequestHttpException('Le corps JSON est invalide.', $e);
        }
        if (array_diff(array_keys($payload), ['title', 'content'])) {
            throw new UnprocessableEntityHttpException('Seuls le titre et le contenu sont modifiables.');
        }
        return $payload;
    }

    private function fields(array $payload, ?Document $document): array
    {
        $title = array_key_exists('title', $payload) ? $payload['title'] : $document?->getTitle();
        $content = array_key_exists('content', $payload) ? $payload['content'] : ($document?->getContent() ?? '');
        if (!is_string($title) || !is_string($content)) {
            throw new UnprocessableEntityHttpException('Titre ou contenu invalide.');
        }
        return [$title, $content];
    }

    private function serialize(CharacterDocument $assignment, bool $includeContent = false): array
    {
        $document = $assignment->getDocument();
        $personal = $document->getCreatedByCharacter() === $assignment->getCharacter();
        $result = [
            'id' => $document->getId(),
            'title' => $document->getTitle(),
            'type' => $document->getType(),
            'canEdit' => $assignment->canEdit(),
            'canDelete' => $personal && $assignment->canEdit() && $document->getType() === 'notebook',
            'isPersonal' => $personal,
            'createdAt' => $document->getCreatedAt()->format(DATE_ATOM),
            'updatedAt' => $document->getUpdatedAt()->format(DATE_ATOM),
        ];
        if ($includeContent) {
            $result['content'] = $document->getContent();
        }
        return $result;
    }
}
