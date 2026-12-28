<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Immutable receipt for one automatic starting-equipment attribution. */
#[ORM\Entity]
#[ORM\Table(name: 'character_starting_equipment_grant')]
class CharacterStartingEquipmentGrant
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $grantedAt;

    public function __construct(
        #[ORM\OneToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Character $character,
        // Snapshots intentionally have no FK to editable reference configurations.
        #[ORM\Column(type: 'json')]
        private array $snapshot,
    ) {
        $this->grantedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCharacter(): Character { return $this->character; }
    public function getSnapshot(): array { return $this->snapshot; }
    public function getGrantedAt(): \DateTimeImmutable { return $this->grantedAt; }
}
