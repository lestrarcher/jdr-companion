<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\TemporaryEffectContext;
use App\Entity\CharacterActiveEffect;

/** Pure projection: never deletes an effect and never loads a session. */
final readonly class TemporaryEffectResolver
{
    public function __construct(private TemporaryEffectCatalogue $catalogue) {}

    /** @param list<CharacterActiveEffect> $effects */
    public function resolve(array $effects, TemporaryEffectContext $context): array
    {
        // Stable representative for identical occurrences; deleting it reveals the next one.
        usort($effects, static fn ($a, $b) => ($a->getId() ?? PHP_INT_MAX) <=> ($b->getId() ?? PHP_INT_MAX));
        $groups = $contributions = $excluded = [];
        foreach ($effects as $effect) {
            if (!TemporaryEffectContext::sameCharacter($context->target, $effect->getTargetCharacter())) {
                throw new \InvalidArgumentException('Effet d’un autre personnage dans le contexte.');
            }
            if ($effect->getDefinitionVersion() === null) continue; // Existing HP projection remains authoritative.
            $definition = $this->catalogue->get($effect->getType(), $effect->getDefinitionVersion());
            $reason = $definition->equipmentFailure($context);
            if ($reason === null && isset($groups[$definition->stackingGroup])) $reason = 'non-stacking';
            if ($reason !== null) {
                $excluded[] = ['effectId' => $effect->getId(), 'type' => $effect->getType(), 'reason' => $reason];
                continue;
            }
            $groups[$definition->stackingGroup] = true;
            foreach ($definition->modifiers as $modifier) {
                $resolved = $modifier->resolveInContext($context);
                if ($resolved === null) continue;
                $contributions[] = $resolved + [
                    'effectId' => $effect->getId(), 'source' => $definition->name,
                    'identity' => 'temporary:'.$definition->stackingGroup,
                    'definitionKey' => $definition->key, 'definitionVersion' => $definition->version,
                ];
            }
        }
        return ['contributions' => $contributions, 'excluded' => $excluded];
    }
}
