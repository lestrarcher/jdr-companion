<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\Ability;
use Doctrine\Common\Collections\{ArrayCollection, Collection};
use Doctrine\ORM\Mapping as ORM;

/** Identity, base scores and background; other construction data remains on Character. */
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

    #[ORM\ManyToOne(targetEntity: CharacterBackground::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CharacterBackground $background = null;

    /** @var Collection<int, CharacterAbilityScore> */
    #[ORM\OneToMany(mappedBy: 'build', targetEntity: CharacterAbilityScore::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['ability' => 'ASC'])]
    private Collection $abilityScores;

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
        $this->abilityScores = new ArrayCollection();
        foreach (Ability::cases() as $ability) {
            $this->abilityScores->add(new CharacterAbilityScore($this, $ability));
        }
        $character->addBuild($this);
    }

    public function getId(): ?int { return $this->id; }
    public function getCharacter(): Character { return $this->character; }
    public function getName(): string { return $this->name; }
    public function getPortraitUrl(): ?string { return $this->portraitUrl; }
    public function getStatus(): string { return $this->status; }
    public function getRevision(): int { return $this->revision; }
    public function getBackground(): ?CharacterBackground { return $this->background; }

    public function setBackground(?CharacterBackground $background): void
    {
        $this->background = $background;
    }

    /** @return Collection<int, CharacterAbilityScore> */
    public function getAbilityScores(): Collection { return $this->abilityScores; }

    public function getAbilityScore(Ability $ability): CharacterAbilityScore
    {
        foreach ($this->abilityScores as $score) {
            if ($score->getAbility() === $ability) return $score;
        }
        // Preserve the existing fallback for an incomplete historical score collection.
        $score = new CharacterAbilityScore($this, $ability);
        $this->abilityScores->add($score);
        return $score;
    }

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
