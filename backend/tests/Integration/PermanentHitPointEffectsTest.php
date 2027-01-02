<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterClass, CharacterClassLevel, CharacterClassLevelRule, CharacterFeatureAssignment, CharacterFeatureDefinition, CharacterFeatureRule, CharacterProgression, CharacterRace, CharacterSessionState, CharacterSubclass, GameSession, ProgressionDefinition, User};
use App\Enum\{Ability, FeatureActivationType, HitPointGainMethod, LevelAdvancementChoice};
use App\Service\{CharacterHitPointCalculator, CharacterHitPointStateService, CharacterLevelUpService, CharacterSessionStateFactory, CharacterSessionStateSynchronizer};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

/** Real resolver and level-up; application tables and sequences are shadowed in pg_temp. */
final class PermanentHitPointEffectsTest extends TestCase
{
    private \App\Kernel $kernel;
    private EntityManagerInterface $em;
    private Connection $db;
    private Character $character;
    private CharacterClass $sorcerer;
    private CharacterClass $warlock;
    private CharacterSubclass $draconic;
    private CharacterRace $hillDwarf;
    private CharacterFeatureDefinition $resilience;
    private CharacterFeatureDefinition $toughness;

    private function service(string $class): object
    {
        return $this->kernel->getContainer()->get('test.service_container')->get($class);
    }

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->service('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($metadata) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        foreach (['Version20261108020000', 'Version20261108030000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            foreach ($class::statements() as $sql) {
                $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql));
            }
        }
        foreach (['Version20261022220000', 'Version20261023001000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            $migration = new $class($this->db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $query) {
                $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $query->getStatement()));
            }
        }
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        $this->db->executeStatement('ALTER TABLE feature_spell_grant ADD enabled BOOLEAN DEFAULT TRUE, ADD casting_ability VARCHAR(10), ADD casting_rules JSONB, ADD resource_definition_id INT, ADD managed_resource_id INT');
        \App\Tests\SpellBuildScopeSchema::install($this->db);
        foreach ([...array_map(static fn ($m) => $m->getTableName(), $metadata), 'feature_spell_grant', 'character_feature_spell', 'feature_choice_group', 'feature_choice_option', 'feature_choice_grant', 'character_feature_choice', 'feature_choice_rule_gate', 'feature_choice_legacy_rule'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$this->db->quoteIdentifier($table)]));
        }
        $owner = (new User())->setEmail('hp@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'hp', 'HP');
        $this->character = new Character($campaign, 'hero', 'Hero', Character::TYPE_PLAYER);
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(14);
        $this->character->getAbilityScore(Ability::Charisma)->setBaseValue(14);
        $this->sorcerer = new CharacterClass('sorcerer', 'Sorcerer', 6, 1);
        $this->warlock = new CharacterClass('warlock', 'Warlock', 8, 20);
        $this->draconic = new CharacterSubclass($this->sorcerer, 'draconic-bloodline', 'Draconic');
        $this->hillDwarf = new CharacterRace('dwarf-hill-phb', 'Hill dwarf');
        $this->resilience = (new CharacterFeatureDefinition('draconic-resilience', 'Resilience'))->configureHitPointEffects([
            ['key' => 'resilience', 'label' => 'Resilience', 'type' => 'per-class-level', 'value' => 1, 'classSlug' => 'sorcerer'],
        ]);
        $this->toughness = (new CharacterFeatureDefinition('racial-dwarf-hill-phb-dwarven-toughness-1', 'Toughness'))->configureHitPointEffects([
            ['key' => 'toughness', 'label' => 'Toughness', 'type' => 'per-total-level', 'value' => 1],
        ]);
        $this->persist($owner, $campaign, $this->character, $this->sorcerer, $this->warlock, $this->draconic, $this->hillDwarf,
            $this->resilience, $this->toughness, CharacterFeatureRule::forSubclass($this->resilience, $this->draconic, 1),
            CharacterFeatureRule::forRace($this->toughness, $this->hillDwarf));
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function persist(object ...$entities): void
    {
        foreach ($entities as $entity) $this->em->persist($entity);
        $this->em->flush();
    }

    private function addLevel(CharacterClass $class, ?int $gain = null, bool $missing = false): CharacterClassLevel
    {
        $position = $this->character->getNextLevelPosition();
        $gain ??= $position === 1 ? $class->getHitDie() : intdiv($class->getHitDie(), 2) + 1;
        $level = new CharacterClassLevel($this->character, $class, $position,
            $class === $this->sorcerer ? $this->draconic : null, $missing ? null : $gain,
            $missing ? null : ($position === 1 ? HitPointGainMethod::FirstLevel : HitPointGainMethod::Rolled));
        $this->character->addClassLevel($level);
        $this->persist($level);
        return $level;
    }

    private function session(): CharacterSessionState
    {
        $game = new GameSession($this->character->getCampaign(), 'hp-session', 'HP session');
        $session = new CharacterSessionState($game, $this->character, [
            'hitPoints' => ['current' => 3, 'temporary' => 7, 'maximumAdjustment' => 9],
            'hitDice' => [['id' => 'd8', 'current' => 0]], 'resources' => [], 'progressions' => [],
        ]);
        $this->persist($game, $session);
        return $session;
    }

    public function testAcquisitionMulticlassingDuplicateRulesAndReloads(): void
    {
        $calc = $this->service(CharacterHitPointCalculator::class);
        $this->addLevel($this->warlock);
        self::assertSame(10, $calc->calculate($this->character)->maximumValue);
        $this->addLevel($this->sorcerer);
        $this->addLevel($this->sorcerer);
        $this->character->setRace($this->hillDwarf);
        $this->persist(CharacterFeatureRule::forSubclass($this->resilience, $this->draconic, 2),
            new CharacterFeatureAssignment($this->character, $this->resilience));
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_class_level ORDER BY position');
        for ($i = 0; $i < 3; ++$i) {
            $result = $calc->calculate($this->character);
            self::assertSame(27, $result->maximumValue); // 8+4+4 + 3*2 CON + 2 sorcerer + 3 total.
            self::assertSame(16, $result->baseValue);
            self::assertSame(6, $result->constitutionBonus);
            self::assertSame(5, $result->featureBonus);
            self::assertCount(2, $result->featureContributions);
            $id = $this->character->getId();
            $this->em->flush(); $this->em->clear();
            $this->character = $this->em->find(Character::class, $id);
        }
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM character_class_level ORDER BY position'));
    }

    public function testFixedAcquiredEffectsAndRemovalDoNotChangeSessionOrRawGains(): void
    {
        $level = $this->addLevel($this->sorcerer);
        $this->character->setRace($this->hillDwarf);
        $fixed = (new CharacterFeatureDefinition('gift', 'Gift'))->configureHitPointEffects([
            ['key' => 'gift', 'label' => 'Gift', 'type' => 'fixed', 'value' => 5],
        ]);
        $this->persist($fixed);
        $calc = $this->service(CharacterHitPointCalculator::class);
        self::assertSame(10, $calc->calculate($this->character)->maximumValue);
        $assignment = new CharacterFeatureAssignment($this->character, $fixed);
        $this->persist($assignment);
        $session = $this->session(); $before = $session->getState();
        self::assertSame(15, $calc->calculate($this->character)->maximumValue);
        self::assertSame(24, $this->service(CharacterHitPointStateService::class)->effectiveMaximum($this->character, $before));
        $fixed->configureHitPointEffects([['key' => 'gift', 'label' => 'Replacement', 'type' => 'fixed', 'value' => 2]]);
        self::assertSame(12, $calc->calculate($this->character)->maximumValue);
        $this->em->remove($assignment); $this->em->flush();
        $level->setSubclass(null); $this->character->setRace(null);
        self::assertSame(8, $calc->calculate($this->character)->maximumValue);
        self::assertSame($before['hitPoints'], $this->service(CharacterSessionStateSynchronizer::class)->synchronize($this->character, $before)['hitPoints']);
        self::assertSame($before, $session->getState());
        self::assertSame(6, $level->getHitPointGain());
    }

    public function testConstitutionRetroactivityAndPerLevelMinimumRemainUnchanged(): void
    {
        $this->addLevel($this->sorcerer); $this->addLevel($this->sorcerer, 1);
        $calc = $this->service(CharacterHitPointCalculator::class);
        foreach ([14 => 13, 16 => 15, 6 => 7] as $constitution => $maximum) {
            $this->character->getAbilityScore(Ability::Constitution)->setBaseValue($constitution);
            $result = $calc->calculate($this->character);
            self::assertSame($maximum, $result->maximumValue);
            self::assertSame(7, $result->baseValue);
            self::assertSame(2, $result->featureBonus);
        }
    }

    public function testChosenBonusUsesExistingSelectionResolverAndAnyExplicitClass(): void
    {
        $this->addLevel($this->warlock);
        $source = new CharacterFeatureDefinition('choice-source', 'Choice source');
        $option = (new CharacterFeatureDefinition('hp-option', 'HP option'))->configureHitPointEffects([
            ['key' => 'warlock', 'label' => 'Warlock bonus', 'type' => 'per-class-level', 'value' => 2, 'classSlug' => 'warlock'],
            ['key' => 'sorcerer', 'label' => 'Sorcerer bonus', 'type' => 'per-class-level', 'value' => 3, 'classSlug' => 'sorcerer'],
        ]);
        $rule = CharacterFeatureRule::forClass($source, $this->warlock, 1);
        $this->persist($source, $option, $rule);
        $this->db->insert('feature_choice_group', ['key' => 'hp', 'name' => 'HP']);
        $this->db->insert('feature_choice_option', ['key' => 'hp-option', 'group_key' => 'hp', 'feature_id' => $option->getId()]);
        $this->db->insert('feature_choice_grant', ['key' => 'hp-grant', 'group_key' => 'hp', 'rule_id' => $rule->getId(), 'choice_count' => 1]);
        $calc = $this->service(CharacterHitPointCalculator::class);
        self::assertSame(10, $calc->calculate($this->character)->maximumValue);
        $this->db->insert('character_feature_choice', ['key' => 'hp-choice', 'character_id' => $this->character->getId(),
            'grant_key' => 'hp-grant', 'option_key' => 'hp-option', 'slot' => 1, 'acquired_position' => 1,
            'acquired_class_level' => 1, 'provenance' => '{}']);
        self::assertSame(12, $calc->calculate($this->character)->maximumValue);
        $this->persist(new CharacterFeatureAssignment($this->character, $option));
        self::assertSame(12, $calc->calculate($this->character)->maximumValue);
        $this->addLevel($this->sorcerer);
        self::assertSame(22, $calc->calculate($this->character)->maximumValue); // 16 base + 1 dragon + 2 warlock + 3 sorcerer.
    }

    public function testBulkHistoryAndSequentialLevelUpsProduceTheSameMaximum(): void
    {
        for ($i = 0; $i < 5; ++$i) $this->addLevel($this->sorcerer);
        $calc = $this->service(CharacterHitPointCalculator::class);
        self::assertSame(37, $calc->calculate($this->character)->maximumValue);
        $other = new Character($this->character->getCampaign(), 'sequential', 'Sequential', Character::TYPE_PLAYER);
        $other->getAbilityScore(Ability::Constitution)->setBaseValue(14);
        $this->persist($other);
        for ($i = 0; $i < 5; ++$i) {
            $this->service(CharacterLevelUpService::class)->levelUp($other, $this->sorcerer, $this->draconic);
        }
        self::assertSame($calc->calculate($this->character)->toArray(), $calc->calculate($other)->toArray());
    }

    public function testExplicitProgressionContextAndPassiveEffectsOnly(): void
    {
        $this->addLevel($this->warlock);
        $progression = (new ProgressionDefinition('story', 'Story'))->setMinimumValue(3);
        $assignment = new CharacterProgression($this->character, $progression);
        $this->character->addProgression($assignment);
        $feature = (new CharacterFeatureDefinition('story-gift', 'Gift'))->configureHitPointEffects([
            ['key' => 'gift', 'label' => 'Gift', 'type' => 'fixed', 'value' => 5],
        ]);
        $this->persist($progression, $assignment, $feature, CharacterFeatureRule::forProgression($feature, $progression, 3));
        $calc = $this->service(CharacterHitPointCalculator::class);
        self::assertSame(10, $calc->calculate($this->character)->maximumValue);
        self::assertSame(10, $calc->calculate($this->character, ['story' => 2])->maximumValue);
        self::assertSame(15, $calc->calculate($this->character, ['story' => 3])->maximumValue);
        self::assertSame(15, $this->service(CharacterSessionStateFactory::class)->create($this->character)['hitPoints']['current']);
        $state = ['hitPoints' => ['current' => 3, 'maximumAdjustment' => 9], 'progressions' => [['id' => 'story', 'currentValue' => 3]]];
        self::assertSame(24, $this->service(CharacterHitPointStateService::class)->effectiveMaximum($this->character, $state));
        self::assertSame(15, $this->service(CharacterSessionStateSynchronizer::class)->snapshot($this->character, ['story' => 3])['hitPoints']);
        $feature->setActivationType(FeatureActivationType::Action);
        self::assertSame(10, $calc->calculate($this->character, ['story' => 3])->maximumValue);
    }

    public function testLevelUpAddsOnlyMaximumDeltaIncludingAcquisitionAndLaterLevels(): void
    {
        $this->addLevel($this->warlock);
        $this->character->setRace($this->hillDwarf);
        $session = $this->session();
        $up = $this->service(CharacterLevelUpService::class);
        $up->levelUp($this->character, $this->sorcerer, $this->draconic);
        self::assertSame(['current' => 11, 'temporary' => 7, 'maximumAdjustment' => 9], $session->getState()['hitPoints']);
        $up->levelUp($this->character, $this->sorcerer);
        self::assertSame(19, $session->getState()['hitPoints']['current']);
        $up->levelUp($this->character, $this->warlock);
        self::assertSame(27, $session->getState()['hitPoints']['current']); // 5+2 CON+1 dwarf, no dragon bonus.
        self::assertSame(35, $this->service(CharacterHitPointCalculator::class)->calculate($this->character)->maximumValue);
        self::assertSame(9, $session->getState()['hitPoints']['maximumAdjustment']);
    }

    public function testLevelUpWithMissingHistoryStillIncludesKnownFeatureDelta(): void
    {
        $this->addLevel($this->warlock, missing: true);
        $this->character->setRace($this->hillDwarf);
        $session = $this->session();
        $this->service(CharacterLevelUpService::class)->levelUp($this->character, $this->sorcerer, $this->draconic);
        $result = $this->service(CharacterHitPointCalculator::class)->calculate($this->character);
        self::assertNull($result->maximumValue);
        self::assertSame([1], $result->missingLevelPositions);
        self::assertSame(3, $result->featureBonus);
        self::assertSame(['current' => 11, 'temporary' => 7, 'maximumAdjustment' => 9], $session->getState()['hitPoints']);
        self::assertNull($this->character->getClassLevels()->first()->getHitPointGain());
    }

    public function testAsiLevelUpCombinesConstitutionRetroactivityAndFeatureGrowthOnce(): void
    {
        for ($i = 0; $i < 3; ++$i) $this->addLevel($this->sorcerer);
        $this->persist(new CharacterClassLevelRule($this->sorcerer, 4, LevelAdvancementChoice::AbilityScoreImprovementOrFeat));
        $session = $this->session();
        $this->service(CharacterLevelUpService::class)->levelUp($this->character, $this->sorcerer,
            advancement: \App\Dto\LevelAdvancementSelection::increaseOneAbility(Ability::Constitution));
        self::assertSame(14, $session->getState()['hitPoints']['current']); // 3 + 7 new HP + 3 retroactive CON + 1 dragon.
        self::assertSame(34, $this->service(CharacterHitPointCalculator::class)->calculate($this->character)->maximumValue);
    }

    public function testAbilityProgressionRecalculatesThirteenLevelsWithoutChangingCurrentHp(): void
    {
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(16);
        for ($i = 0; $i < 13; ++$i) $this->addLevel($this->warlock);
        $progression = new ProgressionDefinition('ability-story', 'Ability story');
        $assignment = new CharacterProgression($this->character, $progression);
        $this->character->addProgression($assignment);
        $feature = (new CharacterFeatureDefinition('constitution-gift', 'Constitution gift'))->configureAbilityScoreEffects([
            ['key' => 'con', 'label' => 'Constitution', 'ability' => 'constitution', 'value' => 2],
        ]);
        $this->persist($progression, $assignment, $feature,
            CharacterFeatureRule::forProgression($feature, $progression, 3),
            CharacterFeatureRule::forProgression($feature, $progression, 5));
        $session = $this->session();
        $beforeState = $session->getState();
        $beforeScores = $this->db->fetchAllAssociative('SELECT * FROM character_ability_score ORDER BY id');
        $beforeLevels = $this->db->fetchAllAssociative('SELECT * FROM character_class_level ORDER BY id');
        $hp = $this->service(CharacterHitPointCalculator::class);
        $abilities = $this->service(\App\Service\CharacterAbilityCalculator::class);
        self::assertSame(107, $hp->calculate($this->character)->maximumValue);
        foreach ([2 => 16, 3 => 18, 5 => 18, 1 => 16] as $stage => $expected) {
            $context = ['ability-story' => $stage];
            $state = array_replace($beforeState, ['progressions' => [['id' => 'ability-story', 'currentValue' => $stage]]]);
            for ($repeat = 0; $repeat < 3; ++$repeat) {
                self::assertSame($expected, $abilities->calculate($this->character, Ability::Constitution, progressionValues: $context)->effectiveValue);
                self::assertSame($expected === 18 ? 120 : 107, $hp->calculate($this->character, $context)->maximumValue);
                self::assertSame(($expected === 18 ? 120 : 107) + 9,
                    $this->service(CharacterHitPointStateService::class)->effectiveMaximum($this->character, $state));
                self::assertSame($beforeState['hitPoints'], $this->service(CharacterSessionStateSynchronizer::class)->synchronize($this->character, $state)['hitPoints']);
            }
        }
        $this->em->flush();
        self::assertSame($beforeState, $session->getState());
        self::assertSame($beforeScores, $this->db->fetchAllAssociative('SELECT * FROM character_ability_score ORDER BY id'));
        self::assertSame($beforeLevels, $this->db->fetchAllAssociative('SELECT * FROM character_class_level ORDER BY id'));
    }

    public function testAcquiredAbilityEffectsRespectCapsAndCanBeRemoved(): void
    {
        $this->addLevel($this->warlock);
        $effects = [];
        foreach (Ability::cases() as $ability) {
            $this->character->getAbilityScore($ability)->setBaseValue(19);
            $effects[] = ['key' => $ability->value, 'label' => $ability->value, 'ability' => $ability->value, 'value' => 4];
        }
        $feature = (new CharacterFeatureDefinition('all-abilities', 'All abilities'))->configureAbilityScoreEffects($effects);
        $this->persist($feature);
        $calc = $this->service(\App\Service\CharacterAbilityCalculator::class);
        self::assertSame(19, $calc->calculate($this->character, Ability::Strength)->effectiveValue);
        $assignment = new CharacterFeatureAssignment($this->character, $feature);
        $this->persist($assignment, CharacterFeatureRule::forClass($feature, $this->warlock, 1));
        foreach ($calc->calculateAll($this->character) as $score) {
            self::assertSame(19, $score->baseValue);
            self::assertSame(20, $score->effectiveValue);
        }
        $this->character->getAbilityScore(Ability::Strength)->setMaximumValue(24);
        // Both a rule and a direct assignment must still apply this +4 only once.
        self::assertSame(23, $calc->calculate($this->character, Ability::Strength)->effectiveValue);
        $effects[0]['scoreCap'] = 21;
        $feature->configureAbilityScoreEffects($effects);
        self::assertSame(21, $calc->calculate($this->character, Ability::Strength)->effectiveValue);
        $effects[0]['scoreCap'] = 18;
        $feature->configureAbilityScoreEffects($effects);
        self::assertSame(19, $calc->calculate($this->character, Ability::Strength)->effectiveValue);
        $feature->setActivationType(FeatureActivationType::Action);
        self::assertSame(19, $calc->calculate($this->character, Ability::Constitution)->effectiveValue);
        $feature->setActivationType(FeatureActivationType::Passive)->configureAbilityScoreEffects(null);
        self::assertSame(19, $calc->calculate($this->character, Ability::Strength)->effectiveValue);
        self::assertSame(19, $this->character->getAbilityScore(Ability::Strength)->getBaseValue());
    }

    public function testAbilityPenaltiesRespectMinimumAndBonusesIgnoreDisplayOrder(): void
    {
        $this->addLevel($this->warlock);
        $this->character->getAbilityScore(Ability::Strength)->setBaseValue(16);
        $low = (new CharacterFeatureDefinition('low-cap', 'Z'))->configureAbilityScoreEffects([
            ['key' => 'str', 'label' => 'Strength', 'ability' => 'strength', 'value' => 2, 'scoreCap' => 18],
            ['key' => 'dex', 'label' => 'Dexterity', 'ability' => 'dexterity', 'value' => -30],
        ]);
        $high = (new CharacterFeatureDefinition('high-cap', 'A'))->configureAbilityScoreEffects([
            ['key' => 'str', 'label' => 'Strength', 'ability' => 'strength', 'value' => 2],
        ]);
        $this->persist($low, $high, CharacterFeatureRule::forClass($low, $this->warlock, 1), CharacterFeatureRule::forClass($high, $this->warlock, 1));
        $calc = $this->service(\App\Service\CharacterAbilityCalculator::class);
        self::assertSame(20, $calc->calculate($this->character, Ability::Strength)->effectiveValue);
        self::assertSame(1, $calc->calculate($this->character, Ability::Dexterity)->effectiveValue);
    }

    public function testLevelUpUsesEffectiveMaximumIncludingManualAdjustment(): void
    {
        for ($i = 0; $i < 11; ++$i) $this->addLevel($this->warlock);
        $session = $this->session();
        $session->setState(['hitPoints' => ['current' => 70, 'temporary' => 8, 'maximumAdjustment' => 10]]);
        $this->em->flush();
        $hp = $this->service(CharacterHitPointStateService::class);
        self::assertSame(90, $hp->effectiveMaximum($this->character, $session->getState()));
        $this->service(CharacterLevelUpService::class)->levelUp($this->character, $this->warlock);
        self::assertSame(97, $hp->effectiveMaximum($this->character, $session->getState()));
        self::assertSame(['current' => 77, 'temporary' => 8, 'maximumAdjustment' => 10], $session->getState()['hitPoints']);
    }

    public function testExhaustedLevelUpUsesHalvedMaximumDelta(): void
    {
        foreach ([8, 6, 5, 5] as $gain) $this->addLevel($this->warlock, $gain);
        $session = $this->session();
        $session->setState(['exhaustionLevel' => 4, 'hitPoints' => ['current' => 16, 'temporary' => 7]]);
        $this->em->flush();
        $hp = $this->service(CharacterHitPointStateService::class);
        self::assertSame(32, $hp->baseMaximum($this->character));
        self::assertSame(16, $hp->effectiveMaximum($this->character, $session->getState()));
        $this->service(CharacterLevelUpService::class)->levelUp($this->character, $this->warlock,
            hitPointGainMethod: HitPointGainMethod::Rolled, hitPointGain: 4);
        self::assertSame(38, $hp->baseMaximum($this->character));
        self::assertSame(19, $hp->effectiveMaximum($this->character, $session->getState()));
        self::assertSame(['current' => 19, 'temporary' => 7], $session->getState()['hitPoints']);
    }

    public function testOutsideLevelUpConstitutionAndHistoryOnlyClamp(): void
    {
        $levels = [];
        for ($i = 0; $i < 13; ++$i) $levels[] = $this->addLevel($this->warlock);
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(16);
        $session = $this->session();
        $session->setState(['hitPoints' => ['current' => 107, 'temporary' => 6]]);
        $sync = $this->service(CharacterSessionStateSynchronizer::class);
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(18);
        $sync->synchronizeHitPointsForCharacter($this->character);
        self::assertSame(107, $session->getState()['hitPoints']['current']);
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(14);
        $sync->synchronizeHitPointsForCharacter($this->character);
        self::assertSame(94, $session->getState()['hitPoints']['current']);
        $levels[1]->setHitPointGain(1, HitPointGainMethod::Rolled);
        $sync->synchronizeHitPointsForCharacter($this->character);
        self::assertSame(['current' => 90, 'temporary' => 6], $session->getState()['hitPoints']);
        $levels[1]->setHitPointGain(5, HitPointGainMethod::Average);
        $sync->synchronizeHitPointsForCharacter($this->character);
        self::assertSame(90, $session->getState()['hitPoints']['current']);
        $this->em->flush();
        $this->em->refresh($session);
        self::assertSame(90, $session->getState()['hitPoints']['current']);
    }

    public function testExhaustionAndManualAdjustmentNeverHeal(): void
    {
        foreach ([8, 6, 5, 5] as $gain) $this->addLevel($this->warlock, $gain);
        $session = $this->session();
        $session->setState(['hitPoints' => ['current' => 32, 'temporary' => 9]]);
        $updater = $this->service(\App\Service\PlayerCharacterStateUpdater::class);
        $state = $updater->merge($session, ['exhaustionLevel' => 4]);
        self::assertSame(16, $state['hitPoints']['current']);
        $session->setState($state);
        $state = $updater->merge($session, ['exhaustionLevel' => 0]);
        self::assertSame(16, $state['hitPoints']['current']);
        $hp = $this->service(CharacterHitPointStateService::class);
        $state = $hp->adjustMaximum($this->character, $state, 10);
        self::assertSame(42, $hp->effectiveMaximum($this->character, $state));
        self::assertSame(16, $state['hitPoints']['current']);
        $state = $hp->adjustMaximum($this->character, $state, -30);
        self::assertSame(12, $state['hitPoints']['current']);
        $state['exhaustionLevel'] = 4;
        $state = $this->service(CharacterSessionStateSynchronizer::class)->synchronize($this->character, $state);
        self::assertSame(['current' => 6, 'temporary' => 9, 'maximumAdjustment' => -20], $state['hitPoints']);
    }

    public function testFeatureAndEquipmentLossClampWithoutHealingOnReturn(): void
    {
        $this->addLevel($this->warlock);
        $feature = (new CharacterFeatureDefinition('hp-state-gift', 'Gift'))->configureHitPointEffects([
            ['key' => 'hp', 'label' => 'HP', 'type' => 'fixed', 'value' => 5],
        ]);
        $this->persist($feature, CharacterFeatureRule::forClass($feature, $this->warlock, 1));
        $session = $this->session();
        $session->setState(['hitPoints' => ['current' => 15, 'temporary' => 4]]);
        $sync = $this->service(CharacterSessionStateSynchronizer::class);
        $feature->configureHitPointEffects(null);
        $sync->synchronizeHitPointsForCharacter($this->character);
        self::assertSame(10, $session->getState()['hitPoints']['current']);
        $item = new \App\Entity\MagicItem(null, 'Constitution item', null, $this->character->getCampaign()->getOwner());
        $item->classify('other', true, true);
        $item->addAbilityEffect(new \App\Entity\MagicItemAbilityEffect($item, Ability::Constitution, \App\Enum\AbilityEffectOperation::Bonus, 2));
        $owned = new \App\Entity\CharacterMagicItem($this->character, $item);
        $this->character->addMagicItem($owned);
        $owned->setEquipped(true);
        $sync->synchronizeHitPointsForCharacter($this->character);
        self::assertSame(10, $session->getState()['hitPoints']['current']);
        $session->setState(['hitPoints' => ['current' => 11, 'temporary' => 4]]);
        $owned->setEquipped(false);
        $sync->synchronizeHitPointsForCharacter($this->character);
        self::assertSame(['current' => 10, 'temporary' => 4], $session->getState()['hitPoints']);
    }

    public function testUnknownMaximumPreservesStateOutsideLevelUp(): void
    {
        $this->addLevel($this->warlock, missing: true);
        $state = ['exhaustionLevel' => 4, 'hitPoints' => ['current' => 99, 'temporary' => 7, 'maximumAdjustment' => -20]];
        self::assertSame($state['hitPoints'], $this->service(CharacterSessionStateSynchronizer::class)->synchronize($this->character, $state)['hitPoints']);
    }

    public function testMigrationOnlyConfiguresOfficialEffectsAndPreservesHistoryAndState(): void
    {
        $this->addLevel($this->sorcerer);
        $session = $this->session();
        $beforeLevels = $this->db->fetchAllAssociative('SELECT * FROM character_class_level');
        $beforeStates = $this->db->fetchAllAssociative('SELECT * FROM character_session_state');
        $this->db->executeStatement('ALTER TABLE character_feature_definition DROP COLUMN hit_point_effects');
        require_once dirname(__DIR__, 2).'/migrations/Version20261122040000.php';
        $migration = new \DoctrineMigrations\Version20261122040000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        $this->em->refresh($this->resilience); $this->em->refresh($this->toughness);
        self::assertSame('sorcerer', $this->resilience->getHitPointEffects()[0]['classSlug']);
        self::assertSame('per-total-level', $this->toughness->getHitPointEffects()[0]['type']);
        self::assertSame(9, $this->service(CharacterHitPointCalculator::class)->calculate($this->character)->maximumValue);
        self::assertSame($beforeLevels, $this->db->fetchAllAssociative('SELECT * FROM character_class_level'));
        self::assertSame($beforeStates, $this->db->fetchAllAssociative('SELECT * FROM character_session_state'));
        self::assertSame(3, $session->getState()['hitPoints']['current']);
        // Replaying data statements neither overwrites custom configuration nor targets personal references.
        $this->db->executeStatement('UPDATE character_feature_definition SET hit_point_effects=NULL, origin=?, owner_id=? WHERE id=?',
            ['CUSTOM', $this->character->getCampaign()->getOwner()->getId(), $this->resilience->getId()]);
        $custom = '[{"key":"custom","label":"Custom","type":"fixed","value":9}]';
        $this->db->executeStatement('UPDATE character_feature_definition SET hit_point_effects=? WHERE id=?', [$custom, $this->toughness->getId()]);
        foreach (array_slice($migration->getSql(), 2) as $query) $this->db->executeStatement($query->getStatement());
        self::assertNull($this->db->fetchOne('SELECT hit_point_effects FROM character_feature_definition WHERE id=?', [$this->resilience->getId()]));
        self::assertSame($custom, $this->db->fetchOne('SELECT hit_point_effects FROM character_feature_definition WHERE id=?', [$this->toughness->getId()]));
    }
}
