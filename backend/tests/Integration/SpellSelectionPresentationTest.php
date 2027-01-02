<?php
declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterClass, CharacterClassLevel, CharacterMagicItem, CharacterSessionState, CharacterSpellAcquisition, GameSession, MagicItem, SpellClassListEntry, SpellDefinition, SpellcastingPolicyDefinition, User};
use App\Enum\{SpellSchool, SpellcastingProgressionType};
use App\Service\{CharacterSpellPreparation, Dnd2014SpellPolicies, PlayerSpellManagement, SpellbookLibrary};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class SpellSelectionPresentationTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private \Psr\Container\ContainerInterface $container;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->container = $this->kernel->getContainer()->get('test.service_container');
        $this->em = $this->container->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($metadata) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        // Reuse the existing isolated DBAL fixture schema (no persistent migrations).
        $extra = ['feature_spell_grant', 'character_feature_spell', 'feature_choice_group', 'feature_choice_option',
            'feature_choice_grant', 'character_feature_choice', 'feature_choice_rule_gate', 'feature_choice_legacy_rule'];
        foreach (['Version20261108020000', 'Version20261108030000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            foreach ($class::statements() as $sql) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql));
        }
        foreach (['Version20261022220000', 'Version20261023001000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            $migration = new $class($this->db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $query) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $query->getStatement()));
        }
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        $this->db->executeStatement('ALTER TABLE feature_spell_grant ADD enabled BOOLEAN DEFAULT TRUE, ADD casting_ability VARCHAR(10), ADD casting_rules JSONB, ADD resource_definition_id INT, ADD managed_resource_id INT');
        \App\Tests\SpellBuildScopeSchema::install($this->db);
        foreach ([...array_map(static fn ($m) => $m->getTableName(), $metadata), ...$extra] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        }
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear(); $this->db->close(); $this->kernel->shutdown();
    }

    public function testDruidCanReadUnpreparedSpellsAndPersistPreparation(): void { $this->checkCaster('druid'); }
    public function testWizardCandidatesRemainRestrictedToTheHeldSpellbook(): void { $this->checkCaster('wizard'); }
    public function testDruidPreparationsAreIndependentBetweenBuilds(): void { $this->checkCaster('druid', true); }
    public function testWizardPreparationsUseTheRequestedBuildAcquisitions(): void { $this->checkCaster('wizard', true); }

    private function checkCaster(string $kind, bool $multiBuild = false): void
    {
        $owner = (new User())->setEmail($kind.'@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'selection', 'Selection');
        $character = new Character($campaign, 'caster', 'Caster', Character::TYPE_PLAYER);
        $class = new CharacterClass($kind, ucfirst($kind), 6, 1, SpellcastingProgressionType::Full);
        $level = new CharacterClassLevel($character, $class, 1); $character->addClassLevel($level);
        $policy = new SpellcastingPolicyDefinition($class, Dnd2014SpellPolicies::get($kind.'-2014'));
        $spell = (new SpellDefinition('fixture', 'Fixture', 1, SpellSchool::Abjuration, '1 action', '18 mètres', '1 minute', 'Description complète.'))
            ->setHigherLevels('Un dé supplémentaire.')->setRitual(true)->setConcentration(true);
        $cantrip = new SpellDefinition('minor', 'Minor', 0, SpellSchool::Evocation, '1 action', '18 mètres', 'Instantanée', 'Description du tour.');
        $game = (new GameSession($campaign, 'selection', 'Selection'))->setStatus('live');
        $session = new CharacterSessionState($game, $character, ['spellPreparationAllowed'=>true]);
        foreach ([$owner,$campaign,$character,$class,$level,$policy,$spell,$cantrip,$game,$session,
            new SpellClassListEntry($spell,$class), new SpellClassListEntry($cantrip,$class)] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $management = $this->container->get(PlayerSpellManagement::class);
        if ($kind === 'wizard') {
            $acquisition = new CharacterSpellAcquisition($character,$spell,$policy,$level,$owner,'level-history','spellbook','Fixture');
            $this->em->persist($acquisition); $this->em->flush();
            self::assertSame([], $management->view($session)['preparations'][0]['available']);
            $book = new MagicItem($campaign, 'Grimoire', null); $book->classify('spellbook', false, false);
            $owned = new CharacterMagicItem($character,$book); $character->addMagicItem($owned);
            $this->em->persist($book); $this->em->persist($owned); $this->em->flush();
            $this->container->get(SpellbookLibrary::class)->inscribe($owned,$spell); $this->em->flush();
        }
        $before = $session->getState();
        $view = $management->view($session);
        $candidate = $view['preparations'][0]['available'][0];
        self::assertSame($spell->getId(), $candidate['id']);
        self::assertSame('Description complète.', $candidate['description']);
        self::assertSame('abjuration', $candidate['school']);
        self::assertSame('Un dé supplémentaire.', $candidate['higherLevels']);
        self::assertTrue($candidate['ritual']); self::assertTrue($candidate['concentration']);
        self::assertSame([], $view['preparations'][0]['selected']);
        self::assertArrayNotHasKey('owner', $candidate);
        $historical = $management->historicalView($session);
        $minor = array_values(array_filter($historical['classes'][0]['categories'], static fn ($c) => $c['quota'] === 'cantrips'))[0];
        self::assertSame('Description du tour.', $minor['available'][0]['description']);
        self::assertSame($before, $session->getState(), 'Reading descriptions never changes preparation');
        $source = $historical['classes'][0];
        $result = $management->completeHistorical($character, $policy->getId(), [
            'choices'=>[['spellId'=>$cantrip->getId(), 'ruleId'=>$minor['ruleId']]],
            'expectedAcquisitionIds'=>$source['expectedAcquisitionIds'], 'confirmed'=>true,
        ]);
        self::assertCount(1, $result['createdAcquisitionIds']);
        $row = $this->db->fetchAssociative('SELECT * FROM character_spell_acquisition WHERE id=?', [$result['createdAcquisitionIds'][0]]);
        self::assertSame('manual-reconciliation', $row['provenance']);
        self::assertSame('cantrips', $row['quota_bucket']);
        self::assertTrue(filter_var($row['known'], FILTER_VALIDATE_BOOL));
        self::assertFalse(filter_var($row['in_spellbook'], FILTER_VALIDATE_BOOL));
        $state = $this->container->get(CharacterSpellPreparation::class)->confirm($character,
            [['policyId'=>$policy->getId(), 'spellIds'=>[$spell->getId()]]], $before);
        if ($multiBuild) {
            $a=$character->getActiveBuild();
            $b=new \App\Entity\CharacterBuild($character,'Other'); $character->addBuild($b);
            $this->em->persist($b); $this->em->flush();
            $preparation=$this->container->get(CharacterSpellPreparation::class);
            $scope=\App\Service\SpellPreparationState::class;
            $session->setState($state);
            $viewB=$management->view($session,$b);
            self::assertSame([],$viewB['preparations'][0]['selected']);
            self::assertTrue($viewB['spellPreparationAllowed']);
            if ($kind==='wizard') self::assertSame([],$viewB['preparations'][0]['available']);
            $other=new SpellDefinition('other','Other',1,SpellSchool::Evocation,'1 action','18 m','Instant','Other preparation');
            $this->em->persist($other); $this->em->persist(new SpellClassListEntry($other,$class));
            $b->getAbilityScore($kind==='wizard'?\App\Enum\Ability::Intelligence:\App\Enum\Ability::Wisdom)->setBaseValue(18);
            $this->em->flush();
            if ($kind==='wizard') {
                $this->em->persist(new CharacterSpellAcquisition($character,$other,$policy,$level,$owner,'level-history','spellbook','Other build',build:$b));
                $this->container->get(SpellbookLibrary::class)->inscribe($owned,$other); $this->em->flush();
            }
            self::assertSame(5,$management->view($session,$b)['preparations'][0]['maximum']);
            $beforeA=$scope::read($character,$state,$a);
            $state=$preparation->confirm($character,[['policyId'=>$policy->getId(),'spellIds'=>[$other->getId()]]],$state,$b);
            self::assertSame($beforeA,$scope::read($character,$state,$a));
            $session->setState($state);
            self::assertSame([$other->getId()],$management->view($session,$b)['preparations'][0]['selected']);
            self::assertNotContains($other->getId(),array_column($management->view($session,$a)['spells'],'spellId'));
            try { $preparation->update($character,$policy->getId(),[],$state,$b); self::fail('Closed preparation accepted'); }
            catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) { self::assertTrue(true); }
            $state=$scope::reopen($character,$state,$b);
            self::assertFalse($scope::read($character,$state,$a)['spellPreparationAllowed']);
            self::assertTrue($scope::read($character,$state,$b)['spellPreparationAllowed']);
            $foreign=new Character($campaign,'foreign','Foreign',Character::TYPE_PLAYER);
            foreach ([fn()=>$preparation->update($character,$policy->getId(),[],$state,$foreign->getDefaultBuild()), fn()=>$management->view($session,$foreign->getDefaultBuild())] as $call) {
                try { $call(); self::fail('Foreign build accepted'); } catch (\InvalidArgumentException) { self::assertTrue(true); }
            }
            self::assertSame($a,$character->getActiveBuild());
            self::assertArrayNotHasKey('preparedSpells',$state);
            self::assertArrayNotHasKey('spellPreparationAllowed',$state);
            $projected=$scope::project($character,$state);
            self::assertSame([$spell->getId()],$projected['preparedSpells'][$policy->getId()]);
            self::assertArrayNotHasKey($scope::KEY,$projected);
        }
        $session->setState($state); $this->em->flush();
        $id = $session->getId(); $spellId = $spell->getId(); $this->em->clear();
        $reloaded = $management->view($this->em->find(CharacterSessionState::class, $id));
        self::assertSame([$spellId], $reloaded['preparations'][0]['selected']);
        self::assertFalse($reloaded['spellPreparationAllowed']);
        $entry = array_values(array_filter($reloaded['spells'], static fn ($s) => $s['spellId'] === $spellId))[0];
        self::assertFalse($entry['known']); self::assertSame($kind === 'wizard', $entry['inSpellbook']);
    }

    private function legacySession(): CharacterSessionState
    {
        $owner=(new User())->setEmail('migration@example.invalid')->setPassword('unused');
        $campaign=new Campaign($owner,'migration','Migration');
        $character=new Character($campaign,'legacy','Legacy',Character::TYPE_PLAYER);
        $other=new \App\Entity\CharacterBuild($character,'Other'); $character->addBuild($other);
        $character->setActiveBuild($other);
        $game=new GameSession($campaign,'migration','Migration');
        $session=new CharacterSessionState($game,$character,['preparedSpells'=>['31'=>[9,7],'32'=>[]],'spellPreparationAllowed'=>false,'resources'=>[['id'=>'slots','currentValue'=>2]],'untouched'=>['history'=>'keep']]);
        foreach ([$owner,$campaign,$character,$other,$game,$session] as $entity) $this->em->persist($entity);
        $this->em->flush(); return $session;
    }

    private function migratePreparation(): void
    {
        self::assertSame('jdr_companion_test',$this->db->fetchOne('SELECT current_database()'));
        self::assertSame('t',$this->db->fetchOne("SELECT relpersistence FROM pg_class WHERE oid='character_session_state'::regclass"));
        require_once dirname(__DIR__,2).'/migrations/Version20270101010000.php';
        $migration=new \DoctrineMigrations\Version20270101010000($this->db,new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
    }

    public function testMigrationPreservesSelectionsAndTargetsDefaultInsteadOfActiveBuild(): void
    {
        $session=$this->legacySession(); $character=$session->getCharacter();
        $before=$session->getState(); $revision=$session->getRevision(); $token=$session->getAccessToken();
        $this->migratePreparation(); $this->em->refresh($session);
        $state=$session->getState();
        self::assertEquals($before,\App\Service\SpellPreparationState::project($character,$state,$character->getDefaultBuild()));
        self::assertSame($before['preparedSpells'],\App\Service\SpellPreparationState::read($character,$state,$character->getDefaultBuild())['preparedSpells']);
        self::assertSame([] ,\App\Service\SpellPreparationState::read($character,$state)['preparedSpells']);
        self::assertSame($revision+1,$session->getRevision()); self::assertSame($token,$session->getAccessToken());
        self::assertArrayNotHasKey('preparedSpells',$state);
        $this->migratePreparation(); $this->em->refresh($session);
        self::assertSame($state,$session->getState()); self::assertSame($revision+1,$session->getRevision());
    }

    public function testMigrationRefusesConflictingPreparationsWithoutLoss(): void
    {
        $session=$this->legacySession(); $state=$session->getState();
        $state['spellPreparations'][$session->getCharacter()->getDefaultBuild()->getId()]=['preparedSpells'=>['31'=>[12]],'spellPreparationAllowed'=>true];
        $session->setState($state); $this->em->flush();
        // Compare the persisted projection: setState may normalize legacy resource counters.
        $state = $session->getState();
        $this->db->createSavepoint('preparation_conflict');
        try { $this->migratePreparation(); self::fail('Conflict accepted'); }
        catch (\Doctrine\DBAL\Exception $error) { self::assertStringContainsString('Conflicting legacy',$error->getMessage()); }
        finally { $this->db->rollbackSavepoint('preparation_conflict'); }
        $this->em->refresh($session); self::assertEquals($state,$session->getState());
    }

    public function testRestsPreserveBothSelectionsAndOnlyReopenTheRequestedBuild(): void
    {
        $session=$this->legacySession(); $character=$session->getCharacter();
        $a=$character->getDefaultBuild(); $b=$character->getActiveBuild();
        $scope=\App\Service\SpellPreparationState::class;
        $state=$scope::write($character,$session->getState(),['preparedSpells'=>['31'=>[11]],'spellPreparationAllowed'=>false],$b);
        $session->setState($state);
        $rest=$this->container->get(\App\Service\CharacterRestService::class);
        $rest->apply($session,\App\Entity\RestRequest::TYPE_SHORT_REST,$a);
        foreach ([$a,$b] as $build) self::assertSame($scope::read($character,$state,$build),$scope::read($character,$session->getState(),$build));
        $rest->apply($session,\App\Entity\RestRequest::TYPE_LONG_REST,$a);
        self::assertSame($scope::read($character,$state,$b),$scope::read($character,$session->getState(),$b));
        $afterA=$scope::read($character,$session->getState(),$a);
        self::assertTrue($afterA['spellPreparationAllowed']); self::assertSame(['31'=>[9,7],'32'=>[]],$afterA['preparedSpells']);
        self::assertSame($b,$character->getActiveBuild());
        $rest->apply($session,\App\Entity\RestRequest::TYPE_LONG_REST);
        self::assertTrue($scope::read($character,$session->getState(),$b)['spellPreparationAllowed']);
        self::assertSame($afterA,$scope::read($character,$session->getState(),$a));
        $this->em->flush(); $this->em->refresh($session);
        self::assertSame(['31'=>[11]],$scope::read($character,$session->getState(),$b)['preparedSpells']);
    }
}
