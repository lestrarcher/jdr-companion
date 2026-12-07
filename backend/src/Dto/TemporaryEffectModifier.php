<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\{Ability, TemporaryEffectModifierType};
use App\Service\ArmorClassEffectSchema;

/** Versioned temporary effect operation; roll definitions use the shared schema. */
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
        public array $contextRules = [],
    ) {}

    public static function fromArray(array $data): self
    {
        $contextRules = array_intersect_key($data, array_flip(['conditions', 'classScaling']));
        if ($contextRules !== []) {
            \App\Service\TemporaryEffectContributionRules::validate($contextRules);
            $inner = self::fromArray(array_diff_key($data, $contextRules));
            if (isset($contextRules['classScaling']) && $inner->type !== TemporaryEffectModifierType::WeaponDamageBonus) throw new \InvalidArgumentException('Progression de dégâts attendue.');
            return new self($inner->key, $inner->type, $inner->value, $inner->ability, $inner->minimum, $inner->scope, $inner->formula, $contextRules);
        }
        if (!is_string($data['key'] ?? null) || !preg_match('/\A[a-z][a-z0-9-]{0,49}\z/', $data['key'])
            || !is_string($data['type'] ?? null) || ($type = TemporaryEffectModifierType::tryFrom($data['type'])) === null) {
            throw new \InvalidArgumentException('Identité de modificateur invalide.');
        }
        if (\App\Service\RollModifierSchema::isRollType($type->value)) {
            \App\Service\RollModifierSchema::validate([$data]);
            return new self($data['key'], $type, $data['value'] ?? null,
                isset($data['ability']) ? Ability::from($data['ability']) : null,
                $data['minimum'] ?? null, $data['scope']);
        }
        if (in_array($type, [TemporaryEffectModifierType::WeaponDamageBonus, TemporaryEffectModifierType::DamageResistance, TemporaryEffectModifierType::DamageVulnerability, TemporaryEffectModifierType::DamageImmunity, TemporaryEffectModifierType::Restriction], true)) {
            $allowed = $type === TemporaryEffectModifierType::WeaponDamageBonus ? ['key', 'type', 'scope', 'value'] : ['key', 'type', 'scope'];
            if (array_diff(array_keys($data), $allowed) || !is_string($data['scope'] ?? null)) throw new \InvalidArgumentException('Contribution invalide.');
            $valid = match ($type) {
                TemporaryEffectModifierType::WeaponDamageBonus => in_array($data['scope'], ['melee:strength', 'thrown:strength'], true) && is_int($data['value'] ?? null) && $data['value'] > 0 && $data['value'] <= 30,
                TemporaryEffectModifierType::DamageResistance, TemporaryEffectModifierType::DamageVulnerability, TemporaryEffectModifierType::DamageImmunity => \App\Enum\DamageType::tryFrom($data['scope']) !== null,
                TemporaryEffectModifierType::Restriction => in_array($data['scope'], ['spellcasting', 'concentration'], true),
            };
            if (!$valid) throw new \InvalidArgumentException('Cible de contribution invalide.');
            return new self($data['key'], $type, $data['value'] ?? null, scope: $data['scope']);
        }
        if ($type === TemporaryEffectModifierType::MinimumSize) {
            if (array_diff(array_keys($data), ['key', 'type', 'scope']) || !is_string($data['scope'] ?? null) || \App\Enum\CreatureSize::tryFrom($data['scope']) === null) throw new \InvalidArgumentException('Taille invalide.');
            return new self($data['key'], $type, scope: $data['scope']);
        }
        if ($type === TemporaryEffectModifierType::ReachBonus) {
            if (array_diff(array_keys($data), ['key', 'type', 'value']) || !is_int($data['value'] ?? null) || $data['value'] < 1 || $data['value'] > 20) throw new \InvalidArgumentException('Bonus d’allonge invalide.');
            return new self($data['key'], $type, $data['value']); // Units of 1.5 m.
        }
        $allowed = match ($type) {
            TemporaryEffectModifierType::ArmorClassFormula => ['formula'],

            TemporaryEffectModifierType::WalkingSpeedBonus => ['value'],
            TemporaryEffectModifierType::ArmorClassBonus => ['value', 'ability', 'minimum'],
            default => throw new \LogicException('Type non pris en charge.'),
        };
        if (array_diff(array_keys($data), ['key', 'type', ...$allowed])) throw new \InvalidArgumentException('Champ de modificateur inconnu.');
        if ($type === TemporaryEffectModifierType::ArmorClassFormula) {
            $formula = $data['formula'] ?? null;
            if (!is_array($formula)) throw new \InvalidArgumentException('Formule manquante.');
            ArmorClassEffectSchema::validate([$formula]);
            if ($formula['type'] !== 'formula') throw new \InvalidArgumentException('Formule alternative requise.');
            return new self($data['key'], $type, formula: $formula);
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
        if (\App\Service\RollModifierSchema::isRollType($this->type->value)) {
            if ($this->ability !== null) $result += ['ability' => $this->ability->value, 'minimum' => $this->minimum];
            elseif ($this->value !== null) $result['value'] = $this->value;
            return \App\Service\RollModifierSchema::resolve($result, $abilityModifiers);
        }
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

    public function resolveInContext(TemporaryEffectContext $context): ?array
    {
        if (!\App\Service\TemporaryEffectContributionRules::applies($this->contextRules, $context)) return null;
        $result = $this->resolve($context->abilityModifiers);
        if (isset($this->contextRules['classScaling'])) {
            $scaling = $this->contextRules['classScaling'];
            foreach ($scaling['steps'] as $step) if ($context->classLevel($scaling['class']) >= $step['level']) $result['value'] = $step['value'];
        }
        return $result;
    }
}
