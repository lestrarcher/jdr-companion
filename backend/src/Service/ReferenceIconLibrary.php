<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final readonly class ReferenceIconLibrary
{
    public const CATEGORIES = ['spell', 'feature', 'condition', 'item', 'other'];
    public const GENERIC_URL = '/assets/icons/reference-generic.svg';

    public function __construct(private Connection $db) {}

    public static function serialize(array $row): array
    {
        return ['id' => (int)$row['id'], 'name' => $row['name'], 'category' => $row['category'], 'url' => '/api/reference/icons/image/'.$row['filename']];
    }

    public function validate(mixed $id): ?int
    {
        if ($id === null) return null;
        if (!is_int($id) || $id < 1 || !$this->db->fetchOne('SELECT id FROM reference_icon WHERE id = ? FOR SHARE', [$id])) {
            throw new BadRequestHttpException('Icône inconnue ou référence invalide.');
        }
        return $id;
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

    /** Visuals use the current identity override and the selected version's source spell. */
    public function effects(array $keys): array
    {
        if ($keys === []) return [];
        $rows = $this->db->fetchAllAssociative('SELECT e.effect_key, e.version, identity.icon_id, s.icon_id AS spell_icon_id FROM temporary_effect_definition e JOIN temporary_effect_definition identity ON identity.effect_key=e.effect_key AND identity.version=1 LEFT JOIN spell_definition s ON s.id=e.spell_id WHERE e.effect_key IN (?)', [$keys], [\Doctrine\DBAL\ArrayParameterType::STRING]);
        $icons = $this->many([...array_column($rows, 'icon_id'), ...array_column($rows, 'spell_icon_id')]);
        $result = [];
        foreach ($rows as $row) {
            $own = $icons[$row['icon_id']] ?? null;
            $inherited = $icons[$row['spell_icon_id']] ?? null;
            $result[$row['effect_key'].':'.$row['version']] = [
                'iconId' => $own['id'] ?? null, 'icon' => $own, 'inheritedIcon' => $inherited,
                'iconUrl' => $own['url'] ?? $inherited['url'] ?? self::GENERIC_URL,
                'iconSource' => $own !== null ? 'effect' : ($inherited !== null ? 'spell' : 'generic'),
            ];
        }
        return $result;
    }
}
