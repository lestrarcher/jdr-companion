<?php
declare(strict_types=1);
namespace App\Entity;

use App\Service\StartingEquipmentRules;
use Doctrine\Common\Collections\{ArrayCollection, Collection};
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity, ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_start_option_key', columns: ['choice_group_id','key'])]
class StartingEquipmentOption
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\OneToMany(mappedBy: 'choiceOption', targetEntity: StartingEquipmentEntry::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['displayOrder'=>'ASC', 'id'=>'ASC'])]
    private Collection $entries;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'options'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StartingEquipmentGroup $choiceGroup,
        #[ORM\Column(length: 120)] private string $key,
        #[ORM\Column(length: 150)] private string $label,
        #[ORM\Column] private int $displayOrder = 0,
    ) {
        StartingEquipmentRules::key($key);
        StartingEquipmentRules::label($label, $displayOrder);
        $this->entries = new ArrayCollection();
        $choiceGroup->addOption($this);
    }
    public function getId(): ?int { return $this->id; }
    public function getKey(): string { return $this->key; }
    public function getLabel(): string { return $this->label; }
    public function getDisplayOrder(): int { return $this->displayOrder; }
    public function getGroup(): StartingEquipmentGroup { return $this->choiceGroup; }
    /** @return list<StartingEquipmentEntry> */
    public function getEntries(): array { return $this->entries->getValues(); }
    public function addEntry(StartingEquipmentEntry $entry): self
    {
        $entry->attachTo($this);
        if (!$this->entries->contains($entry)) $this->entries->add($entry);
        return $this;
    }
    #[ORM\PrePersist, ORM\PreUpdate]
    public function validate(): void
    {
        if ($this->entries->isEmpty()) throw new \DomainException('Alternative vide.');
        StartingEquipmentRules::uniqueKeys($this->getEntries());
        foreach ($this->entries as $entry) $entry->validate();
    }
}
