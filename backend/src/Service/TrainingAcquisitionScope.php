<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{Character, CharacterBuild, ProficiencyGrantRule, ExpertiseGrantRule, LanguageGrantRule};
use Doctrine\ORM\EntityManagerInterface;

/** Ownership is independent of the current selection of personality. */
final readonly class TrainingAcquisitionScope
{
    public function __construct(private CharacterFeatureResolver $features, private EntityManagerInterface $em) {}

    public static function build(Character $character, ?CharacterBuild $build = null): CharacterBuild
    {
        $build ??= $character->getActiveBuild();
        if ($build === null || $build->getCharacter() !== $character) throw new \InvalidArgumentException('Build étranger ou absent.');
        return $build;
    }

    /** null means the feature's actual provenance must be resolved. */
    public static function direct(ProficiencyGrantRule|ExpertiseGrantRule|LanguageGrantRule $rule): ?bool
    {
        if ($rule instanceof LanguageGrantRule) {
            if (count(array_filter([$rule->getCharacterClass(), $rule->getCharacterBackground(), $rule->getCharacterFeatureDefinition()])) !== 1) throw new \DomainException('Provenance de langue ambiguë.');
            return $rule->getCharacterFeatureDefinition() !== null ? null : true;
        }
        $sources = [$rule->getCharacterClass(), $rule->getCharacterSubclass(), $rule->getCharacterBackground(), $rule->getFeat(), $rule->getCharacterRace(),
            $rule instanceof ProficiencyGrantRule ? $rule->getCharacterFeatureDefinition() : null];
        if (count(array_filter($sources)) !== 1) throw new \DomainException('Provenance de formation ambiguë.');
        return $sources[5] !== null ? null : $sources[4] === null;
    }

    /** false explicitly denotes shared ownership; null preserves legacy constructor defaults. */
    public static function owner(Character $character, ProficiencyGrantRule|ExpertiseGrantRule $rule, CharacterBuild|false|null $build): ?CharacterBuild
    {
        $direct = self::direct($rule);
        if ($build instanceof CharacterBuild) self::build($character, $build);
        if ($direct === false) {
            if ($build instanceof CharacterBuild) throw new \DomainException('Une acquisition raciale reste commune.');
            return null;
        }
        if ($direct === true) {
            if ($build === false) throw new \DomainException('Cette acquisition exige un build.');
            return self::build($character, $build);
        }
        if ($build === null) throw new \DomainException('La provenance de capacité doit déterminer la portée.');
        return $build === false ? null : $build;
    }

    public function forRule(Character $character, ProficiencyGrantRule|ExpertiseGrantRule|LanguageGrantRule $rule, ?CharacterBuild $build = null): ?CharacterBuild
    {
        $build = self::build($character, $build);
        $direct = self::direct($rule);
        if ($direct !== null) return $direct ? $build : null;
        $scopes = [];
        foreach ($this->features->acquisitionRules($character, build: $build) as $source) {
            if ($source->getFeatureDefinition() !== $rule->getCharacterFeatureDefinition()) continue;
            if (($key = $source->getChoiceProvenance()) !== null) {
                $row = $this->em->getConnection()->fetchAssociative('SELECT build_id FROM character_feature_choice WHERE key=? AND character_id=?', [$key, $character->getId()]);
                if (!$row) throw new \DomainException('Provenance de capacité introuvable.');
                $scopes[] = $row['build_id'] !== null;
            } else {
                $scopes[] = FeatureChoiceReader::isBuildScoped($source);
            }
        }
        // Creation previews have validated option IDs but no persisted choices.
        // Only a unique scope among currently available grants can be inferred.
        if ($character->getId() === null) {
            $grantSources = $this->em->getConnection()->fetchFirstColumn('SELECT g.rule_id FROM feature_choice_grant g JOIN feature_choice_group family ON family.key=g.group_key JOIN feature_choice_option o ON o.group_key=g.group_key WHERE g.enabled AND family.enabled AND o.enabled AND o.feature_id=? AND (family.owner_id IS NULL OR family.owner_id=?)', [$rule->getCharacterFeatureDefinition()->getId(), $character->getCampaign()->getOwner()->getId()]);
            foreach ($this->features->acquisitionRules($character, false, $build) as $source) {
                if (in_array($source->getId(), $grantSources)) $scopes[] = FeatureChoiceReader::isBuildScoped($source);
            }
        }
        $scopes = array_values(array_unique($scopes, SORT_REGULAR));
        if (count($scopes) !== 1) throw new \DomainException('Provenance de capacité absente ou mixte : arbitrage requis.');
        return $scopes[0] ? $build : null;
    }
}
