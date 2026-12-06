<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\TemporaryEffectDefinition;

final class TemporaryEffectCatalogue
{
    /** @var array<string, TemporaryEffectDefinition> */
    private array $definitions;

    public function __construct()
    {
        $rows = json_decode(file_get_contents(__DIR__.'/../../data/reference/dnd-2014-temporary-effects.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($rows) || !array_is_list($rows)) throw new \InvalidArgumentException('Catalogue invalide.');
        $this->definitions = [];
        foreach ($rows as $row) {
            $definition = TemporaryEffectDefinition::fromArray($row);
            $key = $definition->key.':'.$definition->version;
            if (isset($this->definitions[$key])) throw new \InvalidArgumentException('Version de définition dupliquée.');
            $this->definitions[$key] = $definition;
        }
    }

    /** Historical versions must remain available while occurrences reference them. */
    public function get(string $key, int $version): TemporaryEffectDefinition
    {
        return $this->definitions[$key.':'.$version] ?? throw new \InvalidArgumentException('Version d’effet inconnue.');
    }

    /** Explicit activation versions; historical versions remain readable via get(). */
    public function activatable(): array
    {
        return [$this->get('bladesong', 1), $this->get('rage', 1)];
    }

    public function forSpell(?string $importKey): ?TemporaryEffectDefinition
    {
        // Explicit current versions; historical definitions remain readable by occurrences.
        foreach ([$this->get('mage-armor', 1), $this->get('bless', 1)] as $definition) {
            if ($importKey !== null && ($definition->spellApplication['importKey'] ?? null) === $importKey) return $definition;
        }
        return null;
    }
}
