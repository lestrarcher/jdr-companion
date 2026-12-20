<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\{ControlledCreatureControl, ControlledCreatureKind, ControlledCreaturePresence};
use App\Repository\ControlledCreatureGroupRepository;
use Doctrine\Common\Collections\{ArrayCollection, Collection};
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ControlledCreatureGroupRepository::class)]
#[ORM\Table(name: 'controlled_creature_group')]
#[ORM\Index(name: 'idx_controlled_group_character_active', columns: ['character_id', 'ended_at'])]
#[ORM\UniqueConstraint(name: 'uniq_controlled_group_request', columns: ['character_id', 'request_id'])]
class ControlledCreatureGroup
{
    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Character $character;

    #[ORM\Column(length: 160)]
    private string $name;

    #[ORM\Column(length: 16, enumType: ControlledCreatureKind::class)]
    private ControlledCreatureKind $kind;

    // Server-owned provenance, never set by a public creation payload.
    #[ORM\Column(length: 16)]
    private string $sourceType = 'manual';

    #[ORM\Column(length: 200)]
    private string $sourceLabel;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $sourceKey = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $castId = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $concentrationId = null;

    #[ORM\Column(nullable: true)]
    private ?int $castingLevel = null;

    #[ORM\Column(length: 16, options: ['default'=>'manual'])]
    private string $concentrationEndPolicy = 'manual';

    #[ORM\Column(length: 16, options: ['default'=>'manual'])]
    private string $zeroHpPolicy = 'manual';

    #[ORM\Column(nullable: true)]
    private ?int $durationMinutes;

    // Stable spell definition identity, not a particular acquisition/source key.
    #[ORM\Column(nullable: true)]
    private ?int $renewalSpellId = null;

    #[ORM\Column(nullable: true)]
    private ?int $mountSpellId = null;

    #[ORM\Column(length: 36)]
    private string $requestId;

    #[ORM\Column(length: 64)]
    private string $creationFingerprint;

    /** Immutable resolved profiles, keyed by catalogue reference ID, shared by all individuals of a given profile. */
    #[ORM\Column(type: 'json')]
    private array $profiles;

    /** @var Collection<int, ControlledCreature> */
    #[ORM\OneToMany(mappedBy: 'creatureGroup', targetEntity: ControlledCreature::class, cascade: ['persist'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $creatures;

