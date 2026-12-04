<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\TemporaryEffectContext;
use App\Entity\CharacterActiveEffect;

final readonly class CharacterActiveEffectSerializer
{
    public function __construct(private TemporaryEffectCatalogue $catalogue, private TemporaryEffectResolver $resolver) {}

    /** Keep the historical id/type/amount/sourceCharacter contract; contributions are not applied to statistics yet.
     * @param list<CharacterActiveEffect> $effects
     */
    public function serialize(array $effects, TemporaryEffectContext $context): array
    {
        $projection = $this->resolver->resolve($effects, $context);
        $rows = [];
        foreach ($effects as $effect) {
            $definition = $effect->getDefinitionVersion() === null ? null
                : $this->catalogue->get($effect->getType(), $effect->getDefinitionVersion());
            $rows[] = [
                'id' => $effect->getId(), 'type' => $effect->getType(), 'amount' => $effect->getAmount(),
                'sourceCharacter' => ['id' => $effect->getSourceCharacter()->getId(), 'name' => $effect->getSourceCharacter()->getName()],
                'definitionVersion' => $effect->getDefinitionVersion(),
                'originSessionId' => $effect->getOriginSession()?->getId(),
                'name' => $definition?->name ?? match ($effect->getType()) {
                    CharacterActiveEffect::TYPE_AID => 'Aide', CharacterActiveEffect::TYPE_HEROES_FEAST => 'Festin des héros',
                    default => $effect->getType(),
                },
                'durationLabel' => $definition?->durationLabel,
                'manualRemoval' => true,
                'endOnShortRest' => $definition?->endOnShortRest ?? false,
                'endOnLongRest' => $definition?->endOnLongRest ?? ($effect->getType() === CharacterActiveEffect::TYPE_AID),
            ];
        }
        return ['activeEffects' => $rows, 'activeEffectModifiers' => $projection];
    }
}
