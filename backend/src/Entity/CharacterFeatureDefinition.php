<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\ReferenceOrigin;
use App\Enum\FeatureActivationType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'character_feature_definition')]
#[ORM\UniqueConstraint(name: 'uniq_character_feature_slug', columns: ['slug'])]
#[ORM\Index(name: 'idx_character_feature_definition_owner', columns: ['owner_id'])]
#[ORM\Index(name: 'idx_feature_icon', columns: ['icon_id'])]
#[ORM\HasLifecycleCallbacks]
class CharacterFeatureDefinition
{
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $commonActionGrants = null;

    public function getCommonActionGrants(): ?array { return $this->commonActionGrants; }

    public function configureCommonActionGrants(?array $configuration): static
    {
        $this->commonActionGrants = \App\Service\CommonActionGrantSchema::validate($configuration);
        $this->touch();
        return $this;
    }

    #[ORM\ManyToOne(targetEntity: ReferenceIcon::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?ReferenceIcon $icon = null;

    public function getIcon(): ?ReferenceIcon { return $this->icon; }
    public function setIcon(?ReferenceIcon $icon): self { $this->icon = $icon; return $this; }

    #[ORM\Column(type: 'json', options: ['default' => '[]'])]
    private array $rollModifiers = [];

    #[ORM\Column(type: 'json', options: ['default' => '[]'])]
    private array $damageAffinities = [];

    public function getDamageAffinities(): array { return $this->damageAffinities; }

    public function configureDamageAffinities(array $affinities): static
    {
        $this->damageAffinities = \App\Service\DamageAffinitySchema::validate($affinities);
        $this->touch();
        return $this;
    }

    public function getRollModifiers(): array { return $this->rollModifiers; }

    public function configureRollModifiers(array $modifiers): static
    {
        $this->rollModifiers = \App\Service\RollModifierSchema::validate($modifiers);
        $this->touch();
        return $this;
    }

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $abilityScoreEffects = null;

    public function getAbilityScoreEffects(): ?array { return $this->abilityScoreEffects; }

    public function configureAbilityScoreEffects(?array $effects): static
    {
        $this->abilityScoreEffects = $effects === null ? null : \App\Service\AbilityScoreEffectSchema::validate($effects);
        $this->touch();
        return $this;
    }

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $attackEffects = null;

    public function getAttackEffects(): ?array { return $this->attackEffects; }

    public function configureAttackEffects(?array $effects): static
    {
        $this->attackEffects = $effects === null ? null : \App\Service\FeatureAttackEffectSchema::validate($effects);
        $this->touch();
        return $this;
    }

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $hitPointEffects = null;

    public function getHitPointEffects(): ?array { return $this->hitPointEffects; }

    public function configureHitPointEffects(?array $effects): static
    {
        $this->hitPointEffects = $effects === null ? null : \App\Service\HitPointEffectSchema::validate($effects);
        $this->touch();
        return $this;
    }

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $armorClassEffects = null;

    public function getArmorClassEffects(): ?array { return $this->armorClassEffects; }

    public function configureArmorClassEffects(?array $effects): static
    {
        $this->armorClassEffects = $effects === null ? null : \App\Service\ArmorClassEffectSchema::validate($effects);
        $this->touch();
        return $this;
    }

    // Existing constructors and factories create official references only.
    #[ORM\Column(length: 8, enumType: ReferenceOrigin::class, options: ['default' => 'OFFICIAL'])]
    private ReferenceOrigin $origin = ReferenceOrigin::Official;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $owner = null;

    public function getOrigin(): ReferenceOrigin
    {
        return $this->origin;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    // No independent setters: custom creation is deliberately not exposed yet.
    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    #[ORM\PostLoad]
    public function validateReferenceOwnership(): void
    {
        if (($this->origin === ReferenceOrigin::Official) !== ($this->owner === null)) {
            throw new \LogicException('Invalid reference origin/owner pair.');
        }
    }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100, unique: true)]
    private string $slug;

    #[ORM\Column(length: 150)]
    private string $name;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(enumType: FeatureActivationType::class)]
    private FeatureActivationType $activationType = FeatureActivationType::Passive;

    /**
     * Ressource consommable éventuellement utilisée par cette capacité.
     *
     * Exemples :
     * - Rage -> ressource "Rage"
     * - Présage -> ressource "Dés de présage"
     * - Vision dans le noir -> aucune ressource
     * - Attaque supplémentaire -> aucune ressource
     */
    #[ORM\ManyToOne(targetEntity: TrackableResourceDefinition::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?TrackableResourceDefinition $resourceDefinition = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $visible = true;

    #[ORM\Column]
    private bool $custom = false;

    #[ORM\Column]
    private DateTimeImmutable $createdAt;

    #[ORM\Column]
    private DateTimeImmutable $updatedAt;

    public function __construct(string $slug, string $name)
    {
        $this->setSlug($slug);
        $this->setName($name);

        $now = new DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $slug = strtolower(trim($slug));

        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            throw new \InvalidArgumentException('Le slug de la capacité est invalide.');
        }

        $this->slug = $slug;
        $this->touch();

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $name = trim($name);

        if ($name === '') {
            throw new \InvalidArgumentException('Le nom de la capacité est obligatoire.');
        }

        $this->name = $name;
        $this->touch();

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $description = $description !== null ? trim($description) : null;
        $this->description = $description !== '' ? $description : null;
        $this->touch();

        return $this;
    }

    public function getActivationType(): FeatureActivationType
    {
        return $this->activationType;
    }

    public function setActivationType(FeatureActivationType $activationType): static
    {
        $this->activationType = $activationType;
        $this->touch();

        return $this;
    }

    public function getResourceDefinition(): ?TrackableResourceDefinition
    {
        return $this->resourceDefinition;
    }

    public function setResourceDefinition(?TrackableResourceDefinition $resourceDefinition): static
    {
        $this->resourceDefinition = $resourceDefinition;
        $this->touch();

        return $this;
    }

    public function usesResource(): bool
    {
        return $this->resourceDefinition !== null;
    }

    public function isVisible(): bool
    {
        return $this->visible;
    }

    public function setVisible(bool $visible): static
    {
        $this->visible = $visible;
        $this->touch();

        return $this;
    }

    public function isCustom(): bool
    {
        return $this->custom;
    }

    public function setCustom(bool $custom): static
    {
        $this->custom = $custom;
        $this->touch();

        return $this;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    private function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }
}
