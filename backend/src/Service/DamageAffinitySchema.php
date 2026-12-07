<?php
declare(strict_types=1);
namespace App\Service;

use App\Enum\DamageType;

final class DamageAffinitySchema
{
    public static function validate(mixed $rows): array
    {
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100) throw new \InvalidArgumentException('Affinités de dégâts invalides.');
        $result = [];
        foreach ($rows as $row) {
            if ($row instanceof \stdClass) $row = get_object_vars($row);
            if (!is_array($row) || array_diff(array_keys($row), ['kind', 'damageType', 'condition', 'replacementGroup', 'rank']) || !is_string($row['kind'] ?? null) || !in_array($row['kind'], ['resistance', 'vulnerability', 'immunity', 'normal'], true) || !is_string($row['damageType'] ?? null) || DamageType::tryFrom($row['damageType']) === null) throw new \InvalidArgumentException('Affinité de dégâts invalide.');
            $condition = $row['condition'] ?? null;
            if ($condition !== null && (!is_string($condition) || strlen($condition) > 1000 || str_contains($condition, "\0"))) throw new \InvalidArgumentException('Condition d’affinité invalide.');
            $condition = $condition === null ? null : (trim($condition) ?: null);
            $group = $row['replacementGroup'] ?? null;
            $rank = $row['rank'] ?? null;
            if ($group !== null && (!is_string($group) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $group))) throw new \InvalidArgumentException('Groupe de remplacement invalide.');
            if (($group === null) !== ($rank === null) || ($rank !== null && (!is_int($rank) || $rank < 1 || $rank > 10000)) || ($row['kind'] === 'normal' && $group === null)) throw new \InvalidArgumentException('Groupe et rang requis ensemble.');
            if ($row['kind'] === 'normal' && $condition !== null) throw new \InvalidArgumentException('Un remplacement normal ne peut pas être conditionnel.');
            $entry = ['kind' => $row['kind'], 'damageType' => $row['damageType'], 'condition' => $condition];
            if ($group !== null) $entry += ['replacementGroup' => $group, 'rank' => $rank];
            $result[json_encode($entry, JSON_THROW_ON_ERROR)] = $entry;
        }
        return array_values($result);
    }
}
