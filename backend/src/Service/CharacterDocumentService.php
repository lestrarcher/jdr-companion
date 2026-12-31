<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Campaign;
use App\Entity\Character;
use App\Entity\CharacterDocument;
use App\Entity\Document;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** MJ methods require CAMPAIGN_MANAGE authorization by the caller. */
final readonly class CharacterDocumentService
{
    public function __construct(private EntityManagerInterface $em) {}

    public function listForPlayer(Character $character): array
    {
        return $this->em->createQueryBuilder()->select('a', 'd')
            ->from(CharacterDocument::class, 'a')->join('a.document', 'd')
            ->where('a.character = :character')->andWhere('d.campaign = :campaign')
            ->setParameter('character', $character)->setParameter('campaign', $character->getCampaign())
            ->orderBy('d.title', 'ASC')->addOrderBy('d.id', 'ASC')->getQuery()->getResult();
    }

    public function listForCampaign(Campaign $campaign): array
    {
        return $this->em->getRepository(Document::class)->findBy(['campaign' => $campaign], ['title' => 'ASC', 'id' => 'ASC']);
    }

    public function requirePlayerAssignment(Character $character, Document $document, bool $edit = false): CharacterDocument
    {
        $this->requireCampaign($character->getCampaign(), $document);
        $assignment = $this->findAssignment($character, $document);
        if (!$assignment || ($edit && !$assignment->canEdit())) {
            throw new AccessDeniedException('Document inaccessible.');
        }
        return $assignment;
    }

    public function createNotebook(Character $character, string $title, string $content = ''): Document
    {
        $document = new Document($character->getCampaign(), $title, 'notebook', $content, $character);
        $this->em->persist($document);
        $this->em->persist(new CharacterDocument($document, $character, true));
        $this->em->flush();
        return $document;
    }

    public function reviseForPlayer(Character $character, Document $document, string $title, string $content): void
    {
        $this->requirePlayerAssignment($character, $document, true);
        $document->revise($title, $document->getType(), $content);
        $this->em->flush();
    }

    public function deleteNotebook(Character $character, Document $document): void
    {
        $this->requirePlayerAssignment($character, $document, true);
        if ($document->getCreatedByCharacter() !== $character || $document->getType() !== 'notebook') {
            throw new AccessDeniedException('Seul le créateur peut supprimer son carnet.');
        }
        $this->em->remove($document);
        $this->em->flush();
    }

    public function createForCampaign(Campaign $campaign, string $title, string $type, string $content = ''): Document
    {
        $document = new Document($campaign, $title, $type, $content);
        $this->em->persist($document);
        $this->em->flush();
        return $document;
    }

    public function reviseForCampaign(Campaign $campaign, Document $document, string $title, string $type, string $content): void
    {
        $this->requireCampaign($campaign, $document);
        $document->revise($title, $type, $content);
        $this->em->flush();
    }

    public function deleteForCampaign(Campaign $campaign, Document $document): void
    {
        $this->requireCampaign($campaign, $document);
        $this->em->remove($document);
        $this->em->flush();
    }

    public function assign(Campaign $campaign, Document $document, Character $character, bool $canEdit = false): CharacterDocument
    {
        $this->requireCampaign($campaign, $document);
        $this->requireCampaign($character->getCampaign(), $document);
        if ($document->getCreatedByCharacter() === $character && !$canEdit) {
            throw new \InvalidArgumentException('Le créateur conserve ses droits de modification.');
        }
        $assignment = $this->findAssignment($character, $document);
        if ($assignment) {
            $assignment->setCanEdit($canEdit);
        } else {
            $assignment = new CharacterDocument($document, $character, $canEdit);
            $this->em->persist($assignment);
        }
        $this->em->flush();
        return $assignment;
    }

    public function revoke(Campaign $campaign, Document $document, Character $character): void
    {
        $this->requireCampaign($campaign, $document);
        $this->requireCampaign($character->getCampaign(), $document);
        if ($document->getCreatedByCharacter() === $character) {
            throw new \InvalidArgumentException('Le créateur conserve son carnet.');
        }
        $assignment = $this->findAssignment($character, $document);
        if ($assignment) {
            $this->em->remove($assignment);
            $this->em->flush();
        }
    }

    private function findAssignment(Character $character, Document $document): ?CharacterDocument
    {
        return $this->em->getRepository(CharacterDocument::class)->findOneBy(['character' => $character, 'document' => $document]);
    }

    private function requireCampaign(Campaign $campaign, Document $document): void
    {
        if ($document->getCampaign() !== $campaign) {
            throw new AccessDeniedException('Document inaccessible.');
        }
    }
}
