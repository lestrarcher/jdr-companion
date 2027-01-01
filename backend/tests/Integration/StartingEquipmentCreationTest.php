<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterBackground, CharacterClass, CharacterRace, CharacterStartingEquipmentGrant, CharacterSubclass, EquipmentPack, LanguageDefinition, MagicItem, ProficiencyDefinition, ProficiencyGrantRule, StartingEquipment, StartingEquipmentEntry as Entry, StartingEquipmentGroup as Group, StartingEquipmentOption as Option, User};
use App\Enum\{ProficiencyType, ReferenceOrigin};
use App\Service\{CharacterBuilderService, CharacterLevelUpService, StartingEquipmentGrantService, WizardSpellbookWriter};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class StartingEquipmentCreationTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private Campaign $campaign;
    private CharacterRace $race;
    private CharacterClass $class;
    private CharacterBackground $background;
    private StartingEquipment $classConfig;
    private StartingEquipment $backgroundConfig;
    private MagicItem $torch;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->service('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();

        // All application data is isolated. Exercise the new migration itself
        // and recreate the currently DBAL-managed feature-choice/spell tables.
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $previous = array_values(array_filter($metadata, static fn ($m) => $m->name !== CharacterStartingEquipmentGrant::class));
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($previous) as $sql) $this->temporarySql($sql);

        foreach (['Version20261108020000', 'Version20261215010000', 'Version20261108030000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $migration = 'DoctrineMigrations\\'.$version;
            foreach ($migration::statements() as $sql) $this->temporarySql($sql);
        }
        foreach (['Version20261022220000', 'Version20261023001000', 'Version20261104020000', 'Version20261228170000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            $migration = new $class($this->db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $query) $this->temporarySql($query->getStatement());
        }
        $this->db->executeStatement('ALTER TABLE feature_spell_grant ADD enabled BOOLEAN DEFAULT TRUE, ADD casting_ability VARCHAR(10), ADD casting_rules JSONB, ADD resource_definition_id INT, ADD managed_resource_id INT');
        $this->db->executeStatement('CREATE TEMP TABLE character_seen_beast (character_id INT NOT NULL REFERENCES character(id) ON DELETE CASCADE, beast_id INT NOT NULL REFERENCES beast(id) ON DELETE CASCADE, PRIMARY KEY (character_id, beast_id))');
        foreach ($metadata as $mapping) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$this->db->quoteIdentifier($mapping->getTableName())]));
        }
        foreach (['character', 'character_build', 'character_wallet', 'character_magic_item', 'character_class_level', 'magic_item', 'character_starting_equipment_grant', 'feature_choice_group', 'feature_choice_grant', 'character_feature_choice', 'feature_choice_legacy_rule', 'feature_spell_grant', 'character_feature_spell', 'character_spell_grant_ability_choice', 'character_seen_beast', 'pact_tome_entry'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        }

        // DBAL-managed choice tables must match the new build scope, only after
        // verifying that all mapped and auxiliary fixtures are temporary.
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        \App\Tests\SpellBuildScopeSchema::install($this->db);

        $owner = (new User())->setEmail('starting-creation@example.invalid')->setPassword('unused');
        $this->campaign = new Campaign($owner, 'starting-creation', 'Starting creation');
        $language = new LanguageDefinition('common', 'Commun');
        $this->race = (new CharacterRace('fixture-race', 'Race'))->setLanguages(['common'])->setLanguageChoiceCount(0);
        $this->class = new CharacterClass('fixture-fighter', 'Fighter', 10, 3);
        $this->background = new CharacterBackground('fixture-background', 'Background');
        foreach ([$owner, $this->campaign, $language, $this->race, $this->class, $this->background] as $entity) $this->em->persist($entity);
        $this->torch = $this->item('phb2014-gear-torch');
        $pack = (new EquipmentPack('fixture-pack', 'Sac'))->addItem($this->torch, 5);
        $this->em->persist($pack);
        $this->classConfig = (new StartingEquipment('fixture-class', $this->class))
            ->addEntry(Entry::pack('pack', $pack))
            ->addEntry(Entry::currency('coins', 500));
        $this->backgroundConfig = (new StartingEquipment('fixture-background', $this->background))
            ->addEntry(Entry::item('torch', $this->torch, 3))
            ->addEntry(Entry::currency('coins', 734));
        foreach ([$this->classConfig, $this->backgroundConfig] as $configuration) $this->em->persist($configuration);
        $this->em->flush();
    }

    private function temporarySql(string $sql): void
    {
        $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function service(string $id): object
    {
        return $this->kernel->getContainer()->get('test.service_container')->get($id);
    }

    private function item(string $key, string $category = 'gear', bool $magical = false): MagicItem
    {
        $item = new MagicItem(null, $key, null, null, ReferenceOrigin::Official);
        $item->setImportMetadata($key, 'Test only');
        if ($category === 'weapon') {
            $item->classify('weapon', $magical, true, 'hand', 'one');
        } elseif ($category === 'armor') {
            $item->classify('armor', $magical, true, 'armor');
        } else {
            $item->classify($category, $magical, false);
        }
        $this->em->persist($item);
        return $item;
    }

    private function selection(): array
    {
        return ['classConfigurationId' => $this->classConfig->getId(), 'backgroundConfigurationId' => $this->backgroundConfig->getId()];
    }

    private function create(string $slug, ?array $selection, ?CharacterClass $class = null, ?CharacterBackground $background = null, ?CharacterSubclass $subclass = null, array $training = [], bool $withoutBackground = false): Character
    {
        return $this->service(CharacterBuilderService::class)->create(
            campaign: $this->campaign,
            slug: $slug,
            name: $slug,
            playerName: null,
            type: Character::TYPE_PLAYER,
            race: $this->race,
            abilityScores: ['strength'=>14, 'dexterity'=>12, 'constitution'=>14, 'intelligence'=>12, 'wisdom'=>14, 'charisma'=>10],
            racialAbilityChoices: [],
            racialFeatChoices: [],
            startingClass: $class ?? $this->class,
            startingSubclass: $subclass,
            background: $withoutBackground ? null : ($background ?? $this->background),
            training: $training,
            startingEquipment: $selection,
        );
    }

    private function receipt(Character $character): ?CharacterStartingEquipmentGrant
    {
        return $this->em->getRepository(CharacterStartingEquipmentGrant::class)->findOneBy(['character' => $character]);
    }

    private function counts(): array
    {
        $result = [];
        foreach (['character', 'character_class_level', 'character_wallet', 'character_magic_item', 'character_starting_equipment_grant'] as $table) {
            $result[$table] = (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$table);
        }
        return $result;
    }

    public function testBuilderGrantsOnceAndLevelUpDoesNotGrantAgain(): void
    {
        $hero = $this->create('automatic', $this->selection());
        $receipt = $this->receipt($hero);
        self::assertNotNull($receipt);
        self::assertSame(1234, $receipt->getSnapshot()['amountCopper']);
        self::assertSame(12, $hero->getWallet()->getGoldPieces());
        self::assertSame(3, $hero->getWallet()->getSilverPieces());
        self::assertSame(4, $hero->getWallet()->getCopperPieces());
        self::assertCount(1, $hero->getMagicItems());
        $owned = $hero->getMagicItems()->first();
        self::assertSame(8, $owned->getQuantity());
        self::assertNull($owned->getEquippedSlot());
        self::assertSame([$owned->getId()], $receipt->getSnapshot()['items'][0]['ownedItemIds']);
        $stored = $this->db->fetchOne('SELECT snapshot FROM character_starting_equipment_grant WHERE character_id=?', [$hero->getId()]);
        self::assertSame($receipt->getSnapshot(), json_decode($stored, true, 512, JSON_THROW_ON_ERROR));
        $before = $this->counts();
        try {
            $this->service(StartingEquipmentGrantService::class)->grantForCreation($hero, $this->selection());
            self::fail('Duplicate attribution accepted.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('déjà', $exception->getMessage());
        }
        self::assertSame($before, $this->counts());
        $this->service(CharacterLevelUpService::class)->levelUp($hero, $this->class);
        self::assertSame(2, $hero->getTotalLevel());
        self::assertSame($before['character_magic_item'], $this->counts()['character_magic_item']);
        self::assertSame($before['character_starting_equipment_grant'], $this->counts()['character_starting_equipment_grant']);
        self::assertSame(12, $hero->getWallet()->getGoldPieces());
    }

    public function testExistingManualFlowAndExplicitManualBackground(): void
    {
        $manual = $this->create('manual', null);
        self::assertNull($this->receipt($manual));
        self::assertCount(0, $manual->getMagicItems());
        self::assertSame(0, $manual->getWallet()->getGoldPieces());
        $automatic = $this->create('manual-background', ['classConfigurationId'=>$this->classConfig->getId(), 'backgroundConfigurationId'=>null]);
        self::assertTrue($this->receipt($automatic)->getSnapshot()['manualBackground']);
        self::assertSame(5, $automatic->getMagicItems()->first()->getQuantity());
        self::assertSame(5, $automatic->getWallet()->getGoldPieces());
        self::assertCount(0, $manual->getMagicItems());
        $noBackground = $this->create('no-background', ['classConfigurationId'=>$this->classConfig->getId(), 'backgroundConfigurationId'=>null], withoutBackground: true);
        self::assertNull($noBackground->getBackground());
        self::assertFalse($this->receipt($noBackground)->getSnapshot()['manualBackground']);
        self::assertSame(5, $noBackground->getWallet()->getGoldPieces());
    }

    private function clericFixture(): array
    {
        $cleric = new CharacterClass('cleric', 'Clerc', 8, 1);
        $domain = new CharacterSubclass($cleric, 'fixture-domain', 'Domain');
        $clan = new CharacterBackground('clan-crafter-scag', 'Artisan de clan');
        $martial = new ProficiencyDefinition('martial-weapons', 'Armes de guerre', ProficiencyType::WeaponGroup);
        $heavy = new ProficiencyDefinition('heavy-armor', 'Armures lourdes', ProficiencyType::Armor);
        $smith = new ProficiencyDefinition('smiths-tools', 'Forge', ProficiencyType::Tool);
        $cook = new ProficiencyDefinition('cooks-utensils', 'Cuisine', ProficiencyType::Tool);
        $domainRule = (new ProficiencyGrantRule('Domain bonus'))->setCharacterSubclass($domain)->setImportKey('fixture-domain-mastery')->addOption($martial)->addOption($heavy);
        $toolRule = (new ProficiencyGrantRule('Tool choice'))->setCharacterBackground($clan)->setImportKey('fixture-tool-mastery')->setChoiceCount(1)->addOption($smith)->addOption($cook);
        foreach ([$cleric, $domain, $clan, $martial, $heavy, $smith, $cook, $domainRule, $toolRule] as $entity) $this->em->persist($entity);

        $hammer = $this->item('phb2014-weapon-warhammer', 'weapon');
        $hammer->configureWeaponProfile(['proficiency'=>'warhammer','group'=>'martial-weapons','mode'=>'melee','dice'=>'1d8','damageType'=>'bludgeoning','properties'=>[], 'attackBonus'=>0,'damageBonus'=>0]);
        $chain = $this->item('phb2014-armor-chain-mail', 'armor');
        $chain->configureArmor('heavy', 16);
        $smithTool = $this->item('phb2014-tool-smith');
        $cookTool = $this->item('phb2014-tool-cook');
        $class = new StartingEquipment('phb2014-start-cleric', $cleric);
        $weapon = new Group($class, 'weapon', 'Arme');
        (new Option($weapon, 'warhammer', 'Marteau'))->addEntry(Entry::item('warhammer', $hammer));
        $armor = new Group($class, 'armor', 'Armure');
        (new Option($armor, 'chain-mail', 'Cotte'))->addEntry(Entry::item('chain-mail', $chain));
        $background = (new StartingEquipment('phb2014-start-clan-crafter-scag', $clan))->addEntry(Entry::choice('proficient-artisan-tools', [$smithTool, $cookTool]));
        foreach ([$class, $background] as $configuration) $this->em->persist($configuration);
        $this->em->flush();
        $selection = [
            'classConfigurationId' => $class->getId(), 'backgroundConfigurationId' => $background->getId(),
            'classChoices' => ['groups'=>['weapon'=>['warhammer'], 'armor'=>['chain-mail']]],
            'backgroundChoices' => ['entries'=>['fixed/proficient-artisan-tools'=>[$smithTool->getId()]]],
        ];
        return [$cleric, $domain, $clan, $selection, $toolRule, $smith, $cook, $smithTool, $cookTool];
    }

    public function testActualSubclassAndSelectedToolMasteriesAuthorizeTheGrant(): void
    {
        [$cleric, $domain, $clan, $selection, $rule, $smith, , $smithTool] = $this->clericFixture();
        $hero = $this->create('cleric', $selection, $cleric, $clan, $domain, ['proficiencyChoices'=>[['ruleId'=>$rule->getId(), 'proficiencyIds'=>[$smith->getId()]]]]);
        $result = $this->receipt($hero)->getSnapshot();
        self::assertCount(3, $result['items']);
        self::assertContains($smithTool->getId(), array_column($result['items'], 'itemId'));
        foreach ($hero->getMagicItems() as $owned) self::assertNull($owned->getEquippedSlot());
    }

    public function testEquipmentPreviewUsesProposedTrainingWithoutCreatingCharacter(): void
    {
        [$cleric, $domain, $clan, $selection, $rule, $smith, $cook, $smithTool, $cookTool] = $this->clericFixture();
        $before = $this->counts();
        $preview = (new Character($this->campaign, 'preview', 'Preview', Character::TYPE_PLAYER))
            ->setRace($this->race)->setBackground($clan);
        $preview->addClassLevel(new \App\Entity\CharacterClassLevel($preview, $cleric, 1, $domain));
        $training = $this->service(\App\Service\CharacterTrainingService::class);
        $projector = $this->service(\App\Service\StartingEquipmentPreview::class);
        $initial = $projector->describe($preview, $cleric);
        self::assertTrue($initial['classConfigurations'][0]['view']['groups'][0]['options'][0]['available']);
        self::assertTrue($initial['classConfigurations'][0]['view']['groups'][1]['options'][0]['available']);
        self::assertFalse($initial['backgroundConfigurations'][0]['view']['entries'][0]['available']);

        $training->apply($preview, ['proficiencyChoices'=>[['ruleId'=>$rule->getId(), 'proficiencyIds'=>[$smith->getId()]]]], $this->campaign->getOwner(), false);
        $first = $projector->describe($preview, $cleric);
        self::assertSame([$smithTool->getId()], array_column($first['backgroundConfigurations'][0]['view']['entries'][0]['candidates'], 'itemId'));
        $training->apply($preview, ['proficiencyChoices'=>[['ruleId'=>$rule->getId(), 'proficiencyIds'=>[$cook->getId()]]]], $this->campaign->getOwner(), false);
        $second = $projector->describe($preview, $cleric);
        self::assertSame([$cookTool->getId()], array_column($second['backgroundConfigurations'][0]['view']['entries'][0]['candidates'], 'itemId'));
        self::assertNull($preview->getId());
        self::assertSame($before, $this->counts());
    }

    public function testEquipmentPreviewResolvesMasteryFromAProposedFeatureChoiceOnly(): void
    {
        [$cleric, $domain, $clan, , , $smith, , $smithTool] = $this->clericFixture();
        $source = new \App\Entity\CharacterFeatureDefinition('fixture-equipment-source', 'Source');
        $option = new \App\Entity\CharacterFeatureDefinition('fixture-equipment-option', 'Option');
        $featureRule = \App\Entity\CharacterFeatureRule::forClass($source, $cleric, 1);
        $proficiency = (new ProficiencyGrantRule('Feature mastery'))->setCharacterFeatureDefinition($option)
            ->setImportKey('fixture-equipment-feature-mastery')->addOption($smith);
        foreach ([$source, $option, $featureRule, $proficiency] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->db->insert('feature_choice_group', ['key'=>'fixture-equipment-group', 'name'=>'Choice']);
        $this->db->insert('feature_choice_option', ['key'=>'fixture-equipment-option', 'group_key'=>'fixture-equipment-group', 'feature_id'=>$option->getId()]);
        $this->db->insert('feature_choice_grant', ['key'=>'fixture-equipment-grant', 'group_key'=>'fixture-equipment-group', 'rule_id'=>$featureRule->getId(), 'choice_count'=>1]);

        $before = $this->counts();
        $preview = (new Character($this->campaign, 'preview', 'Preview', Character::TYPE_PLAYER))
            ->setRace($this->race)->setBackground($clan);
        $preview->addClassLevel(new \App\Entity\CharacterClassLevel($preview, $cleric, 1, $domain));
        $projector = $this->service(\App\Service\StartingEquipmentPreview::class);
        $initial = $projector->describe($preview, $cleric);
        self::assertFalse($initial['backgroundConfigurations'][0]['view']['entries'][0]['available']);
        $selected = $projector->describe($preview, $cleric, [['grantKey'=>'fixture-equipment-grant', 'optionKey'=>'fixture-equipment-option', 'slot'=>1]]);
        self::assertSame([$smithTool->getId()], array_column($selected['backgroundConfigurations'][0]['view']['entries'][0]['candidates'], 'itemId'));
        try {
            $projector->describe($preview, $cleric, [['grantKey'=>'fixture-equipment-grant', 'optionKey'=>'forged-option', 'slot'=>1]]);
            self::fail('Forged preview feature accepted.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('indisponible', $exception->getMessage());
        }
        self::assertSame($before, $this->counts());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_feature_choice'));
    }

    public function testUnmasteredToolRejectsAndRollsBackTheWholeCreation(): void
    {
        [$cleric, $domain, $clan, $selection, $rule, , $cook] = $this->clericFixture();
        $before = $this->counts();
        try {
            $this->create('rejected-cleric', $selection, $cleric, $clan, $domain, ['proficiencyChoices'=>[['ruleId'=>$rule->getId(), 'proficiencyIds'=>[$cook->getId()]]]]);
            self::fail('Unmastered tool accepted.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Objet non autorisé', $exception->getMessage());
        }
        self::assertSame($before, $this->counts());
    }

    public function testFailureAfterFirstAcquisitionRollsBackAllWrites(): void
    {
        $scroll = $this->item('srd-5.1:magic-item:spell-scroll', 'scroll', true);
        $this->classConfig->addEntry(Entry::item('unconfigured-scroll', $scroll));
        $this->em->flush();
        $before = $this->counts();
        try {
            $this->create('rollback', $this->selection());
            self::fail('Unconfigured variable spell scroll accepted.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('sort inscrit', $exception->getMessage());
        }
        self::assertSame($before, $this->counts());
    }

    public function testDeferredManualHandlingIsExplicitAndReceipted(): void
    {
        $sailor = new CharacterBackground('sailor-phb', 'Marin');
        $configuration = (new StartingEquipment('phb2014-start-sailor-phb', $sailor))->addEntry(Entry::currency('coins', 200));
        foreach ([$sailor, $configuration] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $selection = ['classConfigurationId'=>$this->classConfig->getId(), 'backgroundConfigurationId'=>$configuration->getId(), 'deferredHandling'=>'manual'];
        $hero = $this->create('sailor', $selection, background: $sailor);
        $receipt = $this->receipt($hero)->getSnapshot();
        self::assertSame('manual', $receipt['deferredHandling']);
        self::assertSame('lucky-charm', $receipt['deferredRequirements'][0]['key']);
        self::assertSame(7, $hero->getWallet()->getGoldPieces());
    }

    public function testUnconfirmedDeferredHandlingDoesNotCreateCharacter(): void
    {
        $sailor = new CharacterBackground('sailor-phb', 'Marin');
        $config = (new StartingEquipment('phb2014-start-sailor-phb', $sailor))->addEntry(Entry::currency('coins', 200));
        foreach ([$sailor, $config] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $before = $this->counts();
        try {
            $this->create('sailor-rejected', ['classConfigurationId'=>$this->classConfig->getId(), 'backgroundConfigurationId'=>$config->getId()], background: $sailor);
            self::fail('Deferred requirements silently skipped.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('restent à choisir', $exception->getMessage());
        }
        self::assertSame($before, $this->counts());
    }

    private function trinketFixture(\App\Enum\StartingTrinketMode $mode, int $count = 1, bool $draft = false): \App\Entity\StartingEquipmentTrinketGrant
    {
        $table = new \App\Entity\StartingTrinketTable('fixture-trinkets', 'Babioles de test', 100, entries: $draft ? [] : [
            ['key'=>'amber-thread', 'from'=>1, 'to'=>20, 'name'=>'Fil ambré', 'description'=>'Un fil lisse.'],
            ['key'=>'glass-leaf', 'from'=>21, 'to'=>100, 'name'=>'Feuille de verre', 'description'=>null],
        ]);
        $grant = new \App\Entity\StartingEquipmentTrinketGrant($this->backgroundConfig, $table, 'fixture-trinket', $mode, $count);
        $this->em->persist($table);
        $this->em->persist($grant);
        $this->em->flush();
        return $grant;
    }

    public function testTrinketPreviewAndSelectedResultBecomePersonalInventory(): void
    {
        $grant = $this->trinketFixture(\App\Enum\StartingTrinketMode::ChooseOrRoll);
        $before = $this->counts();
        $preview = (new Character($this->campaign, 'preview-trinket', 'Preview', Character::TYPE_PLAYER))
            ->setRace($this->race)->setBackground($this->background);
        $preview->addClassLevel(new \App\Entity\CharacterClassLevel($preview, $this->class, 1));
        $view = $this->service(\App\Service\StartingEquipmentPreview::class)->describe($preview, $this->class);
        $requirement = $view['backgroundConfigurations'][0]['view']['deferredRequirements'][0];
        self::assertSame($grant->getId(), $requirement['grantId']);
        self::assertSame([1, 21], array_column($requirement['table']['entries'], 'from'));
        self::assertSame($before, $this->counts());
        $hero = $this->create('trinket-choose', $this->selection() + [
            'trinketChoices'=>[['grantId'=>$grant->getId(), 'method'=>'choose', 'keys'=>['amber-thread']]],
        ]);
        $snapshot = $this->receipt($hero)->getSnapshot();
        self::assertSame([], $snapshot['deferredRequirements']);
        self::assertCount(1, $snapshot['trinkets']);
        $item = $this->em->find(\App\Entity\CharacterMagicItem::class, $snapshot['trinkets'][0]['ownedItemId']);
        self::assertSame($hero, $item->getCharacter());
        self::assertNull($item->getMagicItem());
        self::assertSame('Fil ambré', $item->getDisplayName());
        self::assertSame('Un fil lisse.', $item->getCustomDescription());
        self::assertSame(1, $item->getQuantity());
    }

    public function testReportedPhysicalRollUsesInclusiveRange(): void
    {
        $grant = $this->trinketFixture(\App\Enum\StartingTrinketMode::Roll, 2);
        $hero = $this->create('trinket-roll', $this->selection() + [
            'trinketChoices'=>[['grantId'=>$grant->getId(), 'method'=>'roll', 'rolls'=>[20, 21]]],
        ]);
        $snapshot = $this->receipt($hero)->getSnapshot();
        self::assertSame([], $snapshot['deferredRequirements']);
        self::assertSame([20, 21], array_column($snapshot['trinkets'], 'roll'));
        self::assertSame(['amber-thread', 'glass-leaf'], array_column($snapshot['trinkets'], 'key'));
    }

    public function testPersonalAlternativeCanSatisfyDraftTable(): void
    {
        $grant = $this->trinketFixture(\App\Enum\StartingTrinketMode::ChoosePersonalOrRoll, draft: true);
        $hero = $this->create('trinket-personal', $this->selection() + [
            'trinketChoices'=>[['grantId'=>$grant->getId(), 'method'=>'personal', 'name'=>'  Souvenir  ', 'description'=>'De mon premier voyage.']],
        ]);
        $snapshot = $this->receipt($hero)->getSnapshot();
        self::assertSame([], $snapshot['deferredRequirements']);
        self::assertSame('Souvenir', $snapshot['trinkets'][0]['name']);
    }

    public function testDuplicateReportedTrinketRollsRollbackCreation(): void
    {
        $grant = $this->trinketFixture(\App\Enum\StartingTrinketMode::Roll, 2);
        $before = $this->counts();
        try {
            $this->create('trinket-duplicate', $this->selection() + [
                'trinketChoices'=>[['grantId'=>$grant->getId(), 'method'=>'roll', 'rolls'=>[1, 20]]],
            ]);
            self::fail('Duplicate result accepted.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('déjà obtenue', $exception->getMessage());
        }
        self::assertSame($before, $this->counts());
    }

    public function testForeignTrinketGrantIsRejectedEvenWithManualConfirmation(): void
    {
        $grant = $this->trinketFixture(\App\Enum\StartingTrinketMode::ChooseOrRoll);
        $before = $this->counts();
        try {
            $this->create('trinket-unselected', [
                'classConfigurationId'=>$this->classConfig->getId(), 'backgroundConfigurationId'=>null,
                'deferredHandling'=>'manual',
                'trinketChoices'=>[['grantId'=>$grant->getId(), 'method'=>'choose', 'keys'=>['amber-thread']]],
            ]);
            self::fail('Grant from unselected configuration accepted.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('inconnue', $exception->getMessage());
        }
        self::assertSame($before, $this->counts());
    }

    public function testWizardUsesOneFunctionalBookAndNeverTheGenericGearBook(): void
    {
        $wizard = new CharacterClass('wizard', 'Magicien', 6, 2);
        $generic = $this->item('phb2014-gear-spellbook');
        $configuration = (new StartingEquipment('phb2014-start-wizard', $wizard))->addEntry(Entry::item('spellbook', $generic));
        foreach ([$wizard, $configuration] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $hero = $this->create('wizard', ['classConfigurationId'=>$configuration->getId(), 'backgroundConfigurationId'=>null], $wizard);
        self::assertCount(1, $hero->getMagicItems());
        $book = $hero->getMagicItems()->first();
        self::assertSame('spellbook', $book->getMagicItem()->getCategory());
        self::assertNotSame($generic->getId(), $book->getMagicItem()->getId());
        self::assertSame('individual', $book->getMagicItem()->getQuantityMode());
        self::assertSame($book->getId(), $this->service(WizardSpellbookWriter::class)->ensureBook($hero));
        self::assertCount(1, $hero->getMagicItems());
        self::assertSame($generic->getId(), $this->receipt($hero)->getSnapshot()['items'][0]['requestedItemId']);
    }

    public function testSelectionShapeNeverAcceptsClientQuantitiesOrMasteries(): void
    {
        foreach ([
            [],
            ['classConfigurationId'=>1],
            ['classConfigurationId'=>'1','backgroundConfigurationId'=>null],
            ['classConfigurationId'=>1,'backgroundConfigurationId'=>null,'amountCopper'=>500],
            ['classConfigurationId'=>1,'backgroundConfigurationId'=>null,'masteries'=>[1]],
            ['classConfigurationId'=>1,'backgroundConfigurationId'=>null,'classChoices'=>null],
            ['classConfigurationId'=>1,'backgroundConfigurationId'=>null,'deferredHandling'=>'ignore'],
        ] as $invalid) {
            try {
                StartingEquipmentGrantService::selection($invalid);
                self::fail('Invalid payload accepted.');
            } catch (\DomainException) {
                self::assertTrue(true);
            }
        }
        self::assertNull(StartingEquipmentGrantService::selection(null));
    }
}
