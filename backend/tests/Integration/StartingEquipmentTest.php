<?php
declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, CharacterBackground, CharacterClass, EquipmentPack, EquipmentPackItem, MagicItem, StartingEquipment,
    StartingEquipmentEntry as Entry, StartingEquipmentGroup as Group, StartingEquipmentOption as Option, User};
use App\Enum\ReferenceOrigin;
use App\Service\StartingEquipmentValidator;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StartingEquipmentTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private StartingEquipmentValidator $validator;
    private CharacterClass $fighter;
    private CharacterBackground $background;
    private array $items = [];

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true); $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $new = [StartingEquipment::class, Group::class, Option::class, Entry::class, EquipmentPack::class, EquipmentPackItem::class, \App\Entity\StartingTrinketTable::class, \App\Entity\StartingEquipmentTrinketGrant::class];
        $old = array_values(array_filter($this->em->getMetadataFactory()->getAllMetadata(), static fn ($m) => !in_array($m->name, $new, true)));
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($old) as $sql) $this->db->executeStatement(preg_replace(['/^CREATE TABLE /','/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ','CREATE TEMP SEQUENCE '], $sql));
        $existing = new MagicItem(null, 'Existing catalogue item', null, null, ReferenceOrigin::Official);
        $existing->classify('gear', false, false);
        $existing->setImportMetadata('existing-catalogue-item', 'Preserve metadata');
        $this->em->persist($existing); $this->em->flush();
        $beforeMigration = $this->snapshotCatalogue();
        require_once dirname(__DIR__,2).'/migrations/Version20261224010000.php';
        $migration = new \DoctrineMigrations\Version20261224010000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $query->getStatement()));
        self::assertSame($beforeMigration, $this->snapshotCatalogue());
        foreach (['magic_item','starting_equipment','starting_equipment_entry','equipment_pack'] as $table) self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        $this->validator = new StartingEquipmentValidator($this->em);
        $this->fighter = new CharacterClass('fixture-fighter', 'Fighter', 10, 3);
        $this->background = new CharacterBackground('fixture-background', 'Background');
        $this->em->persist($this->fighter); $this->em->persist($this->background);
        foreach (['chain-mail','leather','longbow','arrow','shield','light-crossbow','bolt','handaxe','dagger','thieves-tools','torch','rope','lute','flute','trinket-one','trinket-two','sword'] as $key) {
            $item = new MagicItem(null, $key, null, null, ReferenceOrigin::Official);
            $item->setImportMetadata('fixture-'.$key, 'Test only');
            if ($key === 'sword') {
                $item->classify('weapon', false, true, 'hand', 'one');
                $item->configureWeaponProfile(['proficiency'=>'longsword','group'=>'martial-weapons','mode'=>'melee','dice'=>'1d8','damageType'=>'slashing','properties'=>[], 'attackBonus'=>0,'damageBonus'=>0]);
            } else $item->classify('gear', false, false);
            $this->em->persist($item); $this->items[$key] = $item;
        }
        $this->em->flush();
    }
    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear(); $this->kernel->shutdown();
    }
    private function fixed(string $key, int $quantity = 1): Entry { return Entry::item($key, $this->items[$key], $quantity); }
    private function option(Group $group, string $key, array $entries, int $order = 0): Option
    {
        $option = new Option($group, $key, $key, $order);
        foreach ($entries as $entry) $option->addEntry($entry);
        return $option;
    }
    private function snapshotCatalogue(): array { return $this->db->fetchAllAssociative('SELECT * FROM magic_item ORDER BY id'); }

    public function testFighterRogueBackgroundAndReusablePacksRoundTripWithoutInventoryWrites(): void
    {
        $before = $this->snapshotCatalogue();
        $dungeon = (new EquipmentPack('dungeoneer', 'Dungeon pack'))->addItem($this->items['torch'], 10)->addItem($this->items['rope'], 15, 1);
        $explorer = (new EquipmentPack('explorer', 'Explorer pack'))->addItem($this->items['torch'], 5);
        $this->em->persist($dungeon); $this->em->persist($explorer);
        $fighter = new StartingEquipment('fighter-2014', $this->fighter);
        $armor = new Group($fighter, 'armor', 'Armor', 1, 0);
        $this->option($armor, 'chain', [$this->fixed('chain-mail')]);
        $this->option($armor, 'leather-bow', [$this->fixed('leather'), $this->fixed('longbow'), $this->fixed('arrow', 20)], 1);
        $weapons = new Group($fighter, 'weapons', 'Weapons', 1, 1);
        $this->option($weapons, 'shield', [Entry::catalogue('martial', 'weapon', magical: false, weaponGroup: 'martial-weapons'), $this->fixed('shield')]);
        $this->option($weapons, 'two-weapons', [Entry::catalogue('two-martial', 'weapon', 2, allowDuplicates: true, magical: false, weaponGroup: 'martial-weapons')], 1);
        $ranged = new Group($fighter, 'ranged', 'Ranged', 1, 2);
        $this->option($ranged, 'crossbow', [$this->fixed('light-crossbow'), $this->fixed('bolt', 20)]);
        $this->option($ranged, 'axes', [$this->fixed('handaxe', 2)], 1);
        $packs = new Group($fighter, 'pack', 'Pack', 1, 3);
        $this->option($packs, 'dungeon', [Entry::pack('pack', $dungeon)]);
        $this->option($packs, 'explorer', [Entry::pack('pack', $explorer)], 1);
        $rogueClass = new CharacterClass('fixture-rogue', 'Rogue', 8, 3); $this->em->persist($rogueClass);
        $rogue = (new StartingEquipment('rogue-2014', $rogueClass))->addEntry($this->fixed('dagger', 2))->addEntry($this->fixed('leather'))->addEntry($this->fixed('thieves-tools'));
        $roguePack = new Group($rogue, 'pack', 'Pack');
        $this->option($roguePack, 'dungeon', [Entry::pack('pack', $dungeon)]);
        $this->option($roguePack, 'explorer', [Entry::pack('pack', $explorer)], 1);
        $background = (new StartingEquipment('background-2014', $this->background))
            ->addEntry($this->fixed('torch'))->addEntry(Entry::currency('money', 1500))
            ->addEntry(Entry::choice('instrument', [$this->items['lute'], $this->items['flute']]))
            ->addEntry(Entry::choice('trinket', [$this->items['trinket-one'], $this->items['trinket-two']]));
        foreach ([$fighter, $rogue, $background] as $config) { $this->validator->validate($config); $this->em->persist($config); }
        $this->em->flush(); $id = $fighter->getId(); $rogueId = $rogue->getId(); $backgroundId = $background->getId();
        $this->em->clear();
        $fighter = $this->em->find(StartingEquipment::class, $id);
        $this->validator->validate($fighter);
        self::assertSame(['armor','weapons','ranged','pack'], array_map(static fn ($g) => $g->getKey(), $fighter->getGroups()));
        foreach ($fighter->getGroups() as $group) { self::assertSame(1, $group->getSelectionCount()); self::assertCount(2, $group->getOptions()); }
        $two = $fighter->getGroups()[1]->getOptions()[1]->getEntries()[0];
        self::assertSame(2, $two->getSelectionCount()); self::assertSame(1, $two->getQuantity()); self::assertTrue($two->allowsDuplicates());
        self::assertCount(1, $this->validator->catalogueCandidates($two), 'One eligible weapon permits two identical selections.');
        self::assertSame(20, $fighter->getGroups()[0]->getOptions()[1]->getEntries()[2]->getQuantity());
        $rogue = $this->em->find(StartingEquipment::class, $rogueId);
        self::assertCount(3, $rogue->getEntries()); self::assertSame(2, $rogue->getEntries()[0]->getQuantity());
        $pack = $fighter->getGroups()[3]->getOptions()[0]->getEntries()[0]->getPack();
        self::assertSame($pack, $rogue->getGroups()[0]->getOptions()[0]->getEntries()[0]->getPack());
        self::assertSame([10,15], array_map(static fn ($line) => $line->getQuantity(), $pack->getItems()));
        $background = $this->em->find(StartingEquipment::class, $backgroundId);
        self::assertSame(1500, $background->getEntries()[1]->getAmountCopper());
        self::assertCount(2, $background->getEntries()[2]->getCandidates());
        self::assertSame($before, $this->snapshotCatalogue());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM character_magic_item'));
    }

    public static function invalidCases(): iterable
    {
        foreach (['empty','empty-group','empty-option','group-count','quantity','money','empty-set','distinct-count','criteria','unknown-criteria','empty-catalogue','dynamic-count','duplicate-key','missing-item','empty-pack'] as $case) yield $case=>[$case];
    }
    #[DataProvider('invalidCases')]
    public function testInvalidConfigurationsAreRejected(string $case): void
    {
        $config = new StartingEquipment('invalid', $this->fighter);
        switch ($case) {
            case 'empty': break;
            case 'empty-group': new Group($config, 'group', 'Group'); break;
            case 'empty-option': new Option(new Group($config, 'group', 'Group'), 'empty', 'Empty'); break;
            case 'group-count': $this->option(new Group($config, 'group', 'Group', 2), 'only', [$this->fixed('dagger')]); break;
            case 'quantity': $config->addEntry($this->fixed('dagger', 0)); break;
            case 'money': $config->addEntry(Entry::currency('money', -1)); break;
            case 'empty-set': $config->addEntry(Entry::choice('choice', [])); break;
            case 'distinct-count': $config->addEntry(Entry::choice('choice', [$this->items['dagger']], 2)); break;
            case 'criteria': $config->addEntry(Entry::catalogue('choice', 'gear', weaponGroup: 'martial-weapons')); break;
            case 'unknown-criteria': $config->addEntry(Entry::catalogue('choice', 'instrument')); break;
            case 'empty-catalogue': $config->addEntry(Entry::catalogue('choice', 'weapon', weaponMode: 'ranged')); break;
            case 'dynamic-count': $config->addEntry(Entry::catalogue('choice', 'weapon', 2, weaponGroup: 'martial-weapons')); break;
            case 'duplicate-key': $config->addEntry($this->fixed('dagger'))->addEntry($this->fixed('dagger')); break;
            case 'missing-item': $config->addEntry(Entry::item('missing', new MagicItem(null, 'Missing', null, null, ReferenceOrigin::Official))); break;
            case 'empty-pack': $config->addEntry(Entry::pack('pack', new EquipmentPack('empty', 'Empty'))); break;
        }
        $this->expectException(\DomainException::class);
        $this->validator->validate($config);
    }

    public function testScopesExcludeForeignPrivateAndCampaignReferencesAndAllowHomebrew(): void
    {
        $a = (new User())->setEmail('a@example.invalid')->setPassword('unused');
        $b = (new User())->setEmail('b@example.invalid')->setPassword('unused');
        $campaign = new Campaign($a, 'scope-a', 'A'); $otherCampaign = new Campaign($a, 'scope-b', 'B');
        $personalClass = (new CharacterClass('personal', 'Personal', 8, 3))->markAsPersonalReference($a);
        $personalBackground = CharacterBackground::forOwner($a, 'personal-bg', 'Personal');
        $personal = new MagicItem(null, 'Personal tool', null, $a); $personal->classify('gear', false, false);
        $local = new MagicItem($campaign, 'Campaign tool', null); $local->classify('gear', false, false);
        $foreign = new MagicItem(null, 'Foreign tool', null, $b); $foreign->classify('gear', false, false);
        foreach ([$a,$b,$campaign,$otherCampaign,$personalClass,$personalBackground,$personal,$local,$foreign] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $private = (new StartingEquipment('same-key', $personalClass, $a))->addEntry(Entry::item('personal', $personal));
        $localPack = (new EquipmentPack('same-pack', 'Local', campaign: $campaign))->addItem($local);
        $localConfig = (new StartingEquipment('same-key', $personalBackground, campaign: $campaign))->addEntry(Entry::pack('local', $localPack));
        foreach ([$private,$localConfig] as $config) $this->validator->validate($config);
        $pool = Entry::catalogue('pool', 'gear', magical: false); $localConfig->addEntry($pool);
        $eligible = $this->validator->catalogueCandidates($pool);
        self::assertContains($local, $eligible); self::assertContains($personal, $eligible); self::assertNotContains($foreign, $eligible);
        $bad = [
            (new StartingEquipment('bad-official', $this->fighter))->addEntry(Entry::item('bad', $personal)),
            (new StartingEquipment('bad-owner', $this->fighter, $b))->addEntry(Entry::item('bad', $personal)),
            (new StartingEquipment('bad-private', $this->fighter, $a))->addEntry(Entry::item('bad', $local)),
            (new StartingEquipment('bad-campaign', $this->fighter, campaign: $otherCampaign))->addEntry(Entry::pack('bad', $localPack)),
            (new StartingEquipment('bad-source', $personalClass))->addEntry($this->fixed('dagger')),
        ];
        foreach ($bad as $config) {
            try { $this->validator->validate($config); self::fail('Cross-scope reference accepted'); }
            catch (\DomainException) { self::assertTrue(true); }
        }
        $this->em->persist($private); $this->em->persist($localPack); $this->em->persist($localConfig); $this->em->flush();
        self::assertNotSame($private->getId(), $localConfig->getId());
    }

    public function testEntryCannotBeSharedBetweenAlternatives(): void
    {
        $config = new StartingEquipment('sharing', $this->fighter);
        $group = new Group($config, 'group', 'Group');
        $entry = $this->fixed('dagger');
        $this->option($group, 'one', [$entry]);
        $other = new Option($group, 'two', 'Two');
        $this->expectException(\DomainException::class); $other->addEntry($entry);
    }

    public function testMultipleAlternativesAndRepeatedExplicitSelectionsAreRepresentable(): void
    {
        $config = new StartingEquipment('multiple', $this->fighter);
        $group = new Group($config, 'two-of-three', 'Choose two', 2);
        $this->option($group, 'one', [$this->fixed('dagger')]);
        $this->option($group, 'two', [$this->fixed('torch')], 1);
        $this->option($group, 'three', [$this->fixed('rope')], 2);
        $config->addEntry(Entry::choice('repeated', [$this->items['arrow']], 2, 20, true));
        $this->validator->validate($config); $this->em->persist($config); $this->em->flush();
        $id = $config->getId(); $this->em->clear();
        $config = $this->em->find(StartingEquipment::class, $id);
        self::assertSame(2, $config->getGroups()[0]->getSelectionCount());
        self::assertCount(3, $config->getGroups()[0]->getOptions());
        self::assertTrue($config->getEntries()[0]->allowsDuplicates());
        self::assertSame(20, $config->getEntries()[0]->getQuantity());
        self::assertSame(2, $config->getEntries()[0]->getSelectionCount());
    }

    public function testOtherEditionsAndArchivedItemsNeverEnterTheDynamicPool(): void
    {
        $config = new StartingEquipment('unavailable', $this->fighter);
        $entry = Entry::catalogue('weapons', 'weapon', magical: false, weaponGroup: 'martial-weapons');
        $config->addEntry($entry);
        self::assertCount(1, $this->validator->catalogueCandidates($entry));
        foreach ([['edition'=>'2024'], ['edition'=>'2014','archived_at'=>'2026-12-24 00:00:00']] as $values) {
            $this->db->update('magic_item', $values, ['id'=>$this->items['sword']->getId()]);
            $this->em->refresh($this->items['sword']);
            self::assertSame([], $this->validator->catalogueCandidates($entry));
            $fixed = (new StartingEquipment('fixed-unavailable', $this->fighter))->addEntry($this->fixed('sword'));
            try { $this->validator->validate($fixed); self::fail('Unavailable catalogue item accepted'); }
            catch (\DomainException) { self::assertTrue(true); }
        }
    }

    public function testSqlConstraintsAndReferenceDeletionProtection(): void
    {
        $config = (new StartingEquipment('constraints', $this->fighter))->addEntry($this->fixed('dagger'));
        $this->em->persist($config); $this->em->flush();
        foreach ([
            ['UPDATE starting_equipment SET character_background_id=? WHERE id=?', [$this->background->getId(),$config->getId()]],
            ["UPDATE starting_equipment SET edition='2024' WHERE id=?", [$config->getId()]],
            ['UPDATE starting_equipment_entry SET quantity=0 WHERE configuration_id=?', [$config->getId()]],
            ['UPDATE starting_equipment_entry SET amount_copper=100 WHERE configuration_id=?', [$config->getId()]],
            ['UPDATE starting_equipment_entry SET configuration_id=NULL WHERE configuration_id=?', [$config->getId()]],
            ['UPDATE starting_equipment_entry SET item_id=2147483647 WHERE configuration_id=?', [$config->getId()]],
            ['DELETE FROM magic_item WHERE id=?', [$this->items['dagger']->getId()]],
            ["INSERT INTO starting_equipment (import_key,edition,origin,character_class_id) VALUES ('duplicate','2014','OFFICIAL',?)", [$this->fighter->getId()]],
        ] as [$sql,$parameters]) {
            $this->db->executeStatement('SAVEPOINT invalid_definition');
            try { $this->db->executeStatement($sql, $parameters); self::fail('Database accepted invalid configuration'); }
            catch (\Doctrine\DBAL\Exception\DriverException) { self::assertTrue(true); }
            finally { $this->db->executeStatement('ROLLBACK TO SAVEPOINT invalid_definition'); }
        }
    }
}
