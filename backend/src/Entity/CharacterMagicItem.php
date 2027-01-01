<?php

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use App\Entity\SpellDefinition;
use App\Repository\CharacterMagicItemRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: CharacterMagicItemRepository::class)]
#[ORM\Table(name: 'character_magic_item')]
#[ORM\UniqueConstraint(name: 'uniq_pact_tome_build', columns: ['pact_build_id'])]
#[ORM\UniqueConstraint(name: 'uniq_pact_tome_choice', columns: ['pact_choice_key'])]
class CharacterMagicItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Campaign::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Campaign $campaign;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $displayName = null;

    #[ORM\ManyToOne(
        inversedBy: 'magicItems',
        targetEntity: Character::class,
    )]
    #[ORM\JoinColumn(
        nullable: true,
        onDelete: 'SET NULL',
    )]
    private ?Character $character;

    #[ORM\ManyToOne(
        targetEntity: MagicItem::class,
    )]
    #[ORM\JoinColumn(
        nullable: true,
        onDelete: 'CASCADE',
    )]
    private ?MagicItem $magicItem;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $customDescription = null;

    /** Original pact owner, independent of the current inventory holder. */
    #[ORM\ManyToOne(targetEntity: Character::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Character $pactOwner = null;

    #[ORM\ManyToOne(targetEntity: CharacterBuild::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CharacterBuild $pactBuild = null;

    public function getPactBuild(): ?CharacterBuild { return $this->pactBuild; }

    public function isPactUsableBy(Character $character, ?CharacterBuild $build = null): bool
    {
        $build = \App\Service\TrainingAcquisitionScope::build($character, $build);
        return $this->pactBuild === $build && $this->pactOwner === $character && $this->character === $character;
    }

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $pactChoiceKey = null;

    public function getPactOwner(): ?Character { return $this->pactOwner; }
    public function getPactChoiceKey(): ?string { return $this->pactChoiceKey; }

    public function bindPact(Character $owner, string $choiceKey, ?CharacterBuild $build = null): void
    {
        $build = \App\Service\TrainingAcquisitionScope::build($owner, $build);
        if ($this->character !== $owner || $this->quantity !== 1 || $this->magicItem?->getCategory() !== 'spellbook'
            || !preg_match('/^[a-f0-9]{32}$/D', $choiceKey)) throw new \DomainException('Livre de pacte incompatible.');
        if ($this->pactOwner !== null && ($this->pactOwner !== $owner || $this->pactChoiceKey !== $choiceKey || $this->pactBuild !== $build)) {
            throw new \DomainException('Ce livre est déjà lié à un pacte.');
        }
        $this->pactOwner = $owner;
        $this->pactBuild = $build;
        $this->pactChoiceKey = $choiceKey;
    }

    #[ORM\ManyToOne(targetEntity: SpellDefinition::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?SpellDefinition $inscribedSpell = null;

    public function getInscribedSpell(): ?SpellDefinition { return $this->inscribedSpell; }

    public function setInscribedSpell(SpellDefinition $spell): static
    {
        if ($this->magicItem === null) {
            throw new \InvalidArgumentException('Un objet personnel ne peut pas contenir de sort.');
        }
        $this->inscribedSpell = $spell;
        $this->touch();
        return $this;
    }

    #[ORM\Column(options: ['default' => 1])]
    private int $quantity = 1;

    #[ORM\Column(nullable: true)]
    private ?int $currentCharges = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $baseWeaponKey = null;

    public function getBaseWeaponKey(): ?string { return $this->baseWeaponKey; }
    public function setBaseWeaponKey(string $key): void
    {
        if ($this->magicItem === null || !\App\Service\SpecialWeaponProfiles::isVariable($this->magicItem)) throw new \InvalidArgumentException('Objet non configurable.');
        \App\Service\SpecialWeaponProfiles::profile($this->magicItem, $key);
        $this->baseWeaponKey = $key;
        $this->setDisplayName($this->magicItem->getName().' ('.\App\Service\SpecialWeaponProfiles::baseLabel($key).')');
    }

    #[ORM\Column]
    private bool $attuned = false;

    #[ORM\Column]
    private bool $equipped = false;

    // Reserved for structured equipment; legacy equipped items occupy no inferred slot.
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $equippedSlot = null;

    #[ORM\Column(nullable: true)]
    private ?int $handsUsed = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $legacyStack = false;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $notes = null;

    #[ORM\Column]
    private DateTimeImmutable $acquiredAt;

    #[ORM\Column]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        Character|Campaign $character,
        ?MagicItem $magicItem,
        ?string $customName = null,
    ) {
        if ($magicItem === null && (!$character instanceof Character || $customName === null || trim($customName) === '')) {
            throw new \InvalidArgumentException('Un objet personnel exige un personnage et un nom.');
        }
        $campaign = $character instanceof Character ? $character->getCampaign() : $character;
        if ($character instanceof Campaign && ($magicItem->getCategory() !== 'spellbook' || $magicItem->getQuantityMode() !== 'individual')) {
            throw new \InvalidArgumentException('Seul un grimoire individuel peut être créé dans la réserve.');
        }
        if (
            $magicItem?->getCampaign() !== null
            && $campaign->getId() !== $magicItem->getCampaign()->getId()
        ) {
            throw new \InvalidArgumentException(
                'Cet objet appartient à une autre campagne.',
            );
        }

        $this->character = $character instanceof Character ? $character : null;
        $this->campaign = $campaign;
        $this->magicItem = $magicItem;
        $this->currentCharges =
            $magicItem?->getMaximumCharges();

        $now = new DateTimeImmutable();

        $this->acquiredAt = $now;
        $this->updatedAt = $now;
        if ($magicItem === null) {
            $this->setDisplayName($customName);
        }
    }

    public static function custom(Character $character, string $name, ?string $description = null, int $quantity = 1): self
    {
        if ($quantity < 1 || $quantity > 9999) {
            throw new \InvalidArgumentException('La quantité doit être comprise entre 1 et 9999.');
        }
        if ($description !== null && mb_strlen($description) > 10000) {
            throw new \InvalidArgumentException('La description ne peut pas dépasser 10000 caractères.');
        }
        $item = new self($character, null, $name);
        $description = $description === null ? null : trim($description);
        $item->customDescription = $description === '' ? null : $description;
        return $item->setQuantity($quantity);
    }

    public function getCustomDescription(): ?string { return $this->customDescription; }

    public function isStackableCustom(): bool
    {
        return $this->magicItem === null && $this->character !== null
            && $this->currentCharges === null && !$this->attuned && !$this->equipped
            && $this->equippedSlot === null && $this->handsUsed === null
            && $this->inscribedSpell === null && $this->notes === null && !$this->legacyStack;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCampaign(): Campaign { return $this->campaign; }

    public function getDisplayName(): string { return $this->displayName ?? $this->magicItem?->getName() ?? ''; }

    public function setDisplayName(?string $name): static
    {
        $name = $name === null ? null : trim($name);
        if ($this->magicItem === null && ($name === null || $name === '')) {
            throw new \InvalidArgumentException('Le nom est obligatoire.');
        }
        if ($name !== null && mb_strlen($name) > 200) {
            throw new \InvalidArgumentException('Nom trop long.');
        }
        $this->displayName = $name === '' ? null : $name;
        $this->touch();
        return $this;
    }

    public function transferTo(?Character $character): static
    {
        if ($this->magicItem?->getCategory() !== 'spellbook') {
            throw new \InvalidArgumentException('Seuls les grimoires peuvent être transférés vers la réserve.');
        }
        if ($character !== null && $character->getCampaign()->getId() !== $this->campaign->getId()) {
            throw new \InvalidArgumentException('Le destinataire appartient à une autre campagne.');
        }
        $this->character = $character;
        $this->equipped = false;
        $this->attuned = false;
        $this->equippedSlot = null;
        $this->handsUsed = null;
        $this->touch();
        return $this;
    }

    public function getCharacter(): ?Character
    {
        return $this->character;
    }

    public function getMagicItem(): ?MagicItem
    {
        return $this->magicItem;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function getEquippedSlot(): ?string { return $this->equippedSlot; }
    public function getHandsUsed(): ?int { return $this->handsUsed; }
    public function isLegacyStack(): bool { return $this->legacyStack; }

    public function setQuantity(int $quantity): static
    {
        if ($this->pactOwner !== null && $quantity !== 1) throw new \DomainException('Le Livre des ombres est individuel.');
        if ($this->magicItem === null && $quantity > 9999) {
            throw new \InvalidArgumentException('La quantité maximale est 9999.');
        }
        if ($quantity < 1) {
            throw new \InvalidArgumentException(
                'La quantité doit être supérieure à zéro.',
            );
        }

        if ($quantity > 1) {
            $mode = $this->magicItem?->getQuantityMode() ?? 'stackable';

            if ($mode === 'individual') {
                throw new \InvalidArgumentException(
                    'Cet objet doit être suivi individuellement.',
                );
            }

            if ($mode === 'legacy' && $this->magicItem->hasCharges()) {
                throw new \InvalidArgumentException(
                    'Les objets à charges doivent être suivis individuellement.',
                );
            }
        }

        $this->quantity = $quantity;
        $this->touch();

        return $this;
    }

    public function getCurrentCharges(): ?int
    {
        return $this->currentCharges;
    }

    public function setCurrentCharges(
        ?int $currentCharges,
    ): static {
        $maximumCharges =
            $this->magicItem
                ?->getMaximumCharges();

        if ($maximumCharges === null) {
            if ($currentCharges !== null) {
                throw new \InvalidArgumentException(
                    'Cet objet ne possède pas de charges.',
                );
            }

            $this->currentCharges = null;
            $this->touch();

            return $this;
        }

        if (
            $currentCharges === null
            || $currentCharges < 0
            || $currentCharges
                > $maximumCharges
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Les charges doivent être comprises entre 0 et %d.',
                    $maximumCharges,
                ),
            );
        }

        $this->currentCharges =
            $currentCharges;

        $this->touch();

        return $this;
    }

    public function adjustCharges(
        int $change,
    ): static {
        if (
            $this->currentCharges === null
        ) {
            throw new \InvalidArgumentException(
                'Cet objet ne possède pas de charges.',
            );
        }

        return $this->setCurrentCharges(
            $this->currentCharges + $change,
        );
    }

    public function isAttuned(): bool
    {
        return $this->attuned;
    }

    public function setAttuned(
        bool $attuned,
        bool $infusionRequiresAttunement = false,
    ): static {
        if (
            $attuned
            && !$infusionRequiresAttunement
            && !$this->magicItem
                ?->requiresAttunement()
        ) {
            throw new \InvalidArgumentException(
                'Cet objet ne nécessite pas d’harmonisation.',
            );
        }

        $this->attuned = $attuned;
        $this->touch();

        return $this;
    }

    public function isEquipped(): bool
    {
        return $this->equipped;
    }

    public function setEquipped(
        bool $equipped,
    ): static {
        if ($equipped && !$this->magicItem?->isEquippable()) {
            throw new \InvalidArgumentException('Cet objet ne peut pas être équipé.');
        }
        $this->equipped = $equipped;
        $this->equippedSlot = $equipped ? $this->magicItem?->getEquipmentSlot() : null;
        $this->handsUsed = $equipped && $this->equippedSlot === 'hand'
            ? ($this->magicItem?->getHandUsage() === 'two' ? 2 : 1) : null;
        $this->touch();

        return $this;
    }

    public function isEffectActive(): bool
    {
        if ($this->magicItem === null || !$this->equipped) {
            return false;
        }

        return (
            !$this->magicItem
                ->requiresAttunement()
            || $this->attuned
        );
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(
        ?string $notes,
    ): static {
        $notes =
            $notes !== null
                ? trim($notes)
                : null;

        $this->notes =
            $notes !== ''
                ? $notes
                : null;

        $this->touch();

        return $this;
    }

    public function getAcquiredAt():
        DateTimeImmutable {
        return $this->acquiredAt;
    }

    public function getUpdatedAt():
        DateTimeImmutable {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt =
            new DateTimeImmutable();
    }
}
