<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class TemporaryEffectDefinition
{
    /** @param list<TemporaryEffectModifier> $modifiers */
    private function __construct(
        public string $key,
        public int $version,
        public string $name,
        public string $sourceType,
        public string $sourceKey,
        public string $target,
        public string $durationLabel,
        public string $stackingGroup,
        public string $stackingPolicy,
        public bool $endOnShortRest,
        public bool $endOnLongRest,
        public array $equipmentConditions,
        public array $modifiers,
        public ?array $activation,
        public array $manualEndConditions,
        public array $informationalBenefits,
        public bool $concentration,
        public ?array $spellApplication,
        public ?TemporaryEffectGrant $grant,
    ) {}

    public static function fromArray(array $data): self
    {
        $required = ['key', 'version', 'name', 'sourceType', 'sourceKey', 'target', 'durationLabel',
            'stackingGroup', 'manualRemoval', 'endOnShortRest', 'endOnLongRest', 'equipmentConditions', 'modifiers'];
        if (array_diff($required, array_keys($data)) || array_diff(array_keys($data), [...$required, 'activation', 'manualEndConditions', 'informationalBenefits', 'concentration', 'spellApplication', 'stackingPolicy', 'grant'])) {
            throw new \InvalidArgumentException('Champs de définition invalides.');
        }
        foreach (['key', 'stackingGroup'] as $field) {
            if (!is_string($data[$field]) || !preg_match('/\A[a-z][a-z0-9-]{0,49}\z/', $data[$field])) {
                throw new \InvalidArgumentException('Clé de définition invalide.');
            }
        }
        foreach (['name', 'sourceKey', 'durationLabel'] as $field) {
            if (!is_string($data[$field]) || trim($data[$field]) === '' || mb_strlen($data[$field]) > 200) {
                throw new \InvalidArgumentException('Libellé ou source invalide.');
            }
        }
        if (!is_int($data['version']) || $data['version'] < 1
            || !in_array($data['sourceType'], ['spell', 'class-feature', 'standalone'], true)
            || !in_array($data['target'], ['self', 'character', 'other-character'], true)
            || $data['manualRemoval'] !== true || !is_bool($data['endOnShortRest']) || !is_bool($data['endOnLongRest'])) {
            throw new \InvalidArgumentException('Politique de définition invalide.');
        }
        if ($data['sourceType'] === 'standalone' && $data['sourceKey'] !== $data['key']) {
            throw new \InvalidArgumentException('Identité de brouillon incohérente.');
        }
        $policy = array_key_exists('stackingPolicy', $data) ? $data['stackingPolicy'] : ($data['sourceType'] === 'class-feature' ? 'reject' : 'coexist');
        if (!in_array($policy, ['replace', 'reject', 'coexist'], true) || ($policy === 'replace' && ($data['concentration'] ?? false))) {
            throw new \InvalidArgumentException('Politique de cumul invalide.');
        }
        $conditions = $data['equipmentConditions'];
        if (!is_array($conditions) || !array_is_list($conditions)
            || array_filter($conditions, static fn ($c) => !is_string($c) || !in_array($c, ['no-armor', 'no-medium-heavy-armor', 'no-shield'], true))
            || count(array_unique($conditions)) !== count($conditions)
            || (in_array('no-armor', $conditions, true) && in_array('no-medium-heavy-armor', $conditions, true))) {
            throw new \InvalidArgumentException('Conditions d’équipement invalides.');
        }
        $information = $data['informationalBenefits'] ?? [];
        if (!is_array($information) || !array_is_list($information)
            || array_filter($information, static fn ($text) => !is_string($text) || trim($text) === '')
            || (array_key_exists('concentration', $data) && !is_bool($data['concentration']))) {
            throw new \InvalidArgumentException('Informations d’effet invalides.');
        }
        if (array_sum(array_map(mb_strlen(...), $information)) > 5000) {
            throw new \InvalidArgumentException('La description informative ne doit pas dépasser 5 000 caractères au total.');
        }
        $application = $data['spellApplication'] ?? null;
        if (array_key_exists('spellApplication', $data)) {
            if (!is_array($application) || count($application) !== 4 || $data['sourceType'] !== 'spell' || !in_array($data['target'], ['self', 'character'], true)
                || !is_string($application['importKey'] ?? null) || trim($application['importKey']) === '' || strlen($application['importKey']) > 200
                || !is_int($application['baseLevel'] ?? null) || $application['baseLevel'] < 0 || $application['baseLevel'] > 9
                || !is_int($application['maximumTargets'] ?? null) || $application['maximumTargets'] < 1
                || !is_int($application['additionalTargetsPerLevel'] ?? null) || $application['additionalTargetsPerLevel'] < 0
                || ($application['baseLevel'] === 0 && $application['additionalTargetsPerLevel'] !== 0)
                || ($data['target'] === 'self' && ($application['maximumTargets'] !== 1 || $application['additionalTargetsPerLevel'] !== 0))
                || $application['maximumTargets'] + (9 - $application['baseLevel']) * $application['additionalTargetsPerLevel'] > 12) {
                throw new \InvalidArgumentException('Politique de ciblage invalide.');
            }
        }
        if (!is_array($data['modifiers']) || !array_is_list($data['modifiers']) || ($data['sourceType'] !== 'standalone' && $data['modifiers'] === [] && $information === []) || count($data['modifiers']) > 32) {
            throw new \InvalidArgumentException('Liste de modificateurs invalide.');
        }
        $modifiers = $keys = [];
        foreach ($data['modifiers'] as $row) {
            if (!is_array($row)) throw new \InvalidArgumentException('Modificateur invalide.');
            $modifier = TemporaryEffectModifier::fromArray($row);
            if (isset($keys[$modifier->key])) throw new \InvalidArgumentException('Clé de modificateur dupliquée.');
            $keys[$modifier->key] = true;
            $modifiers[] = $modifier;
        }
        $activation = $data['activation'] ?? null;
        if (array_key_exists('activation', $data) && (!is_array($activation)
            || ($activation['type'] ?? null) !== 'bonus_action'
            || !in_array($activation['uses'] ?? null, ['proficiency-bonus', 'resource'], true) || ($activation['recharge'] ?? null) !== 'long-rest'
            || (($activation['uses'] ?? null) === 'proficiency-bonus' ? count($activation) !== 3
                : count($activation) !== 3 && (count($activation) !== 5 || !is_string($activation['classSlug'] ?? null) || !preg_match('/\A[a-z][a-z0-9-]{0,99}\z/', $activation['classSlug']) || !is_int($activation['unlimitedAtLevel'] ?? null) || $activation['unlimitedAtLevel'] < 1 || $activation['unlimitedAtLevel'] > 20))
            || array_diff(array_keys($activation), ['type', 'uses', 'recharge', 'classSlug', 'unlimitedAtLevel'])
            || (isset($activation['classSlug']) !== isset($activation['unlimitedAtLevel']))
            || !in_array($data['sourceType'], ['class-feature', 'standalone'], true))) {
            throw new \InvalidArgumentException('Configuration d’activation invalide.');
        }
        $grant = null;
        if (array_key_exists('grant', $data)) {
            if (!is_array($data['grant']) || $activation === null || $data['sourceType'] !== 'class-feature' || $policy !== 'reject') throw new \InvalidArgumentException('Attribution consommable invalide.');
            $grant = TemporaryEffectGrant::fromArray($data['grant']);
        }
        $manual = $data['manualEndConditions'] ?? [];
        if (!is_array($manual) || !array_is_list($manual) || count($manual) > 10
            || array_filter($manual, static fn ($label) => !is_string($label) || trim($label) === '' || mb_strlen($label) > 300)) {
            throw new \InvalidArgumentException('Conditions de fin manuelle invalides.');
        }
        return new self($data['key'], $data['version'], $data['name'], $data['sourceType'], $data['sourceKey'],
            $data['target'], $data['durationLabel'], $data['stackingGroup'], $policy, $data['endOnShortRest'],
            $data['endOnLongRest'], $conditions, $modifiers, $activation, $manual, $information, $data['concentration'] ?? false, $application, $grant);
    }

    public function equipmentFailure(TemporaryEffectContext $context): ?string
    {
        foreach ($this->equipmentConditions as $condition) {
            $failed = match ($condition) {
                'no-armor' => $context->armorType !== null,
                // Unknown armor is not assumed to be light.
                'no-medium-heavy-armor' => in_array($context->armorType, ['medium', 'heavy', 'unknown'], true),
                'no-shield' => $context->shield,
            };
            if ($failed) return $condition;
        }
        return null;
    }
}
