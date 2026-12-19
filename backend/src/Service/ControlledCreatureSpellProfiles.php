<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Beast;
use Doctrine\DBAL\{ArrayParameterType, Connection};

/** Read-only spell details from fixed grants on visible creature features. */
final readonly class ControlledCreatureSpellProfiles
{
    public function __construct(private Connection $db) {}

    public function forReference(Beast $reference, array $features): array
    {
        $ids = array_values(array_filter(array_column($features, 'id'), 'is_int'));
        if ($ids === []) return [];

        // Require the feature to be attached to this reference and respect catalogue ownership,
        // including the rule that an official feature cannot depend on a custom spell.
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
SELECT g.id, g.feature_id, g.casting_ability, g.casting_rules, g.resource_definition_id,
       s.id AS spell_id, s.name, s.level, s.casting_time, s.range, s.duration,
       s.concentration, s.description, s.higher_levels,
       r.base_maximum, r.maximum_type, r.recharge_type
FROM feature_spell_grant g
JOIN beast_feature b ON b.feature_definition_id = g.feature_id AND b.beast_id = :beast
JOIN character_feature_definition f ON f.id = g.feature_id AND f.visible = TRUE
JOIN spell_definition s ON s.id = g.spell_id
LEFT JOIN trackable_resource_definition r ON r.id = g.resource_definition_id
  AND (r.origin = 'OFFICIAL' OR (f.origin = 'CUSTOM' AND r.origin = 'CUSTOM' AND r.owner_id = f.owner_id))
WHERE g.feature_id IN (:ids) AND g.enabled = TRUE AND g.mode = 'fixed'
  AND (f.origin = 'OFFICIAL' OR (f.origin = 'CUSTOM' AND f.owner_id = :owner))
  AND (s.origin = 'OFFICIAL' OR (f.origin = 'CUSTOM' AND s.origin = 'CUSTOM' AND s.owner_id = f.owner_id))
ORDER BY s.level, s.name, g.id
SQL, ['beast'=>$reference->getId(), 'ids'=>$ids, 'owner'=>$reference->getOwner()?->getId()], ['ids'=>ArrayParameterType::INTEGER]);

        return array_map(static function (array $row): array {
            $rules = $row['casting_rules'] === null ? [] : json_decode($row['casting_rules'], true, 512, JSON_THROW_ON_ERROR);
            $methods = $rules['methods'] ?? [];
            $usage = null;
            if ((int) $row['level'] === 0 && $row['resource_definition_id'] === null && $methods === []) {
                $usage = ['kind'=>'at-will'];
            }
            foreach ($methods as $method) {
                if (($method['kind'] ?? null) !== 'resource') continue;
                $cost = $method['cost'] ?? null;
                if ($row['maximum_type'] === 'fixed' && is_int($cost) && $cost > 0) {
                    $usage = ['kind'=>'limited','maximum'=>intdiv((int) $row['base_maximum'], $cost), 'recharge'=>$row['recharge_type']];
                } else {
                    $usage = ['kind'=>'configured'];
                }
                break;
            }
            if ($usage === null && $row['resource_definition_id'] !== null) $usage = ['kind'=>'configured'];
            return [
                'grantId'=>(int) $row['id'], 'featureId'=>(int) $row['feature_id'], 'id'=>(int) $row['spell_id'],
                'name'=>$row['name'], 'level'=>(int) $row['level'], 'castingAbility'=>$row['casting_ability'],
                'castingTime'=>$row['casting_time'], 'range'=>$row['range'], 'duration'=>$row['duration'],
                'concentration'=>(bool) $row['concentration'], 'description'=>$row['description'], 'higherLevels'=>$row['higher_levels'],
                'usage'=>$usage,
            ];
        }, $rows);
    }
}
