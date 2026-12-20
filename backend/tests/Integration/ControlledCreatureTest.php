<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\{ControlledCreatureAdminController, PublicControlledCreatureController};
use App\Entity\{Beast, Campaign, Character, CharacterSessionState, CharacterFeatureDefinition, ControlledCreatureGroup, GameSession, SpellDefinition, TrackableResourceDefinition, User};
use App\Repository\{BeastRepository, ControlledCreatureGroupRepository};
use App\Service\{BeastEditor, BeastSerializer, ControlledCreatureProfiles, ControlledCreatureSerializer, ControlledCreatureService, ControlledCreatureSpellProfiles, PlayerCharacterAccess};
use Doctrine\ORM\{EntityManagerInterface, Tools\SchemaTool};
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException, UnprocessableEntityHttpException};
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ControlledCreatureTest extends TestCase
{
    private \App\Kernel $kernel;
    private EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private BeastRepository $beasts;
    private ControlledCreatureService $service;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()) as $sql) {
            $sql = preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql);
            $sql = preg_replace('/^CREATE SEQUENCE /', 'CREATE TEMP SEQUENCE ', $sql);
            $this->db->executeStatement($sql);
        }
        require_once dirname(__DIR__,2).'/migrations/Version20261022220000.php';
        $migration = new \DoctrineMigrations\Version20261022220000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $query->getStatement()));
        $this->db->executeStatement('ALTER TABLE feature_spell_grant ADD enabled BOOLEAN DEFAULT TRUE, ADD casting_ability VARCHAR(10), ADD casting_rules JSONB, ADD resource_definition_id INT');
        $this->db->executeStatement('CREATE TEMP TABLE character_seen_beast (character_id INT NOT NULL, beast_id INT NOT NULL REFERENCES beast(id), PRIMARY KEY(character_id,beast_id))');
        foreach (['controlled_creature_group','controlled_creature','character','character_session_state','beast','character_seen_beast','feature_spell_grant'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid = to_regclass(?)', [$table]));
        }
        $mapping = $this->em->getClassMetadata(ControlledCreatureGroup::class);
        self::assertTrue($mapping->isVersioned);
        self::assertSame('integer',$mapping->getTypeOfField('revision'));
        $this->beasts = $this->em->getRepository(Beast::class);
        /** @var ControlledCreatureGroupRepository $groups */
        $groups = $this->em->getRepository(ControlledCreatureGroup::class);
        $spells = new ControlledCreatureSpellProfiles($this->db);
        $this->service = new ControlledCreatureService($this->em,$groups,$this->beasts,new ControlledCreatureProfiles(new BeastSerializer(),$spells),new ControlledCreatureSerializer($spells),new \App\Service\CharacterConcentration($this->em,$groups));
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear(); $this->kernel->shutdown();
    }

    private function fixture(): array
    {
        $owner = (new User())->setEmail('creatures@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner,'creatures','Test');
        $character = new Character($campaign,'hero','Héros',Character::TYPE_PLAYER);
        $other = new Character($campaign,'other','Autre',Character::TYPE_PLAYER);
        $session = (new GameSession($campaign,'live','Live'))->setStatus(GameSession::STATUS_LIVE);
        $state = new CharacterSessionState($session,$character,['hitPoints'=>['current'=>24,'temporary'=>2]]);
        $otherState = new CharacterSessionState($session,$other);
        foreach ([$owner,$campaign,$character,$other,$session,$state,$otherState] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $wolf = $this->profile('test-wolf','Loup');
        return [$state,$otherState,$wolf];
    }

    private function profile(string $slug,string $name,?User $owner=null,string $type='beast'): Beast
    {
        $beast = new Beast($slug);
        if ($owner) $beast->markCustom($owner);
        (new BeastEditor($this->em,$this->beasts))->save($beast,[
            'slug'=>$slug,'name'=>$name,'creatureType'=>$type,'challengeRating'=>'1/4',
            'statBlock'=>['armorClass'=>13,'hitPoints'=>11,'hitDice'=>'2d8+2','size'=>'Medium',
                'abilities'=>['str'=>12,'dex'=>15,'con'=>12,'int'=>3,'wis'=>12,'cha'=>6],'speed'=>['walk'=>12]],
            'naturalWeapons'=>[['name'=>'Attaque','attackType'=>'melee','attackBonus'=>4,'damageComponents'=>[['dice'=>'2d4+2','type'=>'piercing']],'description'=>'Test']],
        ]);
        return $beast;
    }

    private function payload(Beast $reference, int $quantity=3, string $kind='summon'): array
    {
        return ['requestId'=>'f51c95ca-275a-4cc7-98db-2918790c9fbb','name'=>'Groupe de test','kind'=>$kind,'sourceLabel'=>'Attribution MJ de test',
            'durationMinutes'=>60,'entries'=>[['referenceId'=>$reference->getId(),'quantity'=>$quantity]]];
    }

    private function action(array $group, string $action, array $values=[]): array
    {
        return ['revision'=>$group['revision'],'action'=>$action]+$values;
    }

    private function persistedHp(int $id): int
    {
        return (int)$this->db->fetchOne('SELECT current_hit_points FROM controlled_creature WHERE id = ?',[$id]);
    }

    public function testDashboardSummariesAndPlayerAvailabilityAreIndependent(): void
    {
        [$state,$otherState,$wolf] = $this->fixture();
        $character = $state->getCharacter();
        $other = $otherState->getCharacter();
        $groups = $this->em->getRepository(ControlledCreatureGroup::class);
        self::assertSame([], $groups->activeCreatureSummaries([]));
        self::assertSame([], $groups->activeCreatureSummaries([$character->getId(),$other->getId()]));
        $group = $this->service->createManual($character,$this->payload($wolf))['group'];
        $otherGroup = $this->service->createManual($other,$this->payload($wolf,2,'companion'))['group'];
        $ids = [$character->getId(),$other->getId()];
        $group = $this->service->actForGm($character,$group['id'],$group['creatures'][0]['id'],$this->action($group,'set-control',['control'=>'independent']));
        $group = $this->service->actForGm($character,$group['id'],$group['creatures'][1]['id'],$this->action($group,'end'));
        $otherGroup = $this->service->actForGm($other,$otherGroup['id'],$otherGroup['creatures'][0]['id'],$this->action($otherGroup,'set-presence',['presence'=>'absent']));
        $summaries = $groups->activeCreatureSummaries($ids);
        self::assertCount(2,$summaries[$character->getId()]);
        self::assertCount(2,$summaries[$other->getId()]);
        self::assertSame('independent',$summaries[$character->getId()][0]['control']);
        self::assertSame('absent',$summaries[$other->getId()][0]['presence']);
        self::assertSame(['current'=>11,'maximum'=>11,'temporary'=>0],$summaries[$character->getId()][0]['hitPoints']);
        self::assertArrayNotHasKey('profiles',$summaries[$character->getId()][0]);
        self::assertSame([$character->getId()=>$summaries[$character->getId()]],$groups->activeCreatureSummaries([$character->getId()]));
        self::assertTrue($groups->hasPlayerControlledFor($character));
        self::assertTrue($groups->hasPlayerControlledFor($other));
        $group = $this->service->actForGm($character,$group['id'],$group['creatures'][2]['id'],$this->action($group,'set-control',['control'=>'gm']));
        self::assertFalse($groups->hasPlayerControlledFor($character));
        self::assertCount(2,$groups->activeCreatureSummaries($ids)[$character->getId()]);
        $this->service->endForGm($character,$group['id'],['revision'=>$group['revision']]);
        self::assertSame([$other->getId()=>$summaries[$other->getId()]],$groups->activeCreatureSummaries($ids));
    }

    public function testSharedSnapshotIndependentIndividualsAndIdempotentCreation(): void
    {
        [$state,,$wolf] = $this->fixture();
        $character = $state->getCharacter();
        $payload = $this->payload($wolf);
        $creation = $this->service->createManual($character,$payload);
        self::assertFalse($creation['replayed']);
        $group = $creation['group'];
        self::assertCount(1,$group['profiles']);
        self::assertCount(3,$group['creatures']);
        self::assertSame(['Loup 1','Loup 2','Loup 3'],array_column($group['creatures'],'name'));
        self::assertSame('manual',$group['source']['type']);
        self::assertNull($group['concentrationId']);
        $secondId = $group['creatures'][1]['id'];
        $group = $this->service->actForPlayer($state,$group['id'],$secondId,$this->action($group,'temporary-hp',['amount'=>5]));
        $previousRevision = $group['revision'];
        $group = $this->service->actForPlayer($state,$group['id'],$secondId,$this->action($group,'damage',['amount'=>8]));
        self::assertGreaterThan($previousRevision,$group['revision']);
        self::assertSame(['current'=>8,'maximum'=>11,'temporary'=>0],$group['creatures'][1]['hitPoints']);
        self::assertSame(11,$group['creatures'][0]['hitPoints']['current']);
        self::assertSame(11,$group['creatures'][2]['hitPoints']['current']);
        $group = $this->service->actForPlayer($state,$group['id'],$secondId,$this->action($group,'heal',['amount'=>90]));
        self::assertSame(11,$group['creatures'][1]['hitPoints']['current']);
        $group = $this->service->actForPlayer($state,$group['id'],$secondId,$this->action($group,'damage',['amount'=>90]));
        self::assertSame(0,$group['creatures'][1]['hitPoints']['current']);
        self::assertSame('present',$group['creatures'][1]['presence']);
        self::assertSame(24,$state->getState()['hitPoints']['current']);
        self::assertSame(2,$state->getState()['hitPoints']['temporary']);
        $block = $wolf->getStatBlock();
        $block['hitPoints'] = 99;
        $wolf->edit($wolf->getSlug(),'Loup corrigé',$wolf->getChallengeRating(),null,$block);
        $this->em->flush();
        $stateId = $state->getId();
        $this->em->clear();
        $state = $this->em->find(CharacterSessionState::class,$stateId);
        $read = $this->service->listForPlayer($state)[0];
        self::assertSame(11,$read['profiles'][0]['statBlock']['hitPoints']);
        self::assertSame(11,$read['creatures'][1]['hitPoints']['maximum']);
        self::assertSame(0,$read['creatures'][1]['hitPoints']['current']);
        $replay = $this->service->createManual($state->getCharacter(),$payload);
        self::assertTrue($replay['replayed']);
        self::assertSame($group['id'],$replay['group']['id']);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature_group'));
        self::assertSame(3,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature'));
    }

    public function testFixedCreatureSpellsAreCapturedAndOlderGroupsGetAReadOnlyProjection(): void
    {
        [$state,,$wolf] = $this->fixture();
        $feature = new CharacterFeatureDefinition('innate-test', 'Magie innée');
        $cantrip = new SpellDefinition('innate-cantrip', 'Lumière test', 0, \App\Enum\SpellSchool::Evocation, '1 action', 'contact', '1 heure', 'Description du sort mineur.');
        $spell = new SpellDefinition('innate-spell', 'Sort limité test', 2, \App\Enum\SpellSchool::Abjuration, '1 action', 'soi', '1 minute', 'Description du sort limité.');
        $resource = new TrackableResourceDefinition('innate-uses','Utilisations', \App\Enum\ResourceRechargeType::LongRest, \App\Enum\ResourceMaximumType::Fixed, 2);
        // Official features must not serialize private spell definitions even if a malformed grant exists.
        $private = SpellDefinition::forOwner($state->getCharacter()->getCampaign()->getOwner(), 'private-innate', 'Sort privé', 0, \App\Enum\SpellSchool::Evocation, '1 action', 'soi', '1 minute', 'Privé.');
        foreach ([$feature,$cantrip,$spell,$resource,$private] as $entity) $this->em->persist($entity);
        $wolf->replaceFeatures([$feature]);
        $this->em->flush();
        $base = ['feature_id'=>$feature->getId(),'mode'=>'fixed','casting_ability'=>'WIS'];
        $this->db->insert('feature_spell_grant', $base + ['spell_id'=>$cantrip->getId()]);
        $this->db->insert('feature_spell_grant', $base + ['spell_id'=>$spell->getId(), 'resource_definition_id'=>$resource->getId(), 'casting_rules'=>json_encode(['version'=>1,'methods'=>[['kind'=>'resource','cost'=>1,'castingLevel'=>2]]])]);
        $this->db->insert('feature_spell_grant', $base + ['spell_id'=>$private->getId()]);
        $this->db->executeStatement('INSERT INTO feature_spell_grant (feature_id, mode, spell_id, enabled) VALUES (?, ?, ?, FALSE)', [$feature->getId(),'fixed',$spell->getId()]);
        $group = $this->service->createManual($state->getCharacter(),$this->payload($wolf,1))['group'];
        $spells = $group['profiles'][0]['spells'];
        self::assertSame([$cantrip->getId(),$spell->getId()],array_column($spells,'id'));
        self::assertSame(['kind'=>'at-will'],$spells[0]['usage']);
        self::assertSame(['kind'=>'limited','maximum'=>2,'recharge'=>'long-rest'],$spells[1]['usage']);
        self::assertSame('Description du sort limité.',$spells[1]['description']);
        $groupId = $group['id']; $stateId = $state->getId();
        $stored = json_decode($this->db->fetchOne('SELECT profiles FROM controlled_creature_group WHERE id=?',[$groupId]),true,512,JSON_THROW_ON_ERROR);
        // The stored spell snapshot is stable across catalogue edits.
        $this->db->executeStatement('UPDATE spell_definition SET description=? WHERE id=?',['Nouvelle description.',$spell->getId()]);
        $this->em->clear();
        $state = $this->em->find(CharacterSessionState::class,$stateId);
        self::assertSame($spells,$this->service->listForPlayer($state)[0]['profiles'][0]['spells']);
        // Older profiles lack this key: show current attached grants without changing their persisted profile.
        foreach ($stored as &$profile) unset($profile['spells']);
        unset($profile);
        $this->db->update('controlled_creature_group',['profiles'=>json_encode($stored, JSON_THROW_ON_ERROR)],['id'=>$groupId]);
        $this->em->clear();
        $state = $this->em->find(CharacterSessionState::class,$stateId);
        $legacy = $this->service->listForPlayer($state)[0]['profiles'][0];
        self::assertSame('Nouvelle description.',$legacy['spells'][1]['description']);
        self::assertSame(11,$legacy['statBlock']['hitPoints']);
        $this->db->executeStatement('UPDATE feature_spell_grant SET enabled=FALSE WHERE feature_id=?',[$feature->getId()]);
        self::assertSame([],$this->service->listForPlayer($state)[0]['profiles'][0]['spells']);
    }

    public function testMixedGroupAndIndividualDiceTotalsPreserveReferenceHistory(): void
    {
        [$state,,$wolf] = $this->fixture();
        $owl = $this->profile('test-owl','Hibou');
        $payload = $this->payload($wolf,2);
        $payload['entries'][0]['rolledHitPoints'] = [6,12];
        $payload['entries'][] = ['referenceId'=>$owl->getId(),'quantity'=>1,'name'=>'Familier','appearance'=>'Dragon féerique','personality'=>'Souvenir'];
        $group = $this->service->createManual($state->getCharacter(),$payload)['group'];
        self::assertCount(2,$group['profiles']);
        self::assertSame([8,14,11],array_map(fn($c)=>$c['hitPoints']['maximum'],$group['creatures']));
        self::assertSame('Dragon féerique',$group['creatures'][2]['appearance']);
        self::assertSame('Souvenir',$group['creatures'][2]['personality']);
        $group = $this->service->actForPlayer($state,$group['id'],$group['creatures'][0]['id'],$this->action($group,'end'));
        self::assertSame('ended',$group['creatures'][0]['presence']);
        self::assertNull($group['endedAt']);
        $group = $this->service->endForPlayer($state,$group['id'],['revision'=>$group['revision']]);
        self::assertNotNull($group['endedAt']);
        self::assertSame(['ended','ended','ended'],array_column($group['creatures'],'presence'));
        self::assertSame([],$this->service->listForPlayer($state));
        self::assertTrue($this->beasts->isReferenced($wolf->getId()));
        self::assertSame(3,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature'));
    }

    public function testPersistentCompanionAcrossSessions(): void
    {
        [$old,,$wolf] = $this->fixture();
        $group = $this->service->createManual($old->getCharacter(),$this->payload($wolf,1,'companion'))['group'];
        $id = $group['creatures'][0]['id'];
        $group = $this->service->actForPlayer($old,$group['id'],$id,$this->action($group,'rename',['name'=>'Mon familier']));
        $group = $this->service->actForPlayer($old,$group['id'],$id,$this->action($group,'set-presence',['presence'=>'absent']));
        $old->getGameSession()->setStatus(GameSession::STATUS_CLOSED);
        $session = (new GameSession($old->getCharacter()->getCampaign(),'next','Next'))->setStatus(GameSession::STATUS_LIVE);
        $new = new CharacterSessionState($session,$old->getCharacter());
        $this->em->persist($session); $this->em->persist($new); $this->em->flush();
        self::assertFalse($this->service->listForPlayer($old)[0]['creatures'][0]['canEdit']);
        $newId = $new->getId();
        $this->em->clear();
        $new = $this->em->find(CharacterSessionState::class,$newId);
        $read = $this->service->listForPlayer($new)[0];
        self::assertSame($id,$read['creatures'][0]['id']);
        self::assertSame('Mon familier',$read['creatures'][0]['name']);
        self::assertSame('absent',$read['creatures'][0]['presence']);
        $read = $this->service->actForPlayer($new,$read['id'],$id,$this->action($read,'set-presence',['presence'=>'present']));
        self::assertSame('present',$read['creatures'][0]['presence']);
        $read = $this->service->actForPlayer($new,$read['id'],$id,$this->action($read,'end'));
        self::assertNotNull($read['endedAt']);
        self::assertSame([],$this->service->listForPlayer($new));
    }

    public function testLossOfControlDoesNotEndOccurrenceAndBlocksPlayer(): void
    {
        [$state] = $this->fixture();
        $fiend = $this->profile('test-fiend','Démon',null,'fiend');
        $fiend->setImageFilename(str_repeat('b',32).'.png'); $this->em->flush();
        $group = $this->service->createManual($state->getCharacter(),$this->payload($fiend,1))['group'];
        $id = $group['creatures'][0]['id'];
        self::assertSame($fiend->getImageFilename(),$this->service->playerImage($state,$group['id'],$fiend->getId()));
        $group = $this->service->actForGm($state->getCharacter(),$group['id'],$id,$this->action($group,'set-control',['control'=>'independent']));
        self::assertSame('present',$group['creatures'][0]['presence']);
        self::assertNull($group['endedAt']);
        $visible = $this->service->listForPlayer($state)[0];
        self::assertSame([],$visible['profiles']);
        self::assertNull($visible['creatures'][0]['hitPoints']);
        self::assertNull($visible['creatures'][0]['referenceId']);
        self::assertFalse($visible['creatures'][0]['canEdit']);
        self::assertFalse($visible['canEnd']);
        try { $this->service->playerImage($state,$group['id'],$fiend->getId()); self::fail('Inaccessible image exposed'); }
        catch (NotFoundHttpException) {}
        $this->expectException(AccessDeniedHttpException::class);
        $this->service->actForPlayer($state,$group['id'],$id,$this->action($visible,'damage',['amount'=>3]));
    }

    public function testStaleGroupRevisionCannotApplyDamageTwice(): void
    {
        [$state,,$wolf] = $this->fixture();
        $group = $this->service->createManual($state->getCharacter(),$this->payload($wolf,1))['group'];
        $id = $group['creatures'][0]['id'];
        $command = $this->action($group,'damage',['amount'=>3]);
        $this->service->actForPlayer($state,$group['id'],$id,$command);
        try {
            $this->service->actForPlayer($state,$group['id'],$id,$command);
            self::fail('Stale action accepted');
        } catch (ConflictHttpException) { self::assertSame(8,$this->persistedHp($id)); }
    }

    public function testForeignGroupRejectedEvenWithExactRevision(): void
    {
        [$state,$other,$wolf] = $this->fixture();
        $group = $this->service->createManual($state->getCharacter(),$this->payload($wolf,1))['group'];
        self::assertSame([],$this->service->listForPlayer($other));
        $id = $group['creatures'][0]['id'];
        try {
            $this->service->actForPlayer($other,$group['id'],$id,$this->action($group,'damage',['amount'=>4]));
            self::fail('Foreign group modified');
        } catch (NotFoundHttpException) { self::assertSame(11,$this->persistedHp($id)); }
    }

    public function testClosedSessionCannotMutate(): void
    {
        [$state,,$wolf] = $this->fixture();
        $group = $this->service->createManual($state->getCharacter(),$this->payload($wolf,1))['group'];
        $state->getGameSession()->setStatus(GameSession::STATUS_CLOSED); $this->em->flush();
        $id = $group['creatures'][0]['id'];
        try {
            $this->service->actForPlayer($state,$group['id'],$id,$this->action($group,'damage',['amount'=>4]));
            self::fail('Closed session modified');
        } catch (ConflictHttpException) { self::assertSame(11,$this->persistedHp($id)); }
    }

    public function testForeignReferenceAndIncompleteProfilesCannotBeSelected(): void
    {
        [$state,,$wolf] = $this->fixture();
        $otherOwner = (new User())->setEmail('foreign-creatures@example.invalid')->setPassword('unused');
        $this->em->persist($otherOwner); $this->em->flush();
        $foreign = $this->profile('secret','Secret',$otherOwner);
        $incomplete = new Beast('incomplete'); $this->em->persist($incomplete); $this->em->flush();
        $options = $this->service->referenceOptions($state->getCharacter());
        self::assertSame([$wolf->getId()],array_column($options,'id'));
        try {
            $this->service->createManual($state->getCharacter(),$this->payload($foreign,1));
            self::fail('Foreign reference selected');
        } catch (NotFoundHttpException) {
            self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature_group'));
        }
    }

    public function testIncompleteReferenceRejectsWholeMixedGroup(): void
    {
        [$state,,$wolf] = $this->fixture();
        $incomplete = new Beast('incomplete'); $this->em->persist($incomplete); $this->em->flush();
        $payload = $this->payload($wolf,1);
        $payload['entries'][] = ['referenceId'=>$incomplete->getId(),'quantity'=>1];
        try {
            $this->service->createManual($state->getCharacter(),$payload);
            self::fail('Incomplete reference created');
        } catch (UnprocessableEntityHttpException) {
            self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature_group'));
            self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature'));
        }
    }

    public function testRequestIdCannotBeReusedWithDifferentCommand(): void
    {
        [$state,,$wolf] = $this->fixture();
        $payload = $this->payload($wolf,1);
        $this->service->createManual($state->getCharacter(),$payload);
        $payload['entries'][0]['quantity'] = 2;
        try {
            $this->service->createManual($state->getCharacter(),$payload);
            self::fail('Conflicting request replay accepted');
        } catch (ConflictHttpException) { self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature')); }
    }

    public function testPlayerEndpointUsesTokenAndMjEndpointChecksCampaignVoter(): void
    {
        [$state,$other,$wolf] = $this->fixture();
        $group = $this->service->createManual($state->getCharacter(),$this->payload($wolf,1))['group'];
        $public = new PublicControlledCreatureController(new PlayerCharacterAccess($this->em->getRepository(CharacterSessionState::class)),$this->service);
        $public->setContainer(new Container());
        $response = json_decode($public->list($state->getAccessToken())->getContent(),true);
        self::assertSame($group['id'],$response['groups'][0]['id']);
        self::assertSame([],json_decode($public->list($other->getAccessToken())->getContent(),true)['groups']);
        try { $public->list(str_repeat('0',64)); self::fail('Invalid link accepted'); }
        catch (NotFoundHttpException) {}
        $admin = new ControlledCreatureAdminController($this->em->getRepository(Character::class),$this->service);
        $container = new Container();
        $auth = $this->createMock(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->with('CAMPAIGN_MANAGE',$state->getCharacter()->getCampaign())->willReturn(false);
        $container->set('security.authorization_checker',$auth);
        $admin->setContainer($container);
        $this->expectException(AccessDeniedException::class);
        $admin->create($state->getCharacter()->getId(),Request::create('/','POST',content:json_encode($this->payload($wolf))));
    }

    public function testAdditiveMigrationCreatesConstraintsAndPersistsActualGroup(): void
    {
        $this->db->executeStatement('DROP TABLE pg_temp.controlled_creature');
        $this->db->executeStatement('DROP TABLE pg_temp.controlled_creature_group');
        require_once dirname(__DIR__,2).'/migrations/Version20261218230000.php';
        $migration = new \DoctrineMigrations\Version20261218230000($this->db,new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) {
            $sql = preg_replace('/^CREATE TABLE /','CREATE TEMP TABLE ',$query->getStatement());
            $this->db->executeStatement($sql,$query->getParameters(),$query->getTypes());
        }
        require_once dirname(__DIR__,2).'/migrations/Version20261219010000.php';
        $policies = new \DoctrineMigrations\Version20261219010000($this->db,new \Psr\Log\NullLogger());
        $policies->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($policies->getSql() as $query) $this->db->executeStatement($query->getStatement(),$query->getParameters(),$query->getTypes());
        // Apply the latest controlled creature schema migrations.
        foreach ([
            'Version20261220010000',
            'Version20261220140000',
            'Version20261220150000',
        ] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';

            $class = '\\DoctrineMigrations\\'.$version;
            $migration = new $class($this->db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());

            foreach ($migration->getSql() as $query) {
                $sql = $query->getStatement();

                if (!preg_match(
                    '/^(ALTER TABLE controlled_creature(?:_group)?\s|CREATE UNIQUE INDEX .* ON controlled_creature_group\s)/i',
                    $sql
                )) {
                    continue;
                }

                $this->db->executeStatement(
                    $sql,
                    $query->getParameters(),
                    $query->getTypes()
                );
            }
}
        [$state,,$wolf] = $this->fixture();
        $group = $this->service->createManual($state->getCharacter(),$this->payload($wolf,1))['group'];
        self::assertSame('manual',$group['concentrationEndPolicy']);
        self::assertSame('manual',$group['zeroHpPolicy']);
        self::assertSame(11,$this->persistedHp($group['creatures'][0]['id']));
        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->db->executeStatement('UPDATE controlled_creature SET current_hit_points = 9999 WHERE id = ?',[$group['creatures'][0]['id']]);
    }
}
