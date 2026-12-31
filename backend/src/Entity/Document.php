<?php

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'document')]
class Document
{
    public const TYPES = ['book', 'notebook', 'note', 'contract'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Campaign::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Campaign $campaign;

    #[ORM\ManyToOne(targetEntity: Character::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Character $createdByCharacter;

    #[ORM\Column(length: 200)]
    private string $title;

    #[ORM\Column(length: 20)]
    private string $type;

    #[ORM\Column(type: 'text')]
    private string $content;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    #[ORM\Column]
    private DateTimeImmutable $updatedAt;

    public function __construct(Campaign $campaign, string $title, string $type, string $content = '', ?Character $createdByCharacter = null)
    {
        if ($createdByCharacter !== null && $createdByCharacter->getCampaign() !== $campaign) {
            throw new \InvalidArgumentException('Le créateur doit appartenir à la campagne.');
        }
        if ($createdByCharacter !== null && $type !== 'notebook') {
            throw new \InvalidArgumentException('Un joueur ne peut créer que des carnets.');
        }
        $this->campaign = $campaign;
        $this->createdByCharacter = $createdByCharacter;
        $this->createdAt = new DateTimeImmutable();
        $this->revise($title, $type, $content);
    }

    public function revise(string $title, string $type, string $content): void
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 200) {
            throw new \InvalidArgumentException('Le titre doit contenir entre 1 et 200 caractères.');
        }
        if (!in_array($type, self::TYPES, true) || ($this->createdByCharacter !== null && $type !== 'notebook')) {
            throw new \InvalidArgumentException('Type de document invalide.');
        }
        if (strlen($content) > 262144) {
            throw new \InvalidArgumentException('Le contenu dépasse 256 Kio.');
        }
        $this->title = $title;
        $this->type = $type;
        $this->content = $content;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCampaign(): Campaign { return $this->campaign; }
    public function getCreatedByCharacter(): ?Character { return $this->createdByCharacter; }
    public function getTitle(): string { return $this->title; }
    public function getType(): string { return $this->type; }
    public function getContent(): string { return $this->content; }
    public function getCreatedAt(): DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): DateTimeImmutable { return $this->updatedAt; }
}
