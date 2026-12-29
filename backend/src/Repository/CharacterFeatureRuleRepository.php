<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\CharacterFeatureRule;
use App\Entity\TrackableResourceDefinition;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;
use App\Entity\User;
use App\Service\ReferenceVisibility;

/**
 * @extends ServiceEntityRepository<CharacterFeatureRule>
 */
final class CharacterFeatureRuleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CharacterFeatureRule::class);
    }

    /**
     * @return list<CharacterFeatureRule>
     */
    public function findOrdered(): array
    {
        return $this->orderedQuery()->getQuery()->getResult();
    }

    /** Same ordering as findOrdered(), scoped before hydration. */
    public function findVisibleForOwner(User $owner): array
    {
        $rules = ReferenceVisibility::scope($this->orderedQuery(), 'rule', $owner)->getQuery()->getResult();
        $em = $this->getEntityManager();
        $ids = [];
        // Visibility checks visit these dependencies even for inapplicable rules.
        // Only initialize missing entities; never refresh existing in-memory changes.
        foreach ($rules as $rule) {
            $resource = $rule->getFeatureDefinition()->getResourceDefinition();
            if ($resource !== null && $em->isUninitializedObject($resource)) {
                $ids[$resource->getId()] = $resource->getId();
            }
        }
        if ($ids !== []) $em->getRepository(TrackableResourceDefinition::class)->findBy(['id'=>array_values($ids)]);
        return $rules;
    }

    private function orderedQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('rule')
            ->addSelect('feature', 'class', 'subclass', 'race', 'feat', 'background')
            ->join('rule.featureDefinition', 'feature')
            ->leftJoin('rule.characterClass', 'class')
            ->leftJoin('rule.characterSubclass', 'subclass')
            ->leftJoin('rule.characterRace', 'race')
            ->leftJoin('rule.feat', 'feat')
            ->leftJoin('rule.characterBackground', 'background')
            ->orderBy('rule.displayOrder', 'ASC')
            ->addOrderBy('feature.name', 'ASC');
    }
}
