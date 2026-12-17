<?php
declare(strict_types=1);
namespace App\Service;

use App\Enum\Ability;

/** Shared definition contract for roll modifiers, independent of their source. */
final class RollModifierSchema
{
    public static function isRollType(string $type): bool
    {
        return preg_match('/\A(skill|ability-check|saving-throw)-(advantage|disadvantage|bonus)\z/', $type) === 1;
    }

    public static function skills(): array
    {
        static $skills = null;
        if ($skills === null) {
            $data = json_decode(file_get_contents(__DIR__.'/../../data/reference/dnd-2014-proficiencies.json'), true, 512, JSON_THROW_ON_ERROR);
            $skills = [];
            foreach ($data['proficiencies'] as $row) if ($row['type'] === 'SKILL') $skills[$row['slug']] = $row;
        }
        return $skills;
    }

    public static function scopes(): array
    {
        return [
            'skills' => array_values(array_map(static fn ($s) => ['value' => $s['slug'], 'label' => $s['name']], self::skills())),
            'abilities' => array_map(static fn (Ability $a) => ['value' => $a->value, 'label' => $a->label()], Ability::cases()),
        ];
    }

    /** Validates definitions, not resolved contributions carrying provenance metadata. */
    public static function validate(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 20) throw new \InvalidArgumentException('Liste de modificateurs de jets invalide.');
        $rows = array_map(static fn ($row) => $row instanceof \stdClass ? get_object_vars($row) : $row, $rows);
        $keys = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['key'] ?? null) || !preg_match('/\A[a-z][a-z0-9-]{0,49}\z/', $row['key'])
                || isset($keys[$row['key']]) || !is_string($row['type'] ?? null) || !self::isRollType($row['type'])) {
                throw new \InvalidArgumentException('Identité de modificateur de jet invalide.');
            }
            $keys[$row['key']] = true;
            $bonus = str_ends_with($row['type'], '-bonus');
            $allowed = ['key', 'type', 'scope', ...($bonus ? ['value', 'ability', 'minimum'] : [])];
            $scope = $row['scope'] ?? null;
            if (array_diff(array_keys($row), $allowed) || !is_string($scope)
                || (str_starts_with($row['type'], 'skill-') ? !isset(self::skills()[$scope])
                    : (Ability::tryFrom($scope) === null && !(str_starts_with($row['type'], 'saving-throw-') && $scope === 'constitution:concentration')))) {
                throw new \InvalidArgumentException('Scope ou champ de modificateur de jet invalide.');
            }
            if (!$bonus) continue;
            if (array_key_exists('ability', $row)) {
                if (array_key_exists('value', $row) || !is_string($row['ability']) || Ability::tryFrom($row['ability']) === null
                    || !is_int($row['minimum'] ?? null) || $row['minimum'] < 0 || $row['minimum'] > 30) {
                    throw new \InvalidArgumentException('Bonus dynamique de jet invalide.');
                }
            } elseif (!is_int($row['value'] ?? null) || $row['value'] === 0 || abs($row['value']) > 30 || array_key_exists('minimum', $row)) {
                throw new \InvalidArgumentException('Bonus fixe de jet invalide.');
            }
        }
        return $rows;
    }

    public static function resolve(array $definition, array $abilityModifiers): array
    {
        self::validate([$definition]);
        if (isset($definition['ability'])) {
            $value = $abilityModifiers[$definition['ability']] ?? null;
            if (!is_int($value)) throw new \InvalidArgumentException('Modificateur de caractéristique explicite manquant.');
            $definition['value'] = max($definition['minimum'], $value);
            unset($definition['minimum']);
        }
        return $definition;
    }

    public static function describe(array $modifier): string
    {
        $scope = $modifier['scope'];
        $target = str_starts_with($modifier['type'], 'skill-') ? 'tests de compétence ('.self::skills()[$scope]['name'].')'
            : (str_starts_with($modifier['type'], 'ability-check-') ? 'tests de caractéristique (' : 'jets de sauvegarde (')
                .Ability::from(explode(':', $scope)[0])->label().')'
                .($scope === 'constitution:concentration' ? ' pour maintenir la concentration' : '');
        return str_ends_with($modifier['type'], '-bonus') ? sprintf('%+d aux %s', $modifier['value'], $target)
            : (str_ends_with($modifier['type'], '-disadvantage') ? 'Désavantage' : 'Avantage').' aux '.$target;
    }
}
