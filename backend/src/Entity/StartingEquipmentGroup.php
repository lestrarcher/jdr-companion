<?php
declare(strict_types=1);
namespace App\Entity;

use App\Service\StartingEquipmentRules;
use Doctrine\Common\Collections\{ArrayCollection, Collection};
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity, ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_start_group_key', columns: ['configuration_id','key'])]
class StartingEquipmentGroup
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\OneToMany(mappedBy: 'choiceGroup', targetEntity: StartingEquipmentOption::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['displayOrder'=>'ASC', 'id'=>'ASC'])]
    private Collection $options;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'groups'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StartingEquipment $configuration,
        #[ORM\Column(length: 120)] private string $key,
        #[ORM\Column(length: 150)] private string $label,
        #[ORM\Column] private int $selectionCount = 1,
        #[ORM\Column] private int $displayOrder = 0,
    ) {
        StartingEquipmentRules::key($key);
        StartingEquipmentRules::label($label, $displayOrder);
        if ($selectionCount < 1) throw new \DomainException('Nombre de choix invalide.');
        $this->options = new ArrayCollection();
        $configuration->addGroup($this);
    }
    public function getId(): ?int { return $this->id; }
    public function getKey(): string { return $this->key; }
    public function getLabel(): string { return $this->label; }
    public function getDisplayOrder(): int { return $this->displayOrder; }
    public function getSelectionCount(): int { return $this->selectionCount; }
    public function getConfiguration(): StartingEquipment { return $this->configuration; }
    /** @return list<StartingEquipmentOption> */
    public function getOptions(): array { return $this->options->getValues(); }
    public function addOption(StartingEquipmentOption $option): self
    {
        if ($option->getGroup() !== $this) throw new \DomainException('Alternative étrangère.');
        if (!$this->options->contains($option)) $this->options->add($option);
        return $this;
    }
    #[ORM\PrePersist, ORM\PreUpdate]
    public function validate(): void
    {
        if ($this->selectionCount < 1 || $this->selectionCount > $this->options->count()) throw new \DomainException('Nombre d’alternatives insuffisant.');
        StartingEquipmentRules::uniqueKeys($this->getOptions());
        foreach ($this->options as $option) $option->validate();
    }
}
