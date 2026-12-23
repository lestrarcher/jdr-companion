<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{CharacterClass, CharacterSubclass, CharacterRace, Feat, ProgressionDefinition, RaceAbilityModifier, User};
use App\Entity\{CharacterFeatureDefinition, TrackableResourceDefinition, CharacterActionDefinition, CharacterFeatureRule, TrackableResourceRule, CharacterActionClassRule};
use App\Enum\ReferenceOrigin;
use App\Entity\ProficiencyDefinition;
use App\Entity\ProficiencyGrantRule;
use App\Entity\CharacterBackground;
use App\Entity\SpellDefinition;
use App\Entity\{LanguageDefinition, LanguageGrantRule, ExpertiseGrantRule};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/** Callers supply the campaign owner, never the authenticated visitor. */
final class ReferenceVisibility
{
    /** Limit root references before hydration; dependencies still require allows(). */
    public static function scope(QueryBuilder $query, string $alias, ?User $owner): QueryBuilder
    {
        $query->setParameter('referenceOfficial', ReferenceOrigin::Official->value);
        if ($owner === null || $owner->getId() === null) {
            return $query->andWhere("$alias.origin = :referenceOfficial");
        }

        return $query->andWhere("($alias.origin = :referenceOfficial OR ($alias.origin = :referenceCustom AND $alias.owner = :referenceOwner))")
            ->setParameter('referenceCustom', ReferenceOrigin::Custom->value)
            ->setParameter('referenceOwner', $owner);
    }

    /** Unpaginated choice lists. Dependencies are checked before anything is serialized. */
    public static function choices(EntityManagerInterface $em, string $type, ?User $owner, array $criteria = []): array
    {
        if (!in_array($type, [CharacterClass::class, CharacterSubclass::class, CharacterRace::class, Feat::class, ProgressionDefinition::class, CharacterBackground::class, SpellDefinition::class, LanguageDefinition::class, ProficiencyDefinition::class], true)) {
            throw new \LogicException('Unsupported reference catalogue.');
        }
        $query = self::scope($em->createQueryBuilder()->select('r')->from($type, 'r'), 'r', $owner)
            ->orderBy('r.name', 'ASC')->addOrderBy('r.id', 'ASC');
        if ($type === Feat::class) $query->leftJoin('r.icon','icon')->addSelect('icon');
        foreach ($criteria as $field => $value) {
            if ($field !== 'characterClass' || $type !== CharacterSubclass::class) throw new \LogicException('Unsupported choice criterion.');
            $query->andWhere('r.characterClass = :class')->setParameter('class', $value);
        }
        return array_values(array_filter($query->getQuery()->getResult(), static fn ($reference) => self::allows($reference, $owner)));
    }

    public static function allows(CharacterClass|CharacterSubclass|CharacterRace|Feat|ProgressionDefinition|RaceAbilityModifier|CharacterFeatureDefinition|TrackableResourceDefinition|CharacterActionDefinition|CharacterFeatureRule|TrackableResourceRule|CharacterActionClassRule|ProficiencyDefinition|ProficiencyGrantRule|CharacterBackground|SpellDefinition|LanguageDefinition|LanguageGrantRule|ExpertiseGrantRule $reference, ?User $owner, array $visited = []): bool
    {
        if ($reference instanceof RaceAbilityModifier) return self::allows($reference->getRace(), $owner, $visited);
        $key = spl_object_id($reference);
        if (isset($visited[$key])) return false;
        $visited[$key] = true;
        if ($reference->getOrigin() === ReferenceOrigin::Custom
            && ($owner === null || ($reference->getOwner() !== $owner && ($owner->getId() === null || $reference->getOwner()?->getId() !== $owner->getId())))) return false;
        $dependencies = match (true) {
            $reference instanceof LanguageGrantRule => [$reference->getCharacterClass(), $reference->getCharacterBackground(), ...$reference->getOptions()->toArray()],
            $reference instanceof ExpertiseGrantRule => [$reference->getCharacterClass(), $reference->getCharacterSubclass(), $reference->getCharacterRace(), $reference->getCharacterBackground(), $reference->getFeat(), ...$reference->getOptions()->toArray()],
            $reference instanceof ProficiencyGrantRule => [
                $reference->getCharacterRace(), $reference->getCharacterClass(),
                $reference->getCharacterSubclass(), $reference->getFeat(),
                $reference->getCharacterBackground(),
                $reference->isRenewableAfterLongRest() ? $reference->getCharacterFeatureDefinition() : null,
                ...$reference->getOptions()->toArray(),
            ],
            $reference instanceof CharacterSubclass => [$reference->getCharacterClass()],
            $reference instanceof CharacterRace => [$reference->getParentRace()],
            $reference instanceof CharacterFeatureDefinition => [$reference->getResourceDefinition()],
            $reference instanceof CharacterFeatureRule => [
                $reference->getFeatureDefinition(), $reference->getCharacterClass(),
                $reference->getCharacterSubclass(), $reference->getCharacterRace(),
                $reference->getFeat(), $reference->getProgressionDefinition(), $reference->getCharacterBackground(),
            ],
            $reference instanceof TrackableResourceRule => [
                $reference->getResourceDefinition(), $reference->getCharacterClass(),
                $reference->getCharacterSubclass(), $reference->getCharacterRace(), $reference->getFeat(),
            ],
            $reference instanceof CharacterActionClassRule => [$reference->getActionDefinition(), $reference->getCharacterClass()],
            default => [],
        };
        // OFFICIAL cannot depend on CUSTOM, even if it belongs to the campaign owner.
        $dependencyOwner = $reference->getOrigin() === ReferenceOrigin::Official ? null : $reference->getOwner();
        foreach ($dependencies as $dependency) {
            if ($dependency !== null && !self::allows($dependency, $dependencyOwner, $visited)) return false;
        }
        return true;
    }

    public static function requireVisible(CharacterClass|CharacterSubclass|CharacterRace|Feat|ProgressionDefinition|RaceAbilityModifier|CharacterBackground|SpellDefinition $reference, User $owner): void
    {
        if (!self::allows($reference, $owner)) throw new \InvalidArgumentException('La référence sélectionnée est indisponible.');
    }
}
