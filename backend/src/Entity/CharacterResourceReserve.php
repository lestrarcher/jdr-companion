<?php
declare(strict_types=1);
namespace App\Entity;

use Doctrine\Common\Collections\{ArrayCollection, Collection};
use Doctrine\ORM\Mapping as ORM;

/** Identity of a counter. A definition/slug alone never identifies a shared counter. */
#[ORM\Entity]
#[ORM\Table(name: 'character_resource_reserve')]
#[ORM\UniqueConstraint(name: 'uniq_reserve_character_key', columns: ['id', 'character_id', 'resource_key'])]
class CharacterResourceReserve
{
    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $id;
    #[ORM\ManyToOne(inversedBy: 'resourceReserves')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Character $character;
    #[ORM\Column(length: 100)]
    private string $resourceKey;
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?TrackableResourceDefinition $definition;
    #[ORM\Column(nullable: true)]
    private ?int $spellLevel;
    // Null means explicitly shared, not "all builds". Membership is always explicit.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CharacterBuild $ownerBuild;
    /** @var Collection<int, CharacterResourceReserveMember> */
    #[ORM\OneToMany(mappedBy: 'reserve', targetEntity: CharacterResourceReserveMember::class, cascade: ['persist'])]
    private Collection $members;

    public function __construct(CharacterBuild $owner, string $resourceKey, ?TrackableResourceDefinition $definition = null, ?int $spellLevel = null)
    {
        if ($resourceKey === '' || strlen($resourceKey) > 100
            || ($definition !== null && ($spellLevel !== null || $definition->getSlug() !== $resourceKey))
            || ($spellLevel !== null && ($spellLevel < 1 || $spellLevel > 9 || $resourceKey !== 'spell-slot-'.$spellLevel))) {
            throw new \InvalidArgumentException('Source de réserve incohérente.');
        }
        $this->id = bin2hex(random_bytes(16));
        $this->character = $owner->getCharacter();
        $this->resourceKey = $resourceKey;
        $this->definition = $definition;
        $this->spellLevel = $spellLevel;
        $this->ownerBuild = $owner;
        $this->members = new ArrayCollection();
        $this->addMember($owner);
        $this->character->addResourceReserve($this);
    }
    public function getId(): string { return $this->id; }
    public function getCharacter(): Character { return $this->character; }
    public function getResourceKey(): string { return $this->resourceKey; }
    public function getDefinition(): ?TrackableResourceDefinition { return $this->definition; }
    public function getSpellLevel(): ?int { return $this->spellLevel; }
    public function getOwnerBuild(): ?CharacterBuild { return $this->ownerBuild; }
    public function isShared(): bool { return $this->ownerBuild === null; }
    public function identifyDefinition(TrackableResourceDefinition $definition): void
    {
        if ($definition->getSlug() !== $this->resourceKey || $this->spellLevel !== null
            || ($this->definition !== null && $this->definition !== $definition)) {
            throw new \DomainException('Provenance de réserve contradictoire.');
        }
        $this->definition = $definition;
    }
    /** @return Collection<int, CharacterResourceReserveMember> */
    public function getMembers(): Collection { return $this->members; }
    public function hasMember(CharacterBuild $build): bool
    {
        foreach ($this->members as $member) if ($member->getBuild() === $build) return true;
        return false;
    }
    /** Explicit configuration: never merge two existing counters or their consumptions. */
    public function shareWith(CharacterBuild $build): void
    {
        $this->assertAvailable($build);
        $this->ownerBuild = null;
        $this->addMember($build);
    }
    private function addMember(CharacterBuild $build): void
    {
        $this->assertAvailable($build);
        if (!$this->hasMember($build)) $this->members->add(new CharacterResourceReserveMember($this, $build));
    }
    private function assertAvailable(CharacterBuild $build): void
    {
        if ($build->getCharacter() !== $this->character) throw new \InvalidArgumentException('Build étranger à la réserve.');
        foreach ($this->character->getResourceReserves() as $reserve) {
            if ($reserve !== $this && $reserve->getResourceKey() === $this->resourceKey && $reserve->hasMember($build)) {
                throw new \DomainException('Ce build possède déjà une réserve pour cette source ; aucune fusion implicite.');
            }
        }
    }
}
