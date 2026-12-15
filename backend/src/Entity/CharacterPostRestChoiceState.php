<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Character-wide, deliberately independent of a particular game session.
 * Opening a new window does not erase the previously confirmed state. */
#[ORM\Entity]
#[ORM\Table(name: 'character_post_rest_choice_state')]
class CharacterPostRestChoiceState
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Character::class)]
    #[ORM\JoinColumn(name: 'character_id', nullable: false, onDelete: 'CASCADE')]
    private Character $character;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $pendingToken = null;

    /** @var array<string, string> option key by definition key */
    #[ORM\Column(type: 'json')]
    private array $selections = [];

    public function __construct(Character $character)
    {
        $this->character = $character;
    }

    public function getPendingToken(): ?string { return $this->pendingToken; }
    public function getSelections(): array { return $this->selections; }

    public function open(): void
    {
        $this->pendingToken = bin2hex(random_bytes(32));
    }

    public function close(): void
    {
        $this->pendingToken = null;
    }

    /** The service validates the complete batch before changing state. */
    public function confirm(string $token, array $selections): void
    {
        if ($this->pendingToken === null || !hash_equals($this->pendingToken, $token)) {
            throw new \DomainException('Le droit de choix post-repos a changé.');
        }
        $this->selections = $selections;
        $this->close();
    }
}
