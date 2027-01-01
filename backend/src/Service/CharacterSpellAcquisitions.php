<?php
declare(strict_types=1);
namespace App\Service;

use App\Dto\SpellcastingPolicy;
use App\Entity\{Character, CharacterBuild, CharacterClass, CharacterSubclass, SpellcastingPolicyDefinition, User};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, BadRequestHttpException, ConflictHttpException, NotFoundHttpException};

/** Standalone GM domain boundary. No player-token authorization, session writes or implicit choices. */
final readonly class CharacterSpellAcquisitions
{
    public function __construct(private EntityManagerInterface $em, private CharacterSpellAccessResolver $access, private CharacterAbilityCalculator $abilityCalculator = new CharacterAbilityCalculator()) {}

    /** Current resolved character values, not a reconstruction of historical ability scores. */
    private function spellStatistics(Character $character, SpellcastingPolicy $policy, CharacterBuild $build): array
    {
        return $this->abilityCalculator->spellStatistics($character, $policy->ability, $build);
    }

    /** Explicit reference administration, never binds a policy by a class name. */
    public function definePolicy(CharacterClass|CharacterSubclass $source, SpellcastingPolicy $policy, User $actor): SpellcastingPolicyDefinition
    {
        $owner = $source->getOwner();
        if ($source->getOrigin()->value === 'OFFICIAL') {
            if (!in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw new AccessDeniedHttpException();
        } elseif ($owner?->getId() !== $actor->getId()) throw new NotFoundHttpException();
        if ($source instanceof CharacterSubclass && !ReferenceVisibility::allows($source->getCharacterClass(), $owner)) throw new NotFoundHttpException();
        return $this->em->wrapInTransaction(function () use ($source, $policy) {
            $this->em->lock($source, LockMode::PESSIMISTIC_WRITE);
            $field = $source instanceof CharacterClass ? 'characterClass' : 'subclass';
            $prior = $this->em->getRepository(SpellcastingPolicyDefinition::class)->findBy([$field => $source], ['version' => 'DESC']);
            if ($prior && $policy->version <= $prior[0]->policy()->version) throw new ConflictHttpException('Une nouvelle version strictement supérieure est requise.');
            $definition = new SpellcastingPolicyDefinition($source, $policy);
            $this->em->persist($definition);
            return $definition;
        });
    }

    /** Rules are supplied as typed references, never identifiers hidden in JSON. */
    public function defineAdvancedPolicy(CharacterClass|CharacterSubclass $source, SpellcastingPolicy $policy, User $actor, array $rules, ?SpellcastingPolicyDefinition $base=null): SpellcastingPolicyDefinition
    {
        if ($source->getOrigin()->value==='OFFICIAL') {
            if (!in_array(SpellCatalogue::ADMIN_ROLE,$actor->getRoles(),true)) throw new AccessDeniedHttpException();
        } elseif ($source->getOwner()?->getId()!==$actor->getId()) throw new NotFoundHttpException();
        if ($source instanceof CharacterSubclass && !ReferenceVisibility::allows($source->getCharacterClass(),$source->getOwner())) throw new NotFoundHttpException();
        if (!$rules || !array_is_list($rules)) throw new BadRequestHttpException('Règles explicites requises.');
        return $this->em->wrapInTransaction(function () use ($source,$policy,$rules,$base) {
            $this->em->lock($source,LockMode::PESSIMISTIC_WRITE);
            $field=$source instanceof CharacterClass?'characterClass':'subclass';
            $prior=$this->em->getRepository(SpellcastingPolicyDefinition::class)->findBy([$field=>$source],['version'=>'DESC'],1);
            if ($prior && $policy->version<=$prior[0]->policy()->version) throw new ConflictHttpException('Version strictement supérieure requise.');
            $definition=new SpellcastingPolicyDefinition($source,$policy,$base,2); $this->em->persist($definition);
            foreach ($rules as $r) {
                if (!is_array($r) || array_diff(array_keys($r),['key','parameters','listClass','replacementListClass','castingClass','requiredSpell']) || !is_string($r['key']??null) || !($r['parameters']??null) instanceof \App\Dto\SpellChoiceParameters) throw new BadRequestHttpException('Règle invalide.');
                $this->em->persist(new \App\Entity\SpellPolicyChoiceRule($definition,$r['key'],$r['parameters'],$r['listClass']??null,$r['replacementListClass']??null,$r['castingClass']??null,$r['requiredSpell']??null));
            }
            $this->em->flush();
            (new AdvancedSpellChoices($this->em,$this->access))->rules($definition);
            return $definition;
        });
    }

    private function authorize(Character $character, User $actor): void
    {
        if ($actor->getId() === null || $character->getId() === null || $character->getCampaign()->getOwner()->getId() !== $actor->getId()) throw new NotFoundHttpException('Personnage indisponible.');
    }

    /** Qualifies a previously declared route, without claiming a reconstructed level history. */
    public function qualifyChoice(Character $character,int $policyId,int $acquisitionId,string $reason,User $actor,?int $expectedRuleId=null,?CharacterBuild $build=null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character,$actor);
        if (trim($reason)==='' || mb_strlen($reason)>10000) throw new BadRequestHttpException('Motif de qualification requis.');
        $db=$this->em->getConnection();
        return $db->transactional(function () use ($db,$character,$policyId,$acquisitionId,$reason,$actor,$expectedRuleId,$build): array {
            $this->em->lock($character,LockMode::PESSIMISTIC_WRITE); $this->em->refresh($character); $this->authorize($character,$actor);
            [$policy]=$this->context($character,$policyId,$build);
            if ($policy->getFormatVersion()!==2) throw new BadRequestHttpException('Transition explicite requise avant qualification avancée.');
            $row=$db->fetchAssociative('SELECT c.* FROM character_spell_choice c JOIN character_spell_acquisition a ON a.id=c.acquisition_id WHERE a.id=? AND a.character_id=? AND a.build_id=? AND a.policy_definition_id IN (?,?) AND a.retirement_id IS NULL AND NOT EXISTS (SELECT 1 FROM character_spell_acquisition n WHERE n.replaces_id=a.id) FOR UPDATE OF c',[$acquisitionId,$character->getId(),$build->getId(),...$this->scope($policyId)]);
            if (!$row) throw new NotFoundHttpException('Choix indisponible.');
            if ($expectedRuleId !== null && (int)$row['rule_id'] !== $expectedRuleId) throw new ConflictHttpException('La règle confirmée ne correspond pas à la voie déclarée. Une révision explicite est requise.');
            if (filter_var($row['origin_known'],FILTER_VALIDATE_BOOL)
                || $db->fetchOne('SELECT 1 FROM character_spell_qualification WHERE acquisition_id=?',[$acquisitionId])) throw new ConflictHttpException('Choix déjà qualifié.');
            $decidedAt=date('Y-m-d H:i:s');
            $db->insert('character_spell_qualification',[
                'acquisition_id'=>$acquisitionId,'rule_id'=>$row['rule_id'],
                'decided_by_id'=>$actor->getId(),'reason'=>trim($reason),'decided_at'=>$decidedAt,
            ]);
            return ['acquisitionId'=>$acquisitionId,'policyId'=>$policyId,'ruleId'=>(int)$row['rule_id'],
                'originKnown'=>true,'decidedById'=>$actor->getId(),'reason'=>trim($reason),'decidedAt'=>$decidedAt];
        });
    }

    private function context(Character $character, int $policyId, CharacterBuild $build): array
    {
        $definition = $this->em->find(SpellcastingPolicyDefinition::class, $policyId);
        if (!$definition || !ReferenceVisibility::allows($definition->getSource(), $character->getCampaign()->getOwner())
            || !ReferenceVisibility::allows($definition->getCharacterClass(), $character->getCampaign()->getOwner())) throw new NotFoundHttpException('Politique indisponible.');
        $class = $definition->getCharacterClass();
        $levels = [];
        foreach ($character->getClassLevels() as $level) if ($level->getCharacterClass() === $class) $levels[] = $level;
        usort($levels, static fn ($a, $b) => $a->getPosition() <=> $b->getPosition());
        if (!$levels) throw new BadRequestHttpException('Classe absente du personnage.');
        $selected = [];
        foreach ($levels as $level) if ($level->getSubclass() !== null) $selected[$level->getSubclass()->getId()] = $level->getSubclass();
        if (count($selected) > 1 || ($definition->getSubclass() !== null && ($selected[$definition->getSubclass()->getId()] ?? null) !== $definition->getSubclass())) throw new ConflictHttpException('Sous-classe absente ou ambiguë.');
        $effective = $this->effectivePolicies($character, $class, $build);
        if (count($effective) !== 1 || $effective[0]->getId() !== $policyId) throw new ConflictHttpException('Politique absente, ambiguë ou remplacée.');
        return [$definition, $levels];
    }

    /** Latest explicit versions; ambiguity is reported rather than resolved by a name or inheritance guess. */
    private function policiesFor(Character $character, CharacterClass $class): array
    {
        $repo = $this->em->getRepository(SpellcastingPolicyDefinition::class);
        $result = $repo->findBy(['characterClass' => $class], ['version' => 'DESC'], 1);
        $subclass = $character->getSubclassFor($class);
        if ($subclass !== null && ReferenceVisibility::allows($subclass, $character->getCampaign()->getOwner())) {
            $result = [...$result, ...$repo->findBy(['subclass' => $subclass], ['version' => 'DESC'], 1)];
        }
        if (count($result)===2 && $result[1]->getBasePolicy()!==null) return [$result[1]];
        return $result;
    }

    private function revisedPolicy(Character $character, CharacterClass $class, CharacterBuild $build): ?int
    {
        $id = $this->em->getConnection()->fetchOne('SELECT r.target_policy_id FROM character_spell_revision r JOIN spellcasting_policy_definition p ON p.id=r.target_policy_id LEFT JOIN character_subclass s ON s.id=p.subclass_id WHERE r.character_id=? AND r.build_id=? AND COALESCE(p.character_class_id,s.character_class_id)=? ORDER BY r.id DESC LIMIT 1', [$character->getId(),$build->getId(),$class->getId()]);
        return $id === false ? null : (int)$id;
    }

    /** Exact composition only: never infer compatibility from a policy key. */
    private function effectivePolicies(Character $character, CharacterClass $class, CharacterBuild $build): array
    {
        $candidates = $this->policiesFor($character, $class);
        $usedIds = array_map('intval', $this->em->getConnection()->fetchFirstColumn('SELECT DISTINCT p.id FROM character_spell_acquisition a JOIN spellcasting_policy_definition p ON p.id=a.policy_definition_id LEFT JOIN character_subclass s ON s.id=p.subclass_id WHERE a.retirement_id IS NULL AND a.character_id=? AND a.build_id=? AND COALESCE(p.character_class_id,s.character_class_id)=?', [$character->getId(), $build->getId(), $class->getId()]));
        $revision = $this->revisedPolicy($character, $class, $build);
        if ($revision !== null && !in_array($revision, $usedIds, true)) $usedIds[] = $revision;
        if (!$usedIds) return $candidates;
        if (count($candidates) === 1 && $candidates[0]->getBasePolicy() !== null
            && !array_diff($usedIds, self::policyScope($candidates[0]))) return $candidates;
        return array_values(array_filter(array_map(fn ($id) => $this->em->find(SpellcastingPolicyDefinition::class, $id), $usedIds)));
    }

    public static function policyScope(SpellcastingPolicyDefinition $policy): array
    {
        return [$policy->getId(), $policy->getBasePolicy()?->getId() ?? $policy->getId()];
    }

    private function scope(int $policyId): array
    {
        return self::policyScope($this->em->find(SpellcastingPolicyDefinition::class, $policyId));
    }

    public function status(Character $character, User $actor, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character, $actor);
        $result = [];
        foreach ($character->getClassLevels() as $level) {
            $class = $level->getCharacterClass();
            if (isset($result[$class->getId()]) || !ReferenceVisibility::allows($class, $actor)) continue;
            $policies = array_values(array_filter($this->effectivePolicies($character, $class, $build), fn ($p) => ReferenceVisibility::allows($p->getSource(), $actor)));
            $result[$class->getId()] = ['classId' => $class->getId(), 'className' => $class->getName(), 'status' => count($policies) === 0 ? 'policy-to-configure' : (count($policies) > 1 ? 'policy-ambiguous' : 'policy-configured'), 'policyIds' => array_map(static fn ($p) => $p->getId(), $policies)];
        }
        return array_values($result);
    }

    /** Applicability for the selected level-up class, shared by preview and mutation.
     * None is explicit reference metadata, not an inference from slots or candidates.
     * Missing/contradictory reference configuration must never become a bypass.
     */
    public function levelUpStatus(Character $character, CharacterClass $class, User $actor, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $status = array_column($this->status($character, $actor, $build), null, 'classId')[$class->getId()] ?? null;
        if ($status === null) throw new NotFoundHttpException('Classe indisponible.');
        $subclasses = [];
        foreach ($character->getClassLevels() as $level) {
            if ($level->getCharacterClass()->getId() !== $class->getId() || $level->getSubclass() === null) continue;
            $sub = $level->getSubclass();
            if ($sub->getCharacterClass()->getId() !== $class->getId() || !ReferenceVisibility::allows($sub, $actor)) {
                return array_replace($status, ['status'=>'policy-to-configure', 'policyIds'=>[]]);
            }
            $subclasses[$sub->getId()] = $sub;
        }
        if (count($subclasses) > 1) return array_replace($status, ['status'=>'policy-ambiguous', 'policyIds'=>[]]);
        if ($status['status'] !== 'policy-to-configure') return $status;
        $subclass = $subclasses ? reset($subclasses) : null;
        if ($class->getSpellcastingProgression() !== \App\Enum\SpellcastingProgressionType::None
            || ($subclass?->getSpellcastingProgression() !== null && $subclass->getSpellcastingProgression() !== \App\Enum\SpellcastingProgressionType::None)) return $status;
        $db = $this->em->getConnection();
        // Do not silently disregard hidden policies, retired decisions or active grants.
        $configured = $db->fetchOne('SELECT 1 FROM spellcasting_policy_definition WHERE character_class_id=? OR subclass_id=? LIMIT 1', [$class->getId(), $subclass?->getId()]);
        $history = $db->fetchOne('SELECT 1 FROM character_spell_acquisition a JOIN character_class_level l ON l.id=a.class_level_id WHERE a.character_id=? AND a.build_id=? AND l.character_class_id=? LIMIT 1', [$character->getId(), $build->getId(), $class->getId()]);
        $grants = $db->fetchOne('SELECT 1 FROM spell_subclass_grant WHERE subclass_id=? AND unlock_level<=? LIMIT 1', [$subclass?->getId(), $character->getLevelInClass($class)]);
        if (!$configured && !$history && !$grants) $status['status'] = 'no-spellcasting';
        return $status;
    }

    private function rows(Character $character, int $policyId, CharacterBuild $build): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT a.*, s.level AS spell_level, s.name AS spell_name, COALESCE(r.override_rules,false) AS override_rules FROM character_spell_acquisition a JOIN spell_definition s ON s.id = a.spell_id LEFT JOIN character_spell_revision r ON r.id=a.revision_id WHERE a.retirement_id IS NULL AND a.character_id = ? AND a.build_id = ? AND a.policy_definition_id IN (?,?) ORDER BY a.id', [$character->getId(), $build->getId(), ...$this->scope($policyId)]);
        foreach ($rows as &$row) if ($row['copy_details'] !== null) $row['copy_details'] = json_decode($row['copy_details'], true, 512, JSON_THROW_ON_ERROR);
        return $rows;
    }

    /** Options do not constitute a permission to cast or a daily preparation. */
    public function options(Character $character, int $policyId, User $actor, ?int $classLevelId = null, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character, $actor);
        [$definition, $levels] = $this->context($character, $policyId, $build);
        $index = count($levels) - 1;
        if ($classLevelId !== null) {
            $index = array_search($classLevelId, array_map(static fn ($l) => $l->getId(), $levels), true);
            if ($index === false) throw new BadRequestHttpException('Niveau étranger à cette classe.');
        }
        $policy = $definition->policy();
        $statistics = $this->spellStatistics($character, $policy, $build);
        if ($definition->getFormatVersion()===2) return (new AdvancedSpellChoices($this->em,$this->access))->options($character,$definition,$levels,$index,$build) + $statistics;
        $limits = $policy->atLevel($index + 1);
        $paths = $this->access->resolve($character,[],$levels[$index]->getPosition(),$build);
        $available = []; $automatic = []; $blocked = [];
        $position = $levels[$index]->getPosition();
        foreach ($paths as $path) {
            // A list extension changes eligibility in its target list; learning still
            // spends the selected acquisition policy. Automatic grants belong to
            // their granting class, independently of casting class or ability.
            $acquisitionClassId = in_array($path->mode, ['class-list', 'add-to-list'], true)
                ? ($path->castingClass['id'] ?? null) : $path->source['classId'];
            if ($acquisitionClassId !== $definition->getCharacterClass()->getId()) continue;
            if ($path->source['type'] === 'subclass-grant') {
                $sourceLevel = 0; $chosen = false;
                foreach ($character->getClassLevels() as $level) {
                    if ($level->getPosition() > $position || $level->getCharacterClass()->getId() !== $path->source['classId']) continue;
                    ++$sourceLevel;
                    if ($level->getSubclass()?->getId() === $path->source['subclassId']) $chosen = true;
                }
                if (!$chosen || $sourceLevel < $path->source['unlockLevel']) continue;
            }
            if (in_array($path->mode, ['class-list', 'add-to-list'], true)) {
                if ($path->spell['level'] <= $limits['maxSpellLevel']) $available[$path->spell['id']] = $path->spell;
                continue;
            }
            if (!in_array($path->mode, ['grant-known', 'grant-always-prepared'], true)) continue;
            // Use the acquisition's pinned version, not a newer source policy.
            $bucket = $policy->grantQuota($path->mode, $path->spell['level']);
            if ($bucket !== null && $path->quotaImpact === 'unspecified') {
                $blocked[] = ['key' => $path->key, 'bucket' => $bucket, 'reason' => 'quota-impact-unspecified'];
            } elseif ($bucket === null && $path->quotaImpact === 'counts-toward-quota') {
                $blocked[] = ['key' => $path->key, 'bucket' => 'source-policy', 'reason' => 'quota-not-defined-for-mode'];
            }
            $automatic[] = ['key' => $path->key, 'spellId' => $path->spell['id'], 'acquisitionClassId' => $acquisitionClassId, 'quotaClassId' => $acquisitionClassId, 'castingClassId' => $path->castingClass['id'] ?? null, 'bucket' => $bucket, 'impact' => $path->quotaImpact];
        }
        $levelPositions = [];
        foreach ($levels as $level) $levelPositions[$level->getId()] = $level->getPosition();
        $rows = array_values(array_filter($this->rows($character, $policyId, $build), static fn ($r) => isset($levelPositions[$r['class_level_id']]) && $levelPositions[$r['class_level_id']] <= $position));
        $replaced = array_column(array_filter($rows, static fn ($r) => $r['replaces_id'] !== null), 'replaces_id');
        $active = array_values(array_filter($rows, static fn ($r) => !in_array($r['id'], $replaced, false)));
        $used = ['cantrips' => 0, 'known' => 0, 'spellbook' => 0, 'preparation' => 0];
        $occupied = [];
        $catalogue = new SpellCatalogue($this->em->getConnection());
        foreach ($active as $row) {
            $catalogue->get((int) $row['spell_id'], $actor);
            if (!isset($used[$row['quota_bucket']]) || ((int)$row['spell_level']===0) !== ($row['quota_bucket']==='cantrips') || ((int)$row['spell_level'] > $limits['maxSpellLevel'] && !filter_var($row['override_rules'], FILTER_VALIDATE_BOOL))) throw new ConflictHttpException('Acquisition existante incohérente.');
            if (isset($occupied[$row['quota_bucket']][$row['spell_id']])) throw new ConflictHttpException('Acquisitions existantes dupliquées.');
            $occupied[$row['quota_bucket']][$row['spell_id']] = true;
            ++$used[$row['quota_bucket']];
        }
        $counted = [];
        foreach ($automatic as $grant) if ($grant['impact'] === 'counts-toward-quota' && isset($used[$grant['bucket'] ?? ''])) $counted[$grant['bucket']][$grant['spellId']] = true;
        foreach ($counted as $bucket => $ids) $used[$bucket] += count(array_diff_key($ids, $occupied[$bucket] ?? []));
        $remaining = ['cantrips' => max(0, $limits['cantrips'] - $used['cantrips']), 'known' => max(0, $limits['known'] - $used['known'])];
        $bookBudget = array_sum(array_column(array_slice($policy->levels, 0, $index + 1), 'bookAdditions'));
        $copied = count(array_filter($active, static fn ($r) => $r['provenance'] === 'spellbook-copy'));
        $remaining['spellbook'] = max(0, $bookBudget - ($used['spellbook'] - $copied));
        $overQuota = $used['cantrips'] > $limits['cantrips'] || $used['known'] > $limits['known'];
        return ['policyId' => $policyId, 'acquisitionClassId' => $definition->getCharacterClass()->getId(), 'quotaClassId' => $definition->getCharacterClass()->getId(), 'classLevelId' => $levels[$index]->getId(), 'classLevel' => $index + 1,
            'ability' => $policy->ability->value, 'learningStyle' => $policy->learningStyle,
            'limits' => $limits, 'remaining' => $remaining, 'used' => $used, 'available' => array_values($available),
            'automatic' => $automatic, 'blocked' => $blocked, 'acquisitions' => $active,
            'preparation' => ['base' => $limits['preparationBase'], 'automaticCounted' => $used['preparation'], 'dailyChoicesManaged' => false],
            'status' => $blocked ? 'quota-configuration-required' : ($overQuota ? 'quota-exceeded' : (array_sum($remaining) > 0 ? 'choices-to-complete' : 'complete')),
            'limitations' => $policy->limitations, 'canCast' => null] + $statistics;
    }

    /**
     * Read-only inventory of outstanding acquisition opportunities at persisted
     * class levels. This does not reconstruct unknown historical decisions and
     * never authorizes a write. Each level is evaluated using the pinned policy.
     */
    public function historicalPreview(Character $character, int $policyId, User $actor, ?CharacterBuild $build = null): array
    {
        return (new CharacterSpellHistoricalChoices($this->em, $this))->preview($character, $policyId, $actor, TrainingAcquisitionScope::build($character, $build));
    }

    /** Internal inventory; the historical evaluator applies cross-level reservations. */
    public function historicalInventory(Character $character, int $policyId, User $actor, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character, $actor);
        [$definition, $levels] = $this->context($character, $policyId, $build);
        $rows = $this->rows($character, $policyId, $build);
        $advancedRules = $definition->getFormatVersion() === 2 ? (new AdvancedSpellChoices($this->em, $this->access))->rules($definition) : [];
        $choiceRules = $this->em->getConnection()->fetchAllKeyValue('SELECT c.acquisition_id, c.rule_id FROM character_spell_choice c JOIN character_spell_acquisition a ON a.id=c.acquisition_id WHERE a.character_id=? AND a.build_id=? AND a.policy_definition_id IN (?,?)', [$character->getId(), $build->getId(), ...$this->scope($policyId)]);
        $issues = [];
        $entries = [];
        foreach ($levels as $index => $level) {
            $options = $this->options($character, $policyId, $actor, $level->getId(), $build);
            $rules = [];
            if ($definition->getFormatVersion() === 2) {
                foreach ($options['choices'] as $choice) {
                    $spent = count(array_filter($rows, static fn ($r) => (int)$r['class_level_id'] === $level->getId() && $r['replaces_id'] === null && $r['provenance'] !== 'spellbook-copy' && (int)($choiceRules[$r['id']] ?? 0) === $choice['ruleId']));
                    if ($spent > $advancedRules[$choice['ruleId']]->parameters()->at('opportunities', $index + 1)) $issues[] = 'Budget historique dépassé au niveau '.($index + 1).'.';
                    $rules[] = [
                        'ruleId' => $choice['ruleId'],
                        'key' => $choice['key'],
                        'quota' => $choice['quota'],
                        'result' => $choice['result'],
                        'remaining' => $choice['remaining'],
                        'available' => $choice['available'],
                        'replacementAvailable' => $choice['replacementAvailable'],
                        'opportunities' => $advancedRules[$choice['ruleId']]->parameters()->at('opportunities', $index + 1),
                        'replacementBudget' => $advancedRules[$choice['ruleId']]->parameters()->values['replacementBudget'],
                        'replacements' => $advancedRules[$choice['ruleId']]->parameters()->values['optionalReplacement'] ? 0 : $advancedRules[$choice['ruleId']]->parameters()->at('replacements', $index + 1),
                        'replacementMinimumSpellLevel' => $advancedRules[$choice['ruleId']]->parameters()->values['replacementMinimumSpellLevel'],
                    ];
                }
            }
            if ($definition->getFormatVersion() === 1) {
                foreach (['cantrips', 'known', 'spellbook'] as $bucket) {
                    $spent = count(array_filter($rows, static fn ($r) => (int)$r['class_level_id'] === $level->getId() && $r['quota_bucket'] === $bucket && $r['replaces_id'] === null && $r['provenance'] !== 'spellbook-copy'));
                    if ($spent > $definition->policy()->additionsAtLevel($index + 1, $bucket)) $issues[] = 'Budget historique dépassé au niveau '.($index + 1).'.';
                    $rules[] = ['ruleId'=>null, 'key'=>$bucket, 'quota'=>$bucket, 'result'=>$bucket,
                        'remaining'=>max(0, $definition->policy()->additionsAtLevel($index + 1, $bucket) - $spent),
                        'available'=>array_values(array_filter($options['available'], static fn ($s) => ($s['level'] === 0) === ($bucket === 'cantrips'))),
                        'replacementAvailable'=>$bucket === 'known' ? array_values(array_filter($options['available'], static fn ($s) => $s['level'] > 0)) : [],
                        'opportunities'=>$definition->policy()->additionsAtLevel($index + 1, $bucket),
                        'replacementBudget'=>$bucket, 'replacements'=>$bucket === 'known' ? $options['limits']['replacements'] : 0,
                        'replacementMinimumSpellLevel'=>1];
                }
            }
            $entries[] = [
                'classLevelId' => $level->getId(),
                'classLevel' => $index + 1,
                'status' => $options['status'],
                'remaining' => $options['remaining'],
                'rules' => $rules,
                'blocked' => $options['blocked'],
                'automatic' => $options['automatic'],
                'acquisitions' => $options['acquisitions'],
            ];
        }
        return [
            'characterId' => $character->getId(),
            'policyId' => $policyId,
            'className' => $definition->getCharacterClass()->getName(),
            'limitations' => $definition->policy()->limitations,
            'issues' => array_values(array_unique($issues)),
            'formatVersion' => $definition->getFormatVersion(),
            'readOnly' => true,
            'historicalChoicesReconstructed' => false,
            'warning' => 'Projection des opportunités non dépensées par niveau. Les acquisitions existantes et la chronologie peuvent empêcher une reprise automatique.',
            'levels' => $entries,
        ];
    }

    /** Current-list additions only; never calls revise(), retires or replaces an acquisition. */
    public function completeHistorical(Character $character, int $policyId, array $input, User $actor, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character, $actor);
        if (array_diff(array_keys($input), ['choices','expectedAcquisitionIds','confirmed']) || ($input['confirmed'] ?? false) !== true
            || !is_array($input['choices'] ?? null) || !array_is_list($input['choices']) || !$input['choices'] || count($input['choices']) > 100
            || !is_array($input['expectedAcquisitionIds'] ?? null) || !array_is_list($input['expectedAcquisitionIds'])) throw new BadRequestHttpException('Réconciliation explicitement confirmée requise.');
        $seen = [];
        foreach ($input['choices'] as $choice) {
            if (!is_array($choice) || array_diff(array_keys($choice), ['spellId','ruleId']) || !is_int($choice['spellId'] ?? null) || $choice['spellId'] < 1
                || !array_key_exists('ruleId', $choice) || ($choice['ruleId'] !== null && (!is_int($choice['ruleId']) || $choice['ruleId'] < 1))
                || isset($seen[$choice['spellId']])) throw new BadRequestHttpException('Sélection invalide ou dupliquée.');
            $seen[$choice['spellId']] = true;
        }
        foreach ($input['expectedAcquisitionIds'] as $id) if (!is_int($id) || $id < 1) throw new BadRequestHttpException('Acquisitions attendues invalides.');
        usort($input['choices'], static fn ($a,$b) => $a['spellId'] <=> $b['spellId']);
        $command = hash('sha256', json_encode(array_map(static fn ($c) => [$c['spellId'],$c['ruleId']], $input['choices']), JSON_THROW_ON_ERROR));
        return $this->em->getConnection()->transactional(function () use ($character, $policyId, $input, $actor, $command, $build): array {
            $this->em->lock($character, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($character);
            $this->authorize($character, $actor);
            $this->em->getConnection()->executeStatement('LOCK TABLE spellcasting_policy_definition, character_class, character_subclass, character_class_level, spell_definition, spell_class_list_entry, spell_subclass_grant, spell_policy_choice_rule IN SHARE MODE');
            $service = new CharacterSpellHistoricalChoices($this->em, $this);
            $preview = $service->preview($character, $policyId, $actor, $build);
            $rows = $service->rows($character, $policyId, $build); $replayed = [];
            foreach ($input['choices'] as $choice) foreach ($rows as $row) {
                if ((int)$row['spell_id'] === $choice['spellId'] && ($row['rule_id'] === null ? null : (int)$row['rule_id']) === $choice['ruleId']
                    && (CharacterSpellHistoricalChoices::trace($row)['command'] ?? null) === $command
                    && in_array((int)$row['id'], $preview['expectedAcquisitionIds'], true)) $replayed[] = (int)$row['id'];
            }
            if (count($replayed) === count($input['choices'])) return ['acquisitionIds'=>$replayed, 'createdAcquisitionIds'=>[]];
            $expected = $input['expectedAcquisitionIds']; $actual = $preview['expectedAcquisitionIds']; sort($expected); sort($actual);
            if ($expected !== $actual) throw new ConflictHttpException('Les acquisitions ont changé. Rechargez la sélection.');
            $witness = $service->validate($character, $policyId, $input['choices'], $actor, $build);
            $ids = [];
            foreach ($input['choices'] as $choice) {
                $internal = $choice + ['classLevelId'=>$preview['classLevelId']];
                if ($internal['ruleId'] === null) unset($internal['ruleId']);
                $note = CharacterSpellHistoricalChoices::NOTE.json_encode(['command'=>$command,'witness'=>$witness[$choice['spellId']], 'meaning'=>'Témoin de faisabilité, pas un historique réel.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $ids = [...$ids, ...$this->record($character, $policyId, [$internal], 'manual-reconciliation', $note, $actor, historicalCompletion: true, build: $build)];
            }
            return ['acquisitionIds'=>$ids, 'createdAcquisitionIds'=>$ids];
        });
    }

    /**
     * Batch decisions are atomic. Each choice: spellId, classLevelId, optional replacesId.
     * Reconciliation is GM-only and explicitly does not validate historical budgets.
     * No automatic grant can create a persistent choice through this command.
     */
    public function acquire(Character $character, int $policyId, array $choices, string $provenance, string $note, User $actor, ?CharacterBuild $build = null): array
    {
        if (!in_array($provenance, ['level-history', 'manual-reconciliation'], true)) throw new BadRequestHttpException('Provenance invalide.');
        return $this->record($character, $policyId, $choices, $provenance, $note, $actor, build: $build);
    }

    /** Progressive initial choices, with exact per-decision replay under the character lock. */
    public function initialize(Character $character, array $input, User $actor, ?CharacterBuild $build = null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character, $actor);
        if (array_diff(array_keys($input), ['policyId', 'choices', 'reason'])
            || !is_int($input['policyId'] ?? null) || $input['policyId'] <= 0
            || !is_string($input['reason'] ?? null) || trim($input['reason']) === '' || mb_strlen($input['reason']) > 10000
            || !is_array($input['choices'] ?? null) || !array_is_list($input['choices'])
            || count($input['choices']) < 1 || count($input['choices']) > 100) throw new BadRequestHttpException('Initialisation invalide.');
        $seen = [];
        foreach ($input['choices'] as $choice) {
            if (!is_array($choice) || array_diff(array_keys($choice), ['spellId', 'ruleId'])
                || !is_int($choice['spellId'] ?? null) || $choice['spellId'] <= 0
                || !array_key_exists('ruleId', $choice)
                || ($choice['ruleId'] !== null && (!is_int($choice['ruleId']) || $choice['ruleId'] <= 0))
                || isset($seen[$choice['spellId']])) throw new BadRequestHttpException('Choix initial invalide ou dupliqué.');
            $seen[$choice['spellId']] = true;
        }
        $db = $this->em->getConnection();
        return $db->transactional(function () use ($db, $character, $input, $actor, $build): array {
            $this->em->lock($character, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($character);
            $this->authorize($character, $actor);
            $db->executeStatement('LOCK TABLE spellcasting_policy_definition, character_class, character_subclass, character_class_level, spell_definition, spell_class_list_entry, spell_subclass_grant IN SHARE MODE');
            if ($character->getTotalLevel() !== 1) throw new ConflictHttpException('Cette initialisation concerne uniquement le niveau 1 ; les choix historiques nécessitent une reprise explicite.');
            [$definition, $levels] = $this->context($character, $input['policyId'], $build);
            $status = $this->levelUpStatus($character, $definition->getCharacterClass(), $actor, $build);
            if ($status['status'] !== 'policy-configured' || $status['policyIds'] !== [$input['policyId']]) throw new ConflictHttpException('Politique absente ou ambiguë.');
            $levelId = $levels[0]->getId();
            $ids = []; $created = []; $replayed = [];
            foreach ($input['choices'] as $choice) {
                if (($definition->getFormatVersion() === 2) !== ($choice['ruleId'] !== null)) throw new BadRequestHttpException('Règle incompatible avec le format de politique.');
                $rows = $db->fetchAllAssociative('SELECT a.*, c.rule_id FROM character_spell_acquisition a LEFT JOIN character_spell_choice c ON c.acquisition_id=a.id WHERE a.character_id=? AND a.build_id=? AND a.policy_definition_id=? AND a.spell_id=?', [$character->getId(), $build->getId(), $input['policyId'], $choice['spellId']]);
                if ($rows !== []) {
                    $row = $rows[0];
                    $successor = $db->fetchOne('SELECT 1 FROM character_spell_acquisition WHERE replaces_id=? LIMIT 1', [$row['id']]);
                    if (count($rows) !== 1 || $row['retirement_id'] !== null || $row['revision_id'] !== null || $row['replaces_id'] !== null || $successor
                        || (int) $row['class_level_id'] !== $levelId || (int) $row['decided_by_id'] !== $actor->getId()
                        || $row['provenance'] !== 'level-history' || $row['decision_note'] !== trim($input['reason'])
                        || ($row['rule_id'] === null ? null : (int) $row['rule_id']) !== $choice['ruleId']) throw new ConflictHttpException('Acquisition existante différente de la décision demandée.');
                    $ids[] = $replayed[] = (int) $row['id'];
                    continue;
                }
                $internal = ['spellId'=>$choice['spellId'], 'classLevelId'=>$levelId];
                if ($choice['ruleId'] !== null) $internal['ruleId'] = $choice['ruleId'];
                $new = $this->acquire($character, $input['policyId'], [$internal], 'level-history', $input['reason'], $actor, $build);
                $ids[] = $created[] = $new[0];
            }
            return ['acquisitionIds'=>$ids, 'createdAcquisitionIds'=>$created, 'replayedAcquisitionIds'=>$replayed];
        });
    }

    public function copyQuote(Character $character, int $policyId, int $spellId, User $actor, ?CharacterBuild $build = null): array
    {
        $options = $this->options($character, $policyId, $actor, build: $build);
        if ($options['learningStyle'] !== 'spellbook') throw new BadRequestHttpException('Cette politique ne permet pas la copie dans un grimoire.');
        $spell = array_column($options['available'], null, 'id')[$spellId] ?? null;
        if ($spell === null || $spell['level'] === 0) throw new BadRequestHttpException('Sort non éligible à la copie.');
        foreach ($options['acquisitions'] as $row) if ((int) $row['spell_id'] === $spellId) throw new ConflictHttpException('Sort déjà inscrit au grimoire.');
        return ['spellId' => $spellId, 'classLevelId' => $options['classLevelId'], 'spellLevel' => $spell['level'], ...\App\Dto\SpellbookCopyDecision::quote($spell['level']), 'walletDebited' => false];
    }

    public function copy(Character $character, int $policyId, int $spellId, array $decision, User $actor, ?CharacterBuild $build = null): int
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        // A quote is informational. Validation and quote comparison are repeated under locks.
        $this->authorize($character, $actor);
        $db = $this->em->getConnection();
        return $db->transactional(function () use ($db, $character, $policyId, $spellId, $decision, $actor, $build): int {
            $this->em->lock($character, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($character);
            $db->executeStatement('LOCK TABLE spellcasting_policy_definition, character_class, character_subclass, character_class_level, spell_definition, spell_class_list_entry, spell_subclass_grant IN SHARE MODE');
            $quote = $this->copyQuote($character, $policyId, $spellId, $actor, $build);
            try { \App\Dto\SpellbookCopyDecision::validate($decision, $quote['spellLevel']); }
            catch (\InvalidArgumentException $e) { throw new BadRequestHttpException($e->getMessage(), $e); }
            return $this->record($character, $policyId, [['spellId' => $spellId, 'classLevelId' => $quote['classLevelId']]], 'spellbook-copy', 'Copie confirmée : '.$decision['source'], $actor, $decision, build: $build)[0];
        });
    }

    /** Complete current selection for one acquisition class; previous decisions remain linked. */
    public function revise(Character $character, int $sourcePolicyId, int $targetPolicyId, array $spellIds, array $expectedAcquisitionIds, string $reason, bool $overrideRules, bool $confirmed, User $actor, array $ruleChoices=[], ?CharacterBuild $build=null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character,$actor);
        if (!$confirmed || trim($reason)==='' || mb_strlen($reason)>10000) throw new BadRequestHttpException('Révision explicitement confirmée et motivée requise.');
        foreach ([$spellIds,$expectedAcquisitionIds] as $ids) {
            if (!array_is_list($ids) || count($ids)>100 || count(array_unique($ids,SORT_REGULAR))!==count($ids)) throw new BadRequestHttpException('Liste de révision invalide.');
            foreach ($ids as $id) if (!is_int($id) || $id<1) throw new BadRequestHttpException('Identifiant invalide.');
        }
        $db=$this->em->getConnection();
        return $db->transactional(function () use ($db,$character,$sourcePolicyId,$targetPolicyId,$spellIds,$expectedAcquisitionIds,$reason,$overrideRules,$actor,$ruleChoices,$build) {
            $this->em->lock($character,LockMode::PESSIMISTIC_WRITE); $this->em->refresh($character); $this->authorize($character,$actor);
            $db->executeStatement('LOCK TABLE spellcasting_policy_definition, character_class, character_subclass, character_class_level, spell_definition, spell_class_list_entry, spell_subclass_grant IN SHARE MODE');
            [$source,$levels]=$this->context($character,$sourcePolicyId,$build);
            $target=$this->em->find(SpellcastingPolicyDefinition::class,$targetPolicyId);
            if (!$target || !ReferenceVisibility::allows($target->getSource(),$actor) || !ReferenceVisibility::allows($target->getCharacterClass(),$actor)) throw new NotFoundHttpException('Politique indisponible.');
            if ($target->getCharacterClass()!==$source->getCharacterClass()) throw new BadRequestHttpException('Une révision ne transfère pas les quotas entre classes.');
            if ($target->getSubclass()!==null && $character->getSubclassFor($target->getCharacterClass())!==$target->getSubclass()) throw new BadRequestHttpException('Sous-classe cible non choisie.');
            $rows=$this->rows($character,$sourcePolicyId,$build);
            $replaced=array_column(array_filter($rows,static fn ($r)=>$r['replaces_id']!==null),'replaces_id');
            $current=array_map(static fn ($r)=>(int)$r['id'],array_filter($rows,static fn ($r)=>!in_array($r['id'],$replaced,false)));
            sort($current); sort($expectedAcquisitionIds);
            if ($current!==$expectedAcquisitionIds) throw new ConflictHttpException('Les acquisitions ont changé : relire la sélection avant de confirmer.');
            $revisionId=(int)$db->fetchOne('INSERT INTO character_spell_revision (character_id,build_id,source_policy_id,target_policy_id,decided_by_id,reason,override_rules,decided_at) VALUES (?,?,?,?,?,?,?,CURRENT_TIMESTAMP) RETURNING id',[$character->getId(),$build->getId(),$sourcePolicyId,$targetPolicyId,$actor->getId(),trim($reason),$overrideRules?1:0]);
            $db->executeStatement('UPDATE character_spell_acquisition SET retirement_id=? WHERE character_id=? AND build_id=? AND policy_definition_id IN (?,?) AND retirement_id IS NULL',[$revisionId,$character->getId(),$build->getId(),...$this->scope($sourcePolicyId)]);
            // The complete new snapshot is explicitly current-state reconciliation,
            // not a retroactive claim that historical level budgets were satisfied.
            $choices=array_map(static fn ($id)=>['spellId'=>$id,'classLevelId'=>$levels[array_key_last($levels)]->getId()],$spellIds);
            if ($target->getFormatVersion()===2) {
                if (!array_is_list($ruleChoices) || count($ruleChoices)!==count($choices)) throw new BadRequestHttpException('Règle explicite requise pour chaque choix de transition.');
                foreach ($choices as $i=>&$choice) {
                    if (!is_int($ruleChoices[$i])) throw new BadRequestHttpException('Règle invalide.');
                    $choice['ruleId']=$ruleChoices[$i];
                }
                unset($choice);
            } elseif ($ruleChoices) throw new BadRequestHttpException('Règles avancées interdites pour le format initial.');
            $ids=$choices===[]?[]:$this->record($character,$targetPolicyId,$choices,'manual-reconciliation',$reason,$actor,null,$revisionId,$overrideRules,build:$build);
            // Even an empty revision must validate the target context.
            $this->context($character,$targetPolicyId,$build);
            return ['revisionId'=>$revisionId,'acquisitionIds'=>$ids,'historicalValidation'=>false,'overrideRules'=>$overrideRules];
        });
    }

    public function revisions(Character $character, User $actor, ?CharacterBuild $build=null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character,$actor);
        return $this->em->getConnection()->fetchAllAssociative('SELECT r.*, (SELECT COUNT(*) FROM character_spell_acquisition a WHERE a.retirement_id=r.id) AS retired_count, (SELECT COUNT(*) FROM character_spell_acquisition a WHERE a.revision_id=r.id) AS created_count FROM character_spell_revision r WHERE r.character_id=? AND r.build_id=? ORDER BY r.id',[$character->getId(),$build->getId()]);
    }

    public function revisionOptions(Character $character, int $policyId, User $actor, ?CharacterBuild $build=null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character,$actor);
        [$source]=$this->context($character,$policyId,$build);
        $repo=$this->em->getRepository(SpellcastingPolicyDefinition::class);
        $targets=$repo->findBy(['characterClass'=>$source->getCharacterClass()],['version'=>'DESC']);
        $subclass=$character->getSubclassFor($source->getCharacterClass());
        if ($subclass!==null && ReferenceVisibility::allows($subclass,$actor)) $targets=[...$targets,...$repo->findBy(['subclass'=>$subclass],['version'=>'DESC'])];
        $rows=$this->rows($character,$policyId,$build);
        $replaced=array_column(array_filter($rows,static fn ($r)=>$r['replaces_id']!==null),'replaces_id');
        $active=array_values(array_filter($rows,static fn ($r)=>!in_array($r['id'],$replaced,false)));
        foreach ($active as &$row) {
            try { (new SpellCatalogue($this->em->getConnection()))->get((int)$row['spell_id'],$actor); }
            catch (NotFoundHttpException) { $row['spell_name']='Référence indisponible'; $row['spell_id']=null; $row['spell_level']=null; }
        }
        return ['policyId'=>$policyId,'acquisitions'=>$active,'targets'=>array_map(static fn ($p)=>['id'=>$p->getId(),'label'=>$p->getSource()->getName().' — '.$p->policy()->key.' v'.$p->policy()->version],$targets),'history'=>$this->revisions($character,$actor,$build)];
    }

    private function record(Character $character, int $policyId, array $choices, string $provenance, string $note, User $actor, ?array $copyDetails = null, ?int $revisionId = null, bool $overrideRules = false, bool $historicalCompletion = false, ?CharacterBuild $build=null): array
    {
        $build = TrainingAcquisitionScope::build($character, $build);
        $this->authorize($character, $actor);
        if (trim($note) === '' || mb_strlen($note) > 10000
            || !array_is_list($choices) || !$choices || count($choices) > 100) throw new BadRequestHttpException('Décision invalide.');
        $db = $this->em->getConnection();
        return $db->transactional(function () use ($db, $character, $policyId, $choices, $provenance, $note, $actor, $copyDetails, $revisionId, $overrideRules, $historicalCompletion, $build) {
            $this->em->lock($character, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($character);
            $this->authorize($character, $actor);
            // Short reference snapshot: edits cannot change eligibility between validation and insert.
            $db->executeStatement('LOCK TABLE spellcasting_policy_definition, character_class, character_subclass, character_class_level, spell_definition, spell_class_list_entry, spell_subclass_grant IN SHARE MODE');
            [$definition, $levels] = $this->context($character, $policyId, $build);
            if ($definition->getFormatVersion()===2) {
                return (new AdvancedSpellChoices($this->em,$this->access))->recordLocked($character,$definition,$levels,$choices,$provenance,$note,$actor,$revisionId,$overrideRules,$copyDetails,$historicalCompletion,$build);
            }
            $policy = $definition->policy();
            $rows = $this->rows($character, $policyId, $build);
            if ($provenance === 'manual-reconciliation' && !$historicalCompletion) foreach ($rows as $row) if ($row['provenance'] !== $provenance) throw new ConflictHttpException('Une reconstruction historique a déjà commencé.');
            $ids = [];
            foreach ($choices as $choice) {
                if (!is_array($choice) || array_diff(array_keys($choice), ['spellId', 'classLevelId', 'replacesId'])
                    || !is_int($choice['spellId'] ?? null) || !is_int($choice['classLevelId'] ?? null)
                    || (isset($choice['replacesId']) && !is_int($choice['replacesId']))) throw new BadRequestHttpException('Choix invalide.');
                $options = $this->options($character, $policyId, $actor, $choice['classLevelId'], $build);
                if (!$overrideRules && $options['status'] === 'quota-exceeded') throw new ConflictHttpException('Les acquisitions existantes dépassent le quota actuel.');
                if ($provenance === 'level-history') foreach ($rows as $row) {
                    if ($row['provenance'] === 'manual-reconciliation' && array_search((int) $row['class_level_id'], array_map(static fn ($l) => $l->getId(), $levels), true) >= $options['classLevel'] - 1) throw new ConflictHttpException('L’historique antérieur à la reprise reste non vérifié.');
                }
                if ($provenance === 'manual-reconciliation' && $options['classLevel'] !== count($levels)) throw new BadRequestHttpException('La reprise utilise le niveau actuel de classe.');
                $spell = array_column($options['available'], null, 'id')[$choice['spellId']] ?? null;
                if ($spell === null && $overrideRules) $spell = (new SpellCatalogue($db))->get($choice['spellId'],$actor);
                if ($spell === null) throw new BadRequestHttpException('Sort non éligible dans cette voie à ce niveau.');
                $bucket = $spell['level'] === 0 ? 'cantrips' : match ($policy->learningStyle) {
                    'known' => 'known', 'spellbook' => 'spellbook', default => throw new BadRequestHttpException('Une liste préparée ne crée pas d’acquisition de sort de niveau.'),
                };
                foreach ($options['blocked'] as $block) if ($block['bucket'] === $bucket || $block['bucket'] === 'source-policy') throw new ConflictHttpException('Impact de quota à configurer.');
                foreach ($options['automatic'] as $grant) if ($grant['spellId'] === $spell['id'] && $grant['bucket'] === $bucket) throw new ConflictHttpException('Sort déjà accordé automatiquement.');
                foreach ($options['acquisitions'] as $row) if ((int) $row['spell_id'] === $spell['id']) throw new ConflictHttpException('Sort déjà acquis dans cette voie.');
                $replaces = $choice['replacesId'] ?? null;
                $rows = $this->rows($character, $policyId, $build);
                if ($replaces !== null) {
                    $old = array_column($options['acquisitions'], null, 'id')[$replaces] ?? null;
                    if ($provenance !== 'level-history' || $bucket !== 'known' || !$old || $old['quota_bucket'] !== 'known'
                        || array_search((int) $old['class_level_id'], array_map(static fn ($l) => $l->getId(), $levels), true) >= $options['classLevel'] - 1) throw new BadRequestHttpException('Remplacement invalide.');
                    $spent = count(array_filter($rows, static fn ($r) => (int) $r['class_level_id'] === $choice['classLevelId'] && $r['replaces_id'] !== null));
                    if ($spent >= $options['limits']['replacements']) throw new ConflictHttpException('Budget de remplacement épuisé.');
                } elseif (!$overrideRules && $options['remaining'][$bucket] === 0 && !(in_array($provenance, ['manual-reconciliation', 'spellbook-copy'], true) && $bucket === 'spellbook')) throw new ConflictHttpException('Quota atteint.');
                if ($provenance === 'level-history') {
                    $indices = array_flip(array_map(static fn ($l) => $l->getId(), $levels));
                    foreach ($rows as $row) if (!$historicalCompletion && $row['provenance'] !== 'spellbook-copy' && $indices[$row['class_level_id']] >= $options['classLevel']) throw new ConflictHttpException('Reconstruction attendue dans l’ordre des niveaux.');
                    if ($replaces === null) {
                        $spent = count(array_filter($rows, static fn ($r) => $r['provenance'] !== 'spellbook-copy' && (int) $r['class_level_id'] === $choice['classLevelId'] && $r['quota_bucket'] === $bucket && $r['replaces_id'] === null));
                        if ($spent >= $policy->additionsAtLevel($options['classLevel'], $bucket)) throw new ConflictHttpException('Budget de ce niveau épuisé.');
                    }
                }
                $ids[] = (int) $db->fetchOne('INSERT INTO character_spell_acquisition (character_id, build_id, spell_id, policy_definition_id, class_level_id, replaces_id, decided_by_id, provenance, quota_bucket, known, in_spellbook, historical_validation, decision_note, decided_at, copy_details, revision_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, ?, ?) RETURNING id',
                    [$character->getId(), $build->getId(), $spell['id'], $policyId, $choice['classLevelId'], $replaces, $actor->getId(), $provenance, $bucket, $bucket !== 'spellbook' ? 1 : 0, $bucket === 'spellbook' ? 1 : 0, $provenance === 'level-history' ? 1 : 0, trim($note), $copyDetails === null ? null : json_encode($copyDetails, JSON_THROW_ON_ERROR), $revisionId]);
                if ($bucket === 'spellbook') {
                    (new WizardSpellbookWriter($this->em))->record($character, (int) $spell['id']);
                }
            }
            return $ids;
        });
    }
}
