<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{CharacterActiveEffect, CharacterSessionState, SpellDefinition};
use Doctrine\DBAL\{ArrayParameterType, LockMode};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** Targeted persistent spell effects; casting costs remain owned by the executor. */
final readonly class CharacterSpellHitPointEffects
{
    public function __construct(
        private EntityManagerInterface $em,
        private CharacterHitPointBoostService $boost,
        private CharacterActiveEffectService $temporaryEffects,
        private TemporaryEffectCatalogue $catalogue,
    ) {}

    /** Before locking the caster: overlapping/crossed casts share one character lock order.
     * Missing historical targets do not prevent receipt replay.
     */
    public function lockCharacters(CharacterSessionState $caster, array $command): void
    {
        if (!isset($command['targetCharacterIds'])) return;
        $ids = array_values(array_unique([$caster->getCharacter()->getId(), ...$command['targetCharacterIds']]));
        $this->em->getConnection()->executeQuery(
            'SELECT id FROM character WHERE id IN (?) ORDER BY id FOR UPDATE',
            [$ids], [ArrayParameterType::INTEGER],
        )->fetchFirstColumn();
    }

    /** Resolve and validate every target before the executor consumes anything.
     * @return array{type:string,amount:int,targets:list<CharacterSessionState>}|null
     */
    public function prepare(CharacterSessionState $caster, array $command, array $validation): ?array
    {
        $spell = $this->em->find(SpellDefinition::class, $validation['source']['spellId']);
        $definition = $this->catalogue->forSpell($spell?->getImportKey());
        $type = $definition?->key ?? match ($spell?->getImportKey()) {
            'aidedd-2014:aide' => CharacterActiveEffect::TYPE_AID,
            'aidedd-2014:festin-des-heros' => CharacterActiveEffect::TYPE_HEROES_FEAST,
            default => null,
        };
        if ($type === null) {
            if (isset($command['targetCharacterIds']) || isset($command['hitPointRoll'])) {
                throw new UnprocessableEntityHttpException('unexpected_spell_effect_parameters');
            }
            return null;
        }
        $aid = $type === CharacterActiveEffect::TYPE_AID;
        $policy = $definition?->spellApplication;
        $baseLevel = $policy['baseLevel'] ?? ($aid ? 2 : 6);
        $maximum = $policy === null ? ($aid ? 3 : 12)
            : $policy['maximumTargets'] + ($validation['castingLevel'] - $baseLevel) * $policy['additionalTargetsPerLevel'];
        if ($definition?->target === 'self') {
            $self = [$caster->getCharacter()->getId()];
            if (isset($command['targetCharacterIds']) && $command['targetCharacterIds'] !== $self) {
                throw new UnprocessableEntityHttpException('invalid_spell_targets');
            }
            $ids = $self;
        } else {
            $ids = $command['targetCharacterIds'] ?? [];
        }
        if (($ids === [] && ($definition === null || !isset($command['targetCharacterIds']))) || count($ids) > $maximum || count(array_unique($ids)) !== count($ids)) {
            throw new UnprocessableEntityHttpException('invalid_spell_targets');
        }
        if ($validation['castingLevel'] < $baseLevel) {
            throw new UnprocessableEntityHttpException('invalid_effect_casting_level');
        }
        if (($aid || $definition !== null) ? isset($command['hitPointRoll']) : !isset($command['hitPointRoll'])) {
            throw new UnprocessableEntityHttpException('invalid_spell_hit_point_roll');
        }
        $amount = $definition !== null ? 0 : ($aid ? 5 * ($validation['castingLevel'] - 1) : $command['hitPointRoll']);
        $targets = [];
        foreach ($ids as $id) {
            $target = $this->em->getRepository(CharacterSessionState::class)->findOneBy([
                'gameSession' => $caster->getGameSession(), 'character' => $id,
            ]);
            if (!$target instanceof CharacterSessionState) throw new UnprocessableEntityHttpException('invalid_spell_target');
            $this->em->lock($target, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($target);
            if (!$target->isParticipating()) throw new UnprocessableEntityHttpException('invalid_spell_target');
            $this->em->refresh($target->getCharacter());
            try {
                if ($definition !== null) {
                    foreach ($target->getCharacter()->getMagicItems() as $owned) $this->em->refresh($owned);
                    $this->temporaryEffects->validate($target, $caster->getCharacter(), $caster->getGameSession(), $type, $definition->version);
                } else {
                    $this->boost->validate($target, $type, $amount);
                }
            } catch (\DomainException $error) {
                throw new UnprocessableEntityHttpException($error->getMessage(), $error);
            }
            $targets[] = $target;
        }
        return ['type'=>$type, 'version'=>$definition?->version, 'amount'=>$amount, 'targets'=>$targets];
    }

    /** @return list<CharacterActiveEffect> Newly applied versioned occurrences. */
    public function apply(CharacterSessionState $caster, ?array $effect): array
    {
        if ($effect === null) return [];
        $applied = [];
        foreach ($effect['targets'] as $target) {
            if (($effect['version'] ?? null) !== null) {
                $applied[] = $this->temporaryEffects->apply($target, $caster->getCharacter(), $caster->getGameSession(), $effect['type'], $effect['version']);
            } else {
                $this->boost->applyHitPointBoost($caster->getCharacter(), $target, $effect['type'], $effect['amount']);
            }
        }
        return $applied;
    }
}
