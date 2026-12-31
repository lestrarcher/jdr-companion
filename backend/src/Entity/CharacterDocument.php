<?php

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'character_document')]
#[ORM\UniqueConstraint(name: 'uniq_character_document', columns: ['character_id', 'document_id'])]
class CharacterDocument
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Document $document;

    #[ORM\ManyToOne(targetEntity: Character::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Character $character;

    #[ORM\Column]
    private bool $canEdit;

    #[ORM\Column]
    private DateTimeImmutable $assignedAt;

    public function __construct(Document $document, Character $character, bool $canEdit = false)
    {
        if ($document->getCampaign() !== $character->getCampaign()) {
            throw new \InvalidArgumentException('Le document et le personnage doivent appartenir à la même campagne.');
        }
        $this->document = $document;
        $this->character = $character;
        $this->setCanEdit($canEdit);
        $this->assignedAt = new DateTimeImmutable();
    }

    public function setCanEdit(bool $canEdit): void
    {
        if (!$canEdit && $this->document->getCreatedByCharacter() === $this->character) {
            throw new \InvalidArgumentException('Le créateur conserve le droit de modification.');
        }
        $this->canEdit = $canEdit;
    }

    public function getId(): ?int { return $this->id; }
    public function getDocument(): Document { return $this->document; }
    public function getCharacter(): Character { return $this->character; }
    public function canEdit(): bool { return $this->canEdit; }
    public function getAssignedAt(): DateTimeImmutable { return $this->assignedAt; }
}
