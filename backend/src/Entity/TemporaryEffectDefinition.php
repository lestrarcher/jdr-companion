<?php

declare(strict_types=1);

namespace App\Entity;

use App\Dto\TemporaryEffectDefinition as Definition;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'temporary_effect_definition')]
#[ORM\UniqueConstraint(name: 'uniq_temporary_effect_version', columns: ['effect_key', 'version'])]
#[ORM\Index(name: 'idx_effect_icon', columns: ['icon_id'])]
#[ORM\Index(name: 'idx_temporary_effect_spell', columns: ['spell_id'])]
#[ORM\Index(name: 'idx_temporary_effect_feature', columns: ['feature_id'])]
#[ORM\Index(name: 'idx_temporary_effect_owner', columns: ['owner_id'])]
#[ORM\UniqueConstraint(name: 'uniq_temporary_effect_enabled', columns: ['effect_key'], options: ['where' => 'enabled'])]
class TemporaryEffectDefinition
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    // Shared visual metadata lives on the immutable identity row (version 1).
    // Later mechanical versions never copy or override this association.
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?ReferenceIcon $icon = null;

    #[ORM\Column(length: 50)]
    private string $effectKey;

    #[ORM\Column]
    private int $version;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?SpellDefinition $spell;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CharacterFeatureDefinition $feature;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $owner = null;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $payload;

    #[ORM\Column]
    private bool $enabled;

    public function __construct(array $payload, ?SpellDefinition $spell, ?CharacterFeatureDefinition $feature, bool $enabled = false, ?User $owner = null)
    {
        $definition = Definition::fromArray($payload);
        if ($definition->sourceType === 'standalone') {
            if ($spell !== null || $feature !== null || $enabled) {
                throw new \InvalidArgumentException('Un brouillon indépendant ne peut pas être activé ni lié.');
            }
        } elseif ($owner !== null) {
            throw new \InvalidArgumentException('Le propriétaire d’un effet lié est défini par sa source.');
        } elseif ($definition->sourceType === 'spell') {
            if ($spell === null || $feature !== null || $spell->getImportKey() !== ($definition->spellApplication['importKey'] ?? null) || $spell->getEdition() !== '2014') {
                throw new \InvalidArgumentException('Source de sort incohérente.');
            }
        } elseif ($feature === null || $spell !== null || $feature->getSlug() !== $definition->sourceKey) {
            throw new \InvalidArgumentException('Source de capacité incohérente.');
        }
        $this->effectKey = $definition->key;
        $this->version = $definition->version;
        $this->payload = $payload;
        $this->spell = $spell;
        $this->feature = $feature;
        $this->enabled = $enabled;
        $this->owner = $owner;
    }

    public function getOwner(): ?User { return $this->owner; }
    public function getId(): ?int { return $this->id; }
    public function getEffectKey(): string { return $this->effectKey; }
    public function getVersion(): int { return $this->version; }
    public function getSpell(): ?SpellDefinition { return $this->spell; }
    public function getFeature(): ?CharacterFeatureDefinition { return $this->feature; }
    public function isEnabled(): bool { return $this->enabled; }
    public function toDefinition(): Definition { return Definition::fromArray($this->payload); }
}
