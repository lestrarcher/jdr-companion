<?php
declare(strict_types=1);
namespace App\Service;

final class ItemDamageAffinitySchema
{
    public static function validate(array $rows): array
    {
        if (!array_is_list($rows) || count($rows) > 100) throw new \InvalidArgumentException('Affinités de dégâts invalides.');
        $result = [];
        foreach ($rows as $row) {
            if ($row instanceof \stdClass) $row = get_object_vars($row);
            if (!is_array($row) || !in_array($row['activation'] ?? null, ['possession', 'equipped', 'attuned'], true)) throw new \InvalidArgumentException('Activation d’affinité invalide.');
            $activation = $row['activation'];
            unset($row['activation']);
            if (array_key_exists('replacementGroup', $row) || array_key_exists('rank', $row) || ($row['kind'] ?? null) === 'normal') throw new \InvalidArgumentException('Les groupes de remplacement sont réservés aux capacités.');
            $entry = DamageAffinitySchema::validate([$row])[0] + ['activation' => $activation];
            $result[json_encode($entry, JSON_THROW_ON_ERROR)] = $entry;
        }
        return array_values($result);
    }
}
