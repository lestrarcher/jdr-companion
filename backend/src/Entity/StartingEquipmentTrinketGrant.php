<?php
declare(strict_types=1);
namespace App\Entity;

use App\Enum\StartingTrinketMode;
use App\Service\StartingEquipmentRules;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity, ORM\HasLifecycleCallbacks]
#[ORM\Table(name: 'starting_equipment_trinket_grant')]
#[ORM\UniqueConstraint(name: 'uniq_start_trinket_grant_key', columns: ['configuration_id','key'])]
class StartingEquipmentTrinketGrant
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StartingEquipment $configuration,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private StartingTrinketTable $trinketTable,
        #[ORM\Column(length: 120)] private string $key,
        #[ORM\Column(length: 24, enumType: StartingTrinketMode::class)] private StartingTrinketMode $mode,
        #[ORM\Column] private int $selectionCount,
        #[ORM\Column] private bool $allowDuplicates = false,
    ) { $this->validate(); }

    public function getId(): ?int { return $this->id; }
    public function getConfiguration(): StartingEquipment { return $this->configuration; }
    public function getTrinketTable(): StartingTrinketTable { return $this->trinketTable; }
    public function getKey(): string { return $this->key; }
    public function getMode(): StartingTrinketMode { return $this->mode; }
    public function getSelectionCount(): int { return $this->selectionCount; }
    public function allowsDuplicates(): bool { return $this->allowDuplicates; }

    public function isReady(): bool
    {
        $this->validate();
        return $this->trinketTable->isReady();
    }

    #[ORM\PrePersist, ORM\PreUpdate]
    public function validate(): void
    {
        StartingEquipmentRules::key($this->key);
        StartingEquipmentRules::reference($this->configuration, $this->trinketTable);
        $this->trinketTable->validate();
        if ($this->selectionCount < 1 || $this->selectionCount > 100
            || ($this->mode->allowsPersonalChoice() && ($this->selectionCount !== 1 || $this->allowDuplicates))
            || ($this->trinketTable->isReady() && !$this->allowDuplicates
                && $this->selectionCount > count($this->trinketTable->getEntries()))) {
            throw new \DomainException('Sélection de babioles incohérente.');
        }
    }
}
