<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, CharacterBackground, CharacterClass, EquipmentPack, MagicItem, StartingEquipment, StartingEquipmentEntry as Entry, StartingEquipmentGroup as Group, StartingEquipmentOption as Option, StartingEquipmentTrinketGrant, StartingTrinketTable, User};
use App\Enum\{ReferenceOrigin, StartingTrinketMode};
use App\Service\{StartingEquipmentMasteries, StartingEquipmentResolver, StartingEquipmentValidator};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class StartingEquipmentResolverTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private StartingEquipmentResolver $resolver;
    private Campaign $campaign;
    private CharacterClass $class;
    private CharacterBackground $background;
    private StartingEquipment $classConfig;
    private StartingEquipment $backgroundConfig;
    private MagicItem $sword;
    private MagicItem $torch;
    private MagicItem $otherSword;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        foreach (['starting_equipment', 'magic_item', 'character_magic_item', 'character_wallet', 'starting_equipment_trinket_grant'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        }

        $owner = (new User())->setEmail('resolver@example.invalid')->setPassword('unused');
        $this->campaign = new Campaign($owner, 'resolver-campaign', 'Resolver campaign');
        $this->class = new CharacterClass('fixture-fighter', 'Fighter', 10, 3);
        $this->background = new CharacterBackground('fixture-background', 'Background');
        foreach ([$owner, $this->campaign, $this->class, $this->background] as $entity) $this->em->persist($entity);
        $this->sword = $this->item('weapon-longsword', 'Épée longue', 'martial-weapons');
        $this->otherSword = $this->item('weapon-other-sword', 'Épée longue', 'martial-weapons');
        $this->torch = $this->item('gear-torch', 'Torche');
        $pack = (new EquipmentPack('fixture-pack', 'Sac'))->addItem($this->torch, 5);
        $this->em->persist($pack);
        $this->classConfig = (new StartingEquipment('fixture-class', $this->class))
            ->addEntry(Entry::pack('pack', $pack, 2))
            ->addEntry(Entry::currency('coins', 500));
        $group = new Group($this->classConfig, 'weapons', 'Weapons');
        (new Option($group, 'two', 'Two'))->addEntry(Entry::catalogue('martial', 'weapon', 2, allowDuplicates: true, magical: false, weaponGroup: 'martial-weapons'));
        (new Option($group, 'one', 'One'))->addEntry(Entry::item('sword', $this->sword));
        $this->backgroundConfig = (new StartingEquipment('fixture-background', $this->background))
            ->addEntry(Entry::item('torch', $this->torch, 3))
            ->addEntry(Entry::currency('coins', 1000))
            ->addEntry(Entry::choice('keepsake', [$this->sword, $this->otherSword]));
        foreach ([$this->classConfig, $this->backgroundConfig] as $configuration) $this->em->persist($configuration);
        $this->em->flush();
        $this->resolver = new StartingEquipmentResolver($this->em, new StartingEquipmentValidator($this->em));
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function item(string $key, string $name, ?string $weaponGroup = null): MagicItem
    {
        $item = new MagicItem(null, $name, null, null, ReferenceOrigin::Official);
        $item->setImportMetadata('phb2014-'.$key, 'Test only');
        if ($weaponGroup !== null) {
            $item->classify('weapon', false, true, 'hand', 'one');
            $item->configureWeaponProfile(['proficiency'=>'longsword', 'group'=>$weaponGroup, 'mode'=>'melee', 'dice'=>'1d8', 'damageType'=>'slashing', 'properties'=>[], 'attackBonus'=>0, 'damageBonus'=>0]);
        } else {
            $item->classify('gear', false, false);
        }
        $this->em->persist($item);
        return $item;
    }

    private function validClassChoices(): array
    {
        return ['groups' => ['weapons' => ['two']], 'entries' => ['groups/weapons/two/martial' => [$this->sword->getId(), $this->sword->getId()]]];
    }

    private function validBackgroundChoices(): array
    {
        return ['entries' => ['fixed/keepsake' => [$this->otherSword->getId()]]];
    }

    private function resolve(?array $classChoices = null, ?array $backgroundChoices = null): array
    {
        return $this->resolver->resolve($this->campaign, $this->class, $this->background, $this->classConfig->getId(), $this->backgroundConfig->getId(), $classChoices ?? $this->validClassChoices(), $backgroundChoices ?? $this->validBackgroundChoices(), new StartingEquipmentMasteries());
    }

    private function reject(callable $action): void
    {
        try {
            $action();
            self::fail('Sélection invalide acceptée.');
        } catch (\DomainException) {
            self::assertTrue(true);
        }
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['magic_item', 'character_magic_item', 'character_wallet', 'starting_equipment', 'starting_equipment_entry', 'starting_equipment_trinket_grant'] as $table) {
            $result[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }
        return $result;
    }

    public function testPreviewAndResolutionAreReadOnlyAndAggregateByCatalogueId(): void
    {
        $before = $this->snapshot();
        $view = $this->resolver->describe($this->campaign, $this->class, $this->classConfig->getId(), new StartingEquipmentMasteries());
        self::assertSame('class', $view['sourceType']);
        self::assertSame(10, $view['entries'][0]['items'][0]['quantity']);
        self::assertSame('groups/weapons/two/martial', $view['groups'][0]['options'][0]['entries'][0]['path']);
        self::assertTrue($view['groups'][0]['options'][0]['entries'][0]['allowDuplicates']);
        $result = $this->resolve();
        self::assertSame(1500, $result['amountCopper']);
        self::assertFalse($result['hasUnresolvedRequirements']);
        self::assertSame([], $result['deferredRequirements']);
        self::assertCount(3, $result['items']);
        $byId = array_column($result['items'], 'quantity', 'itemId');
        self::assertSame(13, $byId[$this->torch->getId()]);
        self::assertSame(2, $byId[$this->sword->getId()]);
        self::assertSame(1, $byId[$this->otherSword->getId()]);
        self::assertSame($result, $this->resolve());
        $this->em->flush();
        self::assertSame($before, $this->snapshot());
    }

    public function testRejectsIncompleteExtraForgedOrUnselectedChoices(): void
    {
        $before = $this->snapshot();
        $id = $this->sword->getId();
        $path = 'groups/weapons/two/martial';
        foreach ([
            [],
            ['groups'=>['weapons'=>['two']]],
            ['groups'=>['weapons'=>['two','two']], 'entries'=>[$path=>[$id,$id]]],
            ['groups'=>['weapons'=>['unknown']], 'entries'=>[$path=>[$id,$id]]],
            ['groups'=>['weapons'=>['two']], 'entries'=>[$path=>[$id]]],
            ['groups'=>['weapons'=>['two']], 'entries'=>[$path=>[(string)$id,$id]]],
            ['groups'=>['weapons'=>['two']], 'entries'=>[$path=>[$id,$this->torch->getId()]]],
            ['groups'=>['weapons'=>['two']], 'entries'=>[$path=>[$id,$id],'fixed/pack'=>[$id]]],
            ['groups'=>['weapons'=>['one']], 'entries'=>[$path=>[$id,$id]]],
            ['groups'=>['weapons'=>['one'],'forged'=>['one']]],
            ['groups'=>['weapons'=>['one']], 'amountCopper'=>50000],
            ['groups'=>null],
        ] as $invalid) {
            $this->reject(fn () => $this->resolve($invalid));
        }
        $this->reject(fn () => $this->resolve(backgroundChoices: ['entries'=>['fixed/keepsake'=>[$this->torch->getId()]]]));
        $this->reject(fn () => $this->resolve(backgroundChoices: ['entries'=>['fixed/keepsake'=>[$id,$id]]]));
        self::assertSame($before, $this->snapshot());
    }

    public function testExplicitScopeAndSourceSelection(): void
    {
        $owner = $this->campaign->getOwner();
        $otherOwner = (new User())->setEmail('foreign-resolver@example.invalid')->setPassword('unused');
        $otherCampaign = new Campaign($owner, 'other-resolver', 'Other');
        $foreignItem = new MagicItem(null, 'Foreign tool', null, $otherOwner);
        $foreignItem->classify('gear', false, false);
        foreach ([$otherOwner, $otherCampaign, $foreignItem] as $entity) $this->em->persist($entity);
        $private = (new StartingEquipment('private-class', $this->class, $owner))->addEntry(Entry::currency('coins', 100));
        $local = (new StartingEquipment('local-class', $this->class, campaign: $this->campaign))->addEntry(Entry::catalogue('gear', 'gear'));
        $foreign = (new StartingEquipment('foreign-class', $this->class, $otherOwner))->addEntry(Entry::currency('coins', 200));
        $other = (new StartingEquipment('other-class', $this->class, campaign: $otherCampaign))->addEntry(Entry::currency('coins', 300));
        foreach ([$private, $local, $foreign, $other] as $configuration) $this->em->persist($configuration);
        $this->em->flush();
        $available = $this->resolver->availableConfigurations($this->campaign, $this->class);
        self::assertSame([$this->classConfig->getId(), $private->getId(), $local->getId()], array_column($available, 'id'));
        self::assertSame(['official', 'private', 'campaign'], array_column($available, 'scope'));
        $masteries = new StartingEquipmentMasteries();
        foreach ([$foreign, $other, $this->backgroundConfig] as $invisible) {
            $this->reject(fn () => $this->resolver->describe($this->campaign, $this->class, $invisible->getId(), $masteries));
        }
        $view = $this->resolver->describe($this->campaign, $this->class, $local->getId(), $masteries);
        self::assertNotContains($foreignItem->getId(), array_column($view['entries'][0]['candidates'], 'itemId'));
        $this->reject(fn () => $this->resolver->resolve($this->campaign, $this->class, $this->background, $local->getId(), $this->backgroundConfig->getId(), ['entries'=>['fixed/gear'=>[$foreignItem->getId()]]], $this->validBackgroundChoices(), $masteries));
        $resolved = $this->resolver->resolve($this->campaign, $this->class, $this->background, $private->getId(), $this->backgroundConfig->getId(), [], $this->validBackgroundChoices(), $masteries);
        self::assertSame(1100, $resolved['amountCopper']);
    }

    public function testConditionalClericAlternativesAndMasteredTools(): void
    {
        $cleric = new CharacterClass('cleric', 'Clerc', 8, 1);
        $clan = new CharacterBackground('clan-crafter-scag', 'Artisan de clan');
        $warhammer = $this->item('weapon-warhammer', 'Marteau', 'martial-weapons');
        $chain = $this->item('armor-chain-mail', 'Cotte de mailles');
        $tool = $this->item('tool-smith', 'Outils de forgeron');
        $otherTool = $this->item('tool-cook', 'Outils de cuisinier');
        foreach ([$cleric, $clan] as $source) $this->em->persist($source);
        $class = new StartingEquipment('phb2014-start-cleric', $cleric);
        $weapon = new Group($class, 'weapon', 'Arme');
        (new Option($weapon, 'warhammer', 'Marteau'))->addEntry(Entry::item('warhammer', $warhammer));
        (new Option($weapon, 'mace', 'Masse'))->addEntry(Entry::item('mace', $this->sword));
        $armor = new Group($class, 'armor', 'Armure');
        (new Option($armor, 'chain-mail', 'Cotte'))->addEntry(Entry::item('chain-mail', $chain));
        (new Option($armor, 'leather', 'Cuir'))->addEntry(Entry::item('leather', $this->torch));
        $background = (new StartingEquipment('phb2014-start-clan-crafter-scag', $clan))->addEntry(Entry::choice('proficient-artisan-tools', [$tool, $otherTool]));
        foreach ([$class, $background] as $configuration) $this->em->persist($configuration);
        $this->em->flush();

        $empty = new StartingEquipmentMasteries();
        $view = $this->resolver->describe($this->campaign, $cleric, $class->getId(), $empty);
        self::assertFalse($view['groups'][0]['options'][0]['available']);
        self::assertFalse($view['groups'][1]['options'][0]['available']);
        self::assertTrue($view['groups'][0]['options'][1]['available']);
        $view = $this->resolver->describe($this->campaign, $clan, $background->getId(), $empty);
        self::assertFalse($view['entries'][0]['available']);
        $choices = ['groups'=>['weapon'=>['warhammer'], 'armor'=>['chain-mail']]];
        $tools = ['entries'=>['fixed/proficient-artisan-tools'=>[$tool->getId()]]];
        $this->reject(fn () => $this->resolver->resolve($this->campaign, $cleric, $clan, $class->getId(), $background->getId(), $choices, $tools, $empty));
        $masteries = new StartingEquipmentMasteries([$warhammer->getId(), $chain->getId(), $tool->getId()]);
        $view = $this->resolver->describe($this->campaign, $clan, $background->getId(), $masteries);
        self::assertSame([$tool->getId()], array_column($view['entries'][0]['candidates'], 'itemId'));
        $result = $this->resolver->resolve($this->campaign, $cleric, $clan, $class->getId(), $background->getId(), $choices, $tools, $masteries);
        self::assertCount(3, $result['items']);
        $this->reject(fn () => $this->resolver->resolve($this->campaign, $cleric, $clan, $class->getId(), $background->getId(), $choices, ['entries'=>['fixed/proficient-artisan-tools'=>[$otherTool->getId()]]], $masteries));
    }

    public function testDuplicatePolicyAndAggregateLimits(): void
    {
        $class = new CharacterClass('fixture-limits', 'Limits', 8, 3);
        $this->em->persist($class);
        $configuration = (new StartingEquipment('fixture-limits', $class))
            ->addEntry(Entry::item('fixed', $this->torch, 9998))
            ->addEntry(Entry::choice('distinct', [$this->sword, $this->otherSword], 2));
        $this->em->persist($configuration);
        $this->em->flush();
        $masteries = new StartingEquipmentMasteries();
        $choice = ['entries'=>['fixed/distinct'=>[$this->sword->getId(), $this->otherSword->getId()]]];
        $this->reject(fn () => $this->resolver->resolve($this->campaign, $class, $this->background, $configuration->getId(), $this->backgroundConfig->getId(), $choice, $this->validBackgroundChoices(), $masteries));
        $this->reject(fn () => $this->resolver->resolve($this->campaign, $class, $this->background, $configuration->getId(), $this->backgroundConfig->getId(), ['entries'=>['fixed/distinct'=>[$this->sword->getId(), $this->sword->getId()]]], $this->validBackgroundChoices(), $masteries));
        $pack = (new EquipmentPack('huge-pack', 'Huge'))->addItem($this->torch, 5000);
        $this->em->persist($pack);
        $tooBig = (new StartingEquipment('huge-pack-config', $class, $this->campaign->getOwner()))->addEntry(Entry::pack('pack', $pack, 2));
        $this->em->persist($tooBig);
        $this->em->flush();
        $this->reject(fn () => $this->resolver->describe($this->campaign, $class, $tooBig->getId(), $masteries));
        $money = (new StartingEquipment('money-config', $class, campaign: $this->campaign))
            ->addEntry(Entry::currency('coins', 2147483647));
        $this->em->persist($money);
        $this->em->flush();
        $this->reject(fn () => $this->resolver->resolve($this->campaign, $class, $this->background, $money->getId(), $this->backgroundConfig->getId(), [], $this->validBackgroundChoices(), $masteries));
    }

    public function testDeferredObligationsNeverDisappearOrTriggerARoll(): void
    {
        $sailor = new CharacterBackground('sailor-phb', 'Marin');
        $urchin = new CharacterBackground('urchin-phb', 'Enfant des rues');
        foreach ([$sailor, $urchin] as $source) $this->em->persist($source);
        $sailorConfig = (new StartingEquipment('phb2014-start-sailor-phb', $sailor))->addEntry(Entry::currency('coins', 100));
        $urchinConfig = (new StartingEquipment('phb2014-start-urchin-phb', $urchin))->addEntry(Entry::currency('coins', 100));
        foreach ([$sailorConfig, $urchinConfig] as $configuration) $this->em->persist($configuration);
        $this->em->flush();
        $masteries = new StartingEquipmentMasteries();
        $resolve = fn () => $this->resolver->resolve($this->campaign, $this->class, $sailor, $this->classConfig->getId(), $sailorConfig->getId(), $this->validClassChoices(), [], $masteries);
        $pending = $resolve();
        self::assertTrue($pending['hasUnresolvedRequirements']);
        self::assertSame('lucky-charm', $pending['deferredRequirements'][0]['key']);
        self::assertNull($pending['deferredRequirements'][0]['grantId']);

        $table = new StartingTrinketTable('fixture-trinkets', 'Fixture', 100);
        $grant = new StartingEquipmentTrinketGrant($sailorConfig, $table, 'lucky-charm', StartingTrinketMode::ChoosePersonalOrRoll, 1);
        foreach ([$table, $grant] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $before = $this->snapshot();
        $pending = $resolve();
        self::assertSame($grant->getId(), $pending['deferredRequirements'][0]['grantId']);
        self::assertFalse($pending['deferredRequirements'][0]['tableReady']);
        self::assertTrue($pending['hasUnresolvedRequirements']);
        self::assertSame($pending, $resolve());
        $table->fill([['key'=>'fixture-token', 'from'=>1, 'to'=>100, 'name'=>'Jeton de test']]);
        $this->em->flush();
        $before = $this->snapshot();
        $ready = $resolve();
        self::assertTrue($ready['deferredRequirements'][0]['tableReady']);
        self::assertTrue($ready['hasUnresolvedRequirements']);
        self::assertSame($ready, $resolve());
        $view = $this->resolver->describe($this->campaign, $urchin, $urchinConfig->getId(), $masteries);
        self::assertSame('companion', $view['deferredRequirements'][0]['kind']);
        self::assertSame('pet-mouse', $view['deferredRequirements'][0]['key']);
        $this->em->flush();
        self::assertSame($before, $this->snapshot());
    }
}