    #[ORM\Version]
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $revision = 1;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    public function __construct(
        Character $character,
        string $name,
        ControlledCreatureKind $kind,
        string $sourceLabel,
        ?int $durationMinutes,
        string $requestId,
        string $creationFingerprint,
        array $profiles,
    ) {
        $this->character = $character;
        $this->name = $name;
        $this->kind = $kind;
        $this->sourceLabel = $sourceLabel;
        $this->durationMinutes = $durationMinutes;
        $this->requestId = $requestId;
        $this->creationFingerprint = $creationFingerprint;
        $this->profiles = $profiles;
        $this->creatures = new ArrayCollection();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    /** Set only on a newly constructed spell occurrence, from the validated server rule. */
    public function linkSpell(string $sourceKey, string $castId, ?string $concentrationId, int $level, string $concentrationEnd, string $zeroHp): void
    {
        if ($this->id !== null || $this->sourceType !== 'manual'
            || !in_array($concentrationEnd,['none','manual','end','release'],true)
            || !in_array($zeroHp,['manual','end'],true)
            || ($concentrationId === null) !== ($concentrationEnd === 'none')
            || $level < 0 || $level > 9) throw new \LogicException('Invalid spell occurrence.');
        $this->sourceType = 'spell';
        $this->sourceKey = $sourceKey;
        $this->castId = $castId;
        $this->concentrationId = $concentrationId;
        $this->castingLevel = $level;
        $this->concentrationEndPolicy = $concentrationEnd;
        $this->zeroHpPolicy = $zeroHp;
    }

    /** Called under the caster lock for exactly this concentration occurrence. */
    public function onConcentrationEnd(): void
    {
        if ($this->isEnded()) return;
        if ($this->concentrationEndPolicy === 'end') {
            $this->end();
        } elseif ($this->concentrationEndPolicy === 'release') {
            foreach ($this->creatures as $creature) {
                if (!$creature->isEnded() && $creature->getControl() === ControlledCreatureControl::Player) {
                    $creature->setControl(ControlledCreatureControl::Independent);
                }
            }
            $this->touch();
        } elseif ($this->concentrationEndPolicy === 'manual') {
            // Notify clients by bumping the revision; the MJ decides what stays or disappears.
            $this->touch();
        }
    }

    public function getConcentrationEndPolicy(): string { return $this->concentrationEndPolicy; }
    public function getZeroHpPolicy(): string { return $this->zeroHpPolicy; }
    public function getId(): ?int { return $this->id; }
    public function getCharacter(): Character { return $this->character; }
    public function getName(): string { return $this->name; }
    public function getKind(): ControlledCreatureKind { return $this->kind; }
    public function getSourceType(): string { return $this->sourceType; }
    public function getSourceLabel(): string { return $this->sourceLabel; }
    public function getSourceKey(): ?string { return $this->sourceKey; }
    public function getCastId(): ?string { return $this->castId; }
    public function getConcentrationId(): ?string { return $this->concentrationId; }
    public function getCastingLevel(): ?int { return $this->castingLevel; }
    public function enableRenewal(int $spellId): void
    {
        if ($this->id !== null || $this->sourceType !== 'spell' || $this->concentrationId !== null
            || $this->durationMinutes === null || $spellId < 1) throw new \LogicException('Invalid renewable occurrence.');
        $this->renewalSpellId = $spellId;
    }
    public function bindMount(int $spellId): void
    {
        if ($this->id !== null || $this->kind !== ControlledCreatureKind::Mount || $this->sourceType !== 'spell'
            || $this->concentrationId !== null || $this->durationMinutes !== null || $spellId < 1) throw new \LogicException('Invalid mount bond.');
        $this->mountSpellId = $spellId;
    }
    public function getMountSpellId(): ?int { return $this->mountSpellId; }
    public function getRenewalSpellId(): ?int { return $this->renewalSpellId; }
    public function getDurationMinutes(): ?int { return $this->durationMinutes; }
    public function getCreationFingerprint(): string { return $this->creationFingerprint; }
    public function getRevision(): int { return $this->revision; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getEndedAt(): ?\DateTimeImmutable { return $this->endedAt; }
    public function isEnded(): bool { return $this->endedAt !== null; }
    /** @return Collection<int, ControlledCreature> */
    public function getCreatures(): Collection { return $this->creatures; }

    public function profileFor(int $referenceId): array
    {
        return $this->profiles[$referenceId] ?? throw new \LogicException('Missing group profile.');
    }

    /** Only the creation service appends individuals; no player can grow an existing group. */
    public function addCreature(ControlledCreature $creature): void
    {
        if ($this->id !== null || $creature->getCreatureGroup() !== $this) throw new \LogicException('Invalid group construction.');
        $this->profileFor($creature->getReference()->getId());
        $this->creatures->add($creature);
    }

    public function canPlayerEnd(): bool
    {
        if ($this->isEnded()) return false;
        foreach ($this->creatures as $creature) {
            if (!$creature->isEnded() && $creature->getControl() !== ControlledCreatureControl::Player) return false;
        }
        return true;
    }

    public function touch(): void
    {
        // Every mutation increments the group optimistic revision, including individual HP mutations.
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function endIfEmpty(): void
    {
        foreach ($this->creatures as $creature) if (!$creature->isEnded()) return;
        $this->endedAt ??= new \DateTimeImmutable();
    }

    public function end(): void
    {
        foreach ($this->creatures as $creature) if (!$creature->isEnded()) $creature->end();
        $this->endedAt ??= new \DateTimeImmutable();
        $this->touch();
    }
}
