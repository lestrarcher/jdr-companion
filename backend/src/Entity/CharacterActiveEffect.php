<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CharacterActiveEffectRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CharacterActiveEffectRepository::class)]
#[ORM\Table(name: 'character_active_effect')]
#[ORM\UniqueConstraint(
    name: 'uniq_character_active_effect_target_type',
    columns: ['target_character_id', 'effect_type'],
    options: ['where' => '(definition_version IS NULL)'],
)]
class CharacterActiveEffect
{
    public const TYPE_AID = 'aid';
    public const TYPE_HEROES_FEAST = 'heroes-feast';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(
        name: 'target_character_id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    private Character $targetCharacter;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(
        name: 'source_character_id',
        nullable: false,
        onDelete: 'CASCADE',
    )]
    private Character $sourceCharacter;

    #[ORM\Column(
        name: 'effect_type',
        length: 50,
    )]
    private string $type;

    #[ORM\Column]
    private int $amount;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    // NULL identifies the historical HP effects, whose behaviour is unchanged.
    #[ORM\Column(nullable: true)]
    private ?int $definitionVersion = null;

    // Immutable resolved source information; the occurrence itself is the only consumable state.
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $grantSnapshot = null;

    public function getGrantSnapshot(): ?array { return $this->grantSnapshot; }
    public function captureGrant(array $snapshot): void
    {
        if ($this->grantSnapshot !== null || $this->definitionVersion === null) throw new \LogicException('Attribution déjà capturée ou effet historique.');
        $this->grantSnapshot = $snapshot;
    }

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?GameSession $originSession = null;

    public function __construct(
        Character $targetCharacter,
        Character $sourceCharacter,
        string $type,
        int $amount,
        ?int $definitionVersion = null,
        ?GameSession $originSession = null,
    ) {
        if ($definitionVersion !== null && ($definitionVersion < 1 || $originSession === null || $amount !== 0)) {
            throw new \InvalidArgumentException('Une nouvelle occurrence exige une version et une session d’origine, sans ajustement permanent.');
        }
        if ($definitionVersion === null && !in_array($type, [self::TYPE_AID, self::TYPE_HEROES_FEAST], true)) {
            throw new \InvalidArgumentException('Effet historique inconnu.');
        }
        $this->targetCharacter = $targetCharacter;
        $this->sourceCharacter = $sourceCharacter;
        $this->type = $type;
        $this->amount = $amount;
        $this->createdAt = new \DateTimeImmutable();
        $this->definitionVersion = $definitionVersion;
        $this->originSession = $originSession;
    }

    public function getDefinitionVersion(): ?int { return $this->definitionVersion; }
    public function getOriginSession(): ?GameSession { return $this->originSession; }

    public function setOriginSession(GameSession $session): void { $this->originSession = $session; }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTargetCharacter(): Character
    {
        return $this->targetCharacter;
    }

    public function getSourceCharacter(): Character
    {
        return $this->sourceCharacter;
    }

    public function setSourceCharacter(
        Character $sourceCharacter,
    ): void {
        $this->sourceCharacter = $sourceCharacter;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function setAmount(int $amount): void
    {
        $this->amount = $amount;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
