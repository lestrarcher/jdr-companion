<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\TemporaryEffectContext;
use App\Entity\CharacterSessionState;
use App\Repository\CharacterActiveEffectRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Feature eligibility, resources and effects share the caller's character/state lock and transaction. */
final readonly class CharacterTemporaryEffectActivation
{
    public function __construct(
        private TemporaryEffectCatalogue $catalogue,
        private CharacterFeatureResolver $features,
        private CharacterResourceResolver $resources,
        private CharacterActiveEffectRepository $effects,
        private CharacterActiveEffectService $lifecycle,
        private EntityManagerInterface $em,
        private CharacterConcentration $concentration,
    ) {}

    public function available(CharacterSessionState $session): array
    {
        $character = $session->getCharacter();
        $state = $session->getState();
        $values = CharacterSessionStateSynchronizer::extractProgressionValues($state);
        $features = $this->features->resolve($character, $values);
        $resources = $this->resources->resolve($character, $values);
        $active = $this->effects->findBy(['targetCharacter' => $character]);
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof \App\Entity\CharacterActiveEffect
                && TemporaryEffectContext::sameCharacter($entity->getTargetCharacter(), $character)) $active[] = $entity;
        }
        $active = array_filter($active, fn ($effect) => !$this->em->getUnitOfWork()->isScheduledForDelete($effect));
        $result = [];
        foreach ($this->catalogue->activatable() as $definition) {
            foreach ($features as $rule) {
                $feature = $rule->getFeatureDefinition();
                if ($feature->getSlug() !== $definition->sourceKey) continue;
                $classLevel = isset($definition->activation['classSlug']) ? TemporaryEffectContext::fromEquipment($character)->classLevel($definition->activation['classSlug']) : null;
                if ($classLevel === 0) continue;
                $unlimited = $classLevel !== null && $classLevel >= $definition->activation['unlimitedAtLevel'];
                $slug = $feature->getResourceDefinition()?->getSlug();
                $maximum = $slug === null ? null : ($resources[$slug] ?? null)?->getMaximum();
                // Missing newly granted counters start full, exactly as the synchronizer does.
                $current = $maximum;
                foreach ($state['resources'] ?? [] as $row) {
                    if (($row['id'] ?? null) === $slug) $current = $row['currentValue'] ?? 0;
                }
                $reason = $maximum === null ? 'Ressource indisponible.' : null;
                if (!$unlimited && $reason === null && (!is_int($current) || $current < 1)) $reason = 'Utilisations épuisées.';
                $die = $definition->grant?->die(TemporaryEffectContext::fromEquipment($character));
                if ($definition->grant !== null && $die === null) $reason = 'Niveau de classe insuffisant.';
                if ($definition->target === 'self' && $definition->equipmentFailure(TemporaryEffectContext::fromEquipment($character)) !== null) $reason = 'Équipement incompatible.';
                foreach ($active as $effect) {
                    if ($definition->target === 'self' && $definition->stackingPolicy === 'reject' && $effect->getDefinitionVersion() !== null
                        && $this->catalogue->get($effect->getType(), $effect->getDefinitionVersion())->stackingGroup === $definition->stackingGroup) {
                        $reason = 'Effet déjà actif.';
                    }
                }
                $result[$feature->getSlug()] = ['key' => $definition->key, 'version' => $definition->version,
                    'resourceSlug' => $slug, 'current' => min((int) $current, (int) $maximum),
                    'maximum' => $maximum, 'unlimited' => $unlimited, 'unavailableReason' => $reason,
                    'target' => $definition->target, 'sourceCharacterId' => $character->getId(), 'name' => $definition->name,
                    'die' => $die, 'manualChecks' => $definition->grant?->manualChecks ?? []];
            }
        }
        return $result;
    }

    public function activate(CharacterSessionState $session, string $key, ?CharacterSessionState $target = null, bool $checksConfirmed = false): void
    {
        if (!$this->em->getConnection()->isTransactionActive()) throw new \LogicException('Transaction requise.');
        // Collections may have been loaded before the caller acquired the character lock.
        foreach ($session->getCharacter()->getMagicItems() as $item) $this->em->refresh($item);
        $activation = null;
        foreach ($this->available($session) as $candidate) {
            if ($candidate['key'] === $key) $activation = $candidate;
        }
        if ($activation === null) throw new \DomainException('Cette capacité n’est pas disponible.');
        if ($activation['unavailableReason'] !== null) throw new \DomainException($activation['unavailableReason']);
        $definition = $this->catalogue->get($key, $activation['version']);
        if ($definition->target !== 'self' && $target === null) throw new \DomainException('Choisissez un bénéficiaire.');
        $target ??= $session;
        if ($target->getGameSession()->getId() !== $session->getGameSession()->getId() || !$target->isParticipating()) throw new \DomainException('Bénéficiaire indisponible dans cette session.');
        if ($definition->grant?->manualChecks && !$checksConfirmed) throw new \DomainException('Confirmez les conditions manuelles d’attribution.');
        $this->lifecycle->validate($target, $session->getCharacter(), $session->getGameSession(), $key, $activation['version']);
        $snapshot = null;
        if ($definition->grant !== null) {
            $sourceFeatures = $this->features->resolve($session->getCharacter(), CharacterSessionStateSynchronizer::extractProgressionValues($session->getState()));
            $snapshot = $definition->grant->snapshot(TemporaryEffectContext::fromEquipment($session->getCharacter(), [], array_map(static fn($rule)=>$rule->getFeatureDefinition()->getSlug(), array_values($sourceFeatures))), $definition->informationalBenefits);
        }
        $state = $session->getState();
        $index = null;
        foreach ($state['resources'] ?? [] as $i => $row) {
            if (($row['id'] ?? null) === $activation['resourceSlug']) $index = $i;
        }
        // Unlimited use preserves the existing counter rather than refilling it.
        if (!$activation['unlimited']) {
            if ($index === null) $state['resources'][] = ['id' => $activation['resourceSlug'], 'currentValue' => $activation['current'] - 1];
            else $state['resources'][$index]['currentValue'] = $activation['current'] - 1;
        }
        $effect = $this->lifecycle->apply($target, $session->getCharacter(), $session->getGameSession(), $key, $activation['version']);
        if ($snapshot !== null) $effect->captureGrant($snapshot);
        foreach ($this->catalogue->get($key, $activation['version'])->modifiers as $modifier) {
            if ($modifier->type === \App\Enum\TemporaryEffectModifierType::Restriction && $modifier->scope === 'concentration') {
                $this->concentration->end($session);
                break;
            }
        }
        $session->setState($state);
    }
}
