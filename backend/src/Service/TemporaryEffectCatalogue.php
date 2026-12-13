<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\TemporaryEffectDefinition;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

final class TemporaryEffectCatalogue implements ResetInterface
{
    private ?array $definitions = null;
    private array $active = [];

    public function __construct(private readonly Connection $connection) {}

    public function reset(): void
    {
        $this->definitions = null;
        $this->active = [];
    }

    private function load(): void
    {
        if ($this->definitions !== null) return;
        $definitions = $active = [];
        foreach ($this->connection->fetchAllAssociative('SELECT effect_key, version, payload, CASE WHEN enabled THEN 1 ELSE 0 END AS enabled FROM temporary_effect_definition WHERE spell_id IS NOT NULL OR feature_id IS NOT NULL ORDER BY effect_key, version') as $row) {
            $definition = TemporaryEffectDefinition::fromArray(json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR));
            if ($definition->key !== $row['effect_key'] || $definition->version !== (int) $row['version']) {
                throw new \UnexpectedValueException('Identité de définition incohérente.');
            }
            $definitions[$definition->key.':'.$definition->version] = $definition;
            if ((int) $row['enabled'] === 1) $active[] = $definition;
        }
        $this->definitions = $definitions;
        $this->active = $active;
    }

    public function get(string $key, int $version): TemporaryEffectDefinition
    {
        $this->load();
        return $this->definitions[$key.':'.$version] ?? throw new \InvalidArgumentException('Version d’effet inconnue.');
    }

    public function activatable(): array
    {
        $this->load();
        return array_values(array_filter($this->active, static fn ($definition) => $definition->sourceType === 'class-feature' && $definition->activation !== null));
    }

    public function forSpell(?string $importKey): ?TemporaryEffectDefinition
    {
        if ($importKey === null) return null;
        $this->load();
        foreach ($this->active as $definition) {
            if ($definition->sourceType === 'spell' && ($definition->spellApplication['importKey'] ?? null) === $importKey) return $definition;
        }
        return null;
    }
}
