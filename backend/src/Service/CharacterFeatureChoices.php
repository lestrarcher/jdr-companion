<?php

declare(strict_types=1);
namespace App\Service;

use App\Entity\{CharacterBuild, CharacterFeatureRule, Character, CharacterClassLevel, User};
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;


/** Mutations own a transaction except when explicitly participating in level-up's transaction. */
final readonly class CharacterFeatureChoices
{
    public function __construct(private EntityManagerInterface $em, private FeatureChoiceReader $reader,
        private CharacterFeatureResolver $features, private CharacterFeatureSpellService $spells,
        private CharacterSessionStateSynchronizer $states, private CharacterLevelUpOptionsService $levelOptions, private PactTomeBinding $pactTomes) {}

    /** Read-only projected rights using the same class/subclass eligibility as level-up. */
    public function previewLevel(Character $character, string $classKey, ?string $subclassKey): array
    {
        $options = $this->levelOptions->getOptions($character);
        $selected = null;
        foreach ($options['classes'] as $option) if ($option['slug'] === $classKey) $selected = $option;
        if ($selected === null || !$selected['eligible']) throw new \DomainException('Classe indisponible.');
        $class = $this->em->find(\App\Entity\CharacterClass::class, $selected['id']);
        $subclass = $character->getSubclassFor($class);
        if ($selected['subclassRequired']) {
            $subclass = null;
            foreach ($selected['subclasses'] as $option) if ($option['slug'] === $subclassKey) $subclass = $this->em->find(\App\Entity\CharacterSubclass::class,$option['id']);
            if ($subclass === null) throw new \DomainException('Sous-classe requise.');
        } elseif ($subclassKey !== null && $subclass?->getSlug() !== $subclassKey) {
            throw new \DomainException('Sous-classe incompatible.');
        }
        $before = $this->preview($character);
        $level = new CharacterClassLevel($character,$class,$character->getNextLevelPosition(),$subclass);
        $character->addClassLevel($level);
        try {
            $result = $this->preview($character);
            $new = array_diff(array_column($result['grants'],'key'),array_column($before['grants'],'key'));
            foreach ($result['grants'] as &$grant) {
                $grant['newAtLevel'] = in_array($grant['key'],$new,true);
                $grant['replacementAvailable'] = $this->reader->replacementAllowed($character, $grant, $classKey, $new, $result['grants']);
            }
            unset($grant);
            $result['baseFingerprint'] = $before['fingerprint'];
            $result['projectedPosition'] = $level->getPosition();
            return $result;
        } finally {
            $character->getClassLevels()->removeElement($level);
        }
    }

    public function preview(Character $character, ?CharacterBuild $build = null): array
    {
        $result = $this->reader->evaluate($character, $this->features->applicableRules($character, [], false, $build), build: $build);
        $history = $this->reader->history($character, $build);
        $grants = array_values($result['grants']);
        foreach ($grants as &$grant) {
            $grant['options'] = array_values($grant['options']);
            $grant['replacementAvailable'] = false; // Only a new class-level event or an explicit GM correction opens this.
        }
        unset($grant);
        return ['fingerprint'=>hash('sha256', json_encode([$grants,$history,$character->getTotalLevel(),($build ?? $character->getActiveBuild())?->getId()], JSON_THROW_ON_ERROR)),
            'grants'=>$grants, 'history'=>$history, 'legacyAttributions'=>$this->reader->legacyAttributions($character, $build),
            'pactTome'=>$this->pactTomes->view($character),
            'missing'=>array_values(array_map(static fn ($g) => $g['key'], array_filter($grants, static fn ($g) => $g['remaining'] > 0))),
            'issues'=>array_values(array_filter($result['selections'], static fn ($row, $index) => !isset($result['valid'][$index]), ARRAY_FILTER_USE_BOTH))];
    }

    public static function selections(mixed $payload): array
    {
        if (!is_array($payload) || !array_is_list($payload) || count($payload) > 100) throw new \InvalidArgumentException('Liste de choix invalide.');
        foreach ($payload as $row) {
            if (!is_array($row) || array_diff(array_keys($row), ['grantKey','optionKey','slot','replacesKey'])
                || !is_string($row['grantKey'] ?? null) || !is_string($row['optionKey'] ?? null)
                || strlen($row['grantKey']) > 100 || strlen($row['optionKey']) > 100
                || !is_int($row['slot'] ?? null) || $row['slot'] < 1 || $row['slot'] > 20
                || (isset($row['replacesKey']) && (!is_string($row['replacesKey']) || !preg_match('/^[a-f0-9]{32}$/D', $row['replacesKey'])))) throw new \InvalidArgumentException('Sélection invalide.');
        }
        return $payload;
    }

    /** Explicit GM regularization. Nothing is inferred from existing manual assignments. */
    public function regularize(Character $character, User $actor, string $fingerprint, array $selections, string $reason, ?int $pactTomeBookId = null, ?CharacterBuild $build = null): array
    {
        if ($actor->getId() !== $character->getCampaign()->getOwner()->getId()) throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
        if (trim($reason) === '') throw new \InvalidArgumentException('Motif de régularisation requis.');
        return $this->em->wrapInTransaction(function () use ($character,$actor,$fingerprint,$selections,$reason,$pactTomeBookId,$build) {
            $this->em->lock($character, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($character);
            $build = $this->reader->build($character, $build);
            if ($build !== $character->getActiveBuild() && $pactTomeBookId !== null) throw new \DomainException('Le rattachement du grimoire exige le build actif.');
            if (!hash_equals($this->preview($character, $build)['fingerprint'], $fingerprint)) throw new ConflictHttpException('Les choix ont changé.');
            $commonChanged = $this->write($character, $selections, $actor, $reason, null, null, build: $build);
            if ($build === $character->getActiveBuild() || $commonChanged) {
                $this->pactTomes->ensure($character,$this->preview($character),$pactTomeBookId);
                $this->spells->synchronize($character);
                foreach ($this->em->getRepository(\App\Entity\CharacterSessionState::class)->findBy(['character'=>$character]) as $state) {
                    $this->em->lock($state, LockMode::PESSIMISTIC_WRITE);
                    $this->em->refresh($state);
                    $state->setState($this->states->synchronizeResources($character, $state->getState()));
                }
            }
            $this->em->flush();
            return $this->preview($character, $build);
        });
    }

    /** Called after the level is added, before resource/spell synchronization, under the character lock. */
    public function applyLevel(Character $character, CharacterClassLevel $level, array $before, array $selections): void
    {
        if ($character->getId() === null && $selections !== []) $this->em->flush();
        $old = array_column($before['grants'], null, 'key');
        $now = $this->preview($character);
        $newKeys = [];
        foreach ($now['grants'] as $grant) if (!isset($old[$grant['key']])) $newKeys[] = $grant['key'];
        // Spell choices have already been applied. Preserve the validity snapshot from
        // before the level so a lost spell prerequisite cannot disappear from validation.
        $previouslyValid = [];
        foreach ($before['grants'] as $grant) foreach ($grant['selected'] as $choice) {
            if ($choice['valid']) $previouslyValid[$choice['key']] = true;
        }
        $this->write($character, $selections, null, null, $level, $newKeys, $previouslyValid);
        $after = $this->preview($character);
        foreach ($after['grants'] as $grant) {
            if (in_array($grant['key'], $newKeys, true) && ($grant['remaining'] !== 0 || array_filter($grant['selected'], static fn ($c) => !$c['valid']))) {
                throw new \DomainException('Choix de capacité obligatoire incomplet : '.$grant['key']);
            }
        }
        $this->pactTomes->ensure($character,$after);
    }

    private function write(Character $character, array $selections, ?User $actor, ?string $reason, ?CharacterClassLevel $level, ?array $newKeys, array $previouslyValid = [], ?CharacterBuild $build = null): bool
    {
        if (!$this->em->getConnection()->isTransactionActive()) throw new \LogicException('Transaction requise.');
        $selections = self::selections($selections);
        $build = $this->reader->build($character, $build);
        $baseRules = $this->features->applicableRules($character, [], false, $build);
        $current = $this->reader->evaluate($character, $baseRules, build: $build);
        $rows = $current['selections'];
        $oldRows = array_column($rows, null, 'key');
        $changed = $retired = $events = [];
        $lostBeforeChoices = $previouslyValid;
        foreach ($current['valid'] as $index => $_) $previouslyValid[$current['selections'][$index]['key']] = true;
        foreach ($current['valid'] as $index => $_) unset($lostBeforeChoices[$current['selections'][$index]['key']]);
        $replacedCantrips = $level !== null && $lostBeforeChoices !== [] ? $this->eldritchReplacedCantrips($level) : [];
        foreach ($selections as $selection) {
            $grant = $current['grants'][$selection['grantKey']] ?? null;
            if ($grant === null || !isset($grant['options'][$selection['optionKey']]) || $selection['slot'] > $grant['choice_count']) throw new \DomainException('Droit ou option indisponible.');
            $rule = $this->em->find(CharacterFeatureRule::class, $grant['rule_id']);
            $buildScoped = FeatureChoiceReader::isBuildScoped($rule);
            $scopeId = $buildScoped ? $build->getId() : null;
            if ($buildScoped && $scopeId === null) {
                $this->em->flush();
                $scopeId = $build->getId();
            }
            $event = null;
            $replaces = $selection['replacesKey'] ?? null;
            if ($replaces !== null) {
                $old = $oldRows[$replaces] ?? null;
                if ($old === null || ($old['build_id'] === null ? null : (int)$old['build_id']) !== $scopeId || isset($retired[$replaces]) || $old['grant_key'] !== $grant['key'] || (int)$old['slot'] !== $selection['slot'] || $old['option_key'] === $selection['optionKey']) throw new \DomainException('Remplacement invalide.');
                if ($level !== null) {
                    $allowed = $this->reader->replacementAllowed($character, $grant, $level->getCharacterClass()->getSlug(), $newKeys, $current['grants'], $build);
                    if (!$allowed) throw new \DomainException('Remplacement non autorisé à ce niveau.');
                    $event = 'replace:'.($grant['replacement_event_key'] ?? $grant['group_key']).':'.$level->getPosition();
                    // Tasha requires replacing every invocation made ineligible by its
                    // cantrip change. These repairs do not grant extra free replacements.
                    if ($grant['group_key'] === 'eldritch-invocations' && isset($lostBeforeChoices[$replaces])
                        && array_intersect($replacedCantrips, $grant['options'][$old['option_key']]['prerequisites']['spellsKnown'] ?? [])) {
                        $event = 'dependent:'.$replaces.':'.$level->getPosition();
                    }
                    if (isset($events[($scopeId ?? 'shared').':'.$event]) || $this->em->getConnection()->fetchOne('SELECT 1 FROM character_feature_choice WHERE character_id=? AND event_key=? AND build_id IS NOT DISTINCT FROM ?::int', [$character->getId(),$event,$scopeId])) throw new \DomainException('Droit de remplacement déjà utilisé.');
                    $events[($scopeId ?? 'shared').':'.$event] = true;
                }
                $retired[$replaces] = true;
                $rows = array_values(array_filter($rows, static fn ($r) => $r['key'] !== $replaces));
            } elseif ($newKeys !== null && !in_array($grant['key'], $newKeys, true)) {
                throw new \DomainException('Choix historique : régularisation MJ requise.');
            }
            foreach ($rows as $row) if ($row['grant_key'] === $grant['key'] && (int)$row['slot'] === $selection['slot']) throw new \DomainException('Emplacement de choix occupé.');
            $key = bin2hex(random_bytes(16));
            $row = ['key'=>$key,'build_id'=>$scopeId,'grant_key'=>$grant['key'],'option_key'=>$selection['optionKey'],'slot'=>$selection['slot'],
                'acquired_position'=>$level?->getPosition() ?? max(1,$character->getTotalLevel()),
                'acquired_class_level'=>$grant['classLevel'], 'replaces_key'=>$replaces,'event_key'=>$event];
            $rows[] = $row; $changed[$key] = $row;
        }
        $evaluated = $this->reader->evaluate($character, $baseRules, $rows, $build);
        $unique = [];
        foreach ($rows as $index => $row) {
            if (!isset($evaluated['valid'][$index])) {
                if (isset($changed[$row['key']]) || isset($previouslyValid[$row['key']])) throw new \DomainException('Prérequis non satisfaits ou capacité dépendante invalidée.');
                continue;
            }
            $option = $evaluated['valid'][$index];
            $grant = $evaluated['grants'][$row['grant_key']];
            foreach ($unique as [$previousGrant,$previousFeature]) {
                if ($previousFeature === $option['featureKey'] && ($grant['uniqueness'] === 'character' || $previousGrant['uniqueness'] === 'character'
                    || ($grant['group_key'] === $previousGrant['group_key'] && $grant['uniqueness'] === 'group'))) throw new \DomainException('Option déjà choisie.');
            }
            $unique[] = [$grant,$option['featureKey']];
        }
        $db = $this->em->getConnection();
        foreach ($retired as $key => $_) $db->update('character_feature_choice', ['active'=>false], ['key'=>$key], ['active'=>'boolean']);
        foreach ($changed as $row) {
            $grant = $current['grants'][$row['grant_key']];
            $db->insert('character_feature_choice', [...$row, 'character_id'=>$character->getId(), 'actor_id'=>$actor?->getId(), 'reason'=>$reason,
                'provenance'=>json_encode(['grantKey'=>$grant['key'],'groupKey'=>$grant['group_key'],'sourceFeature'=>$grant['sourceFeature'],
                    'classKey'=>$grant['classKey'],'unlockLevel'=>$grant['unlockLevel']], JSON_THROW_ON_ERROR)]);
        }
        return array_any($changed, static fn (array $row): bool => $row['build_id'] === null);
    }

    /** @return list<string> */
    private function eldritchReplacedCantrips(CharacterClassLevel $level): array
    {
        // Only an actual replacement accepted by the existing spell engine opens this
        // exception; a feature name or a requested payload alone is insufficient.
        $slugs = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            'SELECT r.parameters,s.slug FROM character_spell_acquisition a JOIN character_spell_choice c ON c.acquisition_id=a.id JOIN spell_policy_choice_rule r ON r.id=c.rule_id JOIN character_spell_acquisition old ON old.id=a.replaces_id JOIN spell_definition s ON s.id=old.spell_id WHERE a.character_id=? AND a.build_id=? AND a.class_level_id=? AND a.quota_bucket=? AND a.retirement_id IS NULL',
            [$level->getCharacter()->getId(),$level->getCharacter()->getActiveBuild()?->getId(),$level->getId(),'cantrips']) as $row) {
            $parameters = json_decode($row['parameters'], true, 512, JSON_THROW_ON_ERROR);
            if (($parameters['replacementBudget'] ?? null) === 'eldritch-versatility' && ($parameters['optionalReplacement'] ?? false) === true) $slugs[] = $row['slug'];
        }
        return $slugs;
    }
}
