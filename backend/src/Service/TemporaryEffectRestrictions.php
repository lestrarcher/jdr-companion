<?php
declare(strict_types=1);
namespace App\Service;

use App\Dto\TemporaryEffectContext;
use App\Entity\Character;
use App\Repository\CharacterActiveEffectRepository;

final readonly class TemporaryEffectRestrictions
{
    public function __construct(private CharacterActiveEffectRepository $effects, private TemporaryEffectCatalogue $catalogue, private CharacterFeatureResolver $features) {}

    public function blocks(Character $character, array $state, string $scope): bool
    {
        $effects = $this->effects->findBy(['targetCharacter'=>$character]);
        if ($effects === []) return false;
        $context = TemporaryEffectContext::fromEquipment($character, [], array_keys($this->features->resolve($character, CharacterSessionStateSynchronizer::extractProgressionValues($state))));
        foreach ($effects as $effect) {
            if ($effect->getDefinitionVersion() === null) continue;
            $definition = $this->catalogue->get($effect->getType(), $effect->getDefinitionVersion());
            if ($definition->equipmentFailure($context) !== null) continue;
            foreach ($definition->modifiers as $modifier) {
                if ($modifier->type === \App\Enum\TemporaryEffectModifierType::Restriction && $modifier->scope === $scope && $modifier->resolveInContext($context) !== null) return true;
            }
        }
        return false;
    }
}
