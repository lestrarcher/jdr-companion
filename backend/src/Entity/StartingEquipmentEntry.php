<?php
declare(strict_types=1);
namespace App\Entity;

use App\Enum\StartingEquipmentEntryType as Type;
use App\Service\StartingEquipmentRules;
use Doctrine\Common\Collections\{ArrayCollection, Collection};
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity, ORM\HasLifecycleCallbacks]
#[ORM\UniqueConstraint(name: 'uniq_start_fixed_entry_key', columns: ['configuration_id','key'])]
#[ORM\UniqueConstraint(name: 'uniq_start_option_entry_key', columns: ['choice_option_id','key'])]
class StartingEquipmentEntry
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne(inversedBy: 'entries'), ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?StartingEquipment $configuration = null;
    #[ORM\ManyToOne(inversedBy: 'entries'), ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?StartingEquipmentOption $choiceOption = null;
    #[ORM\ManyToOne, ORM\JoinColumn(onDelete: 'RESTRICT')]
    private ?MagicItem $item = null;
    #[ORM\ManyToOne, ORM\JoinColumn(onDelete: 'RESTRICT')]
    private ?EquipmentPack $pack = null;
    #[ORM\Column(nullable: true)]
    private ?int $quantity = null;
    #[ORM\Column(nullable: true)]
    private ?int $selectionCount = null;
    #[ORM\Column]
    private bool $allowDuplicates = false;
    #[ORM\Column(nullable: true)]
    private ?int $amountCopper = null;
    #[ORM\Column(length: 24, nullable: true)]
    private ?string $category = null;
    #[ORM\Column(nullable: true)]
    private ?bool $magical = null;
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $weaponGroup = null;
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $weaponMode = null;
    #[ORM\Column(length: 12, nullable: true)]
    private ?string $armorType = null;
    #[ORM\ManyToMany(targetEntity: MagicItem::class)]
    #[ORM\JoinTable(name: 'starting_equipment_entry_candidate')]
    #[ORM\JoinColumn(name: 'entry_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'item_id', onDelete: 'RESTRICT')]
    private Collection $candidates;

    private function __construct(
        #[ORM\Column(length: 120)] private string $key,
        #[ORM\Column(length: 20, enumType: Type::class)] private Type $type,
        #[ORM\Column] private int $displayOrder,
    ) {
        StartingEquipmentRules::key($key);
        if ($displayOrder < 0) throw new \DomainException('Ordre invalide.');
        $this->candidates = new ArrayCollection();
    }
    public static function item(string $key, MagicItem $item, int $quantity = 1, int $order = 0): self
    {
        $entry = new self($key, Type::Item, $order);
        $entry->item = $item; $entry->quantity = $quantity;
        return $entry;
    }
    /** Quantity is per selected item; selectionCount counts selections, not granted units. */
    public static function choice(string $key, array $items, int $selectionCount = 1, int $quantity = 1, bool $allowDuplicates = false, int $order = 0): self
    {
        $entry = new self($key, Type::ItemChoice, $order);
        foreach ($items as $item) {
            if (!$item instanceof MagicItem || $entry->candidates->contains($item)) throw new \DomainException('Candidat invalide ou dupliqué.');
            $entry->candidates->add($item);
        }
        $entry->selectionCount = $selectionCount; $entry->quantity = $quantity; $entry->allowDuplicates = $allowDuplicates;
        return $entry;
    }
    public static function catalogue(string $key, string $category, int $selectionCount = 1, int $quantity = 1, bool $allowDuplicates = false,
        ?bool $magical = null, ?string $weaponGroup = null, ?string $weaponMode = null, ?string $armorType = null, int $order = 0): self
    {
        $entry = new self($key, Type::CatalogueChoice, $order);
        $entry->category = $category; $entry->magical = $magical; $entry->weaponGroup = $weaponGroup;
        $entry->weaponMode = $weaponMode; $entry->armorType = $armorType;
        $entry->selectionCount = $selectionCount; $entry->quantity = $quantity; $entry->allowDuplicates = $allowDuplicates;
        return $entry;
    }
    public static function pack(string $key, EquipmentPack $pack, int $quantity = 1, int $order = 0): self
    {
        $entry = new self($key, Type::Pack, $order);
        $entry->pack = $pack; $entry->quantity = $quantity;
        return $entry;
    }
    public static function currency(string $key, int $amountCopper, int $order = 0): self
    {
        $entry = new self($key, Type::Currency, $order);
        $entry->amountCopper = $amountCopper;
        return $entry;
    }
    public function attachTo(StartingEquipment|StartingEquipmentOption $parent): void
    {
        if (($this->configuration ?? $this->choiceOption) !== null && ($this->configuration ?? $this->choiceOption) !== $parent) throw new \DomainException('Entrée déjà rattachée.');
        if ($parent instanceof StartingEquipment) $this->configuration = $parent;
        else $this->choiceOption = $parent;
    }
    public function getId(): ?int { return $this->id; }
    public function getKey(): string { return $this->key; }
    public function getType(): Type { return $this->type; }
    public function getDisplayOrder(): int { return $this->displayOrder; }
    public function getConfiguration(): StartingEquipment { return $this->configuration ?? $this->choiceOption?->getGroup()->getConfiguration() ?? throw new \DomainException('Entrée sans parent.'); }
    public function getItem(): ?MagicItem { return $this->item; }
    public function getPack(): ?EquipmentPack { return $this->pack; }
    public function getQuantity(): ?int { return $this->quantity; }
    public function getSelectionCount(): ?int { return $this->selectionCount; }
    public function allowsDuplicates(): bool { return $this->allowDuplicates; }
    public function getAmountCopper(): ?int { return $this->amountCopper; }
    public function getCategory(): ?string { return $this->category; }
    public function getMagical(): ?bool { return $this->magical; }
    public function getWeaponGroup(): ?string { return $this->weaponGroup; }
    public function getWeaponMode(): ?string { return $this->weaponMode; }
    public function getArmorType(): ?string { return $this->armorType; }
    /** @return list<MagicItem> */
    public function getCandidates(): array { return $this->candidates->getValues(); }

    #[ORM\PrePersist, ORM\PreUpdate]
    public function validate(): void
    {
        $scope = $this->getConfiguration();
        $choice = in_array($this->type, [Type::ItemChoice, Type::CatalogueChoice], true);
        if (($this->configuration === null) === ($this->choiceOption === null)
            || ($this->type === Type::Currency ? ($this->quantity !== null || $this->amountCopper === null || $this->amountCopper < 1) : ($this->amountCopper !== null || $this->quantity === null || $this->quantity < 1))
            || ($choice ? ($this->selectionCount === null || $this->selectionCount < 1) : ($this->selectionCount !== null || $this->allowDuplicates))
            || (($this->type === Type::Item) !== ($this->item !== null))
            || (($this->type === Type::Pack) !== ($this->pack !== null))
            || ($this->type !== Type::ItemChoice && !$this->candidates->isEmpty())) throw new \DomainException('Entrée incohérente.');
        if ($this->type === Type::ItemChoice && ($this->candidates->isEmpty() || (!$this->allowDuplicates && $this->selectionCount > $this->candidates->count()))) throw new \DomainException('Ensemble de choix insuffisant.');
        StartingEquipmentRules::criteria($this);
        foreach (array_filter([$this->item, $this->pack, ...$this->getCandidates()]) as $reference) StartingEquipmentRules::reference($scope, $reference);
        $this->pack?->validate();
    }
}
