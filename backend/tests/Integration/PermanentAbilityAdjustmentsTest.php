<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterAbilityAdjustment, CharacterClass, CharacterClassLevel, CharacterFeatureAssignment, CharacterFeatureDefinition, CharacterSessionState, GameSession, TrackableResourceDefinition, User};
use App\Enum\{Ability, AbilityAdjustmentOperation, AbilityAdjustmentSource, HitPointGainMethod, ResourceMaximumType, ResourceRechargeType};
use App\Controller\CharacterAbilityAdjustmentController;
use App\Service\{CharacterAbilityCalculator, CharacterHitPointCalculator, CharacterMulticlassEligibilityService, CharacterProfileSerializer, CharacterSessionStateSynchronizer};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** All writes use temporary PostgreSQL tables, rolled back after each test. */
final class PermanentAbilityAdjustmentsTest extends TestCase
{
    private \App\Kernel $kernel;
    private EntityManagerInterface $em;
    private Connection $db;
    private Character $character;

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
        foreach (['Version20261108020000', 'Version20261108030000', 'Version20261215010000'] as $version) {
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
        foreach ([...array_map(static fn ($m) => $m->getTableName(), $metadata), 'feature_spell_grant', 'character_feature_spell', 'feature_choice_group', 'feature_choice_option', 'feature_choice_grant', 'character_feature_choice', 'feature_choice_rule_gate', 'feature_choice_legacy_rule'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$this->db->quoteIdentifier($table)]));
        }
        $owner = (new User())->setEmail('adjustments@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'adjustments', 'Adjustments');
        $this->character = new Character($campaign, 'hero', 'Hero', Character::TYPE_PLAYER);
        foreach (Ability::cases() as $ability) $this->character->getAbilityScore($ability)->setBaseValue(14);
        $class = new CharacterClass('fighter', 'Fighter', 10, 20);
        $level = new CharacterClassLevel($this->character, $class, 1, null, 10, HitPointGainMethod::FirstLevel);
        $this->character->addClassLevel($level);
        foreach ([$owner, $campaign, $class, $this->character, $level] as $entity) $this->em->persist($entity);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function mutate(string $method, ?int $id = null, array $payload = [], bool $allowed = true, ?int $characterId = null, array $query = []): JsonResponse
    {
        $authorization = $this->createMock(AuthorizationCheckerInterface::class);
        $authorization->expects(self::once())->method('isGranted')->with('CAMPAIGN_MANAGE', $this->character->getCampaign())->willReturn($allowed);
        $container = new Container();
        $container->set('security.authorization_checker', $authorization);
        $controller = new CharacterAbilityAdjustmentController();
        $controller->setContainer($container);
        return $controller->mutate($this->character->getCampaign(), $characterId ?? $this->character->getId(),
            Request::create('/?'.http_build_query($query), $method, content: json_encode($payload, JSON_THROW_ON_ERROR)),
            $this->em->getRepository(Character::class), $this->em->getRepository(CharacterSessionState::class),
            $this->service(CharacterSessionStateSynchronizer::class), $this->service(CharacterProfileSerializer::class), $this->em, $id);
    }

    private function payload(string $ability = 'strength', int $value = 1): array
    {
        return ['ability' => $ability, 'value' => $value, 'label' => 'Narrative reward', 'description' => 'Story'];
    }

    public function testCrudCumulatesAndProtectsOtherSources(): void
    {
        $asi = new CharacterAbilityAdjustment($this->character, Ability::Strength, AbilityAdjustmentOperation::Increase, 2, AbilityAdjustmentSource::AbilityScoreImprovement, 'ASI');
        $other = new CharacterAbilityAdjustment($this->character, Ability::Strength, AbilityAdjustmentOperation::Increase, 1, AbilityAdjustmentSource::Other, 'Other');
        $set = new CharacterAbilityAdjustment($this->character, Ability::Wisdom, AbilityAdjustmentOperation::Set, 18, AbilityAdjustmentSource::Narrative, 'Set', displayOrder: 20);
        foreach ([$asi, $other, $set] as $entry) { $this->character->addAbilityAdjustment($entry); $this->em->persist($entry); }
        $this->em->flush();
        $response = $this->mutate('POST', payload: $this->payload() + ['source' => 'other', 'operation' => 'set']);
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $profile = json_decode($response->getContent(), true)['character'];
        $created = array_values(array_filter($profile['abilityAdjustments'], fn ($row) => $row['label'] === 'Narrative reward'))[0];
        self::assertSame('narrative', $created['source']);
        self::assertSame('increase', $created['operation']);
        self::assertSame(18, $this->service(CharacterAbilityCalculator::class)->calculate($this->character, Ability::Strength)->effectiveValue);
        self::assertSame(201, $this->mutate('POST', payload: $this->payload('strength', -2))->getStatusCode());
        self::assertSame(16, $this->service(CharacterAbilityCalculator::class)->calculatePermanentValue($this->character, Ability::Strength));
        self::assertSame(200, $this->mutate('PUT', $created['id'], $this->payload('charisma', -3))->getStatusCode());
        self::assertSame(11, $this->service(CharacterAbilityCalculator::class)->calculate($this->character, Ability::Charisma)->effectiveValue);
        foreach ([$asi, $other, $set] as $protected) {
            self::assertSame(422, $this->mutate('PUT', $protected->getId(), $this->payload())->getStatusCode());
            self::assertSame(422, $this->mutate('DELETE', $protected->getId())->getStatusCode());
        }
        self::assertSame(200, $this->mutate('DELETE', $created['id'])->getStatusCode());
        self::assertSame(14, $this->character->getAbilityScore(Ability::Charisma)->getBaseValue());
        self::assertSame(14, $this->service(CharacterAbilityCalculator::class)->calculate($this->character, Ability::Charisma)->effectiveValue);
        self::assertSame(404, $this->mutate('DELETE', $created['id'])->getStatusCode());
        self::assertSame(14, $this->character->getAbilityScore(Ability::Strength)->getBaseValue());
        $this->mutate('POST', payload: $this->payload('wisdom', 1));
        self::assertSame(19, $this->service(CharacterAbilityCalculator::class)->calculate($this->character, Ability::Wisdom)->effectiveValue);
        $id = $this->character->getId();
        $this->em->clear();
        $reloaded = $this->em->find(Character::class, $id);
        self::assertSame(15, $this->service(CharacterAbilityCalculator::class)->calculate($reloaded, Ability::Strength)->effectiveValue);
        self::assertSame(19, $this->service(CharacterAbilityCalculator::class)->calculate($reloaded, Ability::Wisdom)->effectiveValue);
    }

    public function testValidationOwnershipAndAuthorization(): void
    {
        foreach ([['value' => 0], ['value' => 1.5], ['value' => 2147483648], ['ability' => 'unknown'], ['label' => '  '], ['label' => str_repeat('x', 151)], ['description' => []]] as $invalid) {
            self::assertSame(422, $this->mutate('POST', payload: array_replace($this->payload(), $invalid))->getStatusCode());
        }
        self::assertCount(0, $this->character->getAbilityAdjustments());
        self::assertSame(404, $this->mutate('PUT', 999999, $this->payload())->getStatusCode());
        $foreign = new Character(new Campaign($this->character->getCampaign()->getOwner(), 'foreign', 'Foreign'), 'foreign', 'Foreign', Character::TYPE_PLAYER);
        $this->em->persist($foreign->getCampaign());
        $this->em->persist($foreign);
        $this->em->flush();
        self::assertSame(404, $this->mutate('POST', payload: $this->payload(), characterId: $foreign->getId())->getStatusCode());
        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $this->mutate('POST', payload: $this->payload(), allowed: false);
    }

    public function testSessionSynchronizationAndDerivedStatistics(): void
    {
        $resource = (new TrackableResourceDefinition('narrative-resource', 'Resource', ResourceRechargeType::LongRest, ResourceMaximumType::AbilityModifier))->setScalingAbility(Ability::Constitution);
        $feature = (new CharacterFeatureDefinition('narrative-feature', 'Feature'))->setResourceDefinition($resource);
        foreach ([$resource, $feature, new CharacterFeatureAssignment($this->character, $feature)] as $entity) $this->em->persist($entity);
        $sessions = [];
        for ($i = 0; $i < 2; ++$i) {
            $game = new GameSession($this->character->getCampaign(), 'session-'.$i, 'Session');
            $session = new CharacterSessionState($game, $this->character, [
                'hitPoints' => ['current' => 12, 'temporary' => 3],
                'hitDice' => [['id' => 'd10', 'current' => 0]],
                'resources' => [['id' => 'narrative-resource', 'currentValue' => 2]],
                'progressions' => [['id' => 'story', 'currentValue' => 5]],
            ]);
            $this->em->persist($game); $this->em->persist($session); $sessions[] = $session;
        }
        $this->em->flush();
        $response = $this->mutate('POST', payload: $this->payload('constitution', -2));
        self::assertSame(201, $response->getStatusCode(), $response->getContent());
        $profile = json_decode($response->getContent(), true)['character'];
        self::assertSame(11, $profile['hitPoints']['maximumValue']);
        $constitution = array_column($profile['abilities'], null, 'ability')['constitution'];
        self::assertSame(-2, $constitution['permanentAdjustments'][0]['value']);
        foreach ($sessions as $session) {
            self::assertSame(11, $session->getState()['hitPoints']['current']);
            self::assertSame(3, $session->getState()['hitPoints']['temporary']);
            self::assertSame(1, $session->getState()['resources'][0]['currentValue']);
            self::assertSame(0, $session->getState()['hitDice'][0]['current']);
            self::assertSame(5, $session->getState()['progressions'][0]['currentValue']);
        }
        $id = $profile['abilityAdjustments'][0]['id'];
        self::assertSame(200, $this->mutate('PUT', $id, $this->payload('constitution', 2))->getStatusCode());
        self::assertSame(13, $this->service(CharacterHitPointCalculator::class)->calculate($this->character)->maximumValue);
        foreach ($sessions as $session) {
            self::assertSame(11, $session->getState()['hitPoints']['current']);
            self::assertSame(1, $session->getState()['resources'][0]['currentValue']);
        }
        $wizard = new CharacterClass('wizard', 'Wizard', 6, 1);
        $eligibility = $this->service(CharacterMulticlassEligibilityService::class);
        self::assertTrue($eligibility->canTakeLevel($this->character, $wizard));
        $this->mutate('POST', payload: $this->payload('intelligence', -2));
        self::assertFalse($eligibility->canTakeLevel($this->character, $wizard));
        self::assertSame(['spellSaveDc' => 11, 'spellAttackBonus' => 3], $this->service(CharacterAbilityCalculator::class)->spellStatistics($this->character, Ability::Intelligence));
    }

    public function testBuildAcquisitionsAndExplicitCalculationRemainIndependent(): void
    {
        $character = $this->character;
        $first = $character->getDefaultBuild();
        $second = new \App\Entity\CharacterBuild($character, 'Second');
        $second->getAbilityScore(Ability::Constitution)->setBaseValue(8);
        $class = $character->getClassLevels()->first()->getCharacterClass();
        foreach ([2, 3] as $level) $this->em->persist(new \App\Entity\CharacterClassLevelRule($class, $level, \App\Enum\LevelAdvancementChoice::AbilityScoreImprovementOrFeat));
        $feat = (new \App\Entity\Feat('build-feat', 'Build feat'))->setRequiresAbilityChoice(true)->setChosenAbilityIncrease(1)->setAllowedAbilities(Ability::Constitution);
        $character->addFeat((new \App\Entity\CharacterFeat($character, $feat))->setChosenAbility(Ability::Constitution)->setAcquiredAtLevel(1));
        $race = new \App\Entity\CharacterRace('shared-race', 'Shared race');
        $race->addAbilityModifier(new \App\Entity\RaceAbilityModifier($race, 1, Ability::Constitution));
        $character->setRace($race);
        $character->addAbilityAdjustment(new CharacterAbilityAdjustment($character, Ability::Constitution, AbilityAdjustmentOperation::Increase, 1, AbilityAdjustmentSource::Narrative, 'Shared'));
        $progression = new \App\Entity\ProgressionDefinition('shared-progression', 'Shared progression');
        $assignment = new \App\Entity\CharacterProgression($character, $progression);
        $character->addProgression($assignment);
        $feature = (new CharacterFeatureDefinition('shared-bonus', 'Shared bonus'))->configureAbilityScoreEffects([
            ['key' => 'con', 'label' => 'CON', 'ability' => 'constitution', 'value' => 1],
        ]);
        $rule = \App\Entity\CharacterFeatureRule::forProgression($feature, $progression, 2);
        $featFeature = (new CharacterFeatureDefinition('feat-bonus', 'Feat bonus'))->configureAbilityScoreEffects([
            ['key' => 'con', 'label' => 'CON', 'ability' => 'constitution', 'value' => 1],
        ]);
        $featRule = \App\Entity\CharacterFeatureRule::forFeat($featFeature, $feat);
        foreach ([$feat, $race, $progression, $assignment, $feature, $rule, $featFeature, $featRule] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $levelUp = $this->service(\App\Service\CharacterLevelUpService::class);
        $levelUp->levelUp($character, $class, advancement: \App\Dto\LevelAdvancementSelection::increaseOneAbility(Ability::Constitution));
        self::assertCount(1, $first->getAbilityAdjustments());
        self::assertCount(0, $second->getAbilityAdjustments());
        $calculator = $this->service(CharacterAbilityCalculator::class);
        $character->setActiveBuild($second);
        $this->em->flush(); // Level-up reloads the persisted active selection under its lock.
        // Base 8, racial +1, narrative +1, progression +1; no first-build feat or ASI.
        self::assertSame(11, $calculator->calculate($character, Ability::Constitution, progressionValues: ['shared-progression' => 2])->effectiveValue);
        self::assertSame(10, $calculator->calculate($character, Ability::Constitution)->effectiveValue);
        // Base 14, racial +1, narrative +1, ASI +2, feat +1 and feat feature +1.
        self::assertSame(20, $calculator->calculate($character, Ability::Constitution, build: $first)->effectiveValue);
        self::assertSame($second, $character->getActiveBuild());
        \App\Dto\CharacterFeatureReadContext::read($character, [], $this->service(\App\Service\CharacterFeatureResolver::class), function ($context) use ($calculator, $character, $first): array {
            self::assertSame(20, $calculator->calculate($character, Ability::Constitution, featureContext: $context, build: $first)->effectiveValue);
            return [];
        });
        $levelUp->levelUp($character, $class, advancement: \App\Dto\LevelAdvancementSelection::feat($feat, Ability::Constitution));
        self::assertCount(1, $second->getFeats());
        self::assertSame(1, $first->getFeats()->first()->getAcquiredAtLevel());
        self::assertSame(3, $second->getFeats()->first()->getAcquiredAtLevel());
        $this->em->flush();
        $id = $character->getId();
        $this->em->clear();
        $character = $this->em->find(Character::class, $id);
        self::assertSame(12, $calculator->calculate($character, Ability::Constitution)->effectiveValue);
        self::assertSame(20, $calculator->calculate($character, Ability::Constitution, build: $character->getDefaultBuild())->effectiveValue);
        self::assertSame(2, $character->getDefaultBuild()->getAbilityAdjustments()->first()->getAcquiredAtLevel());
        $foreign = new Character($character->getCampaign(), 'foreign-build', 'Foreign', Character::TYPE_PLAYER);
        $this->expectException(\InvalidArgumentException::class);
        $calculator->calculate($character, Ability::Constitution, build: $foreign->getDefaultBuild());
    }

    public function testExplicitNarrativeScopeCrudAndIsolation(): void
    {
        $character = $this->character;
        $first = $character->getDefaultBuild();
        $second = new \App\Entity\CharacterBuild($character, 'Other personality');
        $foreign = new Character($character->getCampaign(), 'foreign', 'Foreign', Character::TYPE_PLAYER);
        $this->em->persist($foreign);
        $this->em->flush();
        $scope = ['buildId' => $second->getId()];
        self::assertSame(201, $this->mutate('POST', payload: $this->payload('wisdom', 2))->getStatusCode());
        $common = $character->getAbilityAdjustments()->first();
        self::assertNull($common->getBuild());
        self::assertSame(201, $this->mutate('POST', payload: $this->payload('wisdom', -3), query: $scope)->getStatusCode());
        $local = $second->getAbilityAdjustments()->first();
        $localId = $local->getId();
        self::assertSame($second, $local->getBuild());
        $calculator = $this->service(CharacterAbilityCalculator::class);
        self::assertSame(16, $calculator->calculate($character, Ability::Wisdom)->effectiveValue);
        self::assertSame(9, $calculator->calculate($character, Ability::Wisdom, build: $second)->effectiveValue);
        $listed = json_decode($this->mutate('GET', query: $scope)->getContent(), true)['abilityAdjustments'];
        self::assertCount(2, $listed);
        self::assertSame([null, $second->getId()], array_column($listed, 'buildId'));
        self::assertSame(404, $this->mutate('DELETE', $localId)->getStatusCode());
        self::assertSame(404, $this->mutate('DELETE', $common->getId(), query: $scope)->getStatusCode());
        foreach (['GET', 'POST', 'PUT', 'DELETE'] as $method) {
            self::assertSame(404, $this->mutate($method, $method === 'PUT' || $method === 'DELETE' ? $localId : null,
                $this->payload('wisdom', -5), query: ['buildId' => $foreign->getDefaultBuild()->getId()])->getStatusCode());
        }
        self::assertSame(422, $this->mutate('GET', query: ['buildId' => 'invalid'])->getStatusCode());
        self::assertSame(200, $this->mutate('PUT', $localId, $this->payload('wisdom', -5), query: $scope)->getStatusCode());
        $id = $character->getId();
        $this->em->clear();
        $this->character = $character = $this->em->find(Character::class, $id);
        $second = $this->em->find(\App\Entity\CharacterBuild::class, $scope['buildId']);
        self::assertSame(7, $calculator->calculate($character, Ability::Wisdom, build: $second)->effectiveValue);
        self::assertSame(16, $calculator->calculate($character, Ability::Wisdom)->effectiveValue);
        self::assertSame(200, $this->mutate('DELETE', $localId, query: $scope)->getStatusCode());
        self::assertSame(12, $calculator->calculate($character, Ability::Wisdom, build: $second)->effectiveValue);
        self::assertSame(16, $calculator->calculate($character, Ability::Wisdom)->effectiveValue);
        self::assertSame($character->getDefaultBuild(), $character->getActiveBuild());
        $this->expectException(\InvalidArgumentException::class);
        new CharacterAbilityAdjustment($character, Ability::Wisdom, AbilityAdjustmentOperation::Increase, -1,
            AbilityAdjustmentSource::Narrative, 'Invalid owner', build: $foreign->getDefaultBuild());
    }

    public function testNarrativeScopeMigrationPreservesRowsAndEnforcesExclusiveOwners(): void
    {
        $character = $this->character;
        foreach (AbilityAdjustmentSource::cases() as $source) {
            $character->addAbilityAdjustment(new CharacterAbilityAdjustment($character, Ability::Wisdom,
                AbilityAdjustmentOperation::Increase, 1, $source, $source->value, 1));
        }
        $this->em->flush();
        $this->db->executeStatement("ALTER TABLE character_ability_adjustment ADD CONSTRAINT check_adjustment_owner CHECK ((source = 'ability-score-improvement' AND build_id IS NOT NULL AND character_id IS NULL) OR (source <> 'ability-score-improvement' AND character_id IS NOT NULL AND build_id IS NULL))");
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_ability_adjustment ORDER BY id');
        require_once dirname(__DIR__, 2).'/migrations/Version20261223030000.php';
        $migration = new \DoctrineMigrations\Version20261223030000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM character_ability_adjustment ORDER BY id'));
        $build = new \App\Entity\CharacterBuild($character, 'Scoped');
        foreach ([AbilityAdjustmentSource::Narrative, AbilityAdjustmentSource::Other] as $source) {
            $entry = new CharacterAbilityAdjustment($character, Ability::Wisdom, AbilityAdjustmentOperation::Increase, -2, $source, 'Scoped', build: $build);
            $character->addAbilityAdjustment($entry, $build);
        }
        $this->em->flush();
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM character_ability_adjustment WHERE build_id = ?', [$build->getId()]));
        foreach ([
            "UPDATE character_ability_adjustment SET character_id = NULL, build_id = NULL",
            'UPDATE character_ability_adjustment SET character_id = '.$character->getId().', build_id = '.$build->getId(),
            "UPDATE character_ability_adjustment SET build_id = NULL, character_id = ".$character->getId()." WHERE source = 'ability-score-improvement'",
        ] as $invalidSql) {
            $this->db->executeStatement('SAVEPOINT invalid_owner');
            try {
                $this->db->executeStatement($invalidSql);
                self::fail('An invalid adjustment owner was accepted.');
            } catch (\Doctrine\DBAL\Exception\DriverException $exception) {
                self::assertSame('23514', $exception->getSQLState());
            } finally {
                $this->db->executeStatement('ROLLBACK TO SAVEPOINT invalid_owner');
            }
        }
        self::assertSame([], (new \Doctrine\ORM\Tools\SchemaValidator($this->em))->validateMapping());
    }

    public function testNarrativeAdjustmentsParticipateInAsiMaximumValidation(): void
    {
        $class = $this->character->getClassLevels()->first()->getCharacterClass();
        $rule = new \App\Entity\CharacterClassLevelRule($class, 2, \App\Enum\LevelAdvancementChoice::AbilityScoreImprovementOrFeat);
        $this->em->persist($rule);
        $this->em->flush();
        $this->mutate('POST', payload: $this->payload('strength', 5));
        self::assertSame(19, $this->service(CharacterAbilityCalculator::class)->calculatePermanentValue($this->character, Ability::Strength));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('maximum');
        $this->service(\App\Service\CharacterLevelUpService::class)->levelUp($this->character, $class,
            advancement: \App\Dto\LevelAdvancementSelection::increaseOneAbility(Ability::Strength));
    }
}
