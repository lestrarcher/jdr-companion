<?php
declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterBuild, CharacterClass, CharacterClassLevel, CharacterResourceReserve, CharacterSessionState, GameSession, TrackableResourceDefinition, TrackableResourceRule, User};
use App\Enum\{Ability, HitPointGainMethod, ResourceMaximumType, ResourceRechargeType};
use App\Service\{CharacterResourceReserves, CharacterReserveNaturalMaximum, CharacterResourceResolver, ResourceReserveState};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class CharacterResourceReservesTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private Character $character;
    private TrackableResourceDefinition $definition;
    private CharacterSessionState $session;

    private function service(string $class): object { return $this->kernel->getContainer()->get('test.service_container')->get($class); }
    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->service('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        self::assertSame('jdr_companion_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        foreach (['Version20261108020000', 'Version20261108030000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            foreach ($class::statements() as $sql) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql));
        }
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        $this->recreateMigration();
        $user = (new User())->setEmail('reserves@example.invalid')->setPassword('unused');
        $campaign = new Campaign($user, 'reserves', 'Reserves');
        $this->character = new Character($campaign, 'reserve-owner', 'Owner', Character::TYPE_PLAYER);
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(14);
        $class = new CharacterClass('reserve-class', 'Reserve class', 8, 20);
        $level = new CharacterClassLevel($this->character, $class, 1, hitPointGain: 8, hitPointGainMethod: HitPointGainMethod::FirstLevel);
        $this->character->addClassLevel($level);
        $this->definition = (new TrackableResourceDefinition('reserve-power', 'Power', ResourceRechargeType::LongRest, ResourceMaximumType::AbilityModifier))
            ->setScalingAbility(Ability::Constitution);
        $rule = TrackableResourceRule::forClass($this->definition, $class, 1);
        $game = new GameSession($campaign, 'reserves', 'Reserves');
        $this->session = new CharacterSessionState($game, $this->character, [
            'resources' => [['id' => 'reserve-power', 'currentValue' => 1, 'notes' => 'keep']],
            'hitPoints' => ['current' => 7, 'temporary' => 2], 'hitDice' => [['id' => 'd8', 'current' => 0]],
        ]);
        foreach ([$user, $campaign, $this->character, $class, $level, $this->definition, $rule, $game, $this->session] as $entity) $this->em->persist($entity);
        $this->em->flush();
    }
    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear(); $this->db->close(); $this->kernel->shutdown();
    }
    private function recreateMigration(): void
    {
        $this->db->executeStatement('DROP TABLE pg_temp.character_resource_reserve_member');
        $this->db->executeStatement('DROP TABLE pg_temp.character_resource_reserve');
        $this->db->executeStatement('DROP FUNCTION IF EXISTS pg_temp.check_resource_reserve_members()');
        require_once dirname(__DIR__, 2).'/migrations/Version20270103010000.php';
        $migration = new \DoctrineMigrations\Version20270103010000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) {
            $sql = preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $query->getStatement());
            $sql = str_replace('FUNCTION check_resource_reserve_members()', 'FUNCTION pg_temp.check_resource_reserve_members()', $sql);
            $this->db->executeStatement($sql);
        }
    }
    private function synchronize(): void { $this->service(CharacterResourceReserves::class)->synchronizeSession($this->session); }
    private function counter(): array { return array_column($this->session->getState()['resources'], null, 'id')['reserve-power']; }
    private function otherBuild(int $constitution): CharacterBuild
    {
        $build = new CharacterBuild($this->character, 'Other');
        $build->getAbilityScore(Ability::Constitution)->setBaseValue($constitution);
        $this->em->persist($build); $this->em->flush();
        return $build;
    }

    public function testSharedMaximumIsIndependentOfActiveBuildAndDeltaIsCreditedOnce(): void
    {
        $this->synchronize();
        $default = $this->character->getDefaultBuild();
        $other = $this->otherBuild(18);
        $reserve = ResourceReserveState::find($this->character, $default, 'reserve-power');
        $reserve->shareWith($other);
        $this->em->flush();
        $this->synchronize();
        self::assertSame(3, $this->counter()['currentValue']); // 1 + (4 - 2)
        $this->character->setActiveBuild($other);
        $this->em->flush();
        $this->synchronize();
        self::assertSame(3, $this->counter()['currentValue']);
        self::assertSame(4, $this->service(CharacterResourceResolver::class)->resolve($this->character)['reserve-power']->getMaximum());
        $state = $this->session->getState();
        $state['resources'][0]['currentValue'] = 1;
        $this->session->setState($state); $this->em->flush();
        $this->character->setActiveBuild($default); $this->em->flush();
        $this->synchronize(); $this->synchronize();
        self::assertSame(1, $this->counter()['currentValue']);
        $revision = $this->session->getRevision();
        $this->synchronize();
        self::assertSame($revision, $this->session->getRevision());
        $default->getAbilityScore(Ability::Constitution)->setBaseValue(18); $this->em->flush();
        $this->synchronize();
        self::assertSame(1, $this->counter()['currentValue']); // second member catches up: no common increase
        $other->getAbilityScore(Ability::Constitution)->setBaseValue(20); $this->em->flush();
        $this->synchronize(); $this->synchronize();
        self::assertSame(2, $this->counter()['currentValue']); // only 4 -> 5
        self::assertSame('keep', $this->counter()['notes']);
        self::assertSame($default, $this->character->getActiveBuild());
        self::assertSame(['current' => 7, 'temporary' => 2], $this->session->getState()['hitPoints']);
        self::assertSame([['id' => 'd8', 'current' => 0]], $this->session->getState()['hitDice']);
    }

    public function testSameDefinitionDoesNotShareIndividualCounters(): void
    {
        $this->synchronize();
        $other = $this->otherBuild(18);
        $second = new CharacterResourceReserve($other, 'reserve-power', $this->definition);
        $this->em->flush(); $this->synchronize();
        self::assertSame(1, $this->counter()['currentValue']);
        $this->character->setActiveBuild($other); $this->em->flush();
        self::assertSame(4, $this->counter()['currentValue']);
        $state = $this->session->getState(); $state['resources'][0]['currentValue'] = 0;
        $this->session->setState($state); $this->em->flush();
        $this->character->setActiveBuild($this->character->getDefaultBuild()); $this->em->flush();
        $this->synchronize();
        self::assertSame(1, $this->counter()['currentValue']);
        $this->character->setActiveBuild($other); $this->em->flush(); $this->synchronize();
        self::assertSame(0, $this->counter()['currentValue']);
        self::assertFalse($second->isShared());
        $first = ResourceReserveState::find($this->character, $this->character->getDefaultBuild(), 'reserve-power');
        try { $first->shareWith($other); self::fail('Existing counters merged'); }
        catch (\DomainException) { self::assertFalse($first->isShared()); }
    }

    public function testMigrationPreservesPayloadTokensAndAssociatesOnlyDefaultBuild(): void
    {
        $id = $this->session->getId(); $token = $this->session->getAccessToken();
        $before = $this->session->getState();
        $before['resources'][] = ['id' => 'spell-slot-5', 'currentValue' => 0, 'flexibleCastingBonus' => 2, 'maximumValue' => 2];
        $before['resources'][] = ['id' => 'unknown-historical', 'currentValue' => 3, 'storedValues' => [1, 6, 8]];
        unset($before['inspiration']);
        $this->db->executeStatement('UPDATE character_session_state SET state=? WHERE id=?', [json_encode($before), $id]);
        $this->recreateMigration();
        $this->em->clear();
        $this->session = $this->em->find(CharacterSessionState::class, $id);
        $this->character = $this->session->getCharacter();
        $after = ResourceReserveState::publicState($this->session->getState()); unset($after['inspiration']);
        $byId = static fn ($rows) => array_column($rows, null, 'id');
        self::assertEquals($byId($before['resources']), $byId($after['resources']));
        self::assertSame($token, $this->session->getAccessToken());
        self::assertSame($id, $this->session->getId());
        self::assertSame(3, $this->character->getResourceReserves()->count());
        foreach ($this->character->getResourceReserves() as $reserve) {
            self::assertSame($this->character->getDefaultBuild(), $reserve->getOwnerBuild());
            self::assertCount(1, $reserve->getMembers());
        }
        $this->synchronize(); $this->synchronize();
        self::assertEquals($byId($before['resources']), $byId($this->session->getState()['resources']));
        $persisted = json_decode($this->db->fetchOne('SELECT state FROM character_session_state WHERE id=?', [$id]), true);
        self::assertArrayNotHasKey('resources', $persisted);
        self::assertCount(3, $persisted[ResourceReserveState::KEY]);
    }

    public function testRollbackCannotCreditADeltaAndRetryDoesNotCreditTwice(): void
    {
        $this->synchronize();
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(18); $this->em->flush();
        $this->db->createSavepoint('reserve_rollback');
        $this->synchronize(); self::assertSame(3, $this->counter()['currentValue']);
        $this->db->rollbackSavepoint('reserve_rollback');
        $this->em->refresh($this->session);
        self::assertSame(1, $this->counter()['currentValue']);
        $this->synchronize(); $this->synchronize();
        self::assertSame(3, $this->counter()['currentValue']);
    }

    public function testForeignBuildAndStaleProjectionAreRejected(): void
    {
        $this->synchronize();
        $otherCharacter = new Character($this->character->getCampaign(), 'foreign', 'Foreign', Character::TYPE_PLAYER);
        $reserve = ResourceReserveState::find($this->character, $this->character->getDefaultBuild(), 'reserve-power');
        try { $reserve->shareWith($otherCharacter->getDefaultBuild()); self::fail('Foreign build accepted'); }
        catch (\InvalidArgumentException) {}
        $state = $this->session->getState();
        $this->character->setActiveBuild($this->otherBuild(16));
        $this->expectException(\DomainException::class);
        $this->session->setState($state);
    }

    public function testExplicitNaturalCalculationUsesRequestedBuildWithoutSwitching(): void
    {
        $this->synchronize();
        $other = $this->otherBuild(18);
        $reserve = ResourceReserveState::find($this->character, $this->character->getDefaultBuild(), 'reserve-power');
        $reserve->shareWith($other);
        self::assertSame(4, $this->service(CharacterReserveNaturalMaximum::class)->naturalMaximum($reserve, $other, []));
        self::assertSame(2, $this->service(CharacterReserveNaturalMaximum::class)->naturalMaximum($reserve, $this->character->getDefaultBuild(), []));
        self::assertSame($this->character->getDefaultBuild(), $this->character->getActiveBuild());
    }

    public function testSqlConstraintsRejectForeignOwnersDuplicateSourcesAndIndividualSharing(): void
    {
        $this->synchronize();
        $other = $this->otherBuild(16);
        $reserve = ResourceReserveState::find($this->character, $this->character->getDefaultBuild(), 'reserve-power');
        $this->db->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
        $invalid = [
            ['INSERT INTO character_resource_reserve_member(reserve_id,build_id,character_id,resource_key) VALUES (?,?,?,?)', [$reserve->getId(), $this->character->getDefaultBuild()->getId(), $this->character->getId(), 'reserve-power']],
            ['INSERT INTO character_resource_reserve_member(reserve_id,build_id,character_id,resource_key) VALUES (?,?,?,?)', [$reserve->getId(), $other->getId(), $this->character->getId(), 'reserve-power']],
            ['UPDATE character_resource_reserve_member SET resource_key=? WHERE reserve_id=?', ['different-source', $reserve->getId()]],
            ['DELETE FROM character_resource_reserve_member WHERE reserve_id=?', [$reserve->getId()]],
        ];
        $foreign = new Character($this->character->getCampaign(), 'sql-foreign', 'Foreign', Character::TYPE_PLAYER);
        $this->em->persist($foreign); $this->em->flush();
        $invalid[] = ['INSERT INTO character_resource_reserve_member(reserve_id,build_id,character_id,resource_key) VALUES (?,?,?,?)', [$reserve->getId(), $foreign->getDefaultBuild()->getId(), $this->character->getId(), 'reserve-power']];
        foreach ($invalid as [$sql, $params]) {
            $this->db->createSavepoint('invalid_reserve');
            try { $this->db->executeStatement($sql, $params); self::fail('Invalid reserve SQL accepted'); }
            catch (\Doctrine\DBAL\Exception $exception) { self::assertNotSame('', $exception->getMessage()); }
            finally { $this->db->rollbackSavepoint('invalid_reserve'); }
        }
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM character_resource_reserve_member'));
        $this->db->executeStatement('SET CONSTRAINTS ALL DEFERRED');
        $reserve->shareWith($other); $this->em->flush();
        $this->db->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM character_resource_reserve_member'));
    }

    public function testPreChangeSnapshotInitializesMigratedBaselineAndCannotBeReplayed(): void
    {
        $service = $this->service(CharacterResourceReserves::class);
        $service->registerDefault($this->character, []);
        $before = $service->snapshot($this->character, []);
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(18);
        $this->session->setState($service->synchronize($this->character, $this->session->getState(), $before));
        $this->em->flush();
        self::assertSame(3, $this->counter()['currentValue']);
        $this->session->setState($service->synchronize($this->character, $this->session->getState(), $before));
        $this->em->flush();
        self::assertSame(3, $this->counter()['currentValue']);
    }

    public function testTemporaryBonusAndConsumedTemporaryPoolSurviveSwitchAndSynchronization(): void
    {
        $this->synchronize();
        $default = $this->character->getDefaultBuild();
        $other = $this->otherBuild(16);
        $slot = new CharacterResourceReserve($default, 'spell-slot-5', spellLevel: 5);
        $slot->shareWith($other);
        $state = $this->session->getState();
        $state['resources'][] = ['id' => 'spell-slot-5', 'currentValue' => 0, 'flexibleCastingBonus' => 2];
        $this->session->setState($state); $this->em->flush();
        $this->character->setActiveBuild($other); $this->em->flush();
        $this->synchronize(); $this->synchronize();
        $rows = array_column($this->session->getState()['resources'], null, 'id');
        self::assertSame(['id' => 'spell-slot-5', 'currentValue' => 0, 'flexibleCastingBonus' => 2], $rows['spell-slot-5']);
        self::assertSame([5 => 2], $this->service(\App\Service\CharacterSpellSlotStateService::class)->effectiveMaximums($this->character, $this->session->getState()));
    }

    public function testConcurrentStaleWriterCannotOverwriteCreditedMaximum(): void
    {
        $this->synchronize();
        $otherManager = new \Doctrine\ORM\EntityManager($this->db, $this->em->getConfiguration());
        $stale = $otherManager->find(CharacterSessionState::class, $this->session->getId());
        $old = $stale->getState();
        $this->character->getAbilityScore(Ability::Constitution)->setBaseValue(18); $this->em->flush();
        $this->synchronize();
        $old['resources'][0]['currentValue'] = 0;
        $stale->setState($old);
        try { $otherManager->flush(); self::fail('Stale reserve write accepted'); }
        catch (\Doctrine\ORM\OptimisticLockException) { self::assertTrue(true); }
        $this->em->refresh($this->session);
        self::assertSame(3, $this->counter()['currentValue']);
        $this->synchronize();
        self::assertSame(3, $this->counter()['currentValue']);
    }

    public function testPortalWriteAndRestKeepCanonicalCounterAndTemporaryBonus(): void
    {
        $this->synchronize();
        $updater = $this->service(\App\Service\PlayerCharacterStateUpdater::class);
        $state = $updater->merge($this->session, ['resources' => [['id' => 'reserve-power', 'currentValue' => 0]]]);
        $this->session->setState($state); $this->em->flush();
        $this->synchronize();
        self::assertSame(0, $this->counter()['currentValue']);
        self::assertArrayNotHasKey(ResourceReserveState::KEY, ResourceReserveState::publicState($this->session->getState()));
        $state = $this->session->getState();
        $state['resources'][] = ['id' => 'spell-slot-5', 'currentValue' => 0, 'flexibleCastingBonus' => 2];
        $this->session->setState($state); $this->em->flush();
        $this->service(\App\Service\CharacterRestService::class)->apply($this->session, \App\Entity\RestRequest::TYPE_SHORT_REST);
        $this->em->flush();
        self::assertSame(0, $this->counter()['currentValue']);
        self::assertSame(2, array_column($this->session->getState()['resources'], null, 'id')['spell-slot-5']['flexibleCastingBonus']);
        $this->service(\App\Service\CharacterRestService::class)->apply($this->session, \App\Entity\RestRequest::TYPE_LONG_REST);
        $this->em->flush();
        self::assertSame(2, $this->counter()['currentValue']);
        self::assertArrayNotHasKey('spell-slot-5', array_column($this->session->getState()['resources'], null, 'id'));
        $this->synchronize();
        self::assertArrayNotHasKey('spell-slot-5', array_column($this->session->getState()['resources'], null, 'id'));
    }

    public function testMembershipChangeRejectsStaleProjectionWithoutDeletingSharedCounter(): void
    {
        $this->synchronize();
        $other = $this->otherBuild(16);
        $this->character->setActiveBuild($other);
        $old = $this->session->getState();
        $reserve = ResourceReserveState::find($this->character, $this->character->getDefaultBuild(), 'reserve-power');
        $reserve->shareWith($other);
        try { $this->session->setState($old); self::fail('Stale membership accepted'); }
        catch (\DomainException) { self::assertSame(1, $this->counter()['currentValue']); }
    }

    public function testMigrationRefusesDuplicateCountersWithoutChangingData(): void
    {
        $state = ['resources' => [['id' => 'same', 'currentValue' => 1], ['id' => 'same', 'currentValue' => 2]], 'keep' => ['a', 'b']];
        $this->db->executeStatement('UPDATE character_session_state SET state=? WHERE id=?', [json_encode($state), $this->session->getId()]);
        $this->db->createSavepoint('invalid_migration');
        try { $this->recreateMigration(); self::fail('Duplicate counters migrated'); }
        catch (\Doctrine\DBAL\Exception $error) { self::assertStringContainsString('Duplicate historical resource counters', $error->getMessage()); }
        finally { $this->db->rollbackSavepoint('invalid_migration'); }
        self::assertSame($state, json_decode($this->db->fetchOne('SELECT state FROM character_session_state WHERE id=?', [$this->session->getId()]), true));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM character_resource_reserve'));
    }
}
