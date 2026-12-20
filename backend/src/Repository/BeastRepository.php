<?php
declare(strict_types=1);
namespace App\Repository;
use App\Entity\{Beast, User};
use App\Enum\CreatureType;
use App\Service\ReferenceVisibility;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Beast> */
class BeastRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, Beast::class); }
    /** @return list<Beast> */
    public function catalogue(User $owner, string $scope = 'all'): array
    {
        $query = ReferenceVisibility::scope($this->catalogueQuery(), 'b', $owner);
        if ($scope === 'custom' || $scope === 'official') {
            $query->andWhere('b.origin = :origin')->setParameter('origin', strtoupper($scope));
        }
        return $query->getQuery()->getResult();
    }
    /** @return list<Beast> */
    public function wildShapeCatalogue(User $owner): array
    {
        return ReferenceVisibility::scope($this->catalogueQuery(), 'b', $owner)
            ->andWhere('b.spiritScaling IS NULL')->andWhere('b.creatureType = :type')->setParameter('type', CreatureType::Beast->value)
            ->getQuery()->getResult();
    }
    /** MJ-only selection, without hydrating all catalogue associations. */
    public function controlledReferences(User $owner): array
    {
        return ReferenceVisibility::scope($this->createQueryBuilder('b'), 'b', $owner)
            ->andWhere('b.statBlock IS NOT NULL')->orderBy('b.name', 'ASC')->addOrderBy('b.id','ASC')
            ->getQuery()->getResult();
    }

    /** Caller holds the character lock. Lock root references in stable ID order before snapshotting. */
    public function lockControlledReferences(User $owner, array $ids): array
    {
        if ($ids === []) return [];
        $locked = ReferenceVisibility::scope($this->createQueryBuilder('b'), 'b', $owner)
            ->andWhere('b.id IN (:ids)')->setParameter('ids', $ids)->orderBy('b.id','ASC')
            ->getQuery()->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)
            ->setLockMode(\Doctrine\DBAL\LockMode::PESSIMISTIC_READ)->getResult();
        if (count($locked) !== count($ids)) return [];
        // Hydrate the shared associations in one query after acquiring the reference locks.
        return ReferenceVisibility::scope($this->catalogueQuery(), 'b', $owner)
            ->andWhere('b.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();
    }

    private function catalogueQuery(): \Doctrine\ORM\QueryBuilder
    {
        return $this->createQueryBuilder('b')
            ->leftJoin('b.habitats', 'h')->addSelect('h')
            ->leftJoin('b.naturalWeapons', 'w')->addSelect('w')
            ->leftJoin('b.features', 'bf')->addSelect('bf')
            ->leftJoin('bf.definition', 'f')->addSelect('f')
            ->orderBy('b.slug', 'ASC');
    }
    public function isReferenced(int $id): bool
    {
        // Session state is intentionally JSON, not an implicit session lookup in a rules resolver.
        $db = $this->getEntityManager()->getConnection();
        return (bool) $db->fetchOne('SELECT 1 FROM character_seen_beast WHERE beast_id = ?', [$id])
            || (bool) $db->fetchOne('SELECT 1 FROM controlled_creature WHERE reference_id = ? LIMIT 1', [$id])
            || (bool) $db->fetchOne("SELECT 1 FROM character_session_state WHERE state->'wildShape'->'active'->>'beastId' = ? LIMIT 1", [(string) $id]);
    }
}
