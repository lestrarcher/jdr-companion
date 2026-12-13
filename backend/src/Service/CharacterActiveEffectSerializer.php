<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\TemporaryEffectContext;
use App\Entity\CharacterActiveEffect;

final readonly class CharacterActiveEffectSerializer
{
    public function __construct(private TemporaryEffectCatalogue $catalogue, private TemporaryEffectResolver $resolver, private ?ReferenceIconLibrary $icons = null) {}

    /** Keep the historical id/type/amount/sourceCharacter contract.
     * @param list<CharacterActiveEffect> $effects
     */
    public function serialize(array $effects, TemporaryEffectContext $context): array
    {
        $projection = $this->resolver->resolve($effects, $context);
        $visuals = $this->icons?->effects(array_values(array_unique(array_map(static fn ($effect) => $effect->getType(), $effects)))) ?? [];
        $legacy = $this->icons?->legacyEffectIcons(array_map(static fn ($effect) => $effect->getType(), array_filter($effects, static fn ($effect) => $effect->getDefinitionVersion() === null))) ?? [];
        $rows = [];
        foreach ($effects as $effect) {
            $definition = $effect->getDefinitionVersion() === null ? null
                : $this->catalogue->get($effect->getType(), $effect->getDefinitionVersion());
            $contributions = $definition === null ? [] : array_values(array_filter(array_map(
                fn ($modifier) => $modifier->resolveInContext($context), $definition->modifiers)));
            $rows[] = [
                'id' => $effect->getId(), 'type' => $effect->getType(), 'amount' => $effect->getAmount(),
                'sourceCharacter' => ['id' => $effect->getSourceCharacter()->getId(), 'name' => $effect->getSourceCharacter()->getName()],
                'iconUrl' => $visuals[$effect->getType().':'.$effect->getDefinitionVersion()]['iconUrl'] ?? $legacy[$effect->getType()] ?? ReferenceIconLibrary::GENERIC_URL,
                'definitionVersion' => $effect->getDefinitionVersion(),
                'originSessionId' => $effect->getOriginSession()?->getId(),
                'name' => $definition?->name ?? match ($effect->getType()) {
                    CharacterActiveEffect::TYPE_AID => 'Aide', CharacterActiveEffect::TYPE_HEROES_FEAST => 'Festin des héros',
                    default => $effect->getType(),
                },
                'durationLabel' => $definition?->durationLabel,
                'sourceType' => $definition?->sourceType,
                'sourceKey' => $definition?->sourceKey,
                'benefits' => array_map($this->describe(...), $contributions),
                'informationalBenefits' => $effect->getGrantSnapshot()['informationalBenefits'] ?? $definition?->informationalBenefits ?? [],
                'die' => $effect->getGrantSnapshot()['die'] ?? null,
                'consumable' => $effect->getGrantSnapshot() !== null,
                'concentration' => $definition?->concentration ?? false,
                'contributions' => array_map(fn ($modifier) => $modifier + ['label' => $this->describe($modifier)], $contributions),
                'exclusionReason' => $this->exclusionReason($effect->getId(), $projection['excluded']),
                'manualRemoval' => true,
                'manualEndConditions' => $definition?->manualEndConditions ?? [],
                'endOnShortRest' => $definition?->endOnShortRest ?? false,
                'endOnLongRest' => $definition?->endOnLongRest ?? ($effect->getType() === CharacterActiveEffect::TYPE_AID),
            ];
        }
        return ['activeEffects' => $rows, 'activeEffectModifiers' => $projection];
    }

    private function exclusionReason(?int $id, array $excluded): ?string
    {
        foreach ($excluded as $entry) {
            if ($entry['effectId'] === $id) return $entry['reason'] === 'non-stacking'
                ? 'Une autre occurrence fournit déjà ces bénéfices.' : 'Équipement incompatible.';
        }
        return null;
    }

    private function describe(array $modifier): string
    {
        if (RollModifierSchema::isRollType($modifier['type'])) return RollModifierSchema::describe($modifier);
        return match ($modifier['type']) {
            'armor-class-formula' => 'CA : '.$modifier['formula']['value']
                . match ($modifier['formula']['dexterity']) {
                    'full' => ' + DEX', 'capped' => ' + DEX (maximum '.$modifier['formula']['dexterityCap'].')', default => '',
                }
                . (isset($modifier['formula']['ability']) ? ' + '.\App\Enum\Ability::from($modifier['formula']['ability'])->abbreviation() : '')
                .' (formule alternative)',
            'armor-class-bonus' => 'CA : +'.$modifier['value'],
            'walking-speed-bonus' => 'Marche : +'.$modifier['value'].' m',
            'weapon-damage-bonus' => 'Dégâts : +'.$modifier['value'].($modifier['scope'] === 'thrown:strength' ? ' aux attaques à distance avec une arme de jet utilisant la Force.' : ' aux attaques d’arme de corps à corps utilisant la Force (y compris naturelles et à mains nues).'),
            'reach-bonus' => 'Allonge : +'.($modifier['value'] * 1.5).' m',
            'minimum-size' => 'Taille minimale si l’espace le permet : '.match ($modifier['scope']) {'tiny'=>'TP', 'small'=>'P', 'medium'=>'M', 'large'=>'G', 'huge'=>'TG', 'gargantuan'=>'Gig'},
            'damage-resistance', 'damage-vulnerability', 'damage-immunity' => match ($modifier['type']) {
                'damage-resistance' => 'Résistance : ',
                'damage-vulnerability' => 'Vulnérabilité : ',
                'damage-immunity' => 'Immunité : ',
            }.match ($modifier['scope']) {
                'acid'=>'acide', 'bludgeoning'=>'contondant', 'cold'=>'froid', 'fire'=>'feu', 'force'=>'force', 'lightning'=>'foudre', 'necrotic'=>'nécrotique', 'piercing'=>'perforant', 'poison'=>'poison', 'psychic'=>'psychique', 'radiant'=>'radiant', 'slashing'=>'tranchant', 'thunder'=>'tonnerre',
            },
            'restriction' => $modifier['scope'] === 'spellcasting' ? 'Impossible de lancer des sorts.' : 'Impossible de maintenir une concentration sur un sort : abandonner toute concentration dès l’activation.',
        };
    }
}
