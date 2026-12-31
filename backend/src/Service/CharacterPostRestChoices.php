<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Character, CharacterPostRestChoiceState, PostRestChoiceDefinition, ProficiencyGrantRule, ProficiencyDefinition};
use App\Repository\ProficiencyGrantRuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * No character/race-specific rules. The two kinds of choice are sourced from
 * applicable features. Permanent masteries remain in their normal resolver.
 * Mutations participate in the caller's transaction and character lock.
 */
final readonly class CharacterPostRestChoices
{
    public function __construct(
        private EntityManagerInterface $em,
        private CharacterFeatureResolver $features,
        private ProficiencyGrantRuleRepository $rules,
        private CharacterProficiencyResolver $proficiencies,
        private CharacterProficiencyChoiceService $choices,
        private string $projectDir,
        private ReferenceIconLibrary $icons,
    ) {}

    public function afterLongRest(Character $character, array $progressionValues = []): void
    {
        $this->requireTransaction();
        [$states, $rules] = $this->applicable($character, $progressionValues);
        $state = $this->state($character);
        if ($states === [] && $rules === []) {
            $state?->close();
            return;
        }
        if ($state === null) {
            $state = new CharacterPostRestChoiceState($character);
            $this->em->persist($state);
        }
        $state->open();
    }

    public function hasPending(Character $character, array $progressionValues = []): bool
    {
        return $this->summary($character, $progressionValues)['pending'];
    }

    /** Light player profile: never load the complete mastery catalogue here. */
    public function summary(Character $character, array $progressionValues = []): array
    {
        $state = $this->state($character);
        $pending = $state?->getPendingToken() !== null;
        $selections = $state?->getSelections() ?? [];
        if (!$pending && $selections === []) return ['pending'=>false, 'states'=>[]];

        [$definitions, $rules] = $this->applicable($character, $progressionValues, includeProficiencies: $pending);
        $active = [];
        foreach ($definitions as $key => $definition) {
            $selected = $selections[$key] ?? null;
            foreach ($definition->getOptions() as $option) {
                if ($option['key'] !== $selected) continue;
                $active[] = ['key'=>$key, 'featureKey'=>$definition->getFeature()->getSlug(),
                    'label'=>$definition->getLabel(), 'optionKey'=>$selected, 'optionLabel'=>$option['label']];
                break;
            }
        }
        return ['pending'=>$pending && ($definitions !== [] || $rules !== []), 'states'=>$active];
    }

    /** Read-only; a pending window survives a new session or browser reload. */
    public function view(Character $character, array $progressionValues = []): array
    {
        $state = $this->state($character);
        [$definitions, $rules] = $this->applicable($character, $progressionValues);
        $named = [];
        $level = $character->getTotalLevel();
        $optionIcons = $this->icons->postRestOptions(array_keys($definitions));
        foreach ($definitions as $key => $definition) {
            $current = $state?->getSelections()[$key] ?? null;
            $named[] = [
                'key' => $key,
                'label' => $definition->getLabel(),
                'featureKey' => $definition->getFeature()->getSlug(),
                'options' => array_map(static function (array $option) use ($optionIcons, $key, $level): array {
                    if (isset($option['description'], $option['minimumCharacterLevel'])) {
                        $option['descriptionUnlocked'] = $level >= $option['minimumCharacterLevel'];
                    }
                    $icon = $optionIcons[$key][$option['key']] ?? null;
                    return $icon === null ? $option : $option + ['iconUrl' => $icon['url']];
                }, $definition->getOptions()),
                'selected' => is_string($current) && $definition->allows($current) ? $current : null,
            ];
        }
        $permanent = $rules === [] ? [] : $this->proficiencies->resolve($character, $progressionValues, includeRenewable: false);
        $masteries = [];
        foreach ($rules as $id => $rule) {
            $options = $this->availableProficiencies($rule, $permanent);
            $selected = [];
            foreach ($character->getProficiencyChoices() as $choice) {
                if ($choice->getGrantRule() === $rule && ($choice->getBuild() === null || $choice->getBuild() === $character->getActiveBuild())) $selected[] = $choice->getProficiencyDefinition()->getId();
            }
            $masteries[] = [
                'ruleId' => $id,
                'label' => $rule->getLabel(),
                'featureKey' => $rule->getCharacterFeatureDefinition()->getSlug(),
                'choiceCount' => $rule->getChoiceCount(),
                'selectedIds' => $selected,
                'options' => array_values(array_map(static fn (ProficiencyDefinition $option) => [
                    'id' => $option->getId(),
                    'slug' => $option->getSlug(),
                    'name' => $option->getName(),
                    'type' => $option->getType()->value,
                ], $options)),
            ];
        }
        $token = ($named !== [] || $masteries !== []) ? $state?->getPendingToken() : null;
        return ['pending' => $token !== null, 'token' => $token, 'states' => $named, 'proficiencies' => $masteries];
    }

    /**
     * All applicable groups must be confirmed together, even when unchanged.
     * The old selection stays active until the entire submission is valid.
     * The token excludes submissions sent before a newer long rest.
     */
    public function confirm(Character $character, string $token, array $states, array $proficiencies, array $progressionValues = []): void
    {
        $this->requireTransaction();
        $state = $this->state($character);
        if ($state?->getPendingToken() === null || !hash_equals($state->getPendingToken(), $token)) {
            throw new ConflictHttpException('Les choix post-repos ne sont plus ouverts ou ont changé.');
        }
        [$definitions, $rules] = $this->applicable($character, $progressionValues);
        if (($definitions === [] && $rules === []) || count($states) !== count($definitions) || count($proficiencies) !== count($rules)
            || !array_is_list($states) || !array_is_list($proficiencies)) {
            throw new \DomainException('Confirmez tous les choix post-repos disponibles.');
        }

        $named = [];
        foreach ($states as $row) {
            if (!is_array($row) || count($row) !== 2 || !is_string($row['key'] ?? null) || !is_string($row['optionKey'] ?? null)
                || isset($named[$row['key']]) || !isset($definitions[$row['key']]) || !$definitions[$row['key']]->allows($row['optionKey'])) {
                throw new \DomainException('Option post-repos indisponible ou répétée.');
            }
            $named[$row['key']] = $row['optionKey'];
        }

        $permanent = $rules === [] ? [] : $this->proficiencies->resolve($character, $progressionValues, includeRenewable: false);
        $selected = $seen = [];
        foreach ($proficiencies as $row) {
            if (!is_array($row) || count($row) !== 2 || !is_int($row['ruleId'] ?? null) || !is_array($row['proficiencyIds'] ?? null)
                || !array_is_list($row['proficiencyIds']) || !isset($rules[$row['ruleId']]) || isset($selected[$row['ruleId']])) {
                throw new \DomainException('Règle de maîtrise post-repos indisponible ou répétée.');
            }
            $rule = $rules[$row['ruleId']];
            $options = $this->availableProficiencies($rule, $permanent);
            $batch = [];
            foreach ($row['proficiencyIds'] as $id) {
                if (!is_int($id) || !isset($options[$id]) || isset($seen[$id])) {
                    throw new \DomainException('Maîtrise post-repos indisponible, déjà possédée ou répétée.');
                }
                $seen[$id] = true;
                $batch[] = $options[$id];
            }
            $this->choices->validate($rule, $batch);
            $selected[$row['ruleId']] = $batch;
        }

        foreach ($selected as $id => $batch) {
            $this->choices->replaceChoices($character, $rules[$id], $batch, afterLongRest: true);
        }
        $state->confirm($token, array_replace($state->getSelections(), $named));
    }

    private function state(Character $character): ?CharacterPostRestChoiceState
    {
        return $character->getId() === null ? null : $this->em->find(CharacterPostRestChoiceState::class, $character->getId());
    }

    /** @return array{array<string, PostRestChoiceDefinition>, array<int, ProficiencyGrantRule>} */
    private function applicable(Character $character, array $progressionValues, bool $includeProficiencies = true): array
    {
        if ($character->getId() === null) return [[], []];
        $owner = $character->getCampaign()->getOwner();
        $definitions = $rules = [];
        $features = $this->features->resolve($character, $progressionValues);

        // Query by the already-resolved features, not by player-supplied IDs.
        $ids = array_values(array_filter(array_map(static fn ($r) => $r->getFeatureDefinition()->getId(), $features)));
        if ($ids === []) return [[], []];
        foreach ($this->em->getRepository(PostRestChoiceDefinition::class)->findBy(['feature' => $ids], ['key' => 'ASC']) as $definition) {
            if (ReferenceVisibility::allows($definition->getFeature(), $owner)) $definitions[$definition->getKey()] = $definition;
        }
        foreach (($includeProficiencies ? $this->rules->findVisibleRenewableForOwner($owner) : []) as $rule) {
            if (!$rule->isRenewableAfterLongRest() || !ReferenceVisibility::allows($rule, $owner)
                || !in_array($rule->getCharacterFeatureDefinition()?->getId(), $ids, true)) continue;
            $rule->validateRule();
            $rules[$rule->getId()] = $rule;
        }
        return [$definitions, $rules];
    }

    /** An individual PHB weapon is already known when its normal group is known. */
    private function availableProficiencies(ProficiencyGrantRule $rule, array $permanent): array
    {
        // The PHB net has no damage dice and is intentionally absent from attack profiles.
        $groups = ['net' => 'martial-weapons'];
        foreach (json_decode(file_get_contents($this->projectDir.'/data/weapon-profiles-2014.json'), true, 512, JSON_THROW_ON_ERROR) as $weapon) {
            $groups[$weapon['proficiency']] = $weapon['group'];
        }
        $available = [];
        foreach ($rule->getOptions() as $option) {
            $slug = $option->getSlug();
            if (isset($permanent[$slug]) || ($option->getType()->value === 'WEAPON' && isset($permanent[$groups[$slug] ?? '']))) continue;
            $available[$option->getId()] = $option;
        }
        return $available;
    }

    private function requireTransaction(): void
    {
        if (!$this->em->getConnection()->isTransactionActive()) throw new \LogicException('Une transaction de personnage est requise.');
    }
}
