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

    /** Lightweight player tab projection; includes absent companions and released creatures. */
    public function hasActiveFor(Character $character): bool
    {
        return $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT 1 FROM controlled_creature_group WHERE character_id = ? AND ended_at IS NULL LIMIT 1',
            [$character->getId()],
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

    private function detailsQuery(Character $character): QueryBuilder
    {
        return $this->createQueryBuilder('g')->leftJoin('g.creatures', 'c')->addSelect('c')
            ->leftJoin('c.reference', 'r')->addSelect('r')
            ->where('g.character = :character')->setParameter('character', $character)
            ->orderBy('g.id', 'ASC')->addOrderBy('c.id', 'ASC');
    }
}
