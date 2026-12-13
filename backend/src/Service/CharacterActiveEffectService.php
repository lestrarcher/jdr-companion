<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CharacterActiveEffect;
use App\Entity\CharacterSessionState;
use App\Entity\Character;
use App\Entity\GameSession;
use App\Dto\TemporaryEffectContext;
use App\Dto\TemporaryEffectDefinition;
use App\Repository\CharacterActiveEffectRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CharacterActiveEffectService
{
    public function __construct(
        private CharacterHitPointStateService $hitPointStateService,
        private TemporaryEffectCatalogue $catalogue,
        private CharacterActiveEffectRepository $repository,
        private EntityManagerInterface $em,
    ) {
    }

    public function validate(CharacterSessionState $target, Character $source, GameSession $origin, string $key, int $version): TemporaryEffectDefinition
    {
        $definition = $this->catalogue->get($key, $version);
        $campaign = $target->getCharacter()->getCampaign();
        foreach ([$source->getCampaign(), $origin->getCampaign(), $target->getGameSession()->getCampaign()] as $other) {
            if ($other !== $campaign && ($campaign->getId() === null || $other->getId() !== $campaign->getId())) {
                throw new \DomainException('Source, cible et session doivent appartenir à la même campagne.');
            }
        }
        if ($definition->target === 'self' && !TemporaryEffectContext::sameCharacter($source, $target->getCharacter())) {
            throw new \DomainException('Cet effet ne peut cibler que sa source.');
        }
        if ($definition->target === 'other-character' && TemporaryEffectContext::sameCharacter($source, $target->getCharacter())) throw new \DomainException('Choisissez un autre personnage.');
        if ($definition->equipmentFailure(TemporaryEffectContext::fromEquipment($target->getCharacter())) !== null) {
            throw new \DomainException('Équipement incompatible avec cet effet.');
        }
        return $definition;
    }

    /** Caller owns the transaction, authorization, activation costs and character/state locks.
     * No flush here: effects and future activation costs must commit together.
     */
    public function apply(CharacterSessionState $target, Character $source, GameSession $origin, string $key, int $version): CharacterActiveEffect
    {
        $this->requireTransaction();
        $definition = $this->validate($target, $source, $origin, $key, $version);
        if ($definition->stackingPolicy !== 'coexist') {
            foreach ($this->currentEffects($target->getCharacter()) as $existing) {
                if ($existing->getDefinitionVersion() === null) continue;
                $previous = $this->catalogue->get($existing->getType(), $existing->getDefinitionVersion());
                if ($previous->stackingGroup !== $definition->stackingGroup) continue;
                if ($definition->stackingPolicy === 'reject') {
                    throw new \DomainException('Effet déjà actif.');
                }
                if ($previous->concentration) {
                    throw new \DomainException('Impossible de remplacer un effet de concentration.');
                }
                if ($existing->getId() !== null) $this->em->lock($existing, LockMode::PESSIMISTIC_WRITE);
                $this->terminate($target, $existing);
            }
        }
        $effect = new CharacterActiveEffect($target->getCharacter(), $source, $definition->key, 0, $version, $origin);
        $this->em->persist($effect);
        $target->setState($target->getState());
        return $effect;
    }

    /** Idempotent removal; caller locks the character and supplied state first. */
    public function remove(CharacterSessionState $target, int $effectId): bool
    {
        $this->requireTransaction();
        $effect = $this->repository->find($effectId);
        if ($effect === null || $this->em->getUnitOfWork()->isScheduledForDelete($effect)) return false;
        $this->em->lock($effect, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($effect);
        $this->terminate($target, $effect);
        return true;
    }

    /** Equipment is evaluated after the mutation, in the same transaction.
     * No clock or implicit combat events. Deletion is definitive, never a suspension.
     */
    public function removeOnEvent(CharacterSessionState $target, string $event): int
    {
        $this->requireTransaction();
        if (!in_array($event, ['short-rest', 'long-rest', 'equipment-changed'], true)) {
            throw new \InvalidArgumentException('Événement d’effet inconnu.');
        }
        if ($event === 'equipment-changed') {
            $removed = $this->onEquipmentChanged($target->getCharacter());
            if ($removed > 0) $target->setState($target->getState());
            return $removed;
        }
        $removed = 0;
        foreach ($this->currentEffects($target->getCharacter()) as $effect) {
            if ($effect->getDefinitionVersion() === null) {
                $ends = $event === 'long-rest' && $effect->getType() === CharacterActiveEffect::TYPE_AID;
            } else {
                $definition = $this->catalogue->get($effect->getType(), $effect->getDefinitionVersion());
                $ends = match ($event) {
                    'short-rest' => $definition->endOnShortRest,
                    'long-rest' => $definition->endOnLongRest,
                };
            }
            if ($ends) {
                if ($effect->getId() === null) {
                    $this->terminate($target, $effect);
                    ++$removed;
                } elseif ($this->remove($target, $effect->getId())) {
                    ++$removed;
                }
            }
        }
        return $removed;
    }

    /** Character-wide equipment mutation, with no arbitrary session lookup.
     * Caller holds the character lock. Historical HP effects have no equipment conditions.
     */
    public function onEquipmentChanged(Character $character): int
    {
        $this->requireTransaction();
        $context = TemporaryEffectContext::fromEquipment($character);
        $removed = 0;
        foreach ($this->currentEffects($character) as $effect) {
            if ($effect->getDefinitionVersion() === null) continue;
            $definition = $this->catalogue->get($effect->getType(), $effect->getDefinitionVersion());
            if ($definition->equipmentFailure($context) === null) continue;
            if ($effect->getId() !== null) $this->em->lock($effect, LockMode::PESSIMISTIC_WRITE);
            $this->em->remove($effect);
            ++$removed;
        }
        return $removed;
    }

    /** Include applications not flushed yet; skip removals already scheduled in this transaction. */
    private function currentEffects(Character $character): array
    {
        $effects = $this->repository->findBy(['targetCharacter' => $character], ['id' => 'ASC']);
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof CharacterActiveEffect && TemporaryEffectContext::sameCharacter($entity->getTargetCharacter(), $character)) {
                $effects[] = $entity;
            }
        }
        return array_values(array_filter($effects, fn ($effect) => !$this->em->getUnitOfWork()->isScheduledForDelete($effect)));
    }

    private function requireTransaction(): void
    {
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('Le cycle de vie des effets exige la transaction de son appelant.');
        }
    }

    public function terminate(
        CharacterSessionState $sessionState,
        CharacterActiveEffect $effect,
    ): void {
        $this->requireTransaction();
        $character = $sessionState->getCharacter();

        if (
            !TemporaryEffectContext::sameCharacter($effect->getTargetCharacter(), $character)
        ) {
            throw new \DomainException(
                'Cet effet n’appartient pas à ce personnage.',
            );
        }

        if (!$this->em->contains($effect) || $this->em->getUnitOfWork()->isScheduledForDelete($effect)) return;
        if ($effect->getDefinitionVersion() !== null) {
            $this->em->remove($effect);
            $sessionState->setState($sessionState->getState());
            return;
        }

        switch ($effect->getType()) {
            case CharacterActiveEffect::TYPE_AID:
            case CharacterActiveEffect::TYPE_HEROES_FEAST:
                $state = $this->hitPointStateService->adjustMaximum(
                    $character,
                    $sessionState->getState(),
                    -$effect->getAmount(),
                );

                $sessionState->setState($state);

                break;

            default:
                throw new \DomainException(
                    'Ce type d’effet ne peut pas encore être terminé.',
                );
        }
        $this->em->remove($effect);
    }
}
