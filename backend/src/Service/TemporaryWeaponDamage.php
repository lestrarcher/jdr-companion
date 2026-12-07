<?php
declare(strict_types=1);
namespace App\Service;

/** Conditional damage read model, evaluated after the attack's actual ability has been selected. */
final class TemporaryWeaponDamage
{
    public static function resolve(array $contributions, string $mode, string $ability): array
    {
        $rows = [];
        foreach ($contributions as $row) {
            if (($row['type'] ?? null) !== 'weapon-damage-bonus' || ($row['scope'] ?? null) !== $mode.':'.$ability) continue;
            $rows[($row['identity'] ?? $row['source']).':'.$row['key']] = $row;
        }
        return ['bonus'=>array_sum(array_column($rows, 'value')), 'notes'=>array_values(array_map(static fn ($row) => $row['source'].' : +'.$row['value'].($row['scope'] === 'thrown:strength' ? ' aux dégâts à distance avec une arme de jet utilisant la Force.' : ' aux dégâts de corps à corps utilisant la Force.'), $rows))];
    }
}
