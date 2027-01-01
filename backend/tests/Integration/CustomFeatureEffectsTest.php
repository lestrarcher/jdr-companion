<?php

declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterClass, CharacterClassLevel, CharacterFeatureDefinition, CharacterFeatureRule, CharacterFeatureAssignment, CharacterProgression, ProgressionDefinition, ProficiencyDefinition, ProficiencyGrantRule, CharacterSessionState, GameSession, User};
use App\Service\{CharacterFeatureSpellAbilityChoice, CharacterFeatureSpellCastingResolver, CharacterFeatureSpellService, CharacterProficiencyResolver, CharacterProfileSerializer, CharacterSessionStateSynchronizer, CharacterSpellCastExecutor, CharacterRestService};
use PHPUnit\Framework\TestCase;

/** Real services; every application table and sequence is isolated in pg_temp. */
final class CustomFeatureEffectsTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private Character $character;
    private CharacterClass $class;
    private ProgressionDefinition $progression;
    private CharacterProgression $assignment;
    private CharacterFeatureDefinition $feature;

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
        foreach ((new \Doctrine\ORM\Tools\SchemaTool($this->em))->getCreateSchemaSql($metadata) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        foreach (['Version20261108020000', 'Version20261108030000', 'Version20261215010000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            foreach ($class::statements() as $sql) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql));
        }
        foreach (['Version20261022220000', 'Version20261023001000', 'Version20261104020000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            $migration = new $class($this->db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $query) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $query->getStatement()));
        }
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        $this->db->executeStatement('ALTER TABLE feature_spell_grant ADD enabled BOOLEAN DEFAULT TRUE, ADD casting_ability VARCHAR(10), ADD casting_rules JSONB, ADD resource_definition_id INT, ADD managed_resource_id INT');
        \App\Tests\SpellBuildScopeSchema::install($this->db);
        foreach ([...array_map(static fn($m) => $m->getTableName(), $metadata), 'feature_spell_grant', 'character_feature_spell', 'character_spell_grant_ability_choice', 'feature_choice_group', 'feature_choice_option', 'feature_choice_grant', 'character_feature_choice', 'feature_choice_rule_gate', 'feature_choice_legacy_rule'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$this->db->quoteIdentifier($table)]));
        }
        $owner = (new User())->setEmail('custom-effects@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'effects', 'Effects');
        $this->character = new Character($campaign, 'hero', 'Hero', Character::TYPE_PLAYER);
        $this->class = new CharacterClass('fixture', 'Fixture', 8, 3);
        $level = new CharacterClassLevel($this->character, $this->class, 1);
        $level->setHitPointGain(8, \App\Enum\HitPointGainMethod::FirstLevel);
        $this->character->addClassLevel($level);
        $this->progression = new ProgressionDefinition('story', 'Story');
        $this->assignment = new CharacterProgression($this->character, $this->progression);
        $this->character->addProgression($this->assignment);
        $this->feature = (new CharacterFeatureDefinition('gift', 'Gift'))->setCustom(true);
        $rule = CharacterFeatureRule::forProgression($this->feature, $this->progression, 2);
        foreach ([$this->feature, $this->progression, $rule] as $reference) $this->custom($reference);
        foreach ([$owner, $campaign, $this->character, $this->class, $level, $this->progression, $this->assignment, $this->feature,
            $rule] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->db->commit();
    }

    public function testOfficialPostRestCatalogueIsExplicitAndIdempotent(): void
    {
        $catalogue = json_decode(file_get_contents(dirname(__DIR__,2).'/data/reference/dnd-2014-post-rest-choices.json'), true, 512, JSON_THROW_ON_ERROR);
        $masteries = json_decode(file_get_contents(dirname(__DIR__,2).'/data/reference/dnd-2014-proficiencies.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['racial-eladrin-mpmm-fey-step-4','racial-eladrin-mpmm-trance-6'] as $slug) {
            $this->em->persist(new CharacterFeatureDefinition($slug, $slug));
        }
        $allowed = [];
        foreach ($masteries['proficiencies'] as $row) {
            $this->em->persist(new ProficiencyDefinition($row['slug'], $row['name'], \App\Enum\ProficiencyType::from($row['type'])));
            if (in_array($row['type'], ['WEAPON','TOOL'], true)) $allowed[] = $row['slug'];
        }
        $this->em->flush();
        self::assertSame($allowed, $catalogue['proficiencyRules'][0]['options']);
        $installer = $this->service(\App\Service\Catalogue\PostRestChoiceInstaller::class);
        $legacy = $catalogue;
        $legacy['states'][0]['options'] = array_map(static fn ($option) => ['key'=>$option['key'],'label'=>$option['label']], $legacy['states'][0]['options']);
        $dryRun = $installer->install($legacy);
        self::assertSame(['create','create'], array_column($dryRun,'action'));
        self::assertSame([4,74], array_column($dryRun,'optionCount'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM post_rest_choice_definition'));
        self::assertSame($dryRun, $installer->install($legacy, true));
        // Existing season selections, icons and custom text survive a presentation-only upgrade.
        $state = new \App\Entity\CharacterPostRestChoiceState($this->character);
        $state->open();
        $state->confirm($state->getPendingToken(), ['eladrin-mpmm-season'=>'winter']);
        $this->em->persist($state);
        $choice = $this->em->find(\App\Entity\PostRestChoiceDefinition::class, 'eladrin-mpmm-season');
        $choice->updatePresentation('spring', '', 3);
        $this->em->flush();
        $iconId = (int)$this->db->fetchOne('INSERT INTO reference_icon(name,category,filename,sha256) VALUES (?,?,?,?) RETURNING id',
            ['fixture','feature','fixture.png',hash('sha256','fixture')]);
        $this->db->insert('post_rest_choice_icon',['choice_key'=>'eladrin-mpmm-season','option_key'=>'winter','icon_id'=>$iconId]);
        $before = $choice->getOptions();
        self::assertSame(['update','unchanged'], array_column($installer->install($catalogue),'action'));
        self::assertSame($before, $choice->getOptions());
        self::assertSame(['update','unchanged'], array_column($installer->install($catalogue, true),'action'));
        self::assertSame(['unchanged','unchanged'], array_column($installer->install($catalogue, true),'action'));
        $options = array_column($choice->getOptions(), null, 'key');
        self::assertSame('', $options['spring']['description']);
        self::assertSame($catalogue['states'][0]['options'][3]['description'], $options['winter']['description']);
        self::assertSame(3, $options['winter']['minimumCharacterLevel']);
        self::assertSame(['eladrin-mpmm-season'=>'winter'], $state->getSelections());
        self::assertSame($iconId, (int)$this->db->fetchOne("SELECT icon_id FROM post_rest_choice_icon WHERE choice_key='eladrin-mpmm-season' AND option_key='winter'"));
        $rule = $this->em->getRepository(ProficiencyGrantRule::class)->findOneBy(['importKey'=>'dnd-2014-post-rest-eladrin-mpmm-trance']);
        self::assertTrue($rule->isRenewableAfterLongRest());
        self::assertSame(2, $rule->getChoiceCount());
        self::assertSame('racial-eladrin-mpmm-trance-6', $rule->getCharacterFeatureDefinition()->getSlug());
        self::assertCount(74, $rule->getOptions());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_proficiency_choice'));
        $catalogue['states'][0]['options'][0]['label'] = 'Different';
        $this->expectException(\DomainException::class);
        $installer->install($catalogue);
    }

    public function testPostRestChoicesAreAtomicRenewableAndCharacterWide(): void
    {
        $definition = new \App\Entity\PostRestChoiceDefinition('fixture-state', $this->feature, 'État', [
            ['key'=>'first', 'label'=>'Premier'], ['key'=>'second', 'label'=>'Second'],
        ]);
        $type = \App\Enum\ProficiencyType::class;
        $simple = new ProficiencyDefinition('simple-weapons', 'Armes courantes', $type::WeaponGroup);
        $dagger = new ProficiencyDefinition('dagger', 'Dague', $type::Weapon);
        $sword = new ProficiencyDefinition('longsword', 'Épée longue', $type::Weapon);
        $tools = new ProficiencyDefinition('test-tools', 'Outils A', $type::Tool);
        $other = new ProficiencyDefinition('other-tools', 'Outils B', $type::Tool);
        $permanent = (new ProficiencyGrantRule('Permanent'))->setCharacterClass($this->class)->addOption($simple);
        $renewed = ProficiencyGrantRule::forOwner($this->character->getCampaign()->getOwner(), 'Renouvelable')
            ->setCharacterFeatureDefinition($this->feature)->setChoiceCount(2)->setRenewableAfterLongRest(true)
            ->addOption($dagger)->addOption($sword)->addOption($tools)->addOption($other);
        $game = (new GameSession($this->character->getCampaign(), 'rest-choices', 'Choices'))->setStatus(GameSession::STATUS_LIVE);
        $session = new CharacterSessionState($game, $this->character, [
            'hitPoints'=>['current'=>3,'temporary'=>0], 'resources'=>[],
            'progressions'=>[['id'=>'story','currentValue'=>2]],
        ]);
        foreach ([$definition,$simple,$dagger,$sword,$tools,$other,$permanent,$renewed,$game,$session] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $service = $this->service(\App\Service\CharacterPostRestChoices::class);
        $rest = $this->service(CharacterRestService::class);
        $controller = $this->service(\App\Controller\PlayerPostRestChoicesController::class);
        $resolver = $this->service(CharacterProficiencyResolver::class);
        $progressions = ['story'=>2];
        $read = fn () => $service->view($this->character, $progressions);
        $applyRest = function (string $type) use ($rest, $session): void {
            $this->db->transactional(function () use ($rest, $session, $type): void {
                $rest->apply($session, $type); $this->em->flush();
            });
        };
        $submit = function (array $body) use ($controller, $session): array {
            $request = \Symfony\Component\HttpFoundation\Request::create('/', 'POST', server:['CONTENT_TYPE'=>'application/json'], content:json_encode($body, JSON_THROW_ON_ERROR));
            return json_decode($controller->confirm($session->getAccessToken(), $request)->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };
        self::assertFalse($read()['pending']);
        self::assertFalse($service->hasPending($this->character, $progressions));
        self::assertSame(['simple-weapons'], array_keys($resolver->resolve($this->character, $progressions)));
        $applyRest('short-rest');
        self::assertFalse($read()['pending']);
        $applyRest('long-rest');
        $window = $read();
        self::assertTrue($window['pending']);
        self::assertSame($window['token'], $this->db->fetchOne('SELECT pending_token FROM character_post_rest_choice_state WHERE character_id=?', [$this->character->getId()]));
        self::assertTrue(\App\Service\SpellPreparationState::read($this->character,$session->getState())['spellPreparationAllowed']);
        self::assertNull($window['states'][0]['selected']);
        self::assertSame([], $window['proficiencies'][0]['selectedIds']);
        self::assertNotContains($dagger->getId(), array_column($window['proficiencies'][0]['options'], 'id'));
        self::assertNotContains($renewed->getId(), array_map(static fn ($r) => $r->getId(),
            $this->service(\App\Service\CharacterTrainingReferences::class)->load($this->character)['proficiencyRules']));

        $body = ['token'=>$window['token'], 'states'=>[['key'=>'fixture-state','optionKey'=>'first']],
            'proficiencies'=>[['ruleId'=>$renewed->getId(),'proficiencyIds'=>[$sword->getId(),$tools->getId()]]]];
        foreach ([[$dagger->getId(),$tools->getId()], [$tools->getId(),$tools->getId()], [$sword->getId()]] as $invalid) {
            $bad = $body;
            $bad['proficiencies'][0]['proficiencyIds'] = $invalid;
            try { $submit($bad); self::fail('Invalid batch accepted.'); }
            catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
            self::assertSame($window, $read(), 'No partial named state or proficiency change.');
        }

        $bad = $body;
        $bad['states'][0]['optionKey'] = 'unknown';
        try { $submit($bad); self::fail('Unknown state accepted.'); }
        catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        self::assertSame($window, $read());
        $confirmed = $submit($body);
        self::assertFalse($confirmed['pending']);
        self::assertSame('first', $confirmed['states'][0]['selected']);
        self::assertSame(['longsword','simple-weapons','test-tools'], array_keys($resolver->resolve($this->character, $progressions)));
        self::assertSame(['simple-weapons'], array_keys($resolver->resolve($this->character, $progressions, includeRenewable: false)));
        self::assertTrue(\App\Service\SpellPreparationState::read($this->character,$session->getState())['spellPreparationAllowed'], 'Do not confirm spells as a side effect.');
        $firstId = $this->db->fetchOne('SELECT id FROM character_proficiency_choice WHERE character_id=? AND proficiency_definition_id=?', [$this->character->getId(),$sword->getId()]);
        self::assertNotFalse($firstId);
        $applyRest('short-rest');
        self::assertFalse($read()['pending']);
        $applyRest('long-rest');
        $next = $read();
        self::assertNotSame($window['token'], $next['token']);
        self::assertSame('first', $next['states'][0]['selected']);
        self::assertEqualsCanonicalizing([$sword->getId(),$tools->getId()], $next['proficiencies'][0]['selectedIds']);
        try { $submit($body); self::fail('Stale token accepted.'); }
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        $body['token'] = $next['token'];
        $submit($body);
        self::assertSame($firstId, $this->db->fetchOne('SELECT id FROM character_proficiency_choice WHERE character_id=? AND proficiency_definition_id=?', [$this->character->getId(),$sword->getId()]), 'Unchanged choices retain their rows.');
        $applyRest('long-rest');
        $body['token'] = $read()['token'];
        $body['states'][0]['optionKey'] = 'second';
        $body['proficiencies'][0]['proficiencyIds'] = [$sword->getId(),$other->getId()];
        $submit($body);
        self::assertSame(['longsword','other-tools','simple-weapons'], array_keys($resolver->resolve($this->character, $progressions)));
        $characterId = $this->character->getId();
        $this->em->clear();
        $this->character = $this->em->find(Character::class, $characterId);
        self::assertSame('second', $read()['states'][0]['selected']);
        self::assertSame([['key'=>'fixture-state','featureKey'=>'gift','label'=>'État','optionKey'=>'second','optionLabel'=>'Second']],
            $service->summary($this->character, $progressions)['states']);
        self::assertSame([], $service->summary($this->character, ['story'=>1])['states']);
        self::assertFalse($read()['pending']);
        self::assertSame(['longsword','other-tools','simple-weapons'], array_keys($resolver->resolve($this->character, $progressions)));
        self::assertSame([], $service->view($this->character, ['story'=>1])['states']);
        self::assertSame(['simple-weapons'], array_keys($resolver->resolve($this->character, ['story'=>1])));
    }

    public function testRollModifiersEditorPersistenceValidationAndDeletion(): void
    {
        $editor = $this->service(\App\Service\CustomReferenceFeatureService::class);
        $owner = $this->character->getCampaign()->getOwner();
        $rows = json_decode('[{"key":"intuition","type":"skill-advantage","scope":"insight"},{"key":"bonus","type":"skill-bonus","scope":"perception","value":-2}]');
        $saved = $editor->saveEditor(null, ['slug'=>'roll-test', 'name'=>'Roll test', 'rollModifiers'=>$rows], $owner, false);
        $id = $saved['id'];
        self::assertSame(-2, $saved['rollModifiers'][1]['value']);
        $this->em->clear();
        self::assertSame($saved['rollModifiers'], $this->em->find(CharacterFeatureDefinition::class, $id)->getRollModifiers());
        self::assertSame($saved['rollModifiers'], $editor->get($id, $owner)['rollModifiers']);
        $rows[1]->value = 3;
        $editor->patch($id, ['rollModifiers'=>$rows], $owner);
        self::assertSame(3, $editor->get($id, $owner)['rollModifiers'][1]['value']);
        $editor->saveEditor($id, ['name'=>'Renamed'], $owner, false);
        self::assertCount(2, $editor->get($id, $owner)['rollModifiers']);
        foreach ([null, 'invalid', [(object)['key'=>'bad', 'type'=>'skill-bonus', 'scope'=>'insight', 'value'=>0]], [(object)['key'=>'bad', 'type'=>'skill-advantage', 'scope'=>'invalid']]] as $invalid) {
            try { $editor->patch($id, ['rollModifiers'=>$invalid], $owner); self::fail('Invalid modifiers accepted'); }
            catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
            self::assertCount(2, $editor->get($id, $owner)['rollModifiers']);
        }
        $editor->patch($id, ['rollModifiers'=>[]], $owner);
        self::assertSame([], $editor->get($id, $owner)['rollModifiers']);
        $created = $editor->create(['name'=>'Personal', 'rollModifiers'=>$rows], $owner);
        self::assertCount(2, $created['rollModifiers']);
    }

    public function testRollModifiersFollowProgressionAndDirectAssignmentsWithoutDuplicates(): void
    {
        $this->feature->configureRollModifiers(json_decode('[{"key":"intuition","type":"skill-advantage","scope":"insight"},{"key":"bonus","type":"skill-bonus","scope":"perception","value":2},{"key":"focus","type":"saving-throw-bonus","scope":"constitution:concentration","ability":"intelligence","minimum":1}]'));
        $this->em->flush();
        $serializer = $this->service(CharacterProfileSerializer::class);
        $temporary = ['key'=>'intuition', 'type'=>'skill-disadvantage', 'scope'=>'insight', 'identity'=>'temporary:test', 'source'=>'Temporary'];
        foreach ([1, 2, 3, 1, 2] as $value) {
            $profile = $serializer->serialize($this->character, ['story'=>$value], temporaryContributions: [$temporary, $temporary]);
            self::assertCount($value >= 2 ? 4 : 1, $profile['conditionalModifiers']);
            if ($value >= 2) {
                self::assertSame('Gift', $profile['conditionalModifiers'][0]['source']);
                self::assertSame(2, $profile['conditionalModifiers'][1]['value']);
                self::assertSame(1, $profile['conditionalModifiers'][2]['value']);
            }
        }
        $direct = new CharacterFeatureAssignment($this->character, $this->feature);
        $this->em->persist($direct); $this->em->flush();
        foreach ([1, 2] as $value) self::assertCount(3, $serializer->serialize($this->character, ['story'=>$value])['conditionalModifiers']);
        $this->em->remove($direct); $this->em->flush();
        self::assertSame([], $serializer->serialize($this->character, ['story'=>1])['conditionalModifiers']);
        self::assertCount(3, $serializer->serialize($this->character, ['story'=>2])['conditionalModifiers']);
    }

    public function testRollModifiersResolveClassSubclassRaceAndFeatSources(): void
    {
        $race = new \App\Entity\CharacterRace('roll-race', 'Race');
        $subclass = new \App\Entity\CharacterSubclass($this->class, 'roll-subclass', 'Subclass');
        $feat = new \App\Entity\Feat('roll-feat', 'Feat');
        $assignment = new \App\Entity\CharacterFeat($this->character, $feat);
        $this->character->setRace($race); $this->character->addFeat($assignment);
        $this->character->getClassLevels()->first()->setSubclass($subclass);
        foreach ([$race, $subclass, $feat, $assignment] as $entity) $this->em->persist($entity);
        foreach (['class', 'subclass', 'race', 'feat'] as $source) {
            $feature = (new CharacterFeatureDefinition('roll-'.$source, $source))->configureRollModifiers([['key'=>'bonus', 'type'=>'skill-bonus', 'scope'=>'insight', 'value'=>2]]);
            $rule = match ($source) {
                'class' => CharacterFeatureRule::forClass($feature, $this->class, 1),
                'subclass' => CharacterFeatureRule::forSubclass($feature, $subclass, 1),
                'race' => CharacterFeatureRule::forRace($feature, $race),
                'feat' => CharacterFeatureRule::forFeat($feature, $feat),
            };
            $this->em->persist($feature); $this->em->persist($rule);
        }
        $this->em->flush();
        $rows = $this->service(CharacterProfileSerializer::class)->serialize($this->character)['conditionalModifiers'];
        self::assertCount(4, $rows);
        self::assertEqualsCanonicalizing(['class', 'subclass', 'race', 'feat'], array_column($rows, 'source'));
        self::assertSame(8, array_sum(array_column($rows, 'value')));
    }

    public function testEquippedArmorRollModifiersUseTheActualPropertyAndRefresh(): void
    {
        $this->feature->configureRollModifiers([['key'=>'stealth', 'type'=>'skill-advantage', 'scope'=>'stealth']]);
        $serializer = $this->service(CharacterProfileSerializer::class);
        $equipment = $this->service(\App\Service\CharacterEquipmentService::class);
        foreach ([['Armure bruyante', true], ['Armure silencieuse', false], ['Armure de mithral', false], ['Profil incomplet', null]] as [$name, $disadvantage]) {
            $item = new \App\Entity\MagicItem($this->character->getCampaign(), $name, null);
            $item->classify('armor', true, true, 'armor', null);
            $item->configureArmor('heavy', 18);
            $item->configureArmorRestrictions(null, $disadvantage);
            $owned = new \App\Entity\CharacterMagicItem($this->character, $item);
            $this->character->addMagicItem($owned);
            $this->em->persist($item); $this->em->persist($owned); $this->em->flush();
            self::assertCount(1, $serializer->serialize($this->character, ['story'=>2])['conditionalModifiers']);
            $equipment->equip($this->character, $owned, true);
            $this->em->flush();
            $rows = $serializer->serialize($this->character, ['story'=>2])['conditionalModifiers'];
            self::assertCount($disadvantage === true ? 2 : 1, $rows);
            if ($disadvantage === true) {
                self::assertSame('skill-advantage', $rows[0]['type']);
                self::assertSame(['key'=>'armor-stealth', 'type'=>'skill-disadvantage', 'scope'=>'stealth', 'identity'=>'equipment:'.$owned->getId(), 'source'=>$name], $rows[1]);
                self::assertCount(2, \App\Service\CharacterRollModifierCollector::collect($rows, $rows));
            }
            $equipment->equip($this->character, $owned, false);
            $this->em->flush();
            self::assertCount(1, $serializer->serialize($this->character, ['story'=>2])['conditionalModifiers']);
        }
    }

    public function testItemRollModifiersFollowEquipmentAndAttunementOnTheProfile(): void
    {
        $character = $this->character;
        $character->getAbilityScore(\App\Enum\Ability::Intelligence)->setBaseValue(16);
        $cape = new \App\Entity\MagicItem(null, 'Cape de protection', null, null, \App\Enum\ReferenceOrigin::Official);
        $cape->setRequiresAttunement(true);
        $cape->configureArmorClassEffects([['key'=>'protection','label'=>'Protection','type'=>'bonus','value'=>1]]);
        $scopes = array_column(\App\Enum\Ability::cases(), 'value');
        $cape->configureRollModifiers(array_map(static fn ($scope) => [
            'key'=>'save-'.$scope, 'type'=>'saving-throw-bonus', 'scope'=>$scope, 'value'=>1,
        ], $scopes));
        $ring = new \App\Entity\MagicItem($character->getCampaign(), 'Anneau de test', null);
        $ring->configureRollModifiers([
            ['key'=>'save-wisdom','type'=>'saving-throw-bonus','scope'=>'wisdom','value'=>2],
            ['key'=>'focus','type'=>'saving-throw-bonus','scope'=>'constitution:concentration','ability'=>'intelligence','minimum'=>1],
        ]);
        $owned = new \App\Entity\CharacterMagicItem($character, $cape);
        $other = new \App\Entity\CharacterMagicItem($character, $ring);
        foreach ([$owned, $other] as $entry) $character->addMagicItem($entry);
        foreach ([$cape, $ring, $owned, $other] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $serializer = $this->service(CharacterProfileSerializer::class);
        $base = $serializer->serialize($character);
        self::assertSame([], $base['conditionalModifiers']);
        $baseAc = $base['armorClass']['value'];
        foreach ([[true,false], [true,true], [false,true], [true,true], [true,false], [false,false]] as [$equipped,$attuned]) {
            $owned->setEquipped($equipped)->setAttuned($attuned);
            $this->em->flush();
            $profile = $serializer->serialize($character);
            $rows = $profile['conditionalModifiers'];
            if ($equipped && $attuned) {
                self::assertSame($scopes, array_column($rows, 'scope'));
                self::assertSame(array_fill(0, 6, 1), array_column($rows, 'value'));
                self::assertSame(array_fill(0, 6, 'Cape de protection'), array_column($rows, 'source'));
                self::assertSame(array_fill(0, 6, 'item:'.$owned->getId()), array_column($rows, 'identity'));
                self::assertSame($rows, \App\Service\CharacterRollModifierCollector::collect($rows, $rows));
                self::assertSame($baseAc + 1, $profile['armorClass']['value']);
            } else {
                self::assertSame([], $rows);
                self::assertSame($baseAc, $profile['armorClass']['value']);
            }
        }
        $owned->setEquipped(true)->setAttuned(true);
        $other->setEquipped(true);
        $this->em->flush();
        $rows = $serializer->serialize($character)['conditionalModifiers'];
        self::assertCount(8, $rows);
        self::assertSame(3, array_sum(array_column(array_filter($rows, static fn ($row) => $row['scope'] === 'wisdom'), 'value')));
        self::assertSame(3, array_values(array_filter($rows, static fn ($row) => $row['scope'] === 'constitution:concentration'))[0]['value']);
        $id = $character->getId();
        $this->em->clear();
        $reloaded = $this->em->find(Character::class, $id);
        self::assertEqualsCanonicalizing($rows, $serializer->serialize($reloaded)['conditionalModifiers']);
    }

    public function testFeatureLanguagesKeepChoicesAcrossProgressionThresholdsAndMergeSources(): void
    {
        $owner = $this->character->getCampaign()->getOwner();
        $fixed = new \App\Entity\LanguageDefinition('fixed-language', 'Fixed');
        $chosen = new \App\Entity\LanguageDefinition('chosen-language', 'Chosen');
        $automatic = \App\Entity\LanguageGrantRule::forOwner($owner, 'feature-fixed', 'Fixed')->setCharacterFeatureDefinition($this->feature)->addOption($fixed);
        $choice = \App\Entity\LanguageGrantRule::forOwner($owner, 'feature-choice', 'Choice', count: 1)->setCharacterFeatureDefinition($this->feature)->addOption($chosen);
        $other = (new \App\Entity\LanguageGrantRule('class-fixed', 'Class'))->setCharacterClass($this->class)->addOption($fixed);
        foreach ([$fixed, $chosen, $automatic, $choice, $other] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $presenter = $this->service(\App\Service\CharacterTrainingPresenter::class);
        $training = $this->service(\App\Service\CharacterTrainingService::class);
        self::assertContains('feature-choice', array_column($presenter->options($this->character)['languageRules'], 'sourceKey'));
        $training->applyChoices($this->character, ['languageChoices' => [['sourceKey' => 'feature-choice', 'languageSlugs' => ['chosen-language']]]]);
        $this->em->flush();
        $choiceId = $this->character->getLanguageChoices()->first()->getId();
        foreach ([[], ['story'=>1], ['story'=>2], ['story'=>3], ['story'=>1], ['story'=>2]] as $values) {
            $languages = array_column($presenter->resolved($this->character, progressionValues: $values)['languages'], null, 'slug');
            $active = ($values['story'] ?? 0) >= 2;
            self::assertSame($active, isset($languages['chosen-language']));
            self::assertCount($active ? 2 : 1, $languages['fixed-language']['sources']);
            self::assertSame($choiceId, $this->character->getLanguageChoices()->first()->getId());
        }
        $training->applyChoices($this->character, ['languageChoices' => [['sourceKey' => 'feature-choice', 'languageSlugs' => ['chosen-language']]]]);
        $this->em->flush();
        self::assertCount(1, $this->character->getLanguageChoices());
        self::assertSame($choiceId, $this->character->getLanguageChoices()->first()->getId());
    }

    public function testLanguageEditorCrudOwnershipAndUsedRuleProtection(): void
    {
        $owner = $this->character->getCampaign()->getOwner();
        $language = new \App\Entity\LanguageDefinition('editor-language', 'Editor language');
        $this->em->persist($language); $this->em->flush();
        $editor = $this->service(\App\Service\FeatureLanguageEditorService::class);
        $payload = ['label'=>'Language', 'choiceCount'=>1, 'optionIds'=>[$language->getId()]];
        $saved = $editor->save($this->feature->getId(), $owner, $payload);
        self::assertSame($saved['id'], $editor->get($this->feature->getId(), $owner)[0]['id']);
        $editor->save($this->feature->getId(), $owner, ['id'=>$saved['id'], ...$payload, 'label'=>'Updated']);
        self::assertSame('Updated', $editor->get($this->feature->getId(), $owner)[0]['label']);
        $foreign = (new User())->setEmail('foreign-language@example.invalid')->setPassword('unused');
        $this->em->persist($foreign); $this->em->flush();
        try { $editor->delete($this->feature->getId(), $saved['id'], $foreign); self::fail('Foreign deletion accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {}
        $key = $this->db->fetchOne('SELECT import_key FROM language_grant_rule WHERE id=?', [$saved['id']]);
        $selection = new \App\Entity\CharacterLanguageChoice($this->character, $key, $language);
        $this->character->addLanguageChoice($selection); $this->em->persist($selection); $this->em->flush();
        foreach (['save', 'delete'] as $operation) {
            try {
                if ($operation === 'save') $editor->save($this->feature->getId(), $owner, ['id'=>$saved['id'], ...$payload]);
                else $editor->delete($this->feature->getId(), $saved['id'], $owner);
                self::fail('Used rule mutation accepted');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        }
        $this->character->getLanguageChoices()->removeElement($selection); $this->em->remove($selection); $this->em->flush();
        $editor->delete($this->feature->getId(), $saved['id'], $owner);
        self::assertSame([], $editor->get($this->feature->getId(), $owner));
    }

    public function testProficiencyEditorDeletesOnlyUnusedOwnedRules(): void
    {
        $owner = $this->character->getCampaign()->getOwner();
        $definition = new ProficiencyDefinition('editor-skill', 'Editor skill', \App\Enum\ProficiencyType::Skill);
        $this->em->persist($definition); $this->em->flush();
        $editor = $this->service(\App\Service\FeatureProficiencyEditorService::class);
        $saved = $editor->save($this->feature->getId(), $owner, ['label'=>'Skill', 'choiceCount'=>1, 'optionIds'=>[$definition->getId()]]);
        $rule = $this->em->find(ProficiencyGrantRule::class, $saved['id']);
        $selection = new \App\Entity\CharacterProficiencyChoice($this->character, $rule, $definition);
        $this->em->persist($selection); $this->em->flush();
        try { $editor->delete($this->feature->getId(), $saved['id'], $owner); self::fail('Used rule deletion accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        $this->em->remove($selection); $this->em->flush();
        $editor->delete($this->feature->getId(), $saved['id'], $owner);
        self::assertSame([], $editor->get($this->feature->getId(), $owner));
    }

    private function custom(object $reference): void
    {
        (new \ReflectionProperty($reference, 'origin'))->setValue($reference, \App\Enum\ReferenceOrigin::Custom);
        (new \ReflectionProperty($reference, 'owner'))->setValue($reference, $this->character->getCampaign()->getOwner());
    }

    public function testFeatureReadContextIsIsolatedClosedAndFresh(): void
    {
        $resolver = $this->service(\App\Service\CharacterFeatureResolver::class);
        $retained = null;
        $values = ['story'=>2, 'other'=>0];
        \App\Dto\CharacterFeatureReadContext::read($this->character, $values, $resolver,
            function ($context) use ($resolver, &$retained, &$values): array {
                $retained = $context;
                $values['story'] = 1;
                self::assertArrayHasKey('gift', $context->rulesFor($this->character, ['other'=>0, 'story'=>2]));
                self::assertNull($context->rulesFor($this->character, $values));
                self::assertNull($context->rulesFor($this->character, []));
                self::assertNull($context->rulesFor(clone $this->character, ['story'=>2, 'other'=>0]));
                $campaign = $this->character->getCampaign();
                $owner = $campaign->getOwner();
                $property = new \ReflectionProperty($campaign, 'owner');
                try {
                    $property->setValue($campaign, new User());
                    self::assertNull($context->rulesFor($this->character, ['story'=>2, 'other'=>0]));
                } finally { $property->setValue($campaign, $owner); }
                \App\Dto\CharacterFeatureReadContext::read($this->character, ['story'=>1], $resolver,
                    function ($nested) use ($resolver): array {
                        self::assertArrayNotHasKey('gift', $nested->rulesFor($this->character, ['story'=>1]));
                        // Historical ownership remains independent of runtime activation.
                        self::assertContains($this->feature, array_map(static fn ($r) => $r->getFeatureDefinition(), $resolver->acquisitionRules($this->character)));
                        return [];
                    });
                self::assertArrayHasKey('gift', $context->rulesFor($this->character, ['story'=>2, 'other'=>0]));
                return [];
            });
        self::assertNull($retained->rulesFor($this->character, ['story'=>2, 'other'=>0]));
        // Same character and service, same HTTP-like lifetime, but a later read after mutation.
        $this->character->removeProgression($this->assignment);
        \App\Dto\CharacterFeatureReadContext::read($this->character, ['story'=>2], $resolver,
            function ($context): array {
                self::assertArrayNotHasKey('gift', $context->rulesFor($this->character, ['story'=>2]));
                return [];
            });
    }

    public function testFeatureReadContextClosesOnException(): void
    {
        $retained = null;
        try {
            \App\Dto\CharacterFeatureReadContext::read($this->character, ['story'=>2], $this->service(\App\Service\CharacterFeatureResolver::class),
                static function ($context) use (&$retained): array {
                    $retained = $context;
                    throw new \RuntimeException('projection failed');
                });
            self::fail('Exception expected');
        } catch (\RuntimeException $e) { self::assertSame('projection failed', $e->getMessage()); }
        self::assertNull($retained->rulesFor($this->character, ['story'=>2]));
    }

    public function testProfileReadRefreshesEffectsAndProgressionsAfterMutation(): void
    {
        $this->character->getAbilityScore(\App\Enum\Ability::Constitution)->setBaseValue(14);
        $this->feature->setActivationType(\App\Enum\FeatureActivationType::Passive)->configureAbilityScoreEffects([
            ['key'=>'con', 'label'=>'Constitution', 'ability'=>'constitution', 'value'=>2],
        ]);
        $serializer = $this->service(CharacterProfileSerializer::class);
        foreach ([1=>14, 2=>16, 3=>16, 0=>14] as $value=>$expected) {
            $profile = $serializer->serialize($this->character, ['story'=>$value]);
            self::assertSame($expected, array_column($profile['abilities'], 'effectiveValue', 'ability')['constitution']);
            self::assertSame((int) floor(($expected-10)/2), $profile['hitPoints']['constitutionModifier']);
        }
        $this->character->removeProgression($this->assignment);
        self::assertSame(14, array_column($serializer->serialize($this->character, ['story'=>2])['abilities'], 'effectiveValue', 'ability')['constitution']);
        $this->character->addProgression($this->assignment);
        self::assertSame(16, array_column($serializer->serialize($this->character, ['story'=>2])['abilities'], 'effectiveValue', 'ability')['constitution']);
        $this->feature->setActivationType(\App\Enum\FeatureActivationType::Action);
        self::assertSame(14, array_column($serializer->serialize($this->character, ['story'=>2])['abilities'], 'effectiveValue', 'ability')['constitution']);
    }

    public function testNaturalAttacksFollowProgressionAndPersistThroughFeatureEditor(): void
    {
        $editor = $this->service(\App\Service\CustomReferenceFeatureService::class);
        $effects = [['key'=>'claws', 'type'=>'natural-attack', 'name'=>'Griffes narratives', 'dice'=>'1d6', 'damageType'=>'slashing', 'attackBonus'=>2]];
        $saved = $editor->patch($this->feature->getId(), ['attackEffects'=>$effects], $this->character->getCampaign()->getOwner());
        self::assertSame($effects, $saved['attackEffects']);
        $editor->patch($this->feature->getId(), ['description'=>'Updated description'], $this->character->getCampaign()->getOwner());
        $this->em->refresh($this->feature);
        self::assertSame($effects, $this->feature->getAttackEffects());
        $serializer = $this->service(CharacterProfileSerializer::class);
        foreach ([[], ['story'=>1]] as $context) {
            self::assertCount(2, $serializer->serialize($this->character, $context)['weapons']);
        }
        foreach ([2, 3] as $value) {
            $rows = $serializer->serialize($this->character, ['story'=>$value])['weapons'];
            self::assertCount(3, $rows);
            self::assertSame('feature:gift:claws', $rows[2]['id']);
            self::assertSame(4, $rows[2]['attackBonus']);
            self::assertSame('1d6 tranchant', $rows[2]['damage']);
        }
        self::assertCount(2, $serializer->serialize($this->character, ['story'=>0])['weapons']);
        self::assertCount(0, $this->character->getMagicItems());
        $this->feature->setActivationType(\App\Enum\FeatureActivationType::Action);
        self::assertCount(2, $serializer->serialize($this->character, ['story'=>3])['weapons']);
    }

    public function testAttackMigrationSeedsOnlyOfficialDragonHideAndPreservesOtherFeatures(): void
    {
        $dragon = new CharacterFeatureDefinition('dragon-hide', 'Cuir du dragon');
        $this->em->persist($dragon); $this->em->flush();
        $before = $this->db->fetchAllAssociative('SELECT id, slug, description, armor_class_effects FROM character_feature_definition ORDER BY id');
        $this->db->executeStatement('ALTER TABLE character_feature_definition DROP COLUMN attack_effects');
        require_once dirname(__DIR__, 2).'/migrations/Version20261122030000.php';
        $migration = new \DoctrineMigrations\Version20261122030000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT id, slug, description, armor_class_effects FROM character_feature_definition ORDER BY id'));
        $this->em->refresh($dragon);
        self::assertSame('1d4', $dragon->getAttackEffects()[0]['dice']);
        self::assertSame('slashing', $dragon->getAttackEffects()[0]['damageType']);
        self::assertTrue($dragon->getAttackEffects()[0]['unarmed']);
        self::assertNull($this->db->fetchOne('SELECT attack_effects FROM character_feature_definition WHERE id=?', [$this->feature->getId()]));
        $this->character->getAbilityScore(\App\Enum\Ability::Strength)->setBaseValue(16);
        $rows = $this->service(\App\Service\CharacterWeaponCalculator::class)->calculate($this->character, [], [], [CharacterFeatureRule::forCharacter($dragon, $this->character)]);
        self::assertSame(5, $rows[2]['attackBonus']);
        self::assertSame('1d4+3 tranchant', $rows[2]['damage']);
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->db->executeStatement('DISCARD TEMP');
        $this->kernel->shutdown();
    }

    private function spellGrant(?CharacterFeatureDefinition $feature = null, ?string $ability = 'CHOICE'): int
    {
        $spell = new \App\Entity\SpellDefinition('spell-'.($feature ?? $this->feature)->getId(), 'Granted spell', 2,
            \App\Enum\SpellSchool::Illusion, '1 action', 'Self', '1 minute', 'Fixture');
        $this->em->persist($spell);
        $pool = new \App\Entity\TrackableResourceDefinition('free-'.($feature ?? $this->feature)->getId(), 'Free use', \App\Enum\ResourceRechargeType::LongRest);
        $pool->setBaseMaximum(1);
        if (($feature ?? $this->feature)->getOrigin() === \App\Enum\ReferenceOrigin::Custom) $this->custom($pool);
        $this->em->persist($pool); $this->em->flush();
        $this->db->insert('feature_spell_grant', ['feature_id'=>($feature ?? $this->feature)->getId(), 'mode'=>'fixed', 'spell_id'=>$spell->getId(),
            'casting_ability'=>$ability, 'resource_definition_id'=>$pool->getId(), 'managed_resource_id'=>$pool->getId(),
            'casting_rules'=>json_encode(['version'=>1, 'methods'=>[['kind'=>'resource', 'cost'=>1, 'castingLevel'=>2]]])]);
        $grantId = (int)$this->db->lastInsertId();
        $this->service(CharacterFeatureSpellService::class)->synchronize($this->character, $grantId);
        return $grantId;
    }

    public function testProgressionChoicePersistsWithoutRecreatingAcquisitionAndEnforcesThreshold(): void
    {
        $grant = $this->spellGrant();
        $choices = $this->service(CharacterFeatureSpellAbilityChoice::class);
        $casting = $this->service(CharacterFeatureSpellCastingResolver::class);
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_feature_spell');
        self::assertSame([], $choices->list($this->character));
        self::assertSame([], $choices->list($this->character, ['story'=>1]));
        self::assertSame('ability_choice_missing', $casting->resolve($this->character, $grant, ['story'=>2])['reason']);
        self::assertCount(1, $choices->list($this->character, ['story'=>2]));
        foreach (['charisma', 'intelligence'] as $ability) {
            $choices->choose($this->character, $grant, $ability, ['story'=>2]);
            self::assertSame($ability, $casting->resolve($this->character, $grant, ['story'=>3])['castingAbility']);
        }
        $this->em->clear();
        $this->character = $this->em->find(Character::class, $this->character->getId());
        self::assertSame('intelligence', $choices->list($this->character, ['story'=>2])[0]['chosenAbility']);
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM character_feature_spell'));
        self::assertSame([], $choices->list($this->character, ['story'=>1]));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
        $choices->choose($this->character, $grant, 'wisdom', ['story'=>1]);
    }

    public function testLegacyDefaultsFixedAbilitiesAndFutureTierArePreserved(): void
    {
        $this->progression->setDefaultCastingAbility(\App\Enum\Ability::Wisdom);
        $future = new CharacterFeatureDefinition('future', 'Future');
        $rule = CharacterFeatureRule::forProgression($future, $this->progression, 3);
        $this->custom($future); $this->custom($rule);
        $this->em->persist($future);
        $this->em->persist($rule);
        $this->em->flush();
        $grant = $this->spellGrant();
        $later = $this->spellGrant($future);
        $choices = $this->service(CharacterFeatureSpellAbilityChoice::class);
        $casting = $this->service(CharacterFeatureSpellCastingResolver::class);
        self::assertSame('wisdom', $choices->list($this->character, ['story'=>2])[0]['chosenAbility']);
        self::assertCount(1, $choices->list($this->character, ['story'=>2]));
        self::assertCount(2, $choices->list($this->character, ['story'=>3]));
        $choices->choose($this->character, $later, 'charisma', ['story'=>3]);
        self::assertSame('resolved', $casting->resolve($this->character, $later, ['story'=>3])['status']);
        foreach ([[null, 'wisdom'], ['INT', 'intelligence']] as [$stored, $expected]) {
            $this->db->update('feature_spell_grant', ['casting_ability'=>$stored], ['id'=>$grant]);
            self::assertSame($expected, $casting->resolve($this->character, $grant, ['story'=>2])['castingAbility']);
            self::assertSame([], $choices->list($this->character, ['story'=>2]));
        }
    }

    public function testDirectAbilityChoiceUsesTheSameStorageAndDoesNotChooseASpell(): void
    {
        $direct = new CharacterFeatureDefinition('direct', 'Direct');
        $this->custom($direct);
        $this->em->persist($direct);
        $this->em->persist(new CharacterFeatureAssignment($this->character, $direct));
        $this->em->flush();
        $grant = $this->spellGrant($direct);
        $choices = $this->service(CharacterFeatureSpellAbilityChoice::class);
        self::assertCount(1, $choices->list($this->character));
        $choices->choose($this->character, $grant, 'charisma');
        self::assertSame('charisma', $this->service(CharacterFeatureSpellCastingResolver::class)->resolve($this->character, $grant)['castingAbility']);
        self::assertSame([], $this->service(CharacterFeatureSpellService::class)->status($this->character)['pending']);
    }

    public function testAutomaticProficienciesRecalculateWithoutDuplicatesOrDeletingOtherSources(): void
    {
        $perception = new ProficiencyDefinition('perception', 'Perception', \App\Enum\ProficiencyType::Skill);
        $stealth = new ProficiencyDefinition('stealth', 'Stealth', \App\Enum\ProficiencyType::Skill);
        $automatic = (new ProficiencyGrantRule('Automatic'))->setCharacterFeatureDefinition($this->feature)->addOption($perception)->addOption($stealth);
        $this->custom($automatic);
        $second = (new ProficiencyGrantRule('Second'))->setCharacterFeatureDefinition($this->feature)->addOption($stealth);
        $this->custom($second);
        $this->em->persist($second);
        $base = (new ProficiencyGrantRule('Base'))->setCharacterClass($this->class)->addOption($perception);
        foreach ([$perception, $stealth, $automatic, $base] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $resolver = $this->service(CharacterProficiencyResolver::class);
        self::assertSame(['perception'], array_keys($resolver->resolve($this->character, ['story'=>1])));
        $result = $resolver->resolve($this->character, ['story'=>2]);
        self::assertSame(['perception','stealth'], array_keys($result));
        self::assertCount(2, $result['perception']['grants']);
        self::assertCount(2, $result['stealth']['grants']);
        $training = $this->service(\App\Service\CharacterTrainingResolver::class);
        $references = $this->service(\App\Service\CharacterTrainingReferences::class);
        self::assertSame($training->resolve($this->character, $references->load($this->character), ['story'=>2]),
            $training->resolve($this->character, progressionValues: ['story'=>2]));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM character_proficiency_choice'));
        $profile = $this->service(CharacterProfileSerializer::class)->serialize($this->character, ['story'=>2]);
        self::assertSame(['perception','stealth'], array_column($profile['training']['proficiencies'], 'slug'));
        $id = $this->character->getId(); $this->em->clear();
        $this->character = $this->em->find(Character::class, $id);
        self::assertSame(['perception','stealth'], array_keys($resolver->resolve($this->character, ['story'=>2])));
        self::assertSame(['perception'], array_keys($resolver->resolve($this->character, ['story'=>1])));
        $direct = new CharacterFeatureAssignment($this->character, $this->em->find(CharacterFeatureDefinition::class, $this->feature->getId()));
        $this->em->persist($direct); $this->em->flush();
        self::assertSame(['perception','stealth'], array_keys($resolver->resolve($this->character)));
        $this->em->remove($direct); $this->em->flush();
        self::assertSame(['perception'], array_keys($resolver->resolve($this->character)));
    }

    public function testFeatureResourceBatchPreservesVisibilityAndFreshReads(): void
    {
        $resource = new \App\Entity\TrackableResourceDefinition('pool','Pool',\App\Enum\ResourceRechargeType::LongRest,baseMaximum: 2);
        $this->custom($resource);
        $this->feature->setResourceDefinition($resource);
        $this->em->persist($resource); $this->em->flush();
        $id = $this->character->getId();
        $this->em->clear();
        $character = $this->em->find(Character::class,$id);
        $rules = $this->em->getRepository(CharacterFeatureRule::class)->findVisibleForOwner($character->getCampaign()->getOwner());
        $definition = $rules[0]->getFeatureDefinition()->getResourceDefinition();
        self::assertNotNull($definition);
        self::assertFalse((new \ReflectionClass($definition))->isUninitializedLazyObject($definition));
        $resolver = $this->service(\App\Service\CharacterResourceResolver::class);
        self::assertSame(2,$resolver->resolve($character,['story'=>2])['pool']->getMaximum());
        self::assertSame([],$resolver->resolve($character,['story'=>1]));
        $definition->setBaseMaximum(4);
        self::assertSame(4,$resolver->resolve($character,['story'=>2])['pool']->getMaximum());
        // An owned feature cannot expose another owner's private resource.
        (new \ReflectionProperty($definition,'owner'))->setValue($definition,new User());
        self::assertSame([],$resolver->resolve($character,['story'=>2]));
    }

    public function testFreeDailyCastConsumesOnlyItsPoolAndLongRestRechargesIt(): void
    {
        $grant = $this->spellGrant();
        $this->service(CharacterFeatureSpellAbilityChoice::class)->choose($this->character, $grant, 'wisdom', ['story'=>2]);
        $initial = ['progressions'=>[['id'=>'story','currentValue'=>2]], 'resources'=>[['id'=>'spell-slot-1','currentValue'=>2]]];
        $initial = $this->service(CharacterSessionStateSynchronizer::class)->synchronizeResources($this->character, $initial);
        $pool = 'free-'.$this->feature->getId();
        self::assertSame(1, array_column($initial['resources'], 'currentValue', 'id')[$pool]);
        $game = (new GameSession($this->character->getCampaign(), 'live', 'Live'))->setStatus(GameSession::STATUS_LIVE);
        $session = new CharacterSessionState($game, $this->character, $initial);
        $this->em->persist($game); $this->em->persist($session); $this->em->flush();
        $command = ['revision'=>$session->getRevision(), 'requestId'=>'c0000000-0000-4000-8000-000000000001', 'sourceKey'=>'feature:'.$grant, 'method'=>'resource', 'castingLevel'=>2];
        $validator = $this->service(\App\Service\CharacterSpellCastCommandValidator::class);
        self::assertTrue($validator->validate($this->character, $initial, $command)['valid']);
        self::assertFalse($validator->validate($this->character, $initial, array_replace($command, ['method'=>'standard-slot']))['valid']);
        $executor = $this->service(CharacterSpellCastExecutor::class);
        $result = $executor->execute($session, $command);
        $expected = $initial['resources'];
        foreach ($expected as &$counter) if ($counter['id'] === $pool) $counter['currentValue'] = 0;
        unset($counter);
        self::assertSame($expected, $result['state']['resources']);
        self::assertTrue($executor->execute($session, $command)['replayed']);
        $command['revision'] = $session->getRevision();
        $command['requestId'] = 'c0000000-0000-4000-8000-000000000002';
        try { $executor->execute($session, $command); self::fail('Exhausted cast accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException $error) { self::assertSame('exhausted', $error->getMessage()); }
        $rest = $this->service(CharacterRestService::class);
        $this->db->transactional(fn () => $rest->apply($session, \App\Entity\RestRequest::TYPE_SHORT_REST));
        self::assertSame(0, array_column($session->getState()['resources'], 'currentValue', 'id')[$pool]);
        $this->db->transactional(fn () => $rest->apply($session, \App\Entity\RestRequest::TYPE_LONG_REST));
        self::assertSame(1, array_column($session->getState()['resources'], 'currentValue', 'id')[$pool]);
        self::assertSame($initial['progressions'], $session->getState()['progressions']);
    }

    public function testDashboardProjectionPreservesStateAndRefreshesAfterMutation(): void
    {
        $resource = new \App\Entity\TrackableResourceDefinition('pool', 'Pool', \App\Enum\ResourceRechargeType::LongRest, baseMaximum: 2);
        $this->custom($resource);
        $this->feature->setResourceDefinition($resource);
        $game = new GameSession($this->character->getCampaign(), 'dashboard', 'Dashboard');
        $session = new CharacterSessionState($game, $this->character, [
            'hitPoints'=>['current'=>3, 'temporary'=>2, 'maximumAdjustment'=>4],
            'resources'=>[['id'=>'pool', 'currentValue'=>0]],
            'progressions'=>[['id'=>'story', 'currentValue'=>2]],
            'exhaustionLevel'=>4,
        ]);
        $effect = new \App\Entity\CharacterActiveEffect($this->character, $this->character, 'aid', 4);
        foreach ([$resource, $game, $session, $effect] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $serializer = $this->service(\App\Service\CharacterSessionStateSerializer::class);
        $assertEquivalent = function () use ($serializer, $session): array {
            $original = $session->getState();
            $full = $serializer->serialize($session, true);
            $dashboard = $serializer->serializeForDashboard($session);
            self::assertFalse($full['postRestChoicesPending']);
            self::assertSame([], $full['postRestStates']);
            self::assertFalse($full['hasControlledCreatures']);
            self::assertArrayNotHasKey('hasControlledCreatures', $dashboard);
            unset($full['spells'], $full['postRestChoicesPending'], $full['postRestStates'], $full['hasControlledCreatures']);
            $full['character'] = array_intersect_key($full['character'], array_flip(['id', 'name', 'hitPoints', 'resources', 'progressions']));
            self::assertEquals($full, $dashboard);
            self::assertSame($original, $session->getState(), 'Projection must not mutate the stored state');
            self::assertArrayNotHasKey('spells', $dashboard);
            self::assertCount(5, $dashboard['character']);
            return $dashboard;
        };
        $initial = $assertEquivalent();
        self::assertCount(1, $initial['activeEffects']);
        self::assertSame(2, array_column($initial['character']['resources'], 'maximum', 'slug')['pool']);
        self::assertSame(0, $initial['state']['resources'][0]['currentValue']);
        $session->setParticipating(false)->setLevelUpAllowed(true);
        $state = $session->getState();
        $state['hitPoints']['current'] = 1;
        $state['progressions'][0]['currentValue'] = 1;
        $session->setState($state);
        $this->em->remove($effect); $this->em->flush();
        $changed = $assertEquivalent();
        self::assertFalse($changed['participating']);
        self::assertTrue($changed['levelUpAllowed']);
        self::assertSame(1, $changed['state']['hitPoints']['current']);
        self::assertSame([], $changed['activeEffects']);
        self::assertArrayNotHasKey('pool', array_column($changed['character']['resources'], 'maximum', 'slug'));
        $state['progressions'][0]['currentValue'] = 2;
        $session->setState($state)->setParticipating(true);
        $this->db->transactional(fn () => $this->service(CharacterRestService::class)->apply($session, \App\Entity\RestRequest::TYPE_LONG_REST));
        $rested = $assertEquivalent();
        self::assertSame(2, array_column($rested['state']['resources'], 'currentValue', 'id')['pool']);
        self::assertSame($state['progressions'], $rested['state']['progressions']);
    }

    public function testDashboardListIncludesInactiveStatesAndEnforcesOwnership(): void
    {
        $game = new GameSession($this->character->getCampaign(), 'dashboard-access', 'Dashboard access');
        $session = new CharacterSessionState($game, $this->character);
        $session->setParticipating(false);
        $foreign = (new User())->setEmail('foreign-dashboard@example.invalid')->setPassword('unused');
        foreach ([$game, $session, $foreign] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $tokens = $this->service('security.token_storage');
        $tokens->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken(
            $this->character->getCampaign()->getOwner(), 'main', ['ROLE_USER'],
        ));
        $controller = $this->service(\App\Controller\CharacterSessionStateController::class);
        $sessions = $this->service(\App\Repository\GameSessionRepository::class);
        $states = $this->service(\App\Repository\CharacterSessionStateRepository::class);
        try {
            $response = $controller->dashboard($game->getId(), $sessions, $states);
            $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(200, $response->getStatusCode());
            self::assertCount(1, $data['states']);
            self::assertFalse($data['states'][0]['participating']);
            self::assertSame(0, $data['states'][0]['controlledCreatureCount']);
            self::assertSame([], $data['states'][0]['controlledCreatures']);
            self::assertSame($session->getAccessToken(), $data['states'][0]['accessToken']);
            $tokens->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($foreign, 'main', ['ROLE_USER']));
            $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
            $controller->dashboard($game->getId(), $sessions, $states);
        } finally {
            $tokens->setToken(null);
        }
    }

    public function testPortalEndpointsPassTheirOwnSessionContext(): void
    {
        $grant = $this->spellGrant();
        $controller = $this->service(\App\Controller\PlayerSpellController::class);
        $choices = $this->service(CharacterFeatureSpellAbilityChoice::class);
        $game = (new GameSession($this->character->getCampaign(), 'portal', 'Portal'))->setStatus(GameSession::STATUS_LIVE);
        $session = new CharacterSessionState($game, $this->character, ['progressions'=>[['id'=>'story','currentValue'=>2]]]);
        $this->em->persist($game); $this->em->persist($session); $this->em->flush();
        $response = $controller->abilityChoices($session->getAccessToken(), $choices);
        self::assertCount(1, json_decode($response->getContent(), true)['choices']);
        $request = \Symfony\Component\HttpFoundation\Request::create('/', 'PUT', server:['CONTENT_TYPE'=>'application/json'], content:'{"ability":"charisma"}');
        $response = $controller->chooseAbility($session->getAccessToken(), $grant, $request, $choices);
        self::assertSame('charisma', json_decode($response->getContent(), true)['choices'][0]['chosenAbility']);
        $session->setState(['progressions'=>[['id'=>'story','currentValue'=>1]]]); $this->em->flush();
        self::assertSame([], json_decode($controller->abilityChoices($session->getAccessToken(), $choices)->getContent(), true)['choices']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
        $controller->chooseAbility($session->getAccessToken(), $grant, $request, $choices);
    }

    public function testIrreversibleUnlockAndProficiencyChoicesRetainTheirSemantics(): void
    {
        $grant = $this->spellGrant();
        $stealth = new ProficiencyDefinition('stealth', 'Stealth', \App\Enum\ProficiencyType::Skill);
        $rule = (new ProficiencyGrantRule('Choose'))->setCharacterFeatureDefinition($this->feature)->setChoiceCount(1)->addOption($stealth);
        $this->custom($rule);
        $this->em->persist($stealth); $this->em->persist($rule); $this->em->flush();
        $resolver = $this->service(CharacterProficiencyResolver::class);
        self::assertSame([], $resolver->resolve($this->character, ['story'=>2]));
        $this->service(\App\Service\CharacterProficiencyChoiceService::class)->replaceChoices($this->character, $rule, [$stealth]);
        $this->em->flush();
        self::assertSame(['stealth'], array_keys($resolver->resolve($this->character, ['story'=>2])));
        self::assertSame([], $resolver->resolve($this->character, ['story'=>1]));
        self::assertCount(1, $this->character->getProficiencyChoices());
        $this->progression->setIrreversible(true);
        self::assertSame([], $resolver->resolve($this->character, ['story'=>2]));
        $this->assignment->recordReachedValue(2); $this->em->flush();
        self::assertSame(['stealth'], array_keys($resolver->resolve($this->character, ['story'=>1])));
        $choices = $this->service(CharacterFeatureSpellAbilityChoice::class);
        self::assertCount(1, $choices->list($this->character, ['story'=>1]));
        $choices->choose($this->character, $grant, 'wisdom', ['story'=>1]);
        self::assertSame('wisdom', $choices->list($this->character)[0]['chosenAbility']);
    }

    public function testOfficialRaceAndFeatAbilitiesKeepTheirExistingChoiceMechanisms(): void
    {
        $race = new \App\Entity\CharacterRace('fixture-race', 'Race');
        $racial = new CharacterFeatureDefinition('racial', 'Racial gift');
        $feat = new \App\Entity\Feat('fixture-feat', 'Feat');
        $feat->setRequiresAbilityChoice(true);
        $featFeature = new CharacterFeatureDefinition('feat-gift', 'Feat gift');
        $assignment = (new \App\Entity\CharacterFeat($this->character, $feat))->setChosenAbility(\App\Enum\Ability::Intelligence);
        $this->character->setRace($race); $this->character->addFeat($assignment);
        foreach ([$race, $racial, $feat, $featFeature, $assignment, CharacterFeatureRule::forRace($racial, $race, 1), CharacterFeatureRule::forFeat($featFeature, $feat)] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $racialGrant = $this->spellGrant($racial);
        $featGrant = $this->spellGrant($featFeature);
        $choices = $this->service(CharacterFeatureSpellAbilityChoice::class);
        self::assertSame([$racialGrant], array_column($choices->list($this->character), 'grantId'));
        $choices->choose($this->character, $racialGrant, 'charisma');
        $casting = $this->service(CharacterFeatureSpellCastingResolver::class);
        self::assertSame('charisma', $casting->resolve($this->character, $racialGrant)['castingAbility']);
        self::assertSame('intelligence', $casting->resolve($this->character, $featGrant)['castingAbility']);
    }
}
