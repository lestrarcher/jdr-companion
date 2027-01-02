<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{Character, CharacterBuild, CharacterResourceReserve, CharacterSessionState};
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class CharacterResourceReserves
{
    public function __construct(
        private CharacterReserveMaximumCalculator $calculator,
        private CharacterResourceResolver $resources,
        private CharacterSpellSlotCalculator $slots,
        private EntityManagerInterface $em,
    ) {}

    /** Only the default build inherits automatic historical attribution. Other associations are explicit. */
    public function registerDefault(Character $character, array $progressions): void
    {
        $build = TrainingAcquisitionScope::build($character, $character->getDefaultBuild() ?? throw new \DomainException('Build par défaut absent.'));
        $this->registerBuild($character, $build, $progressions);
    }

    /** Explicit acquisition/configuration, never called merely because a build becomes active. */
    public function registerBuild(Character $character, CharacterBuild $build, array $progressions = []): void
    {
        TrainingAcquisitionScope::build($character, $build);
        foreach ($this->resources->resolve($character, $progressions, build: $build, naturalOnly: true) as $resource) {
            if ($resource->getMaximum() === null) continue;
            $key = $resource->getSlug();
            if (($reserve = ResourceReserveState::find($character, $build, $key)) === null) {
                new CharacterResourceReserve($build, $key, $resource->getDefinition());
            } else {
                $reserve->identifyDefinition($resource->getDefinition());
            }
        }
        foreach ($this->slots->calculate($character, $build) as $level => $maximum) {
            if (ResourceReserveState::find($character, $build, 'spell-slot-'.$level) === null) {
                new CharacterResourceReserve($build, 'spell-slot-'.$level, spellLevel: $level);
            }
        }
    }

    /** In-memory transition; caller persists counters and associations in its existing transaction. */
    public function synchronize(Character $character, array $state, array $beforeMaximums = []): array
    {
        $progressions = CharacterSessionStateSynchronizer::extractProgressionValues($state);
        $state = ResourceReserveState::capture($character, $state);
        $this->registerDefault($character, $progressions);
        foreach ($character->getResourceReserves() as $reserve) {
            $maximum = $this->maximum($reserve, $progressions);
            $id = $reserve->getId();
            $entry = $state[ResourceReserveState::KEY][$id] ?? null;
            if ($maximum === null) continue;
            if ($entry === null) {
                if ($maximum === 0) continue;
                $entry = ['value' => ['id' => $reserve->getResourceKey(), 'currentValue' => $maximum], 'naturalMaximum' => $maximum];
            } else {
                // Migration never infers a maximum from remaining uses. A level-up snapshot can
                // supply the pre-change baseline; an ordinary first synchronization only records it.
                $before = $entry['naturalMaximum'] ?? $beforeMaximums[$id] ?? $maximum;
                $delta = max(0, $maximum - $before);
                // Stored series are rolled at rest. Neither synthesize nor repair them here.
                if (!isset($entry['value']['storedValues'])) {
                    $current = $entry['value']['currentValue'];
                    $effectiveMaximum = $maximum + max(0, (int) ($entry['value']['flexibleCastingBonus'] ?? 0));
                    $entry['value']['currentValue'] = max($current, min($effectiveMaximum, $current + $delta));
                }
                $entry['naturalMaximum'] = $maximum;
            }
            $state[ResourceReserveState::KEY][$id] = $entry;
        }
        return ResourceReserveState::project($character, $state);
    }

    public function maximum(CharacterResourceReserve $reserve, array $progressions = []): ?int
    {
        $values = [];
        foreach ($reserve->getMembers() as $member) {
            $value = $this->calculator->naturalMaximum($reserve, $member->getBuild(), $progressions);
            if ($value !== null) $values[] = $value;
        }
        return $values === [] ? null : max($values);
    }

    /** Canonical IDs, never slugs, identify the delta baseline. */
    public function snapshot(Character $character, array $progressions): array
    {
        $values = [];
        foreach ($character->getResourceReserves() as $reserve) {
            if (($maximum = $this->maximum($reserve, $progressions)) !== null) $values[$reserve->getId()] = $maximum;
        }
        return $values;
    }

    /** Standalone synchronization entrypoint: the persisted baseline and delta commit together. */
    public function synchronizeSession(CharacterSessionState $session): void
    {
        $this->em->wrapInTransaction(function () use ($session): void {
            // Same lock order as level-up; associations and maxima cannot change midway.
            $this->em->lock($session->getCharacter(), LockMode::PESSIMISTIC_WRITE);
            $this->em->lock($session, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($session);
            $before = $session->getState();
            $after = $this->synchronize($session->getCharacter(), $before);
            // Projection-only key ordering is not a state change.
            if ($after != $before) $session->setState($after);
        });
    }
}
