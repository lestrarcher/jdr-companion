<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A named state (one option), renewed at the end of a long rest.
 * Ownership and applicability are inherited from its source feature. */
#[ORM\Entity]
#[ORM\Table(name: 'post_rest_choice_definition')]
#[ORM\Index(name: 'idx_post_rest_choice_feature', columns: ['feature_id'])]
#[ORM\HasLifecycleCallbacks]
class PostRestChoiceDefinition
{
    #[ORM\Id]
    #[ORM\Column(name: 'choice_key', length: 100)]
    private string $key;

    #[ORM\ManyToOne(targetEntity: CharacterFeatureDefinition::class)]
    #[ORM\JoinColumn(name: 'feature_id', nullable: false, onDelete: 'CASCADE')]
    private CharacterFeatureDefinition $feature;

    #[ORM\Column(length: 120)]
    private string $label;

    /** @var list<array{key: string, label: string, description?: string, minimumCharacterLevel?: int}> */
    #[ORM\Column(type: 'json')]
    private array $options;

    public function __construct(string $key, CharacterFeatureDefinition $feature, string $label, array $options)
    {
        $this->key = $key;
        $this->feature = $feature;
        $this->label = trim($label);
        $this->options = $options;
        $this->validate();
    }

    public function getKey(): string { return $this->key; }
    public function getFeature(): CharacterFeatureDefinition { return $this->feature; }
    public function getLabel(): string { return $this->label; }
    public function getOptions(): array { return $this->options; }

    /** The choice identities stay immutable; only presentation is configurable. */
    public function updatePresentation(string $optionKey, string $description, int $minimumCharacterLevel): void
    {
        $this->options = self::withPresentation($this->options, $optionKey, $description, $minimumCharacterLevel);
    }

    /** Also used by the DBAL editor, which locks the existing row before writing. */
    public static function withPresentation(array $options, string $optionKey, string $description, int $minimumCharacterLevel): array
    {
        $description = trim($description);
        self::validatePresentation($description, $minimumCharacterLevel);
        foreach ($options as $index => $option) {
            if ($option['key'] !== $optionKey) continue;
            $options[$index]['description'] = $description;
            $options[$index]['minimumCharacterLevel'] = $minimumCharacterLevel;
            return $options;
        }
        throw new \InvalidArgumentException('Option post-repos inconnue.');
    }

    private static function validatePresentation(mixed $description, mixed $minimumCharacterLevel): void
    {
        if (!is_string($description) || mb_strlen($description) > 4000
            || !is_int($minimumCharacterLevel) || $minimumCharacterLevel < 1 || $minimumCharacterLevel > 20) {
            throw new \InvalidArgumentException('Description (4000 caractères maximum) et niveau de personnage (1 à 20) invalides.');
        }
    }

    /** A presentation change must never invalidate already confirmed selections. */
    public function identities(): array
    {
        return array_map(static fn (array $option): array => ['key'=>$option['key'], 'label'=>$option['label']], $this->options);
    }

    public function allows(string $option): bool
    {
        return in_array($option, array_column($this->options, 'key'), true);
    }

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    #[ORM\PostLoad]
    public function validate(): void
    {
        if (!self::validKey($this->key) || $this->label === '' || mb_strlen($this->label) > 120
            || !array_is_list($this->options) || count($this->options) < 2 || count($this->options) > 100) {
            throw new \InvalidArgumentException('Définition de choix post-repos invalide.');
        }

        $seen = [];
        foreach ($this->options as $option) {
            if (!is_array($option) || array_diff(array_keys($option), ['key','label','description','minimumCharacterLevel'])
                || !is_string($option['key'] ?? null) || !self::validKey($option['key'])
                || !is_string($option['label'] ?? null) || trim($option['label']) === ''
                || mb_strlen($option['label']) > 120 || isset($seen[$option['key']])) {
                throw new \InvalidArgumentException('Option de choix post-repos invalide ou dupliquée.');
            }
            if (array_key_exists('description', $option) || array_key_exists('minimumCharacterLevel', $option)) {
                self::validatePresentation($option['description'] ?? null, $option['minimumCharacterLevel'] ?? null);
            }
            $seen[$option['key']] = true;
        }
    }

    private static function validKey(string $key): bool
    {
        return strlen($key) <= 100 && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $key) === 1;
    }
}
