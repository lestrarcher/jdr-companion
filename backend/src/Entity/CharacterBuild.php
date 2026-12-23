<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Build metadata only: construction data still belongs to Character. */
#[ORM\Entity]
#[ORM\Table(name: 'character_build')]
class CharacterBuild
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_READY = 'ready';
    public const STATUS_ARCHIVED = 'archived';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'builds')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Character $character;

    #[ORM\Column(length: 100)]
    private string $name;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $portraitUrl;

    #[ORM\Column(length: 20)]
    private string $status = self::STATUS_READY;

    #[ORM\Version]
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $revision = 1;

    public function __construct(Character $character, string $name, ?string $portraitUrl = null)
    {
        $this->character = $character;
        $this->setName($name);
        $this->portraitUrl = $portraitUrl;
        $character->addBuild($this);
    }

    public function getId(): ?int { return $this->id; }
    public function getCharacter(): Character { return $this->character; }
    public function getName(): string { return $this->name; }
    public function getPortraitUrl(): ?string { return $this->portraitUrl; }
    public function getStatus(): string { return $this->status; }
    public function getRevision(): int { return $this->revision; }

    public function setName(string $name): void
    {
        if (trim($name) === '' || mb_strlen($name) > 100) {
            throw new \InvalidArgumentException('Le nom du build doit contenir entre 1 et 100 caractères.');
        }
        $this->name = $name;
    }

    public function setPortraitUrl(?string $portraitUrl): void
    {
        $this->portraitUrl = $portraitUrl;
    }

    public function setStatus(string $status): void
    {
        if (!in_array($status, [self::STATUS_DRAFT, self::STATUS_READY, self::STATUS_ARCHIVED], true)) {
            throw new \InvalidArgumentException('Statut de build invalide.');
        }
        $this->status = $status;
    }
}
