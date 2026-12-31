<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\CharacterFeatureReadContext;

use App\Entity\Character;
use App\Entity\CharacterBuild;
use App\Entity\ProficiencyDefinition;
use App\Entity\ProficiencyGrantRule;
use App\Enum\ProficiencyAcquisitionMode;
use App\Repository\ProficiencyGrantRuleRepository;

final readonly class CharacterProficiencyResolver
{
    public function __construct(
        private ProficiencyGrantRuleRepository $ruleRepository,
        private CharacterFeatureResolver $features,
    )
    {
    }

    /**
     * One effective proficiency per slug, with every granting rule retained.
     * Incomplete/obsolete choice batches grant nothing, without deleting history.
     * No stacking, substitution or persistence is performed here.
     * @return array<string, array{definition: ProficiencyDefinition, grants: list<ProficiencyGrantRule>}>
     */
    public function resolve(Character $character, array $progressionValues = [], ?CharacterFeatureReadContext $featureContext = null, bool $includeRenewable = true, ?array $previewFeatureIds = null, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $result = $this->resolveBase($character, $progressionValues, $featureContext, $includeRenewable, $previewFeatureIds, $build);
        // Temporary grants must not manufacture or invalidate a permanent background substitution.
        $renewed = [];
        foreach ($result as $slug => &$entry) {
            $temporary = array_values(array_filter($entry['grants'], static fn ($rule) => $rule->isRenewableAfterLongRest()));
            if ($temporary === []) continue;
            $renewed[$slug] = ['definition' => $entry['definition'], 'grants' => $temporary];
            $entry['grants'] = array_values(array_filter($entry['grants'], static fn ($rule) => !$rule->isRenewableAfterLongRest()));
            if ($entry['grants'] === []) unset($result[$slug]);
        }
        unset($entry);
        $seen = [];
        foreach ($character->getProficiencySubstitutions() as $substitution) {
            if ($substitution->getBuild() !== null && $substitution->getBuild() !== $build) continue;
            $rule = $substitution->getGrantRule();
            $from = $substitution->getOriginal();
            $to = $substitution->getReplacement();
            $key = spl_object_id($rule).':'.$from->getSlug();
            if (isset($seen[$key]) || ($rule->getCharacterBackground() === null && $rule->getCharacterRace() === null)
                || !in_array($from->getType()->value, ['SKILL', 'TOOL'], true) || $from->getType() !== $to->getType()
                || count($result[$from->getSlug()]['grants'] ?? []) < 2
                || !in_array($rule, $result[$from->getSlug()]['grants'] ?? [], true)
                || isset($result[$to->getSlug()]) || !ReferenceVisibility::allows($to, $character->getCampaign()->getOwner())) continue;
            $seen[$key] = true;
            $result[$from->getSlug()]['grants'] = array_values(array_filter($result[$from->getSlug()]['grants'], static fn ($grant) => $grant !== $rule));
            $result[$to->getSlug()] = ['definition' => $to, 'grants' => [$rule], 'substitutions' => [$substitution]];
        }
        foreach ($character->getManualGrants() as $grant) {
            $definition = $grant->getProficiencyDefinition();
            if ($grant->getKind() !== 'PROFICIENCY' || $definition === null || !ReferenceVisibility::allows($definition, $character->getCampaign()->getOwner())) continue;
            $result[$definition->getSlug()] ??= ['definition' => $definition, 'grants' => []];
            $result[$definition->getSlug()]['manualGrants'][] = $grant;
        }
        foreach ($renewed as $slug => $entry) {
            $result[$slug] ??= ['definition' => $entry['definition'], 'grants' => []];
            $result[$slug]['grants'] = [...$result[$slug]['grants'], ...$entry['grants']];
        }
        ksort($result);
        return $result;
    }

    /** Grants before explicit background substitutions or manual grants. */
    public function resolveBase(Character $character, array $progressionValues = [], ?CharacterFeatureReadContext $featureContext = null, bool $includeRenewable = true, ?array $previewFeatureIds = null, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $result = [];
        // Only a trusted read-only creation preview supplies proposed feature IDs.
        // Include directly granted features as well; persisted characters always
        // use their actual effective feature rules in isApplicable().
        if ($character->getId() === null && $previewFeatureIds !== null) {
            foreach ($this->features->applicableRules($character, $progressionValues, false, $build) as $featureRule) {
                $previewFeatureIds[] = $featureRule->getFeatureDefinition()->getId();
            }
            $previewFeatureIds = array_values(array_unique($previewFeatureIds));
        }
        $owner = $character->getCampaign()->getOwner();
        foreach ($this->ruleRepository->findVisibleForOwner($owner) as $rule) {
            if ((!$includeRenewable && $rule->isRenewableAfterLongRest()) || !ReferenceVisibility::allows($rule, $owner)) {
                continue;
            }
            $rule->validateRule();
            if (!$this->isApplicable($character, $rule, previewFeatureIds: $previewFeatureIds ?? [], progressionValues: $progressionValues, featureContext: $featureContext, build: $build)) {
                continue;
            }

            $definitions = $rule->getOptions()->toArray();
            if ($rule->matchesFeatChosenAbility()) {
                $abilities = [];
                foreach ($build->getFeats() as $characterFeat) {
                    if ($characterFeat->getFeat() === $rule->getFeat() && $characterFeat->getChosenAbility() !== null) {
                        $abilities[] = $characterFeat->getChosenAbility();
                    }
                }
                $definitions = array_filter($definitions, static fn (ProficiencyDefinition $definition) => in_array($definition->getAbility(), $abilities, true));
            } elseif ($rule->getChoiceCount() > 0) {
                $definitions = [];
                foreach ($character->getProficiencyChoices() as $choice) {
                    if ($choice->getGrantRule() === $rule && ($choice->getBuild() === null || $choice->getBuild() === $build)) {
                        $definition = $choice->getProficiencyDefinition();
                        if (!$rule->getOptions()->contains($definition) || in_array($definition, $definitions, true)) {
                            continue 2;
                        }
                        $definitions[] = $definition;
                    }
                }
                if (count($definitions) !== $rule->getChoiceCount()) {
                    continue;
                }
            }

            foreach ($definitions as $definition) {
                $slug = $definition->getSlug();
                $result[$slug] ??= ['definition' => $definition, 'grants' => []];
                $result[$slug]['grants'][] = $rule;
            }
        }
        ksort($result);

        return $result;
    }

    public function isApplicable(Character $character, ProficiencyGrantRule $rule, array $previewFeatureIds = [], array $progressionValues = [], ?CharacterFeatureReadContext $featureContext = null, ?CharacterBuild $build = null): bool
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        if (($feature = $rule->getCharacterFeatureDefinition()) !== null) {
            // The common resolver covers direct, progression and selected-option grants.
            // It also enforces option gates: owning a parent never implies a selection.
            if ($character->getId() === null) {
                return in_array($feature->getId(), $previewFeatureIds, true);
            }
            foreach ($featureContext?->rulesFor($character, $progressionValues, $build) ?? $this->features->resolve($character, $progressionValues, $build) as $featureRule) {
                if ($featureRule->getFeatureDefinition()->getId() === $feature->getId()) return true;
            }
            return false;
        }
        if (($class = $rule->getCharacterClass()) !== null) {
            if ($character->getLevelInClass($class) < $rule->getUnlockLevel()) {
                return false;
            }
            if ($rule->getAcquisitionMode() === ProficiencyAcquisitionMode::Any) {
                return true;
            }
            foreach ($character->getClassLevels() as $level) {
                if ($level->getPosition() === 1) {
                    $starting = $level->getCharacterClass() === $class;

                    return $rule->getAcquisitionMode() === ProficiencyAcquisitionMode::StartingClass ? $starting : !$starting;
                }
            }
            // Never guess the initial class from collection order or incomplete history.
            return false;
        }
        if (($subclass = $rule->getCharacterSubclass()) !== null) {
            return $character->getSubclassFor($subclass->getCharacterClass()) === $subclass
                && $character->getLevelInClass($subclass->getCharacterClass()) >= $rule->getUnlockLevel();
        }
        if ($character->getTotalLevel() < $rule->getUnlockLevel()) {
            return false;
        }
        if (($race = $rule->getCharacterRace()) !== null) {
            for ($current = $character->getRace(); $current !== null; $current = $current->getParentRace()) {
                if ($current === $race) {
                    return true;
                }
            }

            return false;
        }

        if (($background = $rule->getCharacterBackground()) !== null) {
            return $build->getBackground() === $background;
        }

        return $rule->getFeat() !== null && $build->hasFeat($rule->getFeat());
    }
}
