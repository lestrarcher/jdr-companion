<?php
declare(strict_types=1);
namespace App\Entity;

use App\Service\StartingEquipmentRules;
use Doctrine\Common\Collections\{ArrayCollection, Collection};
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity, ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_pack_key_official', columns: ['import_key'], options: ['where'=>"((origin)::text = 'OFFICIAL'::text)"])]
#[ORM\UniqueConstraint(name: 'uniq_pack_key_private', columns: ['owner_id','import_key'], options: ['where'=>"(((origin)::text = 'CUSTOM'::text) AND (campaign_id IS NULL))"])]
#[ORM\UniqueConstraint(name: 'uniq_pack_key_campaign', columns: ['campaign_id','import_key'], options: ['where'=>'(campaign_id IS NOT NULL)'])]
class EquipmentPack
{
    use EquipmentReferenceScope;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\OneToMany(mappedBy: 'pack', targetEntity: EquipmentPackItem::class, cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['displayOrder'=>'ASC', 'id'=>'ASC'])]
    private Collection $items;

    public function __construct(
        string $key,
        #[ORM\Column(length: 150)] private string $name,
        #[ORM\Column(type: 'text', nullable: true)] private ?string $description = null,
        ?User $owner = null,
        ?Campaign $campaign = null,
    ) {
        $this->initializeScope($key, $owner, $campaign);
        StartingEquipmentRules::label($name, 0);
        $this->items = new ArrayCollection();
    }
    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getDescription(): ?string { return $this->description; }
    /** @return list<EquipmentPackItem> */
    public function getItems(): array { return $this->items->getValues(); }
    public function addItem(MagicItem $item, int $quantity = 1, int $displayOrder = 0): self
    {
        foreach ($this->items as $line) if ($line->getItem() === $item) throw new \DomainException('Objet déjà présent dans le pack ; utiliser sa quantité.');
        $this->items->add(new EquipmentPackItem($this, $item, $quantity, $displayOrder));
        return $this;
    }
    #[ORM\PrePersist, ORM\PreUpdate]
    public function validate(): void
    {
        $this->validateScope();
        if ($this->items->isEmpty()) throw new \DomainException('Pack vide.');
        foreach ($this->items as $line) $line->validate();
    }
}
