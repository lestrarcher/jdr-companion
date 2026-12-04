<?php
declare(strict_types=1);
namespace App\Service;

/** Common projection boundary. Future providers pass resolved, explicitly sourced contributions here. */
final class CharacterRollModifierCollector
{
    public static function collect(array ...$sources): array
    {
        $collected = [];
        foreach ($sources as $source) foreach ($source as $row) {
            if (!RollModifierSchema::isRollType($row['type'] ?? '')) continue;
            $identity = isset($row['identity']) ? json_encode([$row['identity'], $row['key'], $row['type'], $row['scope']])
                : json_encode([$row['effectId'] ?? null, $row['key'], $row['type'], $row['scope'], $row['source'] ?? null, $row['value'] ?? null, $row['ability'] ?? null]);
            $collected[$identity] ??= $row;
        }
        return array_values($collected);
    }
}
