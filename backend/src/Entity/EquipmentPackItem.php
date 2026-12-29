<?php
declare(strict_types=1);
namespace App\Entity;

use App\Service\StartingEquipmentRules;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity, ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_pack_item', columns: ['pack_id','item_id'])]
class EquipmentPackItem
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'items'), ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private EquipmentPack $pack,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
        private MagicItem $item,
        #[ORM\Column] private int $quantity = 1,
        #[ORM\Column] private int $displayOrder = 0,
    ) { $this->validate(); }
    public function getId(): ?int { return $this->id; }
    public function getPack(): EquipmentPack { return $this->pack; }
    public function getItem(): MagicItem { return $this->item; }
    public function getQuantity(): int { return $this->quantity; }
    public function getDisplayOrder(): int { return $this->displayOrder; }
    #[ORM\PrePersist, ORM\PreUpdate]
    public function validate(): void
    {
        if ($this->quantity < 1 || $this->displayOrder < 0) throw new \DomainException('Quantité ou ordre du pack invalide.');
        StartingEquipmentRules::reference($this->pack, $this->item);
    }
}
