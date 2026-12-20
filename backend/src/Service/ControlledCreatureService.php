<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Character, CharacterSessionState, ControlledCreature, ControlledCreatureGroup, GameSession};
use App\Enum\{ControlledCreatureControl, ControlledCreatureKind, ControlledCreaturePresence};
use App\Repository\{BeastRepository, ControlledCreatureGroupRepository};
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException, UnprocessableEntityHttpException};

/**
 * Persistent creature operations. Lock order: character -> session -> state -> group -> catalogue references.
 * Every accepted group mutation bumps its revision; outdated/repeated commands cannot spend HP twice.
 */
final readonly class ControlledCreatureService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ControlledCreatureGroupRepository $groups,
        private BeastRepository $beasts,
        private ControlledCreatureProfiles $profiles,
        private ControlledCreatureSerializer $serializer,
        private CharacterConcentration $concentration,
    ) {}

    public function listForGm(Character $character): array
    {
        return array_map(fn ($group)=>$this->serializer->group($group), $this->groups->activeFor($character));
    }

    public function listForPlayer(CharacterSessionState $state): array
    {
        $this->assertPlayerState($state);
        return array_map(
            fn ($group)=>$this->serializer->group($group, $state->getAccessToken(), $this->isLive($state)),
            $this->groups->activeFor($state->getCharacter()),
        );
    }

    public function referenceOptions(Character $character): array
    {
        $references = array_filter($this->beasts->controlledReferences($character->getCampaign()->getOwner()), static fn ($reference) => $reference->getSpiritScaling() === null && ControlledCreatureProfiles::isComplete($reference));
        return array_values(array_map($this->serializer->referenceOption(...), $references));
    }

    /** MJ creates an occurrence without spending a spell or claiming it came from one. */
    public function createManual(Character $character, array $payload): array
    {
        $command = ControlledCreatureCommands::creation($payload);
        $fingerprint = hash('sha256', json_encode($command, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $this->em->wrapInTransaction(function () use ($character, $command, $fingerprint): array {
            $this->lockCharacter($character);
            $existing = $this->groups->byRequest($character, $command['requestId']);
            if ($existing) {
                if ($existing->getCreationFingerprint() !== $fingerprint) throw new ConflictHttpException('Identifiant de création déjà utilisé pour une autre commande.');
                return ['group'=>$this->serializer->group($existing),'replayed'=>true];
            }
            $total = array_sum(array_column($command['entries'], 'quantity'));
            if ($this->groups->activeCount($character) >= ControlledCreatureCommands::MAX_GROUPS
                || $this->groups->activeCreatureCount($character) + $total > ControlledCreatureCommands::MAX_ACTIVE_CREATURES) {
                throw new UnprocessableEntityHttpException('Limite technique de créatures actives atteinte.');
            }
            $ids = array_values(array_unique(array_column($command['entries'], 'referenceId')));
            sort($ids, SORT_NUMERIC);
            $references = [];
            $snapshots = [];
            foreach ($this->beasts->lockControlledReferences($character->getCampaign()->getOwner(), $ids) as $reference) {
                if ($reference->getSpiritScaling() !== null) throw new UnprocessableEntityHttpException('Invoquez cet esprit via un sort configuré.');
                $references[$reference->getId()] = $reference;
                $snapshots[$reference->getId()] = $this->profiles->capture($reference);
            }
            if (count($references) !== count($ids)) throw new NotFoundHttpException('Une ou plusieurs créatures sont indisponibles.');

            // Resolve every maximum before constructing a managed aggregate.
            $prepared = [];
            $totals = [];
            foreach ($command['entries'] as $entry) {
                $id = $entry['referenceId'];
                $totals[$id] = ($totals[$id] ?? 0) + $entry['quantity'];
                for ($i=0; $i<$entry['quantity']; ++$i) {
                    $prepared[] = $entry + ['maximum'=>ControlledCreatureProfiles::maximum($snapshots[$id], $entry['rolledHitPoints'][$i] ?? null)];
                }
            }
            $group = new ControlledCreatureGroup(
                $character, $command['name'], ControlledCreatureKind::from($command['kind']),
                $command['sourceLabel'], $command['durationMinutes'], $command['requestId'], $fingerprint, $snapshots,
            );
            $ordinals = [];
            foreach ($prepared as $entry) {
                $id = $entry['referenceId'];
                $ordinal = $ordinals[$id] = ($ordinals[$id] ?? 0) + 1;
                $base = $entry['name'] ?? $references[$id]->getName() ?? $references[$id]->getSlug();
                $suffix = $entry['name'] !== null && $entry['quantity'] === 1 ? '' : ($totals[$id] > 1 ? ' '.$ordinal : '');
                $name = mb_substr($base, 0, 160 - mb_strlen($suffix)).$suffix;
                $group->addCreature(new ControlledCreature(
                    $group, $references[$id], $name, $entry['appearance'], $entry['personality'],
                    $entry['maximum'], ControlledCreatureControl::from($entry['control']),
                ));
            }
            $this->em->persist($group);
            $this->em->flush();
            return ['group'=>$this->serializer->group($group),'replayed'=>false];
        });
    }

    public function actForGm(Character $character, int $groupId, int $creatureId, array $payload): array
    {
        return $this->act($character, null, $groupId, $creatureId, ControlledCreatureCommands::individualAction($payload));
    }

    public function actForPlayer(CharacterSessionState $state, int $groupId, int $creatureId, array $payload): array
    {
        return $this->act($state->getCharacter(), $state, $groupId, $creatureId, ControlledCreatureCommands::individualAction($payload));
    }

    public function endForGm(Character $character, int $groupId, array $payload): array
    {
        return $this->end($character, null, $groupId, ControlledCreatureCommands::endGroup($payload));
    }

    public function endForPlayer(CharacterSessionState $state, int $groupId, array $payload): array
    {
        return $this->end($state->getCharacter(), $state, $groupId, ControlledCreatureCommands::endGroup($payload));
    }

    /** Return a live reference only when this occurrence exposes its profile to the participating player. */
    public function playerImage(CharacterSessionState $state, int $groupId, int $referenceId): string
    {
        $this->assertPlayerState($state);
        $group = $this->groups->detailed($state->getCharacter(), $groupId);
        if ($group === null || $group->isEnded()) throw new NotFoundHttpException('Illustration indisponible.');
        foreach ($group->getCreatures() as $creature) {
            $reference = $creature->getReference();
            if ($reference->getId() === $referenceId && ControlledCreatureSerializer::playerCanSee($creature)
                && $reference->getImageFilename() !== null) return $reference->getImageFilename();
        }
        throw new NotFoundHttpException('Illustration indisponible.');
    }

    private function act(Character $character, ?CharacterSessionState $state, int $groupId, int $creatureId, array $command): array
    {
        return $this->em->wrapInTransaction(function () use ($character, $state, $groupId, $creatureId, $command): array {
            $group = $this->lockGroup($character, $state, $groupId, $command['revision']);
            $creature = null;
            foreach ($group->getCreatures() as $item) if ($item->getId() === $creatureId) { $creature = $item; break; }
            if (!$creature) throw new NotFoundHttpException('Créature indisponible.');
            if ($creature->isEnded()) throw new ConflictHttpException('Cette créature n’est plus active.');
            if ($state !== null) {
                if (!ControlledCreatureSerializer::playerCanSee($creature) || $command['action'] === 'set-control'
                    || ($command['action'] === 'set-presence' && !in_array($group->getKind(), [ControlledCreatureKind::Companion, ControlledCreatureKind::Familiar, ControlledCreatureKind::Mount], true))) {
                    throw new AccessDeniedHttpException('Cette action est réservée au MJ.');
                }
            }
            $value = $command['value'];
            $mount = $group->getKind() === ControlledCreatureKind::Mount;
            if ($mount && $command['action'] === 'set-presence' && ($value !== 'absent' || $creature->getPresence() !== ControlledCreaturePresence::Present)) {
                throw new UnprocessableEntityHttpException('Relancez le sort pour rappeler votre destrier.');
            }
            if ($mount && $creature->getPresence() !== ControlledCreaturePresence::Present && in_array($command['action'],['damage','heal','temporary-hp'],true)) {
                throw new UnprocessableEntityHttpException('Le destrier est absent.');
            }
            switch ($command['action']) {
                case 'damage': $creature->damage($value); break;
                case 'heal': $creature->heal($value); break;
                case 'temporary-hp': $creature->setTemporaryHitPoints($value); break;
                case 'rename': $creature->rename($value); break;
                case 'set-presence': if ($mount) $creature->dismissMount(); else $creature->setPresence(ControlledCreaturePresence::from($value)); break;
                case 'set-control': $creature->setControl(ControlledCreatureControl::from($value)); break;
                case 'end': $creature->end(); break;
            }
            if ($command['action'] === 'damage' && $creature->getCurrentHitPoints() === 0) {
                if ($mount) $creature->dismissMount();
                elseif ($group->getZeroHpPolicy() === 'end') $creature->end();
            }
            $group->endIfEmpty();
            $group->touch();
            $this->stopEmptyInvocation($group,$state);
            $this->em->flush();
            return $this->serializer->group($group, $state?->getAccessToken());
        });
    }

    private function end(Character $character, ?CharacterSessionState $state, int $groupId, int $revision): array
    {
        return $this->em->wrapInTransaction(function () use ($character, $state, $groupId, $revision): array {
            $group = $this->lockGroup($character, $state, $groupId, $revision);
            if ($state !== null) {
                foreach ($group->getCreatures() as $creature) {
                    if (!$creature->isEnded() && !ControlledCreatureSerializer::playerCanSee($creature)) throw new AccessDeniedHttpException('Le MJ doit terminer ce groupe.');
                }
            }
            $group->end();
            $this->stopEmptyInvocation($group,$state);
            $this->em->flush();
            return $this->serializer->group($group, $state?->getAccessToken());
        });
    }

    /** A spell with no surviving summons or other maintained effects no longer needs concentration. */
    private function stopEmptyInvocation(ControlledCreatureGroup $group, ?CharacterSessionState $state): void
    {
        $id = $group->getConcentrationId();
        $character = $group->getCharacter();
        $current = $character->getConcentration();
        if (!$group->isEnded() || $id === null || ($current['id'] ?? null) !== $id || ($current['effectIds'] ?? []) !== []) return;
        // Only one invocation group per spell cast in this version. Never stop unrelated effects.
        foreach ($this->groups->activeForConcentration($character,$id) as $other) {
            if ($other !== $group && !$other->isEnded()) return;
        }
        if ($state !== null) $this->concentration->end($state,$id);
        else $this->concentration->endCharacter($character,$id);
    }

    private function lockGroup(Character $character, ?CharacterSessionState $state, int $groupId, int $revision): ControlledCreatureGroup
    {
        if ($state === null) $this->lockCharacter($character);
        else {
            PlayerCharacterAccess::lockForMutation($this->em, $state);
            $this->assertPlayerState($state);
        }
        $group = $this->groups->lockOwned($character, $groupId);
        if ($group === null) throw new NotFoundHttpException('Groupe indisponible.');
        if ($group->isEnded() || $group->getRevision() !== $revision) throw new ConflictHttpException('Groupe terminé ou modifié ailleurs. Rechargez les créatures.');
        return $group;
    }

    private function lockCharacter(Character $character): void
    {
        $this->em->lock($character, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($character);
    }

    private function assertPlayerState(CharacterSessionState $state): void
    {
        if (!$state->isParticipating() || $state->getGameSession()->getCampaign()->getId() !== $state->getCharacter()->getCampaign()->getId()) {
            throw new NotFoundHttpException('Lien joueur invalide.');
        }
    }

    private function isLive(CharacterSessionState $state): bool
    {
        return $state->getGameSession()->getStatus() === GameSession::STATUS_LIVE && $state->isParticipating();
    }
}
