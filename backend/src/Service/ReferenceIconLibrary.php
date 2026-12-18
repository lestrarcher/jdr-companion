<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use App\Entity\{ReferenceIcon, User};
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final readonly class ReferenceIconLibrary
{
    public const CATEGORIES = ['spell', 'feature', 'action', 'condition', 'item', 'other'];
    public const GENERIC_URL = '/assets/icons/reference-generic.svg';

    public function __construct(private Connection $db) {}

    public static function serialize(array $row): array
    {
        return ['id' => (int)$row['id'], 'name' => $row['name'], 'category' => $row['category'], 'url' => '/api/reference/icons/image/'.$row['filename']];
    }

    /** Project shared icon metadata; a supplied batch avoids lazy queries in character reads. */
    public static function visual(?ReferenceIcon $icon, ?array $batch = null): array
    {
        if ($icon === null) return ['iconId' => null, 'iconUrl' => self::GENERIC_URL, 'iconName' => null];
        $id = $icon->getId();
        if ($batch !== null) {
            $row = $batch[$id] ?? null;
            return ['iconId' => $row['id'] ?? null, 'iconUrl' => $row['url'] ?? self::GENERIC_URL, 'iconName' => $row['name'] ?? null];
        }
        return ['iconId' => $id, 'iconUrl' => '/api/reference/icons/image/'.$icon->getFilename(), 'iconName' => $icon->getName()];
    }

    public function validate(mixed $id): ?int
    {
        if ($id === null) return null;
        if (!is_int($id) || $id < 1 || !$this->db->fetchOne('SELECT id FROM reference_icon WHERE id = ? FOR SHARE', [$id])) {
            throw new BadRequestHttpException('Icône inconnue ou référence invalide.');
        }
        return $id;
    }

    /** Count hidden uses, but never disclose another GM's private names or identifiers. */
    public function usages(int $id, User $actor): array
    {
        $items = []; $hidden = [];
        foreach ($this->db->fetchAllAssociative('SELECT DISTINCT f.id,f.name,f.origin,f.owner_id FROM character_feature_definition f WHERE f.id IN (
            SELECT feature_id FROM feature_choice_icon WHERE icon_id=:id
            UNION SELECT d.feature_id FROM post_rest_choice_icon c JOIN post_rest_choice_definition d ON d.choice_key=c.choice_key WHERE c.icon_id=:id
        ) ORDER BY f.name,f.id', ['id'=>$id]) as $row) {
            if (!(($row['origin'] === 'OFFICIAL' && $row['owner_id'] === null) || ($row['origin'] === 'CUSTOM' && (int)$row['owner_id'] === $actor->getId()))) {
                $hidden['conditional-feature:'.$row['id']] = true; continue;
            }
            $items[] = ['type'=>'feature', 'name'=>$row['name'], 'origin'=>$row['origin'], 'inherited'=>false, 'versions'=>[]];
        }
        foreach ($this->db->fetchAllAssociative('SELECT id,name,origin,owner_id FROM character_feature_definition WHERE icon_id=? ORDER BY name,id', [$id]) as $row) {
            if (!(($row['origin'] === 'OFFICIAL' && $row['owner_id'] === null) || ($row['origin'] === 'CUSTOM' && (int)$row['owner_id'] === $actor->getId()))) {
                $hidden['feature:'.$row['id']] = true; continue;
            }
            $items[] = ['type'=>'feature', 'name'=>$row['name'], 'origin'=>$row['origin'], 'inherited'=>false, 'versions'=>[]];
        }
        foreach ($this->db->fetchAllAssociative('SELECT id,name,origin,owner_id FROM spell_definition WHERE icon_id=? ORDER BY name,id', [$id]) as $row) {
            if (!(($row['origin'] === 'OFFICIAL' && $row['owner_id'] === null) || ($row['origin'] === 'CUSTOM' && (int)$row['owner_id'] === $actor->getId()))) {
                $hidden['spell:'.$row['id']] = true; continue;
            }
            $items[] = ['type'=>'spell', 'name'=>$row['name'], 'origin'=>$row['origin'], 'inherited'=>false, 'versions'=>[]];
        }
        foreach ($this->db->fetchAllAssociative('SELECT id,name,origin,owner_id FROM feat WHERE icon_id=? ORDER BY name,id', [$id]) as $row) {
            if (!(($row['origin'] === 'OFFICIAL' && $row['owner_id'] === null) || ($row['origin'] === 'CUSTOM' && (int)$row['owner_id'] === $actor->getId()))) {
                $hidden['feat:'.$row['id']] = true; continue;
            }
            $items[] = ['type'=>'feat', 'name'=>$row['name'], 'origin'=>$row['origin'], 'inherited'=>false, 'versions'=>[]];
        }
        foreach ($this->db->fetchAllAssociative('SELECT action_key FROM common_action_icon WHERE icon_id=? ORDER BY action_key', [$id]) as $row) {
            $definition = CommonActionIconCatalogue::definition($row['action_key']);
            // Include even a historic key so deletion can never hide a use.
            $items[] = ['type'=>'action', 'name'=>$definition === null ? $row['action_key'] : $definition['group'].' — '.$definition['name'], 'origin'=>'OFFICIAL', 'inherited'=>false, 'versions'=>[]];
        }
        $effects = [];
        $rows = $this->db->fetchAllAssociative("SELECT e.effect_key,e.version,e.payload->>'name' AS name, identity.icon_id,
            COALESCE(f.origin,s.origin,CASE WHEN e.owner_id IS NULL THEN 'OFFICIAL' ELSE 'CUSTOM' END) AS origin,
            COALESCE(f.owner_id,s.owner_id,e.owner_id) AS owner_id
            FROM temporary_effect_definition e
            JOIN temporary_effect_definition identity ON identity.effect_key=e.effect_key AND identity.version=1
            LEFT JOIN spell_definition s ON s.id=e.spell_id
            LEFT JOIN character_feature_definition f ON f.id=e.feature_id
            WHERE identity.icon_id=:id OR (identity.icon_id IS NULL AND COALESCE(s.icon_id,f.icon_id)=:id)
            ORDER BY e.effect_key,e.version DESC", ['id'=>$id]);
        foreach ($rows as $row) {
            if (!(($row['origin'] === 'OFFICIAL' && $row['owner_id'] === null) || ($row['origin'] === 'CUSTOM' && (int)$row['owner_id'] === $actor->getId()))) {
                $hidden['effect:'.$row['effect_key']] = true; continue;
            }
            $key = $row['effect_key'];
            $effects[$key] ??= ['type'=>'effect', 'name'=>$row['name'], 'origin'=>$row['origin'], 'inherited'=>$row['icon_id'] === null, 'versions'=>[]];
            $effects[$key]['versions'][] = (int)$row['version'];
        }
        $items = [...$items, ...array_values($effects)];
        return ['items'=>$items, 'hiddenCount'=>count($hidden), 'total'=>count($items)+count($hidden)];
    }

    /** Batched read; no cache survives an edit. */
    public function many(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) return [];
        $result = [];
        foreach ($this->db->fetchAllAssociative('SELECT * FROM reference_icon WHERE id IN (?)', [$ids], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) as $row) {
            $result[(int)$row['id']] = self::serialize($row);
        }
        return $result;
    }

    /** Icon DTOs indexed by choice key and option key; callers supply visible definitions. */
    public function postRestOptions(array $keys): array
    {
        if ($keys === []) return [];
        $result = [];
        foreach ($this->db->fetchAllAssociative('SELECT c.choice_key, c.option_key, i.* FROM post_rest_choice_icon c JOIN reference_icon i ON i.id=c.icon_id WHERE c.choice_key IN (?)',
            [$keys], [\Doctrine\DBAL\ArrayParameterType::STRING]) as $row) {
            $result[$row['choice_key']][$row['option_key']] = self::serialize($row);
        }
        return $result;
    }

    /** Historical HP effects have no definition version. Resolve their official source spell. */
    public function legacyEffectIcons(array $types): array
    {
        $keys = ['aid' => 'aidedd-2014:aide', 'heroes-feast' => 'aidedd-2014:festin-des-heros'];
        $keys = array_intersect_key($keys, array_flip($types));
        if ($keys === []) return [];
        $result = [];
        foreach ($this->db->fetchAllAssociative("SELECT s.import_key, i.filename FROM spell_definition s JOIN reference_icon i ON i.id=s.icon_id WHERE s.origin='OFFICIAL' AND s.owner_id IS NULL AND s.edition='2014' AND s.import_key IN (?)", [array_values($keys)], [\Doctrine\DBAL\ArrayParameterType::STRING]) as $row) {
            $result[array_search($row['import_key'], $keys, true)] = '/api/reference/icons/image/'.$row['filename'];
        }
        return $result;
    }

    /** Visuals use the current identity override and the selected version's source spell or feature. */
    public function effects(array $keys): array
    {
        if ($keys === []) return [];
        $rows = $this->db->fetchAllAssociative('SELECT e.effect_key, e.version, identity.icon_id, s.icon_id AS spell_icon_id, f.icon_id AS feature_icon_id FROM temporary_effect_definition e JOIN temporary_effect_definition identity ON identity.effect_key=e.effect_key AND identity.version=1 LEFT JOIN spell_definition s ON s.id=e.spell_id LEFT JOIN character_feature_definition f ON f.id=e.feature_id WHERE e.effect_key IN (?)', [$keys], [\Doctrine\DBAL\ArrayParameterType::STRING]);
        $icons = $this->many([...array_column($rows, 'icon_id'), ...array_column($rows, 'spell_icon_id'), ...array_column($rows, 'feature_icon_id')]);
        $result = [];
        foreach ($rows as $row) {
            $own = $icons[$row['icon_id']] ?? null;
            $inherited = $icons[$row['spell_icon_id']] ?? $icons[$row['feature_icon_id']] ?? null;
            $result[$row['effect_key'].':'.$row['version']] = [
                'iconId' => $own['id'] ?? null, 'icon' => $own, 'inheritedIcon' => $inherited,
                'iconUrl' => $own['url'] ?? $inherited['url'] ?? self::GENERIC_URL,
                'iconSource' => $own !== null ? 'effect' : ($inherited !== null ? ($row['spell_icon_id'] !== null ? 'spell' : 'feature') : 'generic'),
            ];
        }
        return $result;
    }
}
