<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Character;
use App\Entity\SpellcastingPolicyDefinition;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/** Read-only directory. Never creates acquisitions, prepares spells or spends slots. */
final readonly class PlayerSpellDirectory
{
    public function __construct(
        private Connection $db,
        private EntityManagerInterface $em,
        private CharacterFeatureSpellService $featureSpells,
        private CharacterAbilityCalculator $abilities,
        private CharacterSpellAccessResolver $access,
        private CharacterSpellAcquisitions $acquisitions,
        private CharacterSpellPreparation $preparation,
        private SpellbookLibrary $spellbooks,
        private PactTomeLibrary $pactTomes,
        private PactInvocationAccess $pactInvocations,
        private SpellCatalogue $catalogue,
        private CharacterSpellAvailabilityContext $availabilityContext,
        private CharacterSpellMetamagic $metamagic,
        private TemporaryEffectRestrictions $temporaryRestrictions,
        private TemporaryEffectCatalogue $temporaryEffects,
        private CharacterSpellCastEligibility $eligibility = new CharacterSpellCastEligibility(),
        private CharacterSpellCastAvailability $availability = new CharacterSpellCastAvailability(),
    ) {}

    public function forCharacter(Character $character, array $state = [], ?\App\Entity\CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $preparedSpells = SpellPreparationState::read($character, $state, $build)['preparedSpells'];
        $result = [];
        // These statistics depend only on this character and the explicit ability.
        // Preserve the existing no-progression calculation; never retain across reads.
        $statisticsByAbility = [];
        $statisticsFor = function (\App\Enum\Ability $ability) use ($character, &$statisticsByAbility, $build): array {
            if (isset($statisticsByAbility[$ability->value])) return $statisticsByAbility[$ability->value];
            $statistics = $this->abilities->spellStatistics($character, $ability, $build);
            // A legacy caller may initialize a missing score later in this construction.
            if ($statistics['spellAttackBonus'] !== null) $statisticsByAbility[$ability->value] = $statistics;
            return $statistics;
        };
        $castingContext = $this->availabilityContext->build($character, $state);
        $id = $character->getId();
        $rows = $this->db->fetchAllAssociative(
            'SELECT a.id, a.spell_id, a.policy_definition_id, a.quota_bucket, a.known, a.in_spellbook,
                    s.name, s.level, s.school, r.rule_key, r.policy_id AS choice_policy_id
             FROM character_spell_acquisition a
             JOIN spell_definition s ON s.id=a.spell_id
             LEFT JOIN character_spell_choice c ON c.acquisition_id=a.id
             LEFT JOIN spell_policy_choice_rule r ON r.id=c.rule_id
             WHERE a.character_id=? AND a.build_id=? AND a.retirement_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM character_spell_acquisition next_a WHERE next_a.replaces_id=a.id)
             ORDER BY s.level,s.name,a.id',
            [$id, $build->getId()],
        );
        $accessibleSpellIds = $this->spellbooks->accessibleSpellIds($character);
        $warlockLevel = count(array_filter($character->getClassLevels()->toArray(),
            static fn($level): bool => $level->getCharacterClass()->getSlug() === 'warlock'));
        foreach ($rows as $row) {
            $definition = $this->em->find(SpellcastingPolicyDefinition::class, (int) $row['policy_definition_id']);
            if ($definition === null) continue;
            $ability = $definition->policy()->ability;
            $spellLevel = (int) $row['level'];
            $arcanum = $row['quota_bucket'] === 'cast' && $definition->getCharacterClass()->getSlug() === 'warlock'
                && $row['rule_key'] === 'arcanum-'.$spellLevel
                && (int) $row['choice_policy_id'] === $definition->getId()
                && $spellLevel >= 6 && $spellLevel <= 9 && $warlockLevel >= 2 * $spellLevel - 1;
            $result[] = [
                'arcanum'=>$arcanum,
                'key'=>'acquisition:'.$row['id'], 'policyId'=>(int)$row['policy_definition_id'], 'alwaysPrepared'=>false,
                'spellId' => (int) $row['spell_id'], 'name' => $row['name'],
                'level' => (int) $row['level'], 'school' => $row['school'],
                'source' => $definition->getSource()->getName(), 'sourceType' => 'class',
                'castingAbility' => $ability->value,
                ...$statisticsFor($ability),
                'known' => filter_var($row['known'], FILTER_VALIDATE_BOOL), 'inSpellbook' => filter_var($row['in_spellbook'], FILTER_VALIDATE_BOOL) && in_array((int)$row['spell_id'], $accessibleSpellIds, true),
                'prepared' => filter_var($row['in_spellbook'], FILTER_VALIDATE_BOOL)
                    ? in_array((int)$row['spell_id'], $preparedSpells[(string)$row['policy_definition_id']] ?? [], true) : null,
            ];
        }

        // Use the character's applicable (possibly pinned) policy, not an arbitrary
        // latest version or a class name inferred from the granting subclass.
        $castingPolicies = [];
        foreach ($this->acquisitions->status($character, $character->getCampaign()->getOwner(), $build) as $status) {
            if ($status['status'] !== 'policy-configured' || count($status['policyIds']) !== 1) continue;
            $castingPolicies[$status['classId']] = $this->em->find(SpellcastingPolicyDefinition::class, $status['policyIds'][0]);
        }
        // Automatic subclass grants are distinct from class acquisition quotas.
        foreach ($this->access->resolve($character, CharacterSessionStateSynchronizer::extractProgressionValues($state), build: $build) as $path) {
            if (!in_array($path->mode, ['grant-known', 'grant-always-prepared', 'grant-cast'], true)) continue;
            $castingPolicy = in_array($path->mode, ['grant-known', 'grant-always-prepared'], true)
                ? ($castingPolicies[$path->castingClass['id'] ?? 0] ?? null) : null;
            $ability = $castingPolicy?->policy()->ability;
            $result[] = [
                'key'=>$path->key, 'policyId'=>null, 'alwaysPrepared'=>$path->mode === 'grant-always-prepared',
                'spellId' => (int) $path->spell['id'], 'name' => $path->spell['name'],
                'level' => (int) $path->spell['level'], 'school' => $path->spell['school'] ?? null,
                'source' => $path->source['subclassName'] ?? $path->source['className'] ?? 'Sous-classe',
                'sourceType' => 'subclass', 'castingAbility' => $ability?->value,
                ...($ability === null ? ['spellSaveDc'=>null, 'spellAttackBonus'=>null] : $statisticsFor($ability)),
                'known' => $path->mode === 'grant-known',
                'inSpellbook' => false,
                'prepared' => $path->mode === 'grant-always-prepared',
                'mode' => $path->mode, 'slotUsage' => $path->slotUsage,
                'restrictions' => $path->restrictions, 'resource' => $path->resource,
                'castingClass' => $path->castingClass, 'quotaImpact' => $path->quotaImpact,
            ];
        }

        $feature = $this->featureSpells->status($character, CharacterSessionStateSynchronizer::extractProgressionValues($state), $build);
        foreach ($feature['known'] as $grant) {
            $ability = CharacterFeatureSpellService::castingAbility($grant['castingRulesResolution']['castingAbility']);
            $statistics = $ability === null
                ? ['spellSaveDc' => null, 'spellAttackBonus' => null]
                : $statisticsFor($ability);
            $spell = $this->db->fetchAssociative('SELECT level, school FROM spell_definition WHERE id=?', [$grant['spellId']]);
            $result[] = [
                'key'=>'feature:'.$grant['grantId'], 'policyId'=>null, 'alwaysPrepared'=>false,
                'spellId' => $grant['spellId'], 'name' => $grant['spellName'],
                'level' => $spell === false ? null : (int) $spell['level'], 'school' => $spell['school'] ?? null,
                'source' => $grant['featureName'], 'sourceType' => 'feature',
                'castingRulesResolution' => $grant['castingRulesResolution'],
                'castingAbility' => $ability?->value,
                ...$statistics,
                'known' => true, 'inSpellbook' => false, 'prepared' => null,
            ];
        }
        // Magic-item permissions are per owned instance: identical items may have
        // different charges, equipment states and attunement states.
        // This is read-only. Casting through items is intentionally unsupported
        // until the executor can atomically spend item charges / limited uses.
        foreach ($character->getMagicItems() as $ownedItem) {
            $item = $ownedItem->getMagicItem();
            if ($item === null) continue;
            // A spell scroll stores its spell on the owned instance, not on a grant.
            $inscribed = $ownedItem->getInscribedSpell();
            if ($item->getImportKey() === 'srd-5.1:magic-item:spell-scroll' && $inscribed !== null) {
                $classSlugs = array_unique(array_map(
                    static fn($level): string => $level->getCharacterClass()->getSlug(),
                    $character->getClassLevels()->toArray(),
                ));
                $allowed = $classSlugs !== [] && (bool) $this->db->fetchOne(
                    'SELECT 1 FROM spell_class_list_entry e JOIN character_class c ON c.id=e.character_class_id WHERE e.spell_id=? AND c.slug IN (?) LIMIT 1',
                    [$inscribed->getId(), $classSlugs],
                    [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::STRING],
                );
                $result[] = [
                    'key' => 'scroll:'.$ownedItem->getId(), 'policyId' => null,
                    'alwaysPrepared' => false, 'spellId' => $inscribed->getId(),
                    'name' => $inscribed->getName(), 'level' => $inscribed->getLevel(),
                    'school' => $inscribed->getSchool()->value,
                    'source' => 'Parchemin de '.$inscribed->getName(), 'sourceType' => 'item',
                    'castingAbility' => null, 'spellSaveDc' => null, 'spellAttackBonus' => null,
                    'known' => false, 'inSpellbook' => false, 'prepared' => null,
                    'scroll' => ['ownedItemId' => $ownedItem->getId(), 'eligible' => $allowed],
                ];
            }
            // Book of Shadows: physical source, never a known warlock spell or slot grant.
            // Rituals require an active Book of Ancient Secrets invocation.
            if ($item->getCategory() === 'spellbook' && $warlockLevel >= 3 && $ownedItem->getPactOwner()?->getId() === $character->getId()) {
                foreach ($this->pactTomes->entries($ownedItem) as $pactSpell) {
                    $spell = $this->em->find(\App\Entity\SpellDefinition::class, $pactSpell['spellId']);
                    if ($spell === null) continue;
                    $kind = $pactSpell['kind'];
                    if ($kind === 'ritual' && !$this->pactInvocations->hasAncientSecrets($character, $build)) continue;
                    $result[] = [
                        'key'=>'pact-tome:'.$ownedItem->getId().':'.$spell->getId(),
                        'policyId'=>null, 'alwaysPrepared'=>false,
                        'spellId'=>$spell->getId(), 'name'=>$spell->getName(),
                        'level'=>$spell->getLevel(), 'school'=>$spell->getSchool()->value,
                        'source'=>'Grimoire des Ombres', 'sourceType'=>'item',
                        'castingAbility'=>'charisma',
                        ...$statisticsFor(\App\Enum\Ability::Charisma),
                        'known'=>$kind === 'cantrip', 'inSpellbook'=>false, 'prepared'=>null,
                        'pactTomeKind'=>$kind,
                    ];
                }
            }
            foreach ($item->getSpellGrants() as $grant) {
                $spell = $grant->getSpell();
                $active = match ($grant->getActivation()) {
                    'possession' => true,
                    'equipped' => $ownedItem->isEquipped(),
                    'attuned' => $ownedItem->isAttuned(),
                    default => false,
                };
                $result[] = [
                    'key' => 'item:'.$ownedItem->getId().':'.$grant->getId(),
                    'policyId' => null, 'alwaysPrepared' => false,
                    'spellId' => $spell->getId(), 'name' => $spell->getName(),
                    'level' => $spell->getLevel(), 'school' => $spell->getSchool()->value,
                    'source' => $item->getName(), 'sourceType' => 'item',
                    'castingAbility' => null, 'spellSaveDc' => $grant->getFixedSaveDc(), 'spellAttackBonus' => null,
                    'known' => false, 'inSpellbook' => false, 'prepared' => null,
                    'itemGrant' => [
                        'ownedItemId' => $ownedItem->getId(),
                        'grantId' => $grant->getId(),
                        'activation' => $grant->getActivation(),
                        'active' => $active,
                        'costMode' => $grant->getCostMode(),
                        'cost' => $grant->getCost(),
                        'castingLevel' => $grant->getCastingLevel(),
                        'maxCastingLevel' => $grant->getMaxCastingLevel(),
                        'currentCharges' => $grant->getCostMode() === 'charges' ? $ownedItem->getCurrentCharges() : null,
                        'usesPerReset' => $grant->getUsesPerReset(),
                        'remainingUses' => $grant->getCostMode() === 'limited' ? ($this->em->getRepository(\App\Entity\CharacterMagicItemSpellUsage::class)->findOneBy(['ownedItem'=>$ownedItem, 'grant'=>$grant])?->getRemaining() ?? $grant->getUsesPerReset()) : null,
                        'resetTrigger' => $grant->getResetTrigger(),
                        'castingSupported' => true,
                    ],
                ];
            }
        }
        // Prepared-list casters do not acquire every spell on their class list.
        foreach ($preparedSpells as $policyId => $ids) {
            $definition = $this->em->find(SpellcastingPolicyDefinition::class, (int)$policyId);
            if ($definition?->policy()->learningStyle !== 'prepared') continue;
            try {
                $options = $this->acquisitions->options($character, (int)$policyId, $character->getCampaign()->getOwner(), build: $build);
                $plan = $this->preparation->plan($character, $options, $state, $build);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) { continue; }
            foreach ($plan['available'] ?? [] as $spell) {
                if (!in_array($spell['id'], $plan['selected'], true)) continue;
                $result[] = ['key'=>'prepared:'.$policyId.':'.$spell['id'], 'policyId'=>(int)$policyId, 'alwaysPrepared'=>false,
                    'spellId'=>$spell['id'], 'name'=>$spell['name'], 'level'=>$spell['level'], 'school'=>$spell['school'] ?? null,
                    'source'=>$definition->getSource()->getName(), 'sourceType'=>'class', 'castingAbility'=>$options['ability'],
                    ...$statisticsFor($definition->policy()->ability),
                    'known'=>false, 'inSpellbook'=>false, 'prepared'=>true];
            }
        }
        $details = [];
        $catalogueSpells = $this->catalogue->getVisibleMany(array_column($result, 'spellId'), $character->getCampaign()->getOwner());
        foreach ($catalogueSpells as $spellId => $spell) {
            $details[$spellId] = array_intersect_key($spell, array_flip([
                'description', 'higherLevels', 'castingTime', 'range', 'duration', 'verbal', 'somatic', 'material', 'materialDescription', 'concentration', 'ritual', 'importKey',
                'targetType', 'multipleTargets', 'multipleTargetsProgression', 'multipleTargetsThreshold', 'iconUrl', 'hasInvocationRule',
            ]));
        }
        unset($catalogueSpells);
        foreach ($result as &$entry) {
            $spellId = $entry['spellId'];
            $entry['details'] = $details[$spellId] ?? null;
            $effect = $this->temporaryEffects->forSpell($entry['details']['importKey'] ?? null);
            if ($effect !== null) $entry['temporaryEffect'] = ['key' => $effect->key, 'target' => $effect->target, 'targeting' => $effect->spellApplication];
            // Resolve the exact source policy, never a character-wide casting style.
            $policy = $entry['sourceType'] === 'class' && $entry['policyId'] !== null
                ? $this->em->find(SpellcastingPolicyDefinition::class, $entry['policyId']) : null;
            if ($entry['sourceType'] === 'subclass' && $entry['castingAbility'] !== null) {
                $policy = $castingPolicies[$entry['castingClass']['id'] ?? 0] ?? null;
            }
            if (isset($entry['scroll'])) {
                $available = $entry['scroll']['eligible'];
                $reason = $available ? null : 'scroll_class_not_allowed';
                $entry['castingEligibility'] = [
                    'canCastNormally' => $available, 'canCastAsRitual' => false,
                    'reason' => $reason, 'ritualReason' => 'item_ritual_not_supported',
                    'requiresGrantReview' => false,
                ];
                $entry['castingAvailability'] = [
                    'sourceKey' => $entry['key'], 'policyId' => null,
                    'status' => $available ? 'available' : 'unavailable', 'reason' => $reason,
                    'methods' => [[
                        'kind' => 'scroll', 'castingLevel' => $entry['level'], 'poolSlug' => null,
                        'cost' => 1, 'status' => $available ? 'available' : 'unavailable', 'reason' => $reason,
                    ]],
                ];
                continue;
            }
            if (isset($entry['pactTomeKind'])) {
                $kind = $entry['pactTomeKind'];
                $level = $entry['level'];
                $entry['castingEligibility'] = [
                    'canCastNormally'=>$kind === 'cantrip', 'canCastAsRitual'=>$kind === 'ritual',
                    'reason'=>$kind === 'ritual' ? 'ritual_only' : null,
                    'ritualReason'=>$kind === 'cantrip' ? 'not_a_ritual' : null,
                    'requiresGrantReview'=>false,
                ];
                $entry['castingAvailability'] = [
                    'sourceKey'=>$entry['key'], 'policyId'=>null, 'status'=>'available', 'reason'=>null,
                    'methods'=>[[
                        'kind'=>$kind, 'castingLevel'=>$level, 'poolSlug'=>null,
                        'cost'=>0, 'status'=>'available', 'reason'=>null,
                    ]],
                ];
                continue;
            }
            if ($entry['sourceType'] === 'item') {
                $grant = $entry['itemGrant'];
                $kind = $grant['costMode'] === 'charges' ? 'item-charges' : 'item-limited';
                $remaining = $grant['costMode'] === 'charges' ? $grant['currentCharges'] : $grant['remainingUses'];
                $available = $grant['active'] && $remaining !== null && $remaining >= $grant['cost'];
                $reason = !$grant['active'] ? 'item_inactive' : (!$available ? 'insufficient_item_uses' : null);
                $entry['castingEligibility'] = [
                    'canCastNormally' => $available, 'canCastAsRitual' => false,
                    'reason' => $reason, 'ritualReason' => 'item_ritual_not_supported',
                    'requiresGrantReview' => false,
                ];
                $entry['castingAvailability'] = [
                    'sourceKey' => $entry['key'], 'policyId' => null,
                    'status' => $available ? 'available' : 'unavailable', 'reason' => $reason,
                    'methods' => array_map(static function (int $level) use ($kind, $grant, $remaining): array {
                        $cost = $grant['cost'] + $level - $grant['castingLevel'];
                        $availableAtLevel = $grant['active'] && $remaining !== null && $remaining >= $cost;
                        return [
                            'kind' => $kind, 'castingLevel' => $level, 'poolSlug' => null,
                            'cost' => $cost, 'status' => $availableAtLevel ? 'available' : 'unavailable',
                            'reason' => !$grant['active'] ? 'item_inactive' : ($availableAtLevel ? null : 'insufficient_item_uses'),
                        ];
                    }, range($grant['castingLevel'], $grant['maxCastingLevel'] ?? $grant['castingLevel'])),
                ];
                continue;
            }
            $entry['castingEligibility'] = $this->eligibility->evaluate(
                $entry, $policy?->policy()->learningStyle, $policy?->getCharacterClass()->getSlug(),
            );
            $entry['castingAvailability'] = $this->availability->evaluate($entry, $castingContext);
        }
        unset($entry);
        $acquiredMetamagic = $this->metamagic->acquired($character, $state, $build);
        foreach ($result as &$entry) {
            if ($entry['details'] === null) continue;
            foreach ($entry['castingAvailability']['methods'] as &$method) {
                $method['metamagics'] = $this->metamagic->options($acquiredMetamagic, $entry['details'], $method, $castingContext, $character->getTotalLevel());
            }
            unset($method);
        }
        unset($entry);
        if ($this->temporaryRestrictions->blocks($character, $state, 'spellcasting')) {
            foreach ($result as &$entry) {
                $entry['castingEligibility']['canCastNormally'] = false;
                $entry['castingEligibility']['canCastAsRitual'] = false;
                $entry['castingEligibility']['reason'] = $entry['castingEligibility']['ritualReason'] = 'temporary_effect_spellcasting_blocked';
                $entry['castingAvailability']['status'] = 'unavailable';
                $entry['castingAvailability']['reason'] = 'temporary_effect_spellcasting_blocked';
                foreach ($entry['castingAvailability']['methods'] as &$method) {
                    $method['status'] = 'unavailable'; $method['reason'] = 'temporary_effect_spellcasting_blocked';
                }
                unset($method);
            }
            unset($entry);
        }
        return array_values(array_filter($result, static fn(array $entry): bool => $entry['details'] !== null));
    }
}
