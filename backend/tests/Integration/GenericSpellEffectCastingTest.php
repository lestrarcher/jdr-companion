<?php

declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterClass, CharacterClassLevel, CharacterSessionState, CharacterSpellAcquisition, GameSession, SpellDefinition, SpellcastingPolicyDefinition, User};
use App\Enum\{Ability, HitPointGainMethod, SpellSchool, SpellcastingProgressionType};
use App\Service\{CharacterSpellCastExecutor, CharacterSessionStateSerializer, CharacterProfileSerializer, CharacterRestService};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class GenericSpellEffectCastingTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private CharacterSessionState $caster;
    private CharacterSessionState $target;
    private SpellDefinition $spell;
    private string $source;
    private int $request = 0;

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
        foreach ($metadata as $mapping) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$mapping->getTableName()]));
        }
        $owner = (new User())->setEmail('generic-effect@example.invalid')->setPassword('unused')->setRoles(['ROLE_REFERENCE_ADMIN']);
        $campaign = new Campaign($owner, 'generic-effects', 'Generic effects');
        $wizard = new CharacterClass('wizard', 'Wizard', 6, 2, SpellcastingProgressionType::Full);
        $a = new Character($campaign, 'caster', 'Caster', Character::TYPE_PLAYER);
        $b = new Character($campaign, 'target', 'Target', Character::TYPE_PLAYER);
        $a->getAbilityScore(Ability::Dexterity)->setBaseValue(16);
        $b->getAbilityScore(Ability::Dexterity)->setBaseValue(16);
        $level = new CharacterClassLevel($a, $wizard, 1, null, 6, HitPointGainMethod::FirstLevel);
        $otherLevel = new CharacterClassLevel($b, $wizard, 1, null, 6, HitPointGainMethod::FirstLevel);
        $a->addClassLevel($level); $b->addClassLevel($otherLevel);
        $policy = new SpellcastingPolicyDefinition($wizard, new \App\Dto\SpellcastingPolicy('fixture-mage', 1, Ability::Intelligence, 'known',
            array_fill(0, 20, ['maxSpellLevel'=>1, 'cantrips'=>0, 'known'=>1, 'bookAdditions'=>0, 'replacements'=>0, 'preparationBase'=>null]), 'Fixture'));
        $this->spell = (new SpellDefinition('generic-ward', 'Protection de fixture', 1, SpellSchool::Abjuration, '1 action bonus', '18 metres', 'Concentration, 10 minutes', 'Fixture'))
            ->setImportKey('fixture:generic-ward')->setConcentration(true)->setTargeting('creature', false, null, null)->setComponents(true, true, true, 'Un morceau de cuir tanné');
        $acquisition = new CharacterSpellAcquisition($a, $this->spell, $policy, $level, $owner, 'manual-reconciliation', 'known', 'Fixture');
        $game = (new GameSession($campaign, 'live', 'Live'))->setStatus(GameSession::STATUS_LIVE);
        $state = ['hitPoints'=>['current'=>6, 'temporary'=>0, 'maximumAdjustment'=>0], 'resources'=>[['id'=>'spell-slot-1', 'currentValue'=>2]]];
        $this->caster = new CharacterSessionState($game, $a, $state);
        $this->target = new CharacterSessionState($game, $b, $state);
        foreach ([$owner,$campaign,$wizard,$a,$b,$level,$otherLevel,$policy,$this->spell,$acquisition,$game,$this->caster,$this->target] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->source = 'acquisition:'.$acquisition->getId();
        $this->db->commit(); // Only temporary fixtures: executor owns its transaction.
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) { while ($this->db->isTransactionActive()) $this->db->rollBack(); $this->db->close(); }
        if (isset($this->em)) $this->em->clear();
        $this->kernel->shutdown();
    }

    private function invocationRule(string $choice='player'): array
    {
        return ['kind'=>'summon','selectionMode'=>$choice,'durationMinutes'=>60,'concentrationEnd'=>'manual','zeroHp'=>'end','quantityTiers'=>[],
            'options'=>[['key'=>'choice','label'=>'Deux créatures','quantity'=>2,'maximumChallengeRating'=>'1/4','challengeRatingPerLevel'=>0,
                'creatureTypes'=>['beast'],'requiredSubtypes'=>[],'referenceSlugs'=>[]]]];
    }

    private function invocationProfile(string $slug,?string $fp,?User $owner=null): \App\Entity\Beast
    {
        $profile=new \App\Entity\Beast($slug);
        if ($owner) $profile->markCustom($owner);
        $profile->edit($slug,$slug,$fp,null,['armorClass'=>13,'hitPoints'=>11,'hitDice'=>'2d8+2',
            'abilities'=>['str'=>12,'dex'=>15,'con'=>12,'int'=>3,'wis'=>12,'cha'=>6],'speed'=>['walk'=>12]]);
        $this->em->persist($profile);
        return $profile;
    }

    public function testInvocationConfigurationUsesSpellPermissionsAndRejectsStaleRevision(): void
    {
        $owner=$this->caster->getCharacter()->getCampaign()->getOwner();
        $configuration=$this->service(\App\Service\SpellInvocationConfiguration::class);
        $id=$this->spell->getId();
        $before=$configuration->editor($id,$owner,true);
        self::assertNull($before['rule']);
        $saved=$configuration->save($id,$owner,true,['rule'=>$this->invocationRule(),'expectedFingerprint'=>$before['fingerprint']]);
        self::assertSame($this->invocationRule(),$saved['rule']);
        self::assertNotSame($before['fingerprint'],$saved['fingerprint']);
        self::assertTrue($this->service(\App\Service\SpellCatalogue::class)->get($id,$owner,true)['hasInvocationRule']);
        $visitor=(new User())->setEmail('invocation-visitor@example.invalid')->setPassword('unused');
        $this->em->persist($visitor); $this->em->flush();
        self::assertFalse($configuration->editor($id,$visitor,false)['editable']);
        try {
            $configuration->save($id,$visitor,false,['rule'=>null,'expectedFingerprint'=>$saved['fingerprint']]);
            self::fail('Official rule edited by non-admin.');
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {}
        try {
            $configuration->save($id,$owner,true,['rule'=>null,'expectedFingerprint'=>$before['fingerprint']]);
            self::fail('Stale configuration was accepted.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        self::assertSame($saved['fingerprint'],$configuration->editor($id,$owner,true)['fingerprint']);
        $removed=$configuration->save($id,$owner,true,['rule'=>null,'expectedFingerprint'=>$saved['fingerprint']]);
        self::assertNull($removed['rule']);
        self::assertFalse($this->service(\App\Service\SpellCatalogue::class)->get($id,$owner,true)['hasInvocationRule']);
    }

    public function testInvocationPreviewFiltersReferencesAndNeverConsumesTheSpell(): void
    {
        $owner=$this->caster->getCharacter()->getCampaign()->getOwner();
        $foreignOwner=(new User())->setEmail('invocation-foreign@example.invalid')->setPassword('unused');
        $this->em->persist($foreignOwner);
        $wolf=$this->invocationProfile('fixture-wolf','1/4');
        $owl=$this->invocationProfile('fixture-owl','0',$owner);
        $foreign=$this->invocationProfile('foreign-profile','0',$foreignOwner);
        $this->invocationProfile('too-high','1/2');
        $incomplete=new \App\Entity\Beast('missing-profile'); $this->em->persist($incomplete); $this->em->flush();

        $configuration=$this->service(\App\Service\SpellInvocationConfiguration::class);
        $old=$configuration->editor($this->spell->getId(),$owner,true);
        $saved=$configuration->save($this->spell->getId(),$owner,true,['rule'=>$this->invocationRule(),'expectedFingerprint'=>$old['fingerprint']]);
        $options=$this->service(\App\Service\SpellInvocationOptions::class);
        $intent=['sourceKey'=>$this->source,'method'=>'standard-slot','castingLevel'=>1];
        $dbBefore=$this->db->fetchAssociative('SELECT revision,state FROM character_session_state WHERE id=?',[$this->caster->getId()]);
        $preview=$options->preview($this->caster,$intent);
        self::assertTrue($preview['canChoose']);
        self::assertSame(2,$preview['options'][0]['quantity']);
        self::assertEqualsCanonicalizing([$wolf->getId(),$owl->getId()],array_column($preview['options'][0]['references'],'id'));
        $selection=['optionKey'=>'choice','entries'=>[['referenceId'=>$wolf->getId(),'quantity'=>1,'rolledHitPoints'=>[6]],['referenceId'=>$owl->getId(),'quantity'=>1]]];
        $valid=$options->preview($this->caster,$intent+['selection'=>$selection,'expectedFingerprint'=>$saved['fingerprint']]);
        self::assertEqualsCanonicalizing([[8],[11]],array_column($valid['selection'],'maximumHitPoints'));
        foreach ([
            array_replace($intent,['sourceKey'=>'acquisition:2147483647']),
            $intent+['selection'=>['optionKey'=>'choice','entries'=>[['referenceId'=>$foreign->getId(),'quantity'=>2]]],'expectedFingerprint'=>$saved['fingerprint']],
        ] as $bad) {
            try { $options->preview($this->caster,$bad); self::fail('Invalid preview accepted.'); }
            catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException) {}
        }
        $gmRule=$configuration->save($this->spell->getId(),$owner,true,['rule'=>$this->invocationRule('gm'),'expectedFingerprint'=>$saved['fingerprint']]);
        $hidden=$options->preview($this->caster,$intent);
        self::assertFalse($hidden['canChoose']);
        self::assertSame([],$hidden['options'][0]['references']);
        try {
            $options->preview($this->caster,$intent+['selection'=>$selection,'expectedFingerprint'=>$gmRule['fingerprint']]);
            self::fail('Player selected a GM-only option.');
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {}
        self::assertTrue($options->preview($this->caster,$intent,true)['canChoose']);
        self::assertSame($dbBefore,$this->db->fetchAssociative('SELECT revision,state FROM character_session_state WHERE id=?',[$this->caster->getId()]));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature_group'));
    }

    public function testInvocationPreviewSortsByExactFpAndIssuesScopedImageUrls(): void
    {
        $owner = $this->caster->getCharacter()->getCampaign()->getOwner();
        $foreignOwner = (new User())->setEmail('invocation-image-foreign@example.invalid')->setPassword('unused');
        $this->em->persist($foreignOwner);
        $small = $this->invocationProfile('fixture-alpha', '1/8');
        $large = $this->invocationProfile('fixture-zulu', '6');
        $equal = $this->invocationProfile('fixture-equal', '6');
        $medium = $this->invocationProfile('fixture-bravo', '1/2', $owner);
        $foreign = $this->invocationProfile('fixture-foreign', '6', $foreignOwner);
        $tooHigh = $this->invocationProfile('fixture-too-high', '7');
        foreach ([$small, $large, $equal, $medium, $foreign, $tooHigh] as $reference) {
            $reference->classify(\App\Enum\CreatureType::Fiend, ['demon']);
        }
        $large->setImageFilename(str_repeat('a',32).'.png');
        $medium->setImageFilename(str_repeat('b',32).'.png');
        $foreign->setImageFilename(str_repeat('c',32).'.png');
        $tooHigh->setImageFilename(str_repeat('d',32).'.png');
        $this->em->flush();

        $configuration = $this->service(\App\Service\SpellInvocationConfiguration::class);
        $old = $configuration->editor($this->spell->getId(), $owner, true);
        $rule = $this->invocationRule();
        $rule['options'][0]['maximumChallengeRating'] = '6';
        $rule['options'][0]['creatureTypes'] = ['fiend'];
        $rule['options'][0]['requiredSubtypes'] = ['demon'];
        $configuration->save($this->spell->getId(), $owner, true, ['rule'=>$rule, 'expectedFingerprint'=>$old['fingerprint']]);

        $beasts = $this->em->getRepository(\App\Entity\Beast::class);
        $images = new \App\Service\SpellInvocationImages($beasts, 'fixture-signing-secret');
        $options = new \App\Service\SpellInvocationOptions(
            $configuration, $this->service(\App\Service\PactInvocationAccess::class),
            $this->service(\App\Service\CharacterSpellCastCommandValidator::class),
            $beasts, $this->service(\App\Service\TemporaryEffectRestrictions::class), $images,
            $this->service(\App\Service\ControlledCreatureProfiles::class),
            $this->service(\App\Service\SpellInvocationRenewal::class),
            $this->service(\App\Service\SpellMountBond::class),
        );
        $intent = ['sourceKey'=>$this->source, 'method'=>'standard-slot', 'castingLevel'=>1];
        $preview = $options->preview($this->caster, $intent);
        $refs = $preview['options'][0]['references'];
        self::assertSame([$equal->getId(), $large->getId(), $medium->getId(), $small->getId()], array_column($refs, 'id'));
        self::assertNull($refs[0]['imageUrl']);
        self::assertNull($refs[3]['imageUrl']);
        self::assertStringStartsWith('/api/public/characters/'.$this->caster->getAccessToken().'/spells/invocation-images/', $refs[1]['imageUrl']);
        self::assertStringNotContainsString($large->getImageFilename(), $refs[1]['imageUrl']);
        self::assertNull($images->url($foreign, $this->caster, false));
        $gmRefs = $options->preview($this->caster, $intent, true)['options'][0]['references'];
        self::assertSame('/api/public/beasts/images/'.$large->getImageFilename().'/thumbnail', $gmRefs[1]['imageUrl']);

        foreach ([[$refs[1], $large], [$refs[2], $medium]] as [$ref, $reference]) {
            self::assertSame(1, preg_match('~/invocation-images/(\d+)/(\d+)/([a-f0-9]{64})/thumbnail$~', $ref['imageUrl'], $parts));
            $id = (int) $parts[1]; $expires = (int) $parts[2]; $sig = $parts[3];
            self::assertSame($reference->getId(), $id);
            self::assertSame($reference->getImageFilename(), $images->filename($this->caster, $id, $expires, $sig));
            foreach ([
                [$this->target, $id, $expires, $sig],                 // another player's token
                [$this->caster, $tooHigh->getId(), $expires, $sig],   // ineligible reference
                [$this->caster, $foreign->getId(), $expires, $sig],   // another owner's reference
                [$this->caster, $id, time()-1, $sig],                // expired
                [$this->caster, $id, $expires, str_repeat('0',64)],  // forged signature
            ] as [$state, $requestedId, $deadline, $signature]) {
                try {
                    $images->filename($state, $requestedId, $deadline, $signature);
                    self::fail('Unauthorised invocation thumbnail exposed.');
                } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {}
            }
            $reference->setImageFilename(str_repeat('e',32).'.png');
            try {
                $images->filename($this->caster, $id, $expires, $sig);
                self::fail('Old signature exposed a replacement image.');
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {}
        }
        self::assertNull((new \App\Service\SpellInvocationImages($beasts, ''))->url($large, $this->caster, false));
    }

    private function configureInvocation(string $concentrationEnd='end',string $selectionMode='player'): array
    {
        $owner=$this->caster->getCharacter()->getCampaign()->getOwner();
        $configuration=$this->service(\App\Service\SpellInvocationConfiguration::class);
        $previous=$configuration->editor($this->spell->getId(),$owner,true);
        $rule=array_replace($this->invocationRule($selectionMode),['concentrationEnd'=>$concentrationEnd]);
        return $configuration->save($this->spell->getId(),$owner,true,['rule'=>$rule,'expectedFingerprint'=>$previous['fingerprint']]);
    }

    private function summonCommand(array $config,\App\Entity\Beast $reference): array
    {
        $command=$this->command();
        unset($command['targetCharacterIds']);
        return $command+['invocation'=>['fingerprint'=>$config['fingerprint'],'selection'=>[
            'optionKey'=>'choice','entries'=>[['referenceId'=>$reference->getId(),'quantity'=>2,'rolledHitPoints'=>[6,10]]],
        ]]];
    }

    public function testShepherdPreviewAndCastAgreeAndDoNotModifyCatalogue(): void
    {
        $character = $this->caster->getCharacter();
        $druid = new CharacterClass('druid','Druide',8,2,SpellcastingProgressionType::Full);
        $subclass = new \App\Entity\CharacterSubclass($druid,'shepherd','Cercle du Berger');
        $this->em->persist($druid);
        $this->em->persist($subclass);
        // Keep the acquired wizard spell: the feature is not limited to druid spell sources.
        for ($i=1; $i<=10; ++$i) {
            $level = new CharacterClassLevel($character,$druid,$i+1,$i>=2 ? $subclass : null,5,HitPointGainMethod::Average);
            $character->addClassLevel($level);
            $this->em->persist($level);
        }
        $wolf = $this->invocationProfile('shepherd-wolf','1/4');
        $this->em->flush();
        $config = $this->configureInvocation();
        $command = $this->summonCommand($config,$wolf);
        $options = $this->service(\App\Service\SpellInvocationOptions::class);
        $intent = ['sourceKey'=>$this->source,'method'=>'standard-slot','castingLevel'=>1];
        $preview = $options->preview($this->caster,$intent+[
            'selection'=>$command['invocation']['selection'],'expectedFingerprint'=>$config['fingerprint'],
        ]);
        self::assertSame(15,$preview['options'][0]['references'][0]['hitPoints']);
        self::assertSame(['bonusHitPoints'=>4,'guardianHealing'=>5],$preview['options'][0]['references'][0]['shepherd']);
        self::assertSame([12,16],$preview['selection'][0]['maximumHitPoints']);
        $id = $this->cast($command)['cast']['invocationGroupId'];
        $group = $this->service(\App\Service\ControlledCreatureService::class)->listForPlayer($this->caster)[0];
        self::assertSame($id,$group['id']);
        self::assertSame([12,16],array_column(array_column($group['creatures'],'hitPoints'),'maximum'));
        self::assertSame(['bonusHitPoints'=>4,'guardianHealing'=>5],$group['profiles'][0]['shepherd']);
        self::assertSame(11,$wolf->getStatBlock()['hitPoints']);
        self::assertTrue($this->cast($command)['replayed']);
    }

    public function testInvocationIsAtomicAndReplayDoesNotDuplicateOrPayAgain(): void
    {
        $wolf=$this->invocationProfile('summon-wolf','1/4');
        $this->em->flush();
        self::assertFalse($this->view($this->caster)['hasControlledCreatures']);
        $config=$this->configureInvocation();
        $command=$this->summonCommand($config,$wolf);
        $missing=$command; unset($missing['invocation']);
        $this->reject($missing,'invocation_selection_required');
        $stale=$command; $stale['invocation']['fingerprint']=str_repeat('0',64);
        $this->reject($stale,'invocation_rule_changed');
        $invalid=$command; $invalid['invocation']['selection']['entries'][0]['rolledHitPoints']=[1,10];
        try { $this->cast($invalid); self::fail('Invalid physical roll accepted.'); }
        catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException) {}
        self::assertSame(2,$this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature_group'));
        $result=$this->cast($command);
        $id=$result['cast']['invocationGroupId'];
        self::assertTrue($this->view($this->caster)['hasControlledCreatures']);
        self::assertFalse($this->view($this->target)['hasControlledCreatures']);
        $group=$this->db->fetchAssociative('SELECT * FROM controlled_creature_group WHERE id=?',[$id]);
        self::assertSame('spell',$group['source_type']);
        self::assertSame($this->source,$group['source_key']);
        self::assertSame($this->caster->getCharacter()->getConcentration()['id'],$group['concentration_id']);
        self::assertSame([8,12],array_map('intval',$this->db->fetchFirstColumn('SELECT current_hit_points FROM controlled_creature WHERE creature_group_id=? ORDER BY id',[$id])));
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
        // The historical result survives rule edits, and does not consult the new configuration on replay.
        $this->configureInvocation('manual');
        $replay=$this->cast($command);
        self::assertTrue($replay['replayed']);
        self::assertSame($id,$replay['cast']['invocationGroupId']);
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature_group'));
        $different=$command; $different['invocation']['selection']['entries'][0]['rolledHitPoints']=[7,10];
        $this->reject($different,'request_id_conflict');
        $this->db->transactional(function () {
            \App\Service\PlayerCharacterAccess::lockForMutation($this->em,$this->caster);
            $this->service(\App\Service\CharacterConcentration::class)->end($this->caster);
            $this->em->flush();
        });
        self::assertNotNull($this->db->fetchOne('SELECT ended_at FROM controlled_creature_group WHERE id=?',[$id]));
        self::assertFalse($this->view($this->caster)['hasControlledCreatures']);
        self::assertSame(['ended','ended'],$this->db->fetchFirstColumn('SELECT presence FROM controlled_creature WHERE creature_group_id=? ORDER BY id',[$id]));
    }

    public function testNecromancyRenewalPreservesIndividualsAndIsReplaySafe(): void
    {
        $profile = $this->invocationProfile('fixture-zombi','1/4');
        $profile->classify(\App\Enum\CreatureType::Undead,[]);
        $this->spell->setConcentration(false);
        $this->em->flush();
        $owner = $this->caster->getCharacter()->getCampaign()->getOwner();
        $configuration = $this->service(\App\Service\SpellInvocationConfiguration::class);
        $previous = $configuration->editor($this->spell->getId(),$owner,true);
        $rule = array_replace($this->invocationRule(), ['kind'=>'controlled','durationMinutes'=>1440,'concentrationEnd'=>'none']);
        $rule['options'][0] = array_replace($rule['options'][0],['quantity'=>1,'quantityMode'=>'up-to','maximumChallengeRating'=>null,'creatureTypes'=>['undead'],'referenceSlugs'=>['fixture-zombi']]);
        $rule['options'][] = array_replace($rule['options'][0],['key'=>'renew','label'=>'Renouveler','action'=>'renew','quantity'=>4]);
        $config = $configuration->save($this->spell->getId(),$owner,true,['rule'=>$rule,'expectedFingerprint'=>$previous['fingerprint']]);
        $command = $this->command(); unset($command['targetCharacterIds']);
        $command['invocation'] = ['fingerprint'=>$config['fingerprint'],'selection'=>['optionKey'=>'choice','entries'=>[['referenceId'=>$profile->getId(),'quantity'=>1]]]];
        $created = $this->cast($command);
        $group = $created['cast']['invocationGroupId'];
        $id = (int)$this->db->fetchOne('SELECT id FROM controlled_creature WHERE creature_group_id=?',[$group]);
        $this->db->executeStatement('UPDATE controlled_creature SET name=?,current_hit_points=5 WHERE id=?',['Pépito',$id]);
        $command = $this->command(); unset($command['targetCharacterIds']);
        $command['invocation'] = ['fingerprint'=>$config['fingerprint'],'selection'=>['optionKey'=>'renew','entries'=>[],'creatureIds'=>[$id]]];
        $bad = $command; $bad['invocation']['selection']['creatureIds'] = [$id+10000];
        try { $this->cast($bad); self::fail('Foreign creature renewed.'); }
        catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException) {}
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
        $renewed = $this->cast($command);
        self::assertSame([$id],$renewed['cast']['invocationRenewedCreatureIds']);
        self::assertSame('Pépito',$this->db->fetchOne('SELECT name FROM controlled_creature WHERE id=?',[$id]));
        self::assertSame(5,(int)$this->db->fetchOne('SELECT current_hit_points FROM controlled_creature WHERE id=?',[$id]));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT control_renewal_count FROM controlled_creature WHERE id=?',[$id]));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM controlled_creature_group'));
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT control_renewal_count FROM controlled_creature WHERE id=?',[$id]));
        self::assertSame(0,$this->caster->getState()['resources'][0]['currentValue']);
    }

    public function testOptionalInvocationCanPayWithoutCreatingACreature(): void
    {
        $this->spell->setConcentration(false);
        $this->em->flush();
        $owner = $this->caster->getCharacter()->getCampaign()->getOwner();
        $configuration = $this->service(\App\Service\SpellInvocationConfiguration::class);
        $previous = $configuration->editor($this->spell->getId(),$owner,true);
        $rule = array_replace($this->invocationRule(), ['kind'=>'controlled','durationMinutes'=>null,'concentrationEnd'=>'none']);
        $rule['options'][] = array_replace($rule['options'][0],['key'=>'skip','label'=>'Aucun mort-vivant','action'=>'skip','quantity'=>0,
            'maximumChallengeRating'=>null,'creatureTypes'=>[]]);
        $config = $configuration->save($this->spell->getId(),$owner,true,['rule'=>$rule,'expectedFingerprint'=>$previous['fingerprint']]);
        $command = $this->command(); unset($command['targetCharacterIds']);
        $command['invocation'] = ['fingerprint'=>$config['fingerprint'],'selection'=>['optionKey'=>'skip','entries'=>[]]];
        self::assertTrue($this->cast($command)['cast']['invocationSkipped']);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM controlled_creature_group'));
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
    }

    public function testWeightedInvocationPreviewAndCastAgreeAndCreateOnlySelectedIndividuals(): void
    {
        $owner = $this->caster->getCharacter()->getCampaign()->getOwner();
        $tiny = $this->invocationProfile('fixture-object-tiny',null);
        $huge = $this->invocationProfile('fixture-object-huge',null);
        foreach ([[$tiny,'Tiny',20],[$huge,'Huge',80]] as [$profile,$size,$hp]) {
            $profile->classify(\App\Enum\CreatureType::Construct,[]);
            $profile->edit($profile->getSlug(),$profile->getSlug(),null,null,array_replace($profile->getStatBlock(),
                ['size'=>$size,'hitPoints'=>$hp,'hitDice'=>null]));
        }
        $this->em->flush();
        $configuration = $this->service(\App\Service\SpellInvocationConfiguration::class);
        $old = $configuration->editor($this->spell->getId(),$owner,true);
        $rule = $this->invocationRule();
        $rule['durationMinutes'] = 1; $rule['concentrationEnd'] = 'end';
        $rule['options'][0] = array_replace($rule['options'][0],[
            'quantity'=>10,'quantityMode'=>'budget','quantityPerLevel'=>2,'sizeCosts'=>['Tiny'=>1,'Huge'=>8],
            'creatureTypes'=>['construct'],'maximumChallengeRating'=>null,
            'referenceSlugs'=>[$tiny->getSlug(),$huge->getSlug()],
        ]);
        $saved = $configuration->save($this->spell->getId(),$owner,true,['rule'=>$rule,'expectedFingerprint'=>$old['fingerprint']]);
        $options = $this->service(\App\Service\SpellInvocationOptions::class);
        $intent = ['sourceKey'=>$this->source,'method'=>'standard-slot','castingLevel'=>1];
        $preview = $options->preview($this->caster,$intent);
        self::assertSame('budget',$preview['options'][0]['quantityMode']);
        self::assertSame(10,$preview['options'][0]['quantity']);
        $costs = array_column($preview['options'][0]['references'],'selectionCost','id');
        self::assertSame(1,$costs[$tiny->getId()]);
        self::assertSame(8,$costs[$huge->getId()]);
        $selection = ['optionKey'=>'choice','entries'=>[
            ['referenceId'=>$tiny->getId(),'quantity'=>3],['referenceId'=>$huge->getId(),'quantity'=>1],
        ]];
        $command = $this->command(); unset($command['targetCharacterIds']);
        $command['invocation'] = ['fingerprint'=>$saved['fingerprint'],'selection'=>$selection];
        try { $this->cast($command); self::fail('Over-budget cast accepted.'); }
        catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException) {}
        self::assertSame(2,$this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature_group'));
        $selection['entries'][0]['quantity'] = 1;
        $valid = $options->preview($this->caster,$intent+['selection'=>$selection,'expectedFingerprint'=>$saved['fingerprint']]);
        self::assertEqualsCanonicalizing([[20],[80]],array_column($valid['selection'],'maximumHitPoints'));
        $command['invocation']['selection'] = $selection;
        $result = $this->cast($command);
        $id = $result['cast']['invocationGroupId'];
        self::assertEqualsCanonicalizing([20,80],array_map('intval',$this->db->fetchFirstColumn('SELECT current_hit_points FROM controlled_creature WHERE creature_group_id=?',[$id])));
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
    }

    public function testSpiritVariantsUseServerCastingLevelAndPreserveChosenProfile(): void
    {
        $character = $this->caster->getCharacter();
        $owner = $character->getCampaign()->getOwner();
        $class = $character->getClassLevels()->first()->getCharacterClass();
        foreach ([2,3] as $number) {
            $level = new CharacterClassLevel($character,$class,$number,null,4,HitPointGainMethod::Average);
            $character->addClassLevel($level); $this->em->persist($level);
        }
        $state = $this->caster->getState();
        $state['resources'][] = ['id'=>'spell-slot-2','currentValue'=>2];
        $this->caster->setState($state);
        $scaling = ['baseLevel'=>1,'hitPointsPerLevel'=>10,'armorClassPerLevel'=>1,
            'multiattack'=>'none','useCasterAttackBonus'=>true,'useCasterSaveDc'=>true];
        $mist = $this->invocationProfile('fixture-mist',null);
        $earth = $this->invocationProfile('fixture-earth',null);
        foreach ([$mist,$earth] as $profile) {
            $profile->setSpiritScaling($scaling);
            $feature = new \App\Entity\CharacterFeatureDefinition($profile->getSlug().'-trait', 'Trait '.$profile->getSlug());
            $feature->setDescription('Capacité propre à cette variante.');
            $this->em->persist($feature);
            $profile->replaceFeatures([$feature]);
            $weapon = new \App\Entity\BeastNaturalWeapon($profile);
            $weapon->edit('Frappe','melee',0,[['dice'=>'1d6+3','type'=>'force','perLevel'=>1]],'',0);
            $profile->addNaturalWeapon($weapon);
            $this->em->persist($weapon);
        }
        $this->em->flush();
        $configuration = $this->service(\App\Service\SpellInvocationConfiguration::class);
        $old = $configuration->editor($this->spell->getId(),$owner,true);
        $rule = $this->invocationRule();
        $rule['options'][0] = array_replace($rule['options'][0],['profileMode'=>'spirit','quantity'=>1,
            'maximumChallengeRating'=>null,'referenceSlugs'=>[$mist->getSlug(),$earth->getSlug()]]);
        $saved = $configuration->save($this->spell->getId(),$owner,true,['rule'=>$rule,'expectedFingerprint'=>$old['fingerprint']]);
        $options = $this->service(\App\Service\SpellInvocationOptions::class);
        $intent = ['sourceKey'=>$this->source,'method'=>'standard-slot','castingLevel'=>2];
        $preview = $options->preview($this->caster,$intent);
        $byId = array_column($preview['options'][0]['references'],null,'id');
        self::assertCount(2,$byId);
        $selected = $byId[$earth->getId()];
        self::assertSame('Trait fixture-mist',$byId[$mist->getId()]['features'][0]['name']);
        self::assertSame('Trait fixture-earth',$selected['features'][0]['name']);
        self::assertSame(21,$selected['hitPoints']);
        self::assertSame(14,$selected['armorClass']);
        self::assertNull($selected['hitDice']);
        self::assertIsInt($selected['spirit']['spellAttackBonus']);
        self::assertIsInt($selected['spirit']['spellSaveDc']);
        self::assertSame($selected['spirit']['spellAttackBonus'],$selected['naturalWeapons'][0]['attackBonus']);
        self::assertSame('1d6+4',$selected['naturalWeapons'][0]['damageComponents'][0]['dice']);
        $command = $this->command(null,['castingLevel'=>2]);
        unset($command['targetCharacterIds']);
        $command['invocation'] = ['fingerprint'=>$saved['fingerprint'],'selection'=>[
            'optionKey'=>'choice','entries'=>[['referenceId'=>$earth->getId(),'quantity'=>1]]]];
        $result = $this->cast($command);
        $id = $result['cast']['invocationGroupId'];
        $profiles = json_decode($this->db->fetchOne('SELECT profiles FROM controlled_creature_group WHERE id=?',[$id]),true,512,JSON_THROW_ON_ERROR);
        self::assertCount(1,$profiles);
        $snapshot = $profiles[$earth->getId()];
        self::assertEquals($selected['spirit'],$snapshot['spirit']);
        self::assertSame(21,$snapshot['statBlock']['hitPoints']);
        self::assertSame('1d6+4',$snapshot['naturalWeapons'][0]['damageComponents'][0]['dice']);
        self::assertSame('Trait fixture-earth',$snapshot['features'][0]['name']);
        self::assertSame(21,(int)$this->db->fetchOne('SELECT current_hit_points FROM controlled_creature WHERE creature_group_id=?',[$id]));
        self::assertSame(11,$earth->getStatBlock()['hitPoints']);
        self::assertSame('1d6+3',$earth->getNaturalWeapons()->first()->toArray()['damageComponents'][0]['dice']);
        self::assertSame(1,$this->caster->getState()['resources'][1]['currentValue']);
    }

    public function testFamiliarPreviewReplacementRecallAndZeroHp(): void
    {
        $this->spell->setConcentration(false);
        $standard = $this->invocationProfile('familiar-owl','0');
        $standard->setFamiliarEligibility('standard');
        $chain = $this->invocationProfile('familiar-quasit','1');
        $chain->classify(\App\Enum\CreatureType::Fiend,['demon']);
        $chain->setFamiliarEligibility('chain');
        $this->invocationProfile('untagged-fixture','0');
        $this->em->flush();
        $owner = $this->caster->getCharacter()->getCampaign()->getOwner();
        $configuration = $this->service(\App\Service\SpellInvocationConfiguration::class);
        $previous = $configuration->editor($this->spell->getId(),$owner,true);
        $rule = array_replace($this->invocationRule(), ['kind'=>'familiar','durationMinutes'=>null,'concentrationEnd'=>'none']);
        $rule['options'][0] = array_replace($rule['options'][0], [
            'quantity'=>1,'maximumChallengeRating'=>null,'creatureTypes'=>['beast','fiend'],
        ]);
        $config = $configuration->save($this->spell->getId(),$owner,true,['rule'=>$rule,'expectedFingerprint'=>$previous['fingerprint']]);
        $options = $this->service(\App\Service\SpellInvocationOptions::class);
        $intent = ['sourceKey'=>$this->source,'method'=>'standard-slot','castingLevel'=>1];
        self::assertSame([$standard->getId()],array_column($options->preview($this->caster,$intent)['options'][0]['references'],'id'));
        $command = function ($reference) use ($config): array {
            $command = $this->command();
            unset($command['targetCharacterIds']);
            return $command + ['invocation'=>['fingerprint'=>$config['fingerprint'],'selection'=>[
                'optionKey'=>'choice','entries'=>[['referenceId'=>$reference->getId(),'quantity'=>1]],
            ]]];
        };
        $first = $this->cast($command($standard))['cast']['invocationGroupId'];
        $creatures = $this->service(\App\Service\ControlledCreatureService::class);
        $group = $creatures->listForPlayer($this->caster)[0];
        $id = $group['creatures'][0]['id'];
        self::assertTrue($group['creatures'][0]['canSetPresence']);
        self::assertNull($group['durationMinutes']);
        self::assertNull($group['concentrationId']);
        $absent = $creatures->actForPlayer($this->caster,$first,$id,['revision'=>$group['revision'],'action'=>'set-presence','presence'=>'absent']);
        self::assertSame('absent',$absent['creatures'][0]['presence']);
        self::assertTrue($this->view($this->caster)['hasControlledCreatures']);
        $recalled = $creatures->actForPlayer($this->caster,$first,$id,['revision'=>$absent['revision'],'action'=>'set-presence','presence'=>'present']);
        self::assertSame('present',$recalled['creatures'][0]['presence']);
        $this->reject($command($chain),'Une créature sélectionnée est indisponible ou inadmissible.');
        self::assertNull($this->db->fetchOne('SELECT ended_at FROM controlled_creature_group WHERE id=?',[$first]));
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
        // Real resolved feature (also used for normal selected Pact choices).
        $feature = new \App\Entity\CharacterFeatureDefinition('pact-of-the-chain','Pacte de la chaîne');
        $this->em->persist($feature);
        $this->em->persist(new \App\Entity\CharacterFeatureAssignment($this->caster->getCharacter(),$feature));
        $this->em->flush();
        self::assertSame([$chain->getId(),$standard->getId()],array_column($options->preview($this->caster,$intent)['options'][0]['references'],'id'));
        $secondCommand = $command($chain);
        $second = $this->cast($secondCommand)['cast']['invocationGroupId'];
        self::assertNotSame($first,$second);
        self::assertNotNull($this->db->fetchOne('SELECT ended_at FROM controlled_creature_group WHERE id=?',[$first]));
        self::assertSame('ended',$this->db->fetchOne('SELECT presence FROM controlled_creature WHERE id=?',[$id]));
        self::assertTrue($this->cast($secondCommand)['replayed']);
        self::assertSame(0,$this->caster->getState()['resources'][0]['currentValue']);
        $groups = $creatures->listForPlayer($this->caster);
        self::assertCount(1,$groups);
        $group = $groups[0];
        self::assertSame($second,$group['id']);
        $ended = $creatures->actForPlayer($this->caster,$second,$group['creatures'][0]['id'],['revision'=>$group['revision'],'action'=>'damage','amount'=>100]);
        self::assertNotNull($ended['endedAt']);
        self::assertFalse($this->view($this->caster)['hasControlledCreatures']);
    }

    public function testSteedBondSurvivesZeroHpAndRecallsSameCreatureOnlyThroughCast(): void
    {
        $mount = $this->invocationProfile('fixture-steed','1/4');
        $this->spell->setConcentration(false);
        $this->em->flush();
        $owner = $this->caster->getCharacter()->getCampaign()->getOwner();
        $configuration = $this->service(\App\Service\SpellInvocationConfiguration::class);
        $previous = $configuration->editor($this->spell->getId(),$owner,true);
        $rule = array_replace($this->invocationRule(), ['kind'=>'mount','durationMinutes'=>null,'concentrationEnd'=>'none','zeroHp'=>'manual']);
        $rule['options'][0] = array_replace($rule['options'][0],['quantity'=>1,'maximumChallengeRating'=>null,'referenceSlugs'=>['fixture-steed'],'mountType'=>'fey']);
        $config = $configuration->save($this->spell->getId(),$owner,true,['rule'=>$rule,'expectedFingerprint'=>$previous['fingerprint']]);
        $command = $this->command(); unset($command['targetCharacterIds']);
        $selection = ['optionKey'=>'choice','entries'=>[['referenceId'=>$mount->getId(),'quantity'=>1]]];
        $command['invocation'] = ['fingerprint'=>$config['fingerprint'],'selection'=>$selection];
        $groupId = $this->cast($command)['cast']['invocationGroupId'];
        $service = $this->service(\App\Service\ControlledCreatureService::class);
        $group = $service->listForPlayer($this->caster)[0];
        $id = $group['creatures'][0]['id'];
        self::assertSame('fey',$group['profiles'][0]['creatureType']);
        self::assertSame(6,$group['profiles'][0]['statBlock']['abilities']['int']);
        $group = $service->actForPlayer($this->caster,$groupId,$id,['revision'=>$group['revision'],'action'=>'rename','name'=>'Éclair']);
        $group = $service->actForPlayer($this->caster,$groupId,$id,['revision'=>$group['revision'],'action'=>'damage','amount'=>100]);
        self::assertNull($group['endedAt']);
        self::assertSame('absent',$group['creatures'][0]['presence']);
        self::assertFalse($group['creatures'][0]['canSetPresence']);
        self::assertTrue($this->view($this->caster)['hasControlledCreatures']);
        $intent=['sourceKey'=>$this->source,'method'=>'standard-slot','castingLevel'=>1];
        $preview=$this->service(\App\Service\SpellInvocationOptions::class)->preview($this->caster,$intent);
        self::assertSame('recall-mount-'.$groupId,$preview['options'][0]['key']);
        self::assertSame('Éclair',$preview['options'][0]['references'][0]['name']);
        self::assertNull($preview['options'][0]['references'][0]['hitDice']);
        $second=$this->command(); unset($second['targetCharacterIds']);
        $second['invocation']=['fingerprint'=>$config['fingerprint'],'selection'=>array_replace($selection,['optionKey'=>'recall-mount-'.$groupId])];
        $wrong=$second; $wrong['invocation']['selection']=$selection;
        $this->reject($wrong,'Le choix du destrier lié a changé. Rechargez les choix.');
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame($groupId,$this->cast($second)['cast']['invocationGroupId']);
        $group=$service->listForPlayer($this->caster)[0];
        self::assertSame($id,$group['creatures'][0]['id']);
        self::assertSame('Éclair',$group['creatures'][0]['name']);
        self::assertSame('present',$group['creatures'][0]['presence']);
        self::assertSame(11,$group['creatures'][0]['hitPoints']['current']);
        self::assertSame(0,$this->caster->getState()['resources'][0]['currentValue']);
        self::assertTrue($this->cast($second)['replayed']);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM controlled_creature_group'));
        $service->endForPlayer($this->caster,$groupId,['revision'=>$group['revision']]);
        self::assertFalse($this->view($this->caster)['hasControlledCreatures']);
    }

    public function testInvocationReleaseAndZeroHpPreserveIndependentIndividuals(): void
    {
        $wolf=$this->invocationProfile('release-wolf','1/4');
        $this->em->flush();
        $config=$this->configureInvocation('release');
        $first=$this->cast($this->summonCommand($config,$wolf))['cast']['invocationGroupId'];
        $firstConcentration=$this->caster->getCharacter()->getConcentration()['id'];
        $second=$this->cast($this->summonCommand($config,$wolf))['cast']['invocationGroupId'];
        self::assertNotSame($first,$second);
        self::assertSame(['independent','independent'],$this->db->fetchFirstColumn('SELECT control FROM controlled_creature WHERE creature_group_id=? ORDER BY id',[$first]));
        self::assertSame(['present','present'],$this->db->fetchFirstColumn('SELECT presence FROM controlled_creature WHERE creature_group_id=? ORDER BY id',[$first]));
        $service=$this->service(\App\Service\ControlledCreatureService::class);
        $groups=$service->listForPlayer($this->caster);
        self::assertFalse($groups[0]['concentrationActive']);
        self::assertTrue($this->view($this->caster)['hasControlledCreatures']);
        self::assertNull($groups[0]['creatures'][0]['hitPoints']);
        self::assertTrue($groups[1]['concentrationActive']);
        $group=$groups[1]; $creature=$group['creatures'][0];
        $damaged=$service->actForPlayer($this->caster,$second,$creature['id'],['revision'=>$group['revision'],'action'=>'damage','amount'=>100]);
        self::assertSame('ended',$damaged['creatures'][0]['presence']);
        self::assertSame('present',$damaged['creatures'][1]['presence']);
        self::assertNull($damaged['endedAt']);
        // A stale concentration stop cannot alter the new occurrence.
        $active=$this->caster->getCharacter()->getConcentration()['id'];
        $this->db->transactional(function () use ($firstConcentration) {
            \App\Service\PlayerCharacterAccess::lockForMutation($this->em,$this->caster);
            $this->service(\App\Service\CharacterConcentration::class)->end($this->caster,$firstConcentration);
            $this->em->flush();
        });
        self::assertSame($active,$this->caster->getCharacter()->getConcentration()['id']);
        $ended=$service->actForPlayer($this->caster,$second,$damaged['creatures'][1]['id'],['revision'=>$damaged['revision'],'action'=>'damage','amount'=>100]);
        self::assertNotNull($ended['endedAt']);
        self::assertNull($this->caster->getCharacter()->getConcentration());
        self::assertFalse($this->view($this->caster)['hasControlledCreatures']);
        self::assertCount(1,$service->listForGm($this->caster->getCharacter()));
    }

    public function testInvocationRollsBackWhenConcentrationPersistenceFails(): void
    {
        $wolf=$this->invocationProfile('rollback-wolf','1/4');
        $this->em->flush();
        $config=$this->configureInvocation('end');
        $before=$this->db->fetchAllAssociative('SELECT id,state,revision FROM character_session_state ORDER BY id');
        // Fail after the group, individuals, debit and receipt have been flushed.
        $this->db->executeStatement('ALTER TABLE character ADD CHECK (concentration IS NULL)');
        try { $this->cast($this->summonCommand($config,$wolf)); self::fail('Constraint must reject concentration.'); }
        catch (\Doctrine\DBAL\Exception\DriverException) {}
        self::assertSame($before,$this->db->fetchAllAssociative('SELECT id,state,revision FROM character_session_state ORDER BY id'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature_group'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM controlled_creature'));
    }

    public function testGmOnlyInvocationCannotBeSelectedByPlayer(): void
    {
        $wolf=$this->invocationProfile('gm-wolf','1/4');
        $this->em->flush();
        $config=$this->configureInvocation('manual','gm');
        $command=$this->summonCommand($config,$wolf);
        $this->reject($command,'invocation_gm_selection_required');
        $result=$this->service(CharacterSpellCastExecutor::class)->execute($this->caster,$command,true);
        self::assertGreaterThan(0,$result['cast']['invocationGroupId']);
        self::assertSame(1,$this->caster->getState()['resources'][0]['currentValue']);
    }

    public function testInvocationRuleMigrationIsAdditive(): void
    {
        $id=$this->spell->getId();
        $name=$this->db->fetchOne('SELECT name FROM spell_definition WHERE id=?',[$id]);
        $this->db->executeStatement('ALTER TABLE spell_definition DROP invocation_rule');
        require_once dirname(__DIR__,2).'/migrations/Version20261219000000.php';
        $migration=new \DoctrineMigrations\Version20261219000000($this->db,new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        self::assertSame($name,$this->db->fetchOne('SELECT name FROM spell_definition WHERE id=?',[$id]));
        self::assertNull($this->db->fetchOne('SELECT invocation_rule FROM spell_definition WHERE id=?',[$id]));
    }

    public function testGenericEffectImporterDryRunApplyAndPreservation(): void
    {
        $importer = new \App\Service\SpellEffect2014Importer($this->db, $this->service(\App\Service\TemporaryEffectCatalogue::class));
        $entry = ['spellImportKey'=>'fixture:generic-ward','name'=>'Fixture','application'=>'on-cast','maximumTargets'=>1,'additionalTargetsPerLevel'=>0,'informationalBenefits'=>['Protection.'],'modifiers'=>[],'endOnShortRest'=>false,'endOnLongRest'=>false];
        $document = ['schemaVersion'=>1,'edition'=>'2014','effects'=>[$entry]];
        $count = (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition');
        self::assertSame(0, $importer->run($document)['applied']);
        self::assertSame($count, (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition'));
        $invalid = $document;
        $invalid['effects'][] = array_replace($entry, ['spellImportKey'=>'fixture:missing']);
        self::assertNotEmpty($importer->run($invalid, true)['errors']);
        self::assertSame($count, (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition'));
        $invalid['effects'] = [array_replace($entry, ['maximumTargets'=>2])];
        self::assertNotEmpty($importer->run($invalid, true)['errors']);
        $invalid['effects'] = [array_replace($entry, ['modifiers'=>[['key'=>'bad','type'=>'unknown']]])];
        self::assertNotEmpty($importer->run($invalid, true)['errors']);
        $invalid['effects'] = [array_replace($entry, ['application'=>'conditional'])];
        self::assertNotEmpty($importer->run($invalid, true)['review']);
        self::assertSame(1, $importer->run($document, true)['applied']);
        self::assertSame(['fixture:generic-ward'], $importer->run($document, true)['preserved']);
        $this->db->executeStatement('UPDATE temporary_effect_definition SET enabled=false WHERE spell_id=?', [$this->spell->getId()]);
        self::assertSame(0, $importer->run($document, true)['applied']);
        self::assertSame($count+1, (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition'));
    }

    public function testImporterAcceptsPersonalSpellOnlyWithOneRecipient(): void
    {
        $this->spell->setTargeting('self', false, null, null);
        $this->em->flush();
        $importer = new \App\Service\SpellEffect2014Importer($this->db, $this->service(\App\Service\TemporaryEffectCatalogue::class));
        $entry = ['spellImportKey'=>'fixture:generic-ward','name'=>'Fixture','application'=>'on-cast','maximumTargets'=>1,'additionalTargetsPerLevel'=>0,'informationalBenefits'=>['Protection.'],'modifiers'=>[],'endOnShortRest'=>false,'endOnLongRest'=>false];
        $document = ['schemaVersion'=>1,'edition'=>'2014','effects'=>[$entry]];
        foreach (['maximumTargets'=>2,'additionalTargetsPerLevel'=>1] as $field=>$value) {
            $invalid = $document;
            $invalid['effects'][0][$field] = $value;
            self::assertNotEmpty($importer->run($invalid, true)['errors']);
        }
        self::assertSame(1, $importer->run($document, true)['applied']);
        self::assertSame('self', $this->service(\App\Service\TemporaryEffectCatalogue::class)->forSpell('fixture:generic-ward')->target);
    }

    public function testImporterVersionsWithoutChangingOccurrencesAndRejectsDriftAtomically(): void
    {
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $importer = new \App\Service\SpellEffect2014Importer($this->db, $catalogue);
        $entry = ['spellImportKey'=>'fixture:generic-ward','name'=>'Fixture','application'=>'on-cast','maximumTargets'=>1,'additionalTargetsPerLevel'=>0,'informationalBenefits'=>['Protection.'],'modifiers'=>[['key'=>'armor','type'=>'armor-class-bonus','value'=>2]],'endOnShortRest'=>false,'endOnLongRest'=>false];
        $document = ['schemaVersion'=>1,'edition'=>'2014','effects'=>[$entry]];
        self::assertSame(1, $importer->run($document, true)['applied']);
        $this->cast($this->command());
        $old = $this->db->fetchAssociative('SELECT effect_key, version, payload FROM temporary_effect_definition WHERE spell_id=?', [$this->spell->getId()]);
        $occurrences = $this->db->fetchAllAssociative('SELECT * FROM character_active_effect');
        $entry['expectedDefinition'] = json_decode($old['payload'], true, 512, JSON_THROW_ON_ERROR);
        $entry['modifiers'][0]['value'] = 3;
        $document['effects'] = [$entry];
        self::assertSame(['fixture:generic-ward'], $importer->run($document)['planned']);
        self::assertSame(1, $catalogue->forSpell('fixture:generic-ward')->version);
        self::assertSame(1, $importer->run($document, true)['applied']);
        self::assertSame(2, $catalogue->forSpell('fixture:generic-ward')->version);
        self::assertSame(15, $this->armor($this->target)); // The active occurrence still uses v1 (+2).
        self::assertSame($old, $this->db->fetchAssociative('SELECT effect_key, version, payload FROM temporary_effect_definition WHERE spell_id=? AND version=1', [$this->spell->getId()]));
        self::assertSame($occurrences, $this->db->fetchAllAssociative('SELECT * FROM character_active_effect'));
        self::assertSame(0, $importer->run($document, true)['applied']);
        $document['effects'][0]['modifiers'][0]['value'] = 4;
        self::assertNotEmpty($importer->run($document, true)['errors']);
        self::assertSame(2, $catalogue->forSpell('fixture:generic-ward')->version);
        $document['effects'][0]['expectedDefinition'] = json_decode($this->db->fetchOne('SELECT payload FROM temporary_effect_definition WHERE version=2'), true, 512, JSON_THROW_ON_ERROR);
        $document['effects'][] = array_replace($entry, ['spellImportKey'=>'missing']);
        self::assertNotEmpty($importer->run($document, true)['errors']);
        self::assertSame(2, $catalogue->forSpell('fixture:generic-ward')->version);
        $document['effects'] = [$document['effects'][0]];
        $this->db->executeStatement('UPDATE temporary_effect_definition SET enabled=false WHERE version=2');
        self::assertNotEmpty($importer->run($document, true)['errors']);
        self::assertSame(2, (int)$this->db->fetchOne('SELECT count(*) FROM temporary_effect_definition'));
    }

    public static function officialCantrips(): iterable
    {
        foreach (['amis','assistance','resistance','gourdin-magique','flammes'] as $slug) yield $slug => [$slug];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('officialCantrips')]
    public function testOfficialCantripEffectsConsumeNoSlots(string $slug): void
    {
        $old = $this->em->getRepository(CharacterSpellAcquisition::class)->findOneBy(['spell'=>$this->spell]);
        $policy = $old->getPolicyDefinition();
        $level = $old->getClassLevel();
        $this->em->remove($old);
        $this->em->flush();
        $self = in_array($slug, ['amis','gourdin-magique','flammes'], true);
        $this->spell = (new SpellDefinition($slug, $slug, 0, SpellSchool::Transmutation, '1 action', $self ? 'personnelle' : 'contact', '1 minute', 'Cantrip fixture'))
            ->setImportKey('aidedd-2014:'.$slug)->setTargeting($self ? 'self' : 'creature', false, null, null)->setConcentration(in_array($slug, ['amis','assistance','resistance'], true));
        $this->em->persist($this->spell);
        $acquisition = new CharacterSpellAcquisition($this->caster->getCharacter(), $this->spell, $policy, $level, $this->caster->getCharacter()->getCampaign()->getOwner(), 'manual-reconciliation', 'cantrips', 'Cantrip fixture');
        $this->em->persist($acquisition);
        $state = $this->caster->getState();
        $state['resources'][0]['currentValue'] = 0;
        $this->caster->setState($state);
        $this->em->flush();
        $this->source = 'acquisition:'.$acquisition->getId();
        $document = json_decode(file_get_contents(__DIR__.'/../../data/reference/dnd-2014-spell-effects.json'), true, 512, JSON_THROW_ON_ERROR);
        $document['effects'] = array_values(array_filter($document['effects'], static fn ($e) => $e['spellImportKey'] === 'aidedd-2014:'.$slug));
        $importer = new \App\Service\SpellEffect2014Importer($this->db, $this->service(\App\Service\TemporaryEffectCatalogue::class));
        self::assertSame(1, $importer->run($document, true)['applied']);
        $command = $this->command($self ? $this->caster : $this->target, ['method'=>'cantrip','castingLevel'=>0]);
        $result = $this->cast($command);
        self::assertSame(0, $result['cast']['cost']);
        self::assertNull($result['cast']['poolSlug']);
        self::assertSame($state['resources'], $this->caster->getState()['resources']);
        self::assertSame(1, $this->effects());
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame(1, $this->effects());
        self::assertSame($state['resources'], $this->caster->getState()['resources']);
    }

    private function command(?CharacterSessionState $target = null, array $overrides = []): array
    {
        return array_replace(['revision'=>$this->caster->getRevision(), 'requestId'=>sprintf('22222222-2222-4222-8222-%012d', ++$this->request),
            'sourceKey'=>$this->source, 'method'=>'standard-slot', 'castingLevel'=>1,
            'targetCharacterIds'=>[($target ?? $this->target)->getCharacter()->getId()]], $overrides);
    }

    private function cast(array $command): array { return $this->service(CharacterSpellCastExecutor::class)->execute($this->caster, $command); }
    private function view(CharacterSessionState $state): array { return $this->service(CharacterSessionStateSerializer::class)->serialize($state); }
    private function effects(): int { return (int)$this->db->fetchOne('SELECT count(*) FROM character_active_effect'); }

    private function request(array $data): \Symfony\Component\HttpFoundation\Request
    {
        return \Symfony\Component\HttpFoundation\Request::create('/', 'POST', server: ['CONTENT_TYPE'=>'application/json'], content: json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** Exercise the same controller operations as the editor, without seeding a runtime definition. */
    private function configureEffect(?array $modifiers = null, array $information = []): array
    {
        $actor = $this->caster->getCharacter()->getCampaign()->getOwner();
        $this->service('security.token_storage')->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($actor, 'main', $actor->getRoles()));
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        self::assertNull($catalogue->forSpell($this->spell->getImportKey()));
        $created = $controller->create('official', $this->request(['name'=>'Protection configurable']), $this->db);
        self::assertSame(201, $created->getStatusCode());
        $draft = json_decode($created->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $draft['version']);
        self::assertFalse($draft['enabled']);
        $payload = $draft['definition'];
        $payload['modifiers'] = $modifiers ?? [['key'=>'armor-bonus', 'type'=>'armor-class-bonus', 'value'=>2]];
        $payload['informationalBenefits'] = $information;
        $payload['endOnShortRest'] = $payload['endOnLongRest'] = false;
        $saved = $controller->saveDraft('official', $draft['key'], $this->request(['expectedVersion'=>1, 'enabled'=>false, 'definition'=>$payload]), $this->db);
        $configured = json_decode($saved->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $configured['version']);
        $history = $this->db->fetchAllAssociative('SELECT version, payload FROM temporary_effect_definition WHERE effect_key=? ORDER BY version', [$draft['key']]);
        $response = $controller->associateSpell($draft['key'], $this->request(['spellId'=>$this->spell->getId(), 'expectedVersion'=>2, 'maximumTargets'=>1, 'additionalTargetsPerLevel'=>0]), $this->db, $catalogue);
        $linked = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(3, $linked['version']);
        self::assertTrue($linked['enabled']);
        self::assertSame('spell', $linked['sourceType']);
        self::assertSame($this->spell->getId(), $linked['sourceId']);
        self::assertSame($history, $this->db->fetchAllAssociative('SELECT version, payload FROM temporary_effect_definition WHERE effect_key=? AND version<3 ORDER BY version', [$draft['key']]));
        self::assertSame($payload['modifiers'], $linked['definition']['modifiers']);
        self::assertSame($this->spell->isConcentration(), $linked['definition']['concentration']);
        self::assertFalse($linked['definition']['endOnShortRest']);
        self::assertFalse($linked['definition']['endOnLongRest']);
        self::assertSame($this->spell->isConcentration() ? 'coexist' : 'reject', $linked['definition']['stackingPolicy']);
        self::assertSame(3, $catalogue->forSpell($this->spell->getImportKey())->version);
        $directory = $this->service(\App\Service\PlayerSpellDirectory::class)->forCharacter($this->caster->getCharacter(), $this->caster->getState());
        self::assertSame($linked['key'], $directory[0]['temporaryEffect']['key']);
        self::assertSame(1, $directory[0]['temporaryEffect']['targeting']['maximumTargets']);
        self::assertSame(0, $directory[0]['temporaryEffect']['targeting']['additionalTargetsPerLevel']);
        return $linked;
    }

    private function armor(CharacterSessionState $state): int
    {
        return $this->view($state)['character']['armorClass']['value'];
    }

    private function stop(CharacterSessionState $caster): void
    {
        $id = $caster->getCharacter()->getConcentration()['id'];
        $this->service(\App\Controller\CharacterConcentrationController::class)->player($caster->getAccessToken(), $id, $this->service(\App\Service\PlayerCharacterAccess::class));
        self::assertNull($caster->getCharacter()->getConcentration());
    }

    public static function recipients(): array { return [[true], [false]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('recipients')]
    public function testEditorToCastingOnSelfOrAnotherCharacter(bool $self): void
    {
        $linked = $this->configureEffect();
        $recipient = $self ? $this->caster : $this->target;
        $other = $self ? $this->target : $this->caster;
        $permanent = $this->service(CharacterProfileSerializer::class)->serialize($recipient->getCharacter())['armorClass'];
        $command = $this->command($recipient);
        $this->cast($command);
        self::assertSame(15, $this->armor($recipient));
        self::assertSame(13, $this->armor($other));
        self::assertSame($permanent, $this->service(CharacterProfileSerializer::class)->serialize($recipient->getCharacter())['armorClass']);
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(2, $this->target->getState()['resources'][0]['currentValue']);
        self::assertSame($this->spell->getId(), $this->caster->getCharacter()->getConcentration()['spellId']);
        self::assertNull($this->target->getCharacter()->getConcentration());
        $effect = $this->view($recipient)['activeEffects'][0];
        self::assertSame($linked['key'], $effect['type']);
        self::assertSame(3, $effect['definitionVersion']);
        self::assertSame($this->caster->getCharacter()->getId(), $effect['sourceCharacter']['id']);
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame(1, $this->effects());
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
        $this->stop($this->caster);
        self::assertSame(13, $this->armor($recipient));
        self::assertSame(0, $this->effects());
        self::assertSame(3, (int)$this->db->fetchOne('SELECT COUNT(*) FROM temporary_effect_definition'));
    }

    public function testPersonalSpellAppliesWithoutRecipientAndRejectsAnotherCharacter(): void
    {
        $this->spell->setTargeting('self', false, null, null);
        $this->em->flush();
        $linked = $this->configureEffect();
        self::assertSame('self', $linked['definition']['target']);
        try {
            $this->cast($this->command($this->target));
            self::fail('A personal spell cannot target another character.');
        } catch (HttpExceptionInterface $error) {
            self::assertSame(422, $error->getStatusCode());
        }
        self::assertSame(2, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(0, $this->effects());
        $command = $this->command();
        unset($command['targetCharacterIds']);
        $this->cast($command);
        self::assertSame(15, $this->armor($this->caster));
        self::assertSame(13, $this->armor($this->target));
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame($this->spell->getId(), $this->caster->getCharacter()->getConcentration()['spellId']);
        self::assertTrue($this->cast($command)['replayed']);
        $this->stop($this->caster);
        self::assertSame(0, $this->effects());
    }

    public function testAnotherConcentrationSpellRemovesTheRemoteBonus(): void
    {
        $this->configureEffect();
        $this->cast($this->command());
        $old = $this->caster->getCharacter()->getConcentration()['id'];
        $previous = $this->em->find(CharacterSpellAcquisition::class, (int)substr($this->source, strlen('acquisition:')));
        $spell = (new SpellDefinition('another-concentration', 'Autre concentration', 1, SpellSchool::Divination, '1 action', 'soi', '1 minute', 'Fixture'))->setConcentration(true);
        $acquisition = new CharacterSpellAcquisition($this->caster->getCharacter(), $spell, $previous->getPolicyDefinition(), $previous->getClassLevel(), $this->caster->getCharacter()->getCampaign()->getOwner(), 'manual-reconciliation', 'known', 'Fixture');
        $this->em->remove($previous);
        $this->em->persist($spell); $this->em->persist($acquisition); $this->em->flush();
        $this->source = 'acquisition:'.$acquisition->getId();
        $command = $this->command(); unset($command['targetCharacterIds']);
        $this->cast($command);
        self::assertSame(13, $this->armor($this->target));
        self::assertSame(0, $this->effects());
        self::assertSame(0, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame($spell->getId(), $this->caster->getCharacter()->getConcentration()['spellId']);
        self::assertNotSame($old, $this->caster->getCharacter()->getConcentration()['id']);
    }

    public static function terminationOrders(): array { return [[true], [false]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('terminationOrders')]
    public function testTwoRealCastsNeverStackAndConcentrationsEndIndependently(bool $oldestFirst): void
    {
        $this->configureEffect();
        $previous = $this->em->find(CharacterSpellAcquisition::class, (int)substr($this->source, strlen('acquisition:')));
        $second = new CharacterSpellAcquisition($this->target->getCharacter(), $this->spell, $previous->getPolicyDefinition(), $this->target->getCharacter()->getClassLevels()->first(), $this->target->getCharacter()->getCampaign()->getOwner(), 'manual-reconciliation', 'known', 'Fixture');
        $this->em->persist($second); $this->em->flush();
        $this->cast($this->command());
        $command = $this->command($this->target, ['revision'=>$this->target->getRevision(), 'sourceKey'=>'acquisition:'.$second->getId()]);
        $this->service(CharacterSpellCastExecutor::class)->execute($this->target, $command);
        self::assertSame(2, $this->effects());
        self::assertSame(15, $this->armor($this->target));
        self::assertSame(13, $this->armor($this->caster));
        self::assertCount(1, $this->view($this->target)['activeEffectModifiers']['excluded']);
        foreach ([$this->caster, $this->target] as $caster) {
            self::assertSame(1, $caster->getState()['resources'][0]['currentValue']);
            self::assertCount(1, $caster->getCharacter()->getConcentration()['effectIds']);
        }
        $first = $oldestFirst ? $this->caster : $this->target;
        $last = $oldestFirst ? $this->target : $this->caster;
        $remaining = $last->getCharacter()->getConcentration();
        $this->stop($first);
        self::assertSame($remaining, $last->getCharacter()->getConcentration());
        self::assertSame(1, $this->effects());
        self::assertSame(15, $this->armor($this->target));
        $this->stop($last);
        self::assertSame(0, $this->effects());
        self::assertSame(13, $this->armor($this->target));
    }

    public function testEmptyRecipientsSpendSlotAndKeepConcentrationWithoutEffects(): void
    {
        $this->configureEffect();
        $command = $this->command(null, ['targetCharacterIds'=>[]]);
        $this->cast($command);
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(0, $this->effects());
        self::assertSame($this->spell->getId(), $this->caster->getCharacter()->getConcentration()['spellId']);
        self::assertSame([], $this->caster->getCharacter()->getConcentration()['effectIds']);
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
        $this->stop($this->caster);
        self::assertNull($this->caster->getCharacter()->getConcentration());
    }

    public function testUpcastingStillAllowsOnlyOneTargetAndInvalidTargetsSpendNothing(): void
    {
        $this->configureEffect();
        $character = $this->caster->getCharacter();
        $class = $character->getClassLevels()->first()->getCharacterClass();
        foreach ([2, 3] as $number) {
            $level = new CharacterClassLevel($character, $class, $number, null, 4, HitPointGainMethod::Average);
            $character->addClassLevel($level); $this->em->persist($level);
        }
        $state = $this->caster->getState();
        $state['resources'][] = ['id'=>'spell-slot-2', 'currentValue'=>2];
        $this->caster->setState($state); $this->em->flush();
        $this->reject($this->command(null, ['castingLevel'=>2, 'targetCharacterIds'=>[$character->getId(), $this->target->getCharacter()->getId()]]), 'invalid_spell_targets');
        $this->reject($this->command(null, ['targetCharacterIds'=>[2147483647]]), 'invalid_spell_target');
        $this->reject($this->command(null, ['targetCharacterIds'=>[$character->getId(), $character->getId()]]), 'duplicate_targets');
        $this->target->setParticipating(false); $this->em->flush();
        $this->reject($this->command(), 'invalid_spell_target');
        $this->target->setParticipating(true);
        $otherSession = new GameSession($character->getCampaign(), 'elsewhere', 'Elsewhere');
        $outsider = new Character($character->getCampaign(), 'outsider', 'Outsider', Character::TYPE_PLAYER);
        $outsideState = new CharacterSessionState($otherSession, $outsider, $state);
        foreach ([$otherSession, $outsider, $outsideState] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->reject($this->command(null, ['targetCharacterIds'=>[$outsider->getId()]]), 'invalid_spell_target');
        $this->cast($this->command(null, ['castingLevel'=>2]));
        self::assertSame(2, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(1, $this->caster->getState()['resources'][1]['currentValue']);
        self::assertSame(15, $this->armor($this->target));
        self::assertSame(1, $this->effects());
    }

    public function testBeneficiaryRestsDoNotRemoveAnEffectMaintainedByAnotherCaster(): void
    {
        $this->configureEffect();
        $this->cast($this->command());
        $concentration = $this->caster->getCharacter()->getConcentration();
        foreach (['short-rest', 'long-rest'] as $rest) {
            $this->em->wrapInTransaction(fn () => $this->service(CharacterRestService::class)->apply($this->target, $rest));
            self::assertSame(15, $this->armor($this->target));
            self::assertSame($concentration, $this->caster->getCharacter()->getConcentration());
        }
        // Existing concentration lifecycle still ends concentration when the caster rests.
        $this->em->wrapInTransaction(fn () => $this->service(CharacterRestService::class)->apply($this->caster, 'short-rest'));
        self::assertSame(13, $this->armor($this->target));
    }

    public function testDissociationAndReassociationPreserveActiveOccurrencesAndHistoricalPayloads(): void
    {
        $linked = $this->configureEffect();
        $this->cast($this->command());
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $historical = $catalogue->get($linked['key'], 3);
        $concentration = $this->caster->getCharacter()->getConcentration();
        $effects = $this->db->fetchAllAssociative('SELECT * FROM character_active_effect ORDER BY id');
        $payloads = $this->db->fetchAllAssociative('SELECT version, payload, spell_id FROM temporary_effect_definition ORDER BY version');
        $response = $controller->dissociateSpell($linked['key'], $this->request(['spellId'=>$this->spell->getId(), 'expectedVersion'=>3]), $this->db, $catalogue);
        $detached = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(4, $detached['version']);
        self::assertSame('standalone', $detached['sourceType']);
        self::assertTrue($detached['hasLinkedHistory']);
        self::assertFalse($detached['enabled']);
        self::assertNull($catalogue->forSpell($this->spell->getImportKey()));
        self::assertEquals($historical, $catalogue->get($linked['key'], 3));
        self::assertSame($payloads, $this->db->fetchAllAssociative('SELECT version, payload, spell_id FROM temporary_effect_definition WHERE version<=3 ORDER BY version'));
        self::assertSame($effects, $this->db->fetchAllAssociative('SELECT * FROM character_active_effect ORDER BY id'));
        self::assertSame($concentration, $this->caster->getCharacter()->getConcentration());
        self::assertSame(15, $this->armor($this->target));
        $library = json_decode($controller->list('official', $this->db)->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('standalone', $library['items'][0]['sourceType']);
        self::assertNull($library['items'][0]['sourceId']);
        $directory = $this->service(\App\Service\PlayerSpellDirectory::class)->forCharacter($this->caster->getCharacter(), $this->caster->getState());
        self::assertArrayNotHasKey('temporaryEffect', $directory[0]);
        $response = $controller->associateSpell($linked['key'], $this->request(['spellId'=>$this->spell->getId(), 'expectedVersion'=>4, 'maximumTargets'=>1, 'additionalTargetsPerLevel'=>0]), $this->db, $catalogue);
        $relinked = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(5, $relinked['version']);
        self::assertSame(5, $catalogue->forSpell($this->spell->getImportKey())->version);
        self::assertSame(3, $this->view($this->target)['activeEffects'][0]['definitionVersion']);
        $library = json_decode($controller->list('official', $this->db)->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $library['items']);
        self::assertSame('spell', $library['items'][0]['sourceType']);
        self::assertSame($this->spell->getId(), $library['items'][0]['sourceId']);
        self::assertSame($this->spell->getName(), $library['items'][0]['sourceName']);
        self::assertSame(5, $library['items'][0]['version']);
        $this->stop($this->caster);
        self::assertSame(13, $this->armor($this->target));
        $this->cast($this->command());
        self::assertSame(5, $this->view($this->target)['activeEffects'][0]['definitionVersion']);
        self::assertSame(15, $this->armor($this->target));
    }

    public function testRelationRejectsStaleVersionsCompetingAssociationsAndNonAdministrators(): void
    {
        $linked = $this->configureEffect();
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $before = $this->db->fetchAllAssociative('SELECT * FROM temporary_effect_definition ORDER BY id');
        foreach ([['spellId'=>$this->spell->getId(), 'expectedVersion'=>2], ['spellId'=>2147483647, 'expectedVersion'=>3]] as $data) {
            try { $controller->dissociateSpell($linked['key'], $this->request($data), $this->db, $catalogue); self::fail('Stale association accepted'); }
            catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
            self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM temporary_effect_definition ORDER BY id'));
        }
        $other = json_decode($controller->create('official', $this->request(['name'=>'Competing effect']), $this->db)->getContent(), true);
        $data = ['spellId'=>$this->spell->getId(), 'expectedVersion'=>1, 'maximumTargets'=>1, 'additionalTargetsPerLevel'=>0];
        try { $controller->associateSpell($other['key'], $this->request($data), $this->db, $catalogue); self::fail('Second association accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        $actor = (new User())->setEmail('non-admin@example.invalid')->setPassword('unused');
        $this->em->persist($actor); $this->em->flush();
        $this->service('security.token_storage')->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($actor, 'main', $actor->getRoles()));
        foreach (['associateSpell', 'dissociateSpell', 'saveSpellTargeting'] as $method) {
            try { $controller->$method($linked['key'], $this->request($data), $this->db, $catalogue); self::fail('Non-admin accepted'); }
            catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {}
        }
        self::assertSame(3, $catalogue->forSpell($this->spell->getImportKey())->version);
    }

    public function testAStaleDetachCannotRemoveTheReassociatedVersionAndDraftDeletionRemainsProtected(): void
    {
        $linked = $this->configureEffect();
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $data = ['spellId'=>$this->spell->getId(), 'expectedVersion'=>3];
        $controller->dissociateSpell($linked['key'], $this->request($data), $this->db, $catalogue);
        $delete = \Symfony\Component\HttpFoundation\Request::create('/?expectedVersion=4', 'DELETE');
        try { $controller->deleteDraft('official', $linked['key'], $delete, $this->db); self::fail('History deleted'); }
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        $controller->associateSpell($linked['key'], $this->request(array_replace($data, ['expectedVersion'=>4, 'maximumTargets'=>1, 'additionalTargetsPerLevel'=>0])), $this->db, $catalogue);
        try { $controller->dissociateSpell($linked['key'], $this->request($data), $this->db, $catalogue); self::fail('New relation removed by stale request'); }
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        self::assertSame(5, $catalogue->forSpell($this->spell->getImportKey())->version);
        self::assertSame(5, (int)$this->db->fetchOne('SELECT COUNT(*) FROM temporary_effect_definition'));
    }

    public function testDefinitionsLinkedSinceTheirFirstVersionCanAlsoBeReassociated(): void
    {
        $actor = $this->caster->getCharacter()->getCampaign()->getOwner();
        $this->service('security.token_storage')->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($actor, 'main', $actor->getRoles()));
        $payload = ['key'=>'legacy-ward', 'version'=>1, 'name'=>'Legacy ward', 'sourceType'=>'spell', 'sourceKey'=>$this->spell->getImportKey(),
            'target'=>'character', 'durationLabel'=>'10 minutes', 'stackingGroup'=>'legacy-ward', 'stackingPolicy'=>'coexist',
            'manualRemoval'=>true, 'endOnShortRest'=>false, 'endOnLongRest'=>false, 'concentration'=>true, 'equipmentConditions'=>[],
            'modifiers'=>[['key'=>'armor', 'type'=>'armor-class-bonus', 'value'=>2]],
            'spellApplication'=>['importKey'=>$this->spell->getImportKey(), 'baseLevel'=>1, 'maximumTargets'=>1, 'additionalTargetsPerLevel'=>0]];
        $this->em->persist(new \App\Entity\TemporaryEffectDefinition($payload, $this->spell, null, true)); $this->em->flush();
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $controller->dissociateSpell('legacy-ward', $this->request(['spellId'=>$this->spell->getId(), 'expectedVersion'=>1]), $this->db, $catalogue);
        self::assertNull($catalogue->forSpell($this->spell->getImportKey()));
        $controller->associateSpell('legacy-ward', $this->request(['spellId'=>$this->spell->getId(), 'expectedVersion'=>2, 'maximumTargets'=>1, 'additionalTargetsPerLevel'=>0]), $this->db, $catalogue);
        self::assertSame(3, $catalogue->forSpell($this->spell->getImportKey())->version);
        self::assertSame(1, $catalogue->get('legacy-ward', 1)->version);
        self::assertEquals($payload, json_decode($this->db->fetchOne("SELECT payload FROM temporary_effect_definition WHERE effect_key='legacy-ward' AND version=1"), true));
    }

    public function testInformativeDraftAssociationCastingAndManualRemoval(): void
    {
        $this->spell->setConcentration(false)->setDuration('1 minute');
        $this->em->flush();
        $information = ["Protection descriptive.\nUne seconde ligne.", 'Les zones restent applicables.'];
        $linked = $this->configureEffect([], $information);
        self::assertSame($information, $linked['definition']['informationalBenefits']);
        $this->cast($this->command());
        $effect = $this->view($this->target)['activeEffects'][0];
        self::assertSame($information, $effect['informationalBenefits']);
        self::assertSame([], $effect['contributions']);
        self::assertSame([], $effect['benefits']);
        self::assertSame(13, $this->armor($this->target));
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertNull($this->caster->getCharacter()->getConcentration());
        $this->service(\App\Controller\PublicCharacterActiveEffectController::class)->remove($this->target->getAccessToken(), $effect['id'], $this->service(\App\Service\PlayerCharacterAccess::class), $this->service(\App\Service\CharacterActiveEffectService::class), $this->service(CharacterSessionStateSerializer::class), $this->em);
        self::assertSame(0, $this->effects());
    }

    public function testEmptyDraftRemainsSaveableButCannotBeAssociated(): void
    {
        $actor = $this->caster->getCharacter()->getCampaign()->getOwner();
        $this->service('security.token_storage')->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($actor, 'main', $actor->getRoles()));
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $draft = json_decode($controller->create('official', $this->request(['name'=>'Empty fixture']), $this->db)->getContent(), true);
        $controller->saveDraft('official', $draft['key'], $this->request(['expectedVersion'=>1, 'enabled'=>false, 'definition'=>$draft['definition']]), $this->db);
        try { $controller->associateSpell($draft['key'], $this->request(['spellId'=>$this->spell->getId(), 'expectedVersion'=>2, 'maximumTargets'=>1, 'additionalTargetsPerLevel'=>0]), $this->db, $catalogue); self::fail('Empty effect activated'); }
        catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        self::assertNull($catalogue->forSpell($this->spell->getImportKey()));
        self::assertSame(2, (int)$this->db->fetchOne('SELECT COUNT(*) FROM temporary_effect_definition'));
    }

    public function testEditingAssociatedHybridPreservesHistoryAndChangesOnlyFutureCasts(): void
    {
        $linked = $this->configureEffect(null, ['Ancien bénéfice']);
        $this->cast($this->command());
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $history = $this->db->fetchAllAssociative('SELECT version, payload, spell_id FROM temporary_effect_definition ORDER BY version');
        $payload = $linked['definition'];
        $payload['name'] = 'Protection révisée';
        $payload['modifiers'][0]['value'] = 3;
        $payload['informationalBenefits'] = ['Nouveau bénéfice'];
        $payload['equipmentConditions'] = ['no-shield'];
        $payload['manualEndConditions'] = ['Sur décision du bénéficiaire'];
        $updated = json_decode($controller->saveSpell($linked['key'], $this->request(['expectedVersion'=>3, 'definition'=>$payload]), $this->db, $catalogue)->getContent(), true);
        self::assertSame(4, $updated['version']);
        self::assertSame($linked['key'], $updated['key']);
        self::assertSame($linked['sourceId'], $updated['sourceId']);
        self::assertTrue($updated['enabled']);
        self::assertSame($history, $this->db->fetchAllAssociative('SELECT version, payload, spell_id FROM temporary_effect_definition WHERE version<=3 ORDER BY version'));
        self::assertSame([4], array_map('intval', $this->db->fetchFirstColumn('SELECT version FROM temporary_effect_definition WHERE enabled=true')));
        self::assertSame(15, $this->armor($this->target));
        self::assertSame(['Ancien bénéfice'], $this->view($this->target)['activeEffects'][0]['informationalBenefits']);
        self::assertSame(3, $this->view($this->target)['activeEffects'][0]['definitionVersion']);
        $this->stop($this->caster);
        $this->cast($this->command());
        self::assertSame(16, $this->armor($this->target));
        self::assertSame(4, $this->view($this->target)['activeEffects'][0]['definitionVersion']);
        self::assertSame(['Nouveau bénéfice'], $this->view($this->target)['activeEffects'][0]['informationalBenefits']);
    }

    public function testAssociatedEditsRejectStaleUnauthorizedEmptyAndInheritedChanges(): void
    {
        $linked = $this->configureEffect();
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $before = $this->db->fetchAllAssociative('SELECT * FROM temporary_effect_definition ORDER BY id');
        $changes = ['durationLabel'=>'99 heures', 'sourceKey'=>'another', 'sourceType'=>'standalone', 'target'=>'self', 'concentration'=>false, 'stackingPolicy'=>'reject', 'activation'=>['type'=>'bonus_action'], 'spellApplication'=>array_replace($linked['definition']['spellApplication'], ['maximumTargets'=>2]), 'modifiers'=>[], 'informationalBenefits'=>[' ']];
        foreach ($changes as $field=>$value) {
            try { $controller->saveSpell($linked['key'], $this->request(['expectedVersion'=>3, 'definition'=>array_replace($linked['definition'], [$field=>$value])]), $this->db, $catalogue); self::fail('Invalid change accepted: '.$field); }
            catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        }
        try { $controller->saveSpell($linked['key'], $this->request(['expectedVersion'=>2, 'definition'=>$linked['definition']]), $this->db, $catalogue); self::fail('Stale edit accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        try { $controller->saveSpell($linked['key'], $this->request(['expectedVersion'=>3, 'definition'=>$linked['definition'], 'enabled'=>false]), $this->db, $catalogue); self::fail('Manual deactivation accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        $actor = (new User())->setEmail('non-admin-edit@example.invalid')->setPassword('unused');
        $this->service('security.token_storage')->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($actor, 'main', $actor->getRoles()));
        try { $controller->saveSpell($linked['key'], $this->request(['expectedVersion'=>3, 'definition'=>$linked['definition']]), $this->db, $catalogue); self::fail('Non-admin edit accepted'); }
        catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {}
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM temporary_effect_definition ORDER BY id'));
    }

    public function testSavingDisabledAssociatedDefinitionDoesNotActivateIt(): void
    {
        $linked = $this->configureEffect();
        // Isolated fixture only: no activation toggle is exposed by the editor.
        $this->db->executeStatement('UPDATE temporary_effect_definition SET enabled=false WHERE effect_key=?', [$linked['key']]);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $updated = json_decode($this->service(\App\Controller\TemporaryEffectLibraryController::class)->saveSpell($linked['key'], $this->request(['expectedVersion'=>3, 'definition'=>$linked['definition']]), $this->db, $catalogue)->getContent(), true);
        self::assertFalse($updated['enabled']);
        self::assertNull($catalogue->forSpell($this->spell->getImportKey()));
        self::assertSame(3, $catalogue->get($linked['key'], 3)->version);
    }

    public function testTargetingEditsPreserveVersionsAndDriveLevelTwoUpcasting(): void
    {
        $this->spell->setLevel(2)->setTargeting('creature', false, 'slot', 3);
        $character = $this->caster->getCharacter();
        $previous = $this->em->find(CharacterSpellAcquisition::class, (int)substr($this->source, strlen('acquisition:')));
        $class = $previous->getPolicyDefinition()->getCharacterClass();
        for ($number=2; $number<=5; ++$number) {
            $level = new CharacterClassLevel($character, $class, $number, null, 4, HitPointGainMethod::Average);
            $character->addClassLevel($level); $this->em->persist($level);
        }
        $policy = new SpellcastingPolicyDefinition($class, new \App\Dto\SpellcastingPolicy('fixture-mage', 2, Ability::Intelligence, 'known',
            array_fill(0, 20, ['maxSpellLevel'=>3, 'cantrips'=>0, 'known'=>1, 'bookAdditions'=>0, 'replacements'=>0, 'preparationBase'=>null]), 'Fixture'));
        $acquisition = new CharacterSpellAcquisition($character, $this->spell, $policy, $previous->getClassLevel(), $character->getCampaign()->getOwner(), 'manual-reconciliation', 'known', 'Fixture');
        $this->em->remove($previous); $this->em->persist($policy); $this->em->persist($acquisition);
        $state = $this->caster->getState(); $state['resources'] = [['id'=>'spell-slot-2', 'currentValue'=>3], ['id'=>'spell-slot-3', 'currentValue'=>2]];
        $this->caster->setState($state); $this->em->flush(); $this->source = 'acquisition:'.$acquisition->getId();
        $linked = $this->configureEffect([], [str_repeat('Texte descriptif. ', 40)."\n\nFin."]);
        $this->cast($this->command(null, ['castingLevel'=>2]));
        $effects = $this->db->fetchAllAssociative('SELECT * FROM character_active_effect');
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $catalogue = $this->service(\App\Service\TemporaryEffectCatalogue::class);
        $data = ['spellId'=>$this->spell->getId(), 'expectedVersion'=>3, 'maximumTargets'=>1, 'additionalTargetsPerLevel'=>1];
        $updated = json_decode($controller->saveSpellTargeting($linked['key'], $this->request($data), $this->db, $catalogue)->getContent(), true);
        self::assertSame(4, $updated['version']);
        self::assertSame($linked['sourceId'], $updated['sourceId']);
        self::assertSame($effects, $this->db->fetchAllAssociative('SELECT * FROM character_active_effect'));
        self::assertSame(0, $catalogue->get($linked['key'], 3)->spellApplication['additionalTargetsPerLevel']);
        self::assertSame(1, $catalogue->forSpell($this->spell->getImportKey())->spellApplication['additionalTargetsPerLevel']);
        $ids = [$character->getId(), $this->target->getCharacter()->getId()];
        $this->reject($this->command(null, ['castingLevel'=>2, 'targetCharacterIds'=>$ids]), 'invalid_spell_targets');
        $this->cast($this->command(null, ['castingLevel'=>3, 'targetCharacterIds'=>$ids]));
        self::assertSame(2, $this->effects());
        self::assertSame(4, $this->view($this->target)['activeEffects'][0]['definitionVersion']);
        self::assertSame(1, $this->caster->getState()['resources'][1]['currentValue']);
        $before = $this->db->fetchAllAssociative('SELECT * FROM temporary_effect_definition ORDER BY id');
        foreach ([$data, array_replace($data, ['expectedVersion'=>4, 'spellId'=>999999])] as $stale) {
            try { $controller->saveSpellTargeting($linked['key'], $this->request($stale), $this->db, $catalogue); self::fail('Stale targeting accepted'); }
            catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        }
        foreach ([['maximumTargets'=>2], ['additionalTargetsPerLevel'=>2], ['maximumTargets'=>0], ['additionalTargetsPerLevel'=>-1], ['additionalTargetsPerLevel'=>1.5]] as $invalid) {
            try { $controller->saveSpellTargeting($linked['key'], $this->request(array_replace($data, ['expectedVersion'=>4], $invalid)), $this->db, $catalogue); self::fail('Invalid targeting accepted'); }
            catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        }
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM temporary_effect_definition ORDER BY id'));
        $this->spell->setTargeting('creature', true); $this->em->flush();
        $controller->saveSpellTargeting($linked['key'], $this->request(array_replace($data, ['expectedVersion'=>4, 'maximumTargets'=>2, 'additionalTargetsPerLevel'=>0])), $this->db, $catalogue);
        self::assertSame(2, $catalogue->forSpell($this->spell->getImportKey())->spellApplication['maximumTargets']);
        self::assertSame(4, $this->view($this->target)['activeEffects'][0]['definitionVersion']);
    }

    public function testVisualEditsOfAcquiredSpellAndActiveEffectNeverChangeMechanics(): void
    {
        $entry = $this->configureEffect();
        $this->cast($this->command());
        $before = $this->view($this->target);
        $payloads = $this->db->fetchAllAssociative('SELECT version,payload FROM temporary_effect_definition WHERE effect_key=? ORDER BY version', [$entry['key']]);
        $icon = (int)$this->db->fetchOne("INSERT INTO reference_icon (name,category,filename,sha256) VALUES ('Fixture','spell',?,?) RETURNING id", [str_repeat('a',64).'.png',str_repeat('a',64)]);
        $owner = $this->caster->getCharacter()->getCampaign()->getOwner();
        $spells = new \App\Service\SpellCatalogue($this->db);
        self::assertSame($icon, $spells->patch($this->spell->getId(), ['iconId'=>$icon], $owner, true)['iconId']);
        try { $spells->patch($this->spell->getId(), ['level'=>2], $owner, true); self::fail('Acquired mechanics must remain locked'); }
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        $expected = $before;
        $expected['activeEffects'][0]['iconUrl'] =
            '/api/reference/icons/image/'.str_repeat('a', 64).'.png';

        $visuals = new \App\Service\ReferenceIconLibrary($this->db);
        $controller = $this->service(\App\Controller\TemporaryEffectLibraryController::class);
        $controller->saveIcon('official', $entry['key'], $this->request(['iconId'=>$icon,'expectedIconId'=>null,'expectedVersion'=>3]), $this->db, $visuals);
        self::assertSame($payloads, $this->db->fetchAllAssociative('SELECT version,payload FROM temporary_effect_definition WHERE effect_key=? ORDER BY version', [$entry['key']]));
        self::assertSame($expected, $this->view($this->target));
        self::assertSame('effect', $visuals->effects([$entry['key']])[$entry['key'].':3']['iconSource']);
        $controller->saveIcon('official', $entry['key'], $this->request(['iconId'=>null,'expectedIconId'=>$icon,'expectedVersion'=>3]), $this->db, $visuals);
        self::assertSame('spell', $visuals->effects([$entry['key']])[$entry['key'].':3']['iconSource']);
        self::assertSame($expected, $this->view($this->target));
    }

    private function reject(array $command, string $reason): void
    {
        $before = $this->db->fetchAllAssociative('SELECT id, state, revision FROM character_session_state ORDER BY id');
        $concentration = $this->caster->getCharacter()->getConcentration();
        $effects = $this->effects();
        try { $this->cast($command); self::fail('Invalid cast accepted'); }
        catch (HttpExceptionInterface $error) { self::assertSame($reason, $error->getMessage()); }
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT id, state, revision FROM character_session_state ORDER BY id'));
        self::assertSame($effects, $this->effects());
        self::assertSame($concentration, $this->caster->getCharacter()->getConcentration());
    }
}
