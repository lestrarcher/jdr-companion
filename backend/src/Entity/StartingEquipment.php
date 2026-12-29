<?php
declare(strict_types=1);
namespace App\Entity;

use App\Service\{ReferenceVisibility, StartingEquipmentRules};
use Doctrine\Common\Collections\{ArrayCollection, Collection};
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity, ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_start_key_official', columns: ['import_key'], options: ['where'=>"((origin)::text = 'OFFICIAL'::text)"])]
#[ORM\UniqueConstraint(name: 'uniq_start_key_private', columns: ['owner_id','import_key'], options: ['where'=>"(((origin)::text = 'CUSTOM'::text) AND (campaign_id IS NULL))"])]
#[ORM\UniqueConstraint(name: 'uniq_start_key_campaign', columns: ['campaign_id','import_key'], options: ['where'=>'(campaign_id IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_start_class_official', columns: ['character_class_id'], options: ['where'=>"((origin)::text = 'OFFICIAL'::text)"])]
#[ORM\UniqueConstraint(name: 'uniq_start_class_private', columns: ['owner_id','character_class_id'], options: ['where'=>"(((origin)::text = 'CUSTOM'::text) AND (campaign_id IS NULL))"])]
#[ORM\UniqueConstraint(name: 'uniq_start_class_campaign', columns: ['campaign_id','character_class_id'], options: ['where'=>'(campaign_id IS NOT NULL)'])]
#[ORM\UniqueConstraint(name: 'uniq_start_background_official', columns: ['character_background_id'], options: ['where'=>"((origin)::text = 'OFFICIAL'::text)"])]
#[ORM\UniqueConstraint(name: 'uniq_start_background_private', columns: ['owner_id','character_background_id'], options: ['where'=>"(((origin)::text = 'CUSTOM'::text) AND (campaign_id IS NULL))"])]
#[ORM\UniqueConstraint(name: 'uniq_start_background_campaign', columns: ['campaign_id','character_background_id'], options: ['where'=>'(campaign_id IS NOT NULL)'])]
class StartingEquipment
{
    use EquipmentReferenceScope;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne, ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?CharacterClass $characterClass = null;
    #[ORM\ManyToOne, ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?CharacterBackground $characterBackground = null;
    #[ORM\OneToMany(mappedBy: 'configuration', targetEntity: StartingEquipmentEntry::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['displayOrder'=>'ASC', 'id'=>'ASC'])]
    private Collection $entries;
    #[ORM\OneToMany(mappedBy: 'configuration', targetEntity: StartingEquipmentGroup::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['displayOrder'=>'ASC', 'id'=>'ASC'])]
    private Collection $groups;

    public function __construct(string $key, CharacterClass|CharacterBackground $source, ?User $owner = null, ?Campaign $campaign = null)
    {
        $this->initializeScope($key, $owner, $campaign);
        if ($source instanceof CharacterClass) $this->characterClass = $source;
        else $this->characterBackground = $source;
        $this->entries = new ArrayCollection();
        $this->groups = new ArrayCollection();
    }
    public function getId(): ?int { return $this->id; }
    public function getCharacterClass(): ?CharacterClass { return $this->characterClass; }
    public function getCharacterBackground(): ?CharacterBackground { return $this->characterBackground; }
    /** @return list<StartingEquipmentEntry> */
    public function getEntries(): array { return $this->entries->getValues(); }
    /** @return list<StartingEquipmentGroup> */
    public function getGroups(): array { return $this->groups->getValues(); }
    public function addEntry(StartingEquipmentEntry $entry): self
    {
        $entry->attachTo($this);
        if (!$this->entries->contains($entry)) $this->entries->add($entry);
        return $this;
    }
    public function addGroup(StartingEquipmentGroup $group): self
    {
        if ($group->getConfiguration() !== $this) throw new \DomainException('Groupe étranger.');
        if (!$this->groups->contains($group)) $this->groups->add($group);
        return $this;
    }
    /** Only after validation of the replacement, inside an editor transaction. */
    public function clearCustomContents(bool $allowOfficial = false): void
    {
        if (!$allowOfficial && $this->getOrigin() !== \App\Enum\ReferenceOrigin::Custom) {
            throw new \DomainException('Configuration officielle protégée.');
        }
        $this->entries->clear();
        $this->groups->clear();
    }

    #[ORM\PrePersist, ORM\PreUpdate]
    public function validate(): void
    {
        $this->validateScope();
        $source = $this->characterClass ?? $this->characterBackground;
        if (($this->characterClass === null) === ($this->characterBackground === null)
            || !ReferenceVisibility::allows($source, $this->owner)
            || ($this->entries->isEmpty() && $this->groups->isEmpty())) throw new \DomainException('Configuration ou source invalide.');
        StartingEquipmentRules::uniqueKeys($this->getEntries());
        StartingEquipmentRules::uniqueKeys($this->getGroups());
        foreach ($this->entries as $entry) $entry->validate();
        foreach ($this->groups as $group) $group->validate();
    }
}
