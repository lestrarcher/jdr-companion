<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{Character, ControlledCreature, ControlledCreatureGroup};
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ControlledCreatureGroup> */
final class ControlledCreatureGroupRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ControlledCreatureGroup::class);
    }

    /** @return list<ControlledCreatureGroup> */
    public function activeFor(Character $character): array
    {
        return $this->detailsQuery($character)->andWhere('g.endedAt IS NULL')
            ->getQuery()->getResult();
    }

    /** Same character lock as other creature mutations for the write-side caller. */
    public function renewableFor(Character $character, int $spellId): array
    {
        return $this->detailsQuery($character)->andWhere('g.endedAt IS NULL AND g.renewalSpellId = :spell')
            ->setParameter('spell',$spellId)->getQuery()->setHint(\Doctrine\ORM\Query::HINT_REFRESH,true)->getResult();
    }

    public function activeMount(Character $character): ?ControlledCreatureGroup
    {
        return $this->detailsQuery($character)->andWhere("g.endedAt IS NULL AND g.kind = :kind")
            ->setParameter('kind','mount')->getQuery()->setHint(\Doctrine\ORM\Query::HINT_REFRESH,true)->getOneOrNullResult();
    }

    /** The caller holds the character lock for replacement. */
    public function activeFamiliars(Character $character): array
    {
        return $this->detailsQuery($character)->andWhere("g.endedAt IS NULL AND g.kind = :kind")
            ->setParameter('kind', 'familiar')->getQuery()->getResult();
    }

    /** The caller already holds the character lock, shared with every creature mutation. */
    public function activeForConcentration(Character $character, string $concentrationId): array
    {
        return $this->detailsQuery($character)->andWhere('g.endedAt IS NULL AND g.concentrationId = :occurrence')
            ->setParameter('occurrence',$concentrationId)->getQuery()->getResult();
    }

    public function detailed(Character $character, int $id): ?ControlledCreatureGroup
    {
        return $this->detailsQuery($character)->andWhere('g.id = :id')->setParameter('id', $id)
            ->getQuery()->getOneOrNullResult();
    }

    /** No JOIN in the locked query (PostgreSQL disallows FOR UPDATE on nullable sides). */
    public function lockOwned(Character $character, int $id): ?ControlledCreatureGroup
    {
        $group = $this->createQueryBuilder('g')->andWhere('g.character = :character AND g.id = :id')
            ->setParameter('character', $character)->setParameter('id', $id)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult();
        if ($group === null) return null;
        $this->getEntityManager()->refresh($group);
        return $this->detailed($character, $id);
    }

    public function byRequest(Character $character, string $requestId): ?ControlledCreatureGroup
    {
        return $this->detailsQuery($character)->andWhere('g.requestId = :request')
            ->setParameter('request', $requestId)->getQuery()->getOneOrNullResult();
    }

    /** Only the player's accessible, non-ended creatures keep the tab visible;
     * an absent familiar remains recallable.
     */
    public function hasPlayerControlledFor(Character $character): bool
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT 1 FROM controlled_creature_group g
             JOIN controlled_creature c ON c.creature_group_id = g.id
             JOIN beast b ON b.id = c.reference_id
             WHERE g.character_id = ? AND g.ended_at IS NULL
               AND c.presence <> 'ended' AND c.control = 'player'
               AND (b.origin = 'OFFICIAL' OR b.owner_id = ?) LIMIT 1",
            [$character->getId(), $character->getCampaign()->getOwner()->getId()],
        ) !== false;
    }

    public function activeCount(Character $character): int
    {
        return (int) $this->createQueryBuilder('g')->select('COUNT(g.id)')
            ->where('g.character = :character AND g.endedAt IS NULL')->setParameter('character', $character)
            ->getQuery()->getSingleScalarResult();
    }

    public function activeCreatureCount(Character $character): int
    {
        return (int) $this->getEntityManager()->createQueryBuilder()->select('COUNT(c.id)')
            ->from(ControlledCreature::class, 'c')->join('c.creatureGroup', 'g')
            ->where('g.character = :character AND g.endedAt IS NULL AND c.presence <> :ended')
            ->setParameter('character', $character)->setParameter('ended', 'ended')
            ->getQuery()->getSingleScalarResult();
    }

    /** Lightweight MJ rows in one query; never hydrate group snapshots or spell profiles.
     * @param list<int> $characterIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function activeCreatureSummaries(array $characterIds): array
    {
        if ($characterIds === []) return [];
        $summaries = [];
        foreach ($this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT g.character_id, g.id AS group_id, g.name AS group_name,
                    c.id, c.name, c.control, c.presence, c.current_hit_points,
                    c.maximum_hit_points, c.temporary_hit_points, b.image_filename
             FROM controlled_creature_group g
             JOIN controlled_creature c ON c.creature_group_id = g.id
             JOIN beast b ON b.id = c.reference_id
             WHERE g.character_id IN (?) AND g.ended_at IS NULL AND c.presence <> 'ended'
             ORDER BY g.id, c.id",
            [array_values(array_unique($characterIds))], [\Doctrine\DBAL\ArrayParameterType::INTEGER],
        ) as $row) {
            $summaries[(int) $row['character_id']][] = [
                'id' => (int) $row['id'], 'groupId' => (int) $row['group_id'],
                'groupName' => $row['group_name'], 'name' => $row['name'],
                'control' => $row['control'], 'presence' => $row['presence'],
                'hitPoints' => ['current' => (int) $row['current_hit_points'], 'maximum' => (int) $row['maximum_hit_points'],
                    'temporary' => (int) $row['temporary_hit_points']],
                'imageUrl' => $row['image_filename'] === null ? null : '/api/public/beasts/images/'.$row['image_filename'].'/thumbnail',
            ];
        }
        return $summaries;
    }

    private function detailsQuery(Character $character): QueryBuilder
    {
        return $this->createQueryBuilder('g')->leftJoin('g.creatures', 'c')->addSelect('c')
            ->leftJoin('c.reference', 'r')->addSelect('r')
            ->where('g.character = :character')->setParameter('character', $character)
            ->orderBy('g.id', 'ASC')->addOrderBy('c.id', 'ASC');
    }
}
