<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\{Ability, TemporaryEffectModifierType};
use App\Service\ArmorClassEffectSchema;

/** Only the five operations needed by the pilots are supported. */
final readonly class TemporaryEffectModifier
{
    private function __construct(
        public string $key,
        public TemporaryEffectModifierType $type,
        public ?int $value = null,
        public ?Ability $ability = null,
        public ?int $minimum = null,
        public ?string $scope = null,
        public ?array $formula = null,
    ) {}

    public static function fromArray(array $data): self
    {
        if (!is_string($data['key'] ?? null) || !preg_match('/\A[a-z][a-z0-9-]{0,49}\z/', $data['key'])
            || !is_string($data['type'] ?? null) || ($type = TemporaryEffectModifierType::tryFrom($data['type'])) === null) {
            throw new \InvalidArgumentException('Identité de modificateur invalide.');
        }
        $allowed = match ($type) {
            TemporaryEffectModifierType::ArmorClassFormula => ['formula'],
            TemporaryEffectModifierType::SkillAdvantage => ['scope'],
            TemporaryEffectModifierType::WalkingSpeedBonus => ['value'],
            TemporaryEffectModifierType::ArmorClassBonus => ['value', 'ability', 'minimum'],
            TemporaryEffectModifierType::SavingThrowBonus => ['value', 'ability', 'minimum', 'scope'],
        };
        if (array_diff(array_keys($data), ['key', 'type', ...$allowed])) throw new \InvalidArgumentException('Champ de modificateur inconnu.');
        if ($type === TemporaryEffectModifierType::ArmorClassFormula) {
            $formula = $data['formula'] ?? null;
            if (!is_array($formula)) throw new \InvalidArgumentException('Formule manquante.');
            ArmorClassEffectSchema::validate([$formula]);
            if ($formula['type'] !== 'formula') throw new \InvalidArgumentException('Formule alternative requise.');
            return new self($data['key'], $type, formula: $formula);
        }
        if ($type === TemporaryEffectModifierType::SkillAdvantage) {
            if (($data['scope'] ?? null) !== 'acrobatics') throw new \InvalidArgumentException('Compétence non prise en charge.');
            return new self($data['key'], $type, scope: 'acrobatics');
        }
        if ($type === TemporaryEffectModifierType::SavingThrowBonus && ($data['scope'] ?? null) !== 'constitution:concentration') {
            throw new \InvalidArgumentException('Le bonus doit être limité aux sauvegardes de concentration.');
        }
        $ability = null;
        if (array_key_exists('ability', $data)) {
            if ($type === TemporaryEffectModifierType::WalkingSpeedBonus || array_key_exists('value', $data)
                || !is_string($data['ability']) || ($ability = Ability::tryFrom($data['ability'])) === null
                || !is_int($data['minimum'] ?? null) || $data['minimum'] < 0 || $data['minimum'] > 30) {
                throw new \InvalidArgumentException('Bonus dynamique invalide.');
            }
        } elseif (!is_int($data['value'] ?? null) || $data['value'] < 1 || $data['value'] > 30 || array_key_exists('minimum', $data)) {
            throw new \InvalidArgumentException('Bonus fixe invalide.');
        }
        return new self($data['key'], $type, $data['value'] ?? null, $ability, $data['minimum'] ?? null, $data['scope'] ?? null);
    }

    /** Dynamic values are resolved from explicit effective ability modifiers, never permanent adjustments. */
    public function resolve(array $abilityModifiers): array
    {
        $result = ['key' => $this->key, 'type' => $this->type->value];
        if ($this->formula !== null) return $result + ['formula' => $this->formula];
        if ($this->scope !== null) $result['scope'] = $this->scope;
        if ($this->type === TemporaryEffectModifierType::SkillAdvantage) return $result;
        if ($this->ability !== null) {
            $modifier = $abilityModifiers[$this->ability->value] ?? null;
            if (!is_int($modifier)) throw new \InvalidArgumentException('Modificateur de caractéristique explicite manquant.');
            $result['ability'] = $this->ability->value;
            $result['value'] = max($this->minimum, $modifier);
        } else {
            $result['value'] = $this->value;
        }
        return $result;
    }
}
