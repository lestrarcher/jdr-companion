<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\{ControlledCreatureControl, ControlledCreaturePresence};
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'controlled_creature')]
#[ORM\Index(name: 'idx_controlled_creature_group', columns: ['creature_group_id'])]
#[ORM\Index(name: 'idx_controlled_creature_reference', columns: ['reference_id'])]
class ControlledCreature
{
    public const MAX_HIT_POINTS = 100000;

    #[ORM\Id, ORM\GeneratedValue(strategy: 'IDENTITY'), ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'creatures')]
    #[ORM\JoinColumn(name: 'creature_group_id', nullable: false, onDelete: 'CASCADE')]
    private ControlledCreatureGroup $creatureGroup;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'reference_id', nullable: false, onDelete: 'RESTRICT')]
    private Beast $reference;

    #[ORM\Column(length: 160)]
    private string $name;

    #[ORM\Column(length: 160, nullable: true)]
    private ?string $appearance;

    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $personality;

    #[ORM\Column]
    private int $maximumHitPoints;

    #[ORM\Column]
    private int $currentHitPoints;

    #[ORM\Column]
    private int $temporaryHitPoints = 0;

    #[ORM\Column(options: ['default'=>0])]
    private int $controlRenewalCount = 0;

    #[ORM\Column(length: 16, enumType: ControlledCreaturePresence::class)]
    private ControlledCreaturePresence $presence = ControlledCreaturePresence::Present;

    #[ORM\Column(length: 16, enumType: ControlledCreatureControl::class)]
    private ControlledCreatureControl $control;

    public function __construct(
        ControlledCreatureGroup $creatureGroup,
        Beast $reference,
        string $name,
        ?string $appearance,
        ?string $personality,
        int $maximumHitPoints,
        ControlledCreatureControl $control,
    ) {
        if ($maximumHitPoints < 1 || $maximumHitPoints > self::MAX_HIT_POINTS) throw new \InvalidArgumentException('Invalid maximum HP.');
        $this->creatureGroup = $creatureGroup;
        $this->reference = $reference;
        $this->name = $name;
        $this->appearance = $appearance;
        $this->personality = $personality;
        $this->maximumHitPoints = $this->currentHitPoints = $maximumHitPoints;
        $this->control = $control;
    }

    public function getId(): ?int { return $this->id; }
    public function getCreatureGroup(): ControlledCreatureGroup { return $this->creatureGroup; }
    public function getReference(): Beast { return $this->reference; }
    public function getName(): string { return $this->name; }
    public function getAppearance(): ?string { return $this->appearance; }
    public function getPersonality(): ?string { return $this->personality; }
    public function getMaximumHitPoints(): int { return $this->maximumHitPoints; }
    public function getCurrentHitPoints(): int { return $this->currentHitPoints; }
    public function getTemporaryHitPoints(): int { return $this->temporaryHitPoints; }
    public function getPresence(): ControlledCreaturePresence { return $this->presence; }
    public function getControlRenewalCount(): int { return $this->controlRenewalCount; }
    public function renewControl(): void
    {
        $this->assertMutable();
        if ($this->creatureGroup->getRenewalSpellId() === null || $this->control !== ControlledCreatureControl::Player
            || $this->presence !== ControlledCreaturePresence::Present || $this->currentHitPoints < 1) throw new \LogicException('Control cannot be renewed.');
        ++$this->controlRenewalCount;
        $this->creatureGroup->touch();
    }
    public function recallMount(): void
    {
        $this->assertMutable();
        if ($this->creatureGroup->getMountSpellId() === null || $this->control !== ControlledCreatureControl::Player) throw new \LogicException('Mount cannot be recalled.');
        $this->presence = ControlledCreaturePresence::Present;
        $this->currentHitPoints = $this->maximumHitPoints;
        $this->temporaryHitPoints = 0;
        $this->creatureGroup->touch();
    }
    public function dismissMount(): void
    {
        $this->assertMutable();
        if ($this->creatureGroup->getMountSpellId() === null) throw new \LogicException('No mount bond.');
        $this->presence = ControlledCreaturePresence::Absent;
        $this->temporaryHitPoints = 0;
    }
    public function getControl(): ControlledCreatureControl { return $this->control; }
    public function isEnded(): bool { return $this->presence === ControlledCreaturePresence::Ended; }

    public function damage(int $amount): void
    {
        $this->assertMutable();
        if ($amount < 1 || $amount > self::MAX_HIT_POINTS) throw new \InvalidArgumentException('Invalid damage.');
        $absorbed = min($this->temporaryHitPoints, $amount);
        $this->temporaryHitPoints -= $absorbed;
        $this->currentHitPoints = max(0, $this->currentHitPoints - ($amount - $absorbed));
    }

    public function heal(int $amount): void
    {
        $this->assertMutable();
        if ($amount < 1 || $amount > self::MAX_HIT_POINTS) throw new \InvalidArgumentException('Invalid healing.');
        $this->currentHitPoints = min($this->maximumHitPoints, $this->currentHitPoints + $amount);
    }

    public function setTemporaryHitPoints(int $amount): void
    {
        $this->assertMutable();
        if ($amount < 0 || $amount > self::MAX_HIT_POINTS) throw new \InvalidArgumentException('Invalid temporary HP.');
        $this->temporaryHitPoints = $amount;
    }

    public function rename(string $name): void
    {
        $this->assertMutable();
        if (trim($name) === '' || mb_strlen($name) > 160) throw new \InvalidArgumentException('Invalid creature name.');
        $this->name = $name;
    }

    public function setPresence(ControlledCreaturePresence $presence): void
    {
        $this->assertMutable();
        if ($presence === ControlledCreaturePresence::Ended) throw new \InvalidArgumentException('Use end().');
        $this->presence = $presence;
    }

    public function setControl(ControlledCreatureControl $control): void
    {
        $this->assertMutable();
        $this->control = $control;
    }

    public function end(): void
    {
        $this->presence = ControlledCreaturePresence::Ended;
    }

    private function assertMutable(): void
    {
        if ($this->isEnded()) throw new \LogicException('Creature already ended.');
    }
}
