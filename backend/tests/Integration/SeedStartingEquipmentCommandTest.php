<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Command\SeedAdventuringEquipmentCommand;
use App\Command\SeedEquipmentPacksCommand;
use App\Command\SeedStartingEquipmentCommand;
use App\Entity\CharacterBackground;
use App\Entity\CharacterClass;
use App\Entity\EquipmentPack;
use App\Entity\MagicItem;
use App\Entity\StartingEquipment;
use App\Entity\StartingEquipmentEntry;
use App\Entity\User;
use App\Enum\ReferenceOrigin;
use App\Service\StartingEquipmentValidator;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedStartingEquipmentCommandTest extends TestCase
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
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();

        // Same isolated, temporary PostgreSQL schema as the seed-pack tests.
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()) as $sql) {
            $this->db->executeStatement(preg_replace(
                ['/^CREATE TABLE /', '/^CREATE SEQUENCE /'],
                ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '],
                $sql
            ));
        }
        foreach (['magic_item', 'character_class', 'character_background', 'equipment_pack', 'equipment_pack_item',
            'starting_equipment', 'starting_equipment_group', 'starting_equipment_option', 'starting_equipment_entry',
            'starting_equipment_entry_candidate', 'character_magic_item', 'character_wallet'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        }

        $this->validator = new StartingEquipmentValidator($this->em);
        $this->fighter = new CharacterClass('fighter', 'Guerrier', 10, 3);
        $this->background = new CharacterBackground('fixture-background', 'Historique de test');
        $this->em->persist($this->fighter);
        $this->em->persist($this->background);

        foreach (['armor-chain-mail', 'armor-leather', 'weapon-longbow', 'gear-arrow', 'shield',
            'weapon-light-crossbow', 'gear-crossbow-bolts', 'weapon-handaxe', 'weapon-longsword',
            'gear-torch', 'gear-rope-hempen'] as $key) {
            $item = $this->makeItem($key);
            $this->items[$key] = $item;
        }

        foreach (['dungeoneer', 'explorer'] as $slug) {
            $pack = new EquipmentPack('phb2014-pack-'.$slug, $slug);
            $pack->addItem($this->items['gear-torch'], 10, 0);
            $pack->addItem($this->items['gear-rope-hempen'], 15, 1);
            $this->em->persist($pack);
        }
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function makeItem(string $key): MagicItem
    {
        $item = new MagicItem(null, $key, null, null, ReferenceOrigin::Official);
        $item->setImportMetadata('phb2014-'.$key, 'Test');
        if (str_starts_with($key, 'armor-')) {
            $item->classify('armor', false, true, 'armor');
            [$type, $ac] = match ($key) {
                'armor-chain-mail' => ['heavy', 16],
                'armor-scale-mail' => ['medium', 14],
                'armor-studded-leather' => ['light', 12],
                default => ['light', 11],
            };
            $item->configureArmor($type, $ac);
        } elseif ($key === 'shield') {
            $item->classify('shield', false, true, 'hand', 'one');
            $item->configureArmor('shield', 2);
        } elseif (str_starts_with($key, 'weapon-')) {
            $ranged = in_array($key, ['weapon-longbow', 'weapon-light-crossbow', 'weapon-shortbow', 'weapon-dart'], true);
            $twoHanded = in_array($key, ['weapon-longbow', 'weapon-light-crossbow', 'weapon-shortbow', 'weapon-greataxe'], true);
            $martial = in_array($key, ['weapon-longbow', 'weapon-longsword', 'weapon-greataxe', 'weapon-rapier',
                'weapon-scimitar', 'weapon-shortsword', 'weapon-warhammer'], true);
            $item->classify('weapon', false, true, 'hand', $twoHanded ? 'two' : 'one');
            $item->configureWeaponProfile([
                'proficiency' => substr($key, 7),
                'group' => $martial ? 'martial-weapons' : 'simple-weapons',
                'mode' => $ranged ? 'ranged' : 'melee',
                'dice' => '1d8', 'damageType' => $ranged ? 'piercing' : 'slashing',
                'properties' => [], 'attackBonus' => 0, 'damageBonus' => 0,
            ]);
        } else {
            $item->classify('gear', false, false);
        }
        $this->em->persist($item);

        return $item;
    }

    private function definitions(): array
    {
        $rows = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/data/starting-equipment-classes-2014.json'),
            true, 512, JSON_THROW_ON_ERROR
        );
        // Keep this pilot fixture independent of the twelve future class definitions.
        $fighter = array_values(array_filter($rows, static fn (array $row) =>
            $row['sourceType'] === 'class' && $row['sourceSlug'] === 'fighter'
        ));
        self::assertCount(1, $fighter);

        return $fighter;
    }

    private function runImport(bool $dry = false, ?array $definitions = null): CommandTester
    {
        $tester = new CommandTester(new SeedStartingEquipmentCommand($this->em, $this->validator));
        $arguments = $dry ? ['--dry-run' => true] : [];
        $path = tempnam(sys_get_temp_dir(), 'starting-equipment-');
        self::assertNotFalse($path);
        try {
            file_put_contents($path, json_encode($definitions ?? $this->definitions(), JSON_THROW_ON_ERROR));
            $arguments['--file'] = $path;
            $tester->execute($arguments);

            return $tester;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['starting_equipment', 'starting_equipment_group', 'starting_equipment_option', 'starting_equipment_entry',
            'starting_equipment_entry_candidate', 'magic_item', 'equipment_pack', 'equipment_pack_item',
            'character_magic_item', 'character_wallet'] as $table) {
            $order = $table === 'starting_equipment_entry_candidate' ? 'entry_id, item_id' : 'id';
            $result[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY '.$order);
        }

        return $result;
    }

    private function fighterDefinition(): StartingEquipment
    {
        $configuration = $this->em->getRepository(StartingEquipment::class)->findOneBy([
            'importKey' => 'phb2014-start-fighter',
            'origin' => ReferenceOrigin::Official,
        ]);
        self::assertInstanceOf(StartingEquipment::class, $configuration);

        return $configuration;
    }

    public function testDryRunAndRepeatedImportsAreIdempotent(): void
    {
        $before = $this->snapshot();
        $dryRun = $this->runImport(true);
        self::assertSame(0, $dryRun->getStatusCode(), $dryRun->getDisplay());
        self::assertStringContainsString('Configurations créées : 1 ; inchangées : 0', $dryRun->getDisplay());
        self::assertSame($before, $this->snapshot());

        $first = $this->runImport();
        self::assertSame(0, $first->getStatusCode(), $first->getDisplay());
        $created = $this->snapshot();
        self::assertCount(1, $created['starting_equipment']);
        self::assertCount(4, $created['starting_equipment_group']);
        self::assertCount(8, $created['starting_equipment_option']);
        self::assertCount(12, $created['starting_equipment_entry']);
        self::assertSame([], $created['starting_equipment_entry_candidate']);
        foreach (['magic_item', 'equipment_pack', 'equipment_pack_item', 'character_magic_item', 'character_wallet'] as $table) {
            self::assertSame($before[$table], $created[$table], $table);
        }

        $this->em->clear();
        $second = $this->runImport();
        self::assertSame(0, $second->getStatusCode(), $second->getDisplay());
        self::assertStringContainsString('Configurations créées : 0 ; inchangées : 1', $second->getDisplay());
        self::assertSame($created, $this->snapshot());
    }

    public function testFighterChoicesAndCatalogueAreCorrect(): void
    {
        $result = $this->runImport();
        self::assertSame(0, $result->getStatusCode(), $result->getDisplay());
        $this->em->clear();
        $config = $this->fighterDefinition();
        self::assertSame('fighter', $config->getCharacterClass()->getSlug());
        self::assertNull($config->getCharacterBackground());
        self::assertSame('2014', $config->getEdition());
        self::assertNull($config->getCampaign());
        self::assertNull($config->getOwner());
        self::assertSame([], $config->getEntries());

        $groups = $config->getGroups();
        self::assertSame(['armor', 'weapons', 'secondary', 'pack'], array_map(static fn ($g) => $g->getKey(), $groups));
        foreach ($groups as $order => $group) {
            self::assertSame($order, $group->getDisplayOrder());
            self::assertSame(1, $group->getSelectionCount());
            self::assertCount(2, $group->getOptions());
            foreach ($group->getOptions() as $optionOrder => $option) {
                self::assertSame($optionOrder, $option->getDisplayOrder());
                foreach ($option->getEntries() as $entryOrder => $entry) {
                    self::assertSame($entryOrder, $entry->getDisplayOrder());
                }
            }
        }
        $armor = $groups[0]->getOptions();
        self::assertSame('phb2014-armor-chain-mail', $armor[0]->getEntries()[0]->getItem()->getImportKey());
        self::assertSame(['phb2014-armor-leather', 'phb2014-weapon-longbow', 'phb2014-gear-arrow'],
            array_map(static fn ($e) => $e->getItem()->getImportKey(), $armor[1]->getEntries()));
        self::assertSame(20, $armor[1]->getEntries()[2]->getQuantity());

        $weapons = $groups[1]->getOptions();
        self::assertSame(1, $weapons[0]->getEntries()[0]->getSelectionCount());
        self::assertSame('phb2014-shield', $weapons[0]->getEntries()[1]->getItem()->getImportKey());
        $two = $weapons[1]->getEntries()[0];
        self::assertSame(2, $two->getSelectionCount());
        self::assertSame(1, $two->getQuantity());
        self::assertTrue($two->allowsDuplicates());
        self::assertSame('martial-weapons', $two->getWeaponGroup());
        self::assertFalse($two->getMagical());
        $candidates = array_map(static fn ($item) => $item->getImportKey(), $this->validator->catalogueCandidates($two));
        sort($candidates);
        self::assertSame(['phb2014-weapon-longbow', 'phb2014-weapon-longsword'], $candidates);

        $secondary = $groups[2]->getOptions();
        self::assertSame('phb2014-weapon-light-crossbow', $secondary[0]->getEntries()[0]->getItem()->getImportKey());
        self::assertSame('phb2014-gear-crossbow-bolts', $secondary[0]->getEntries()[1]->getItem()->getImportKey());
        self::assertSame(20, $secondary[0]->getEntries()[1]->getQuantity());
        self::assertSame('phb2014-weapon-handaxe', $secondary[1]->getEntries()[0]->getItem()->getImportKey());
        self::assertSame(2, $secondary[1]->getEntries()[0]->getQuantity());
        self::assertSame(['phb2014-pack-dungeoneer', 'phb2014-pack-explorer'],
            array_map(static fn ($o) => $o->getEntries()[0]->getPack()->getImportKey(), $groups[3]->getOptions()));
    }

    private function backgroundRow(): array
    {
        return [
            'importKey' => 'fixture-start-background', 'sourceType' => 'background', 'sourceSlug' => 'fixture-background',
            'entries' => [
                ['key' => 'coins', 'type' => 'currency', 'amountCopper' => 1500],
                ['key' => 'choice', 'type' => 'item-choice', 'selectionCount' => 2, 'quantity' => 1,
                    'allowDuplicates' => false, 'candidates' => ['phb2014-gear-torch', 'phb2014-gear-rope-hempen']],
            ],
            'groups' => [],
        ];
    }

    public function testGenericImporterSupportsBackgroundCurrencyAndExplicitChoices(): void
    {
        $rows = [...$this->definitions(), $this->backgroundRow()];
        $result = $this->runImport(false, $rows);
        self::assertSame(0, $result->getStatusCode(), $result->getDisplay());
        $this->em->clear();
        $config = $this->em->getRepository(StartingEquipment::class)->findOneBy(['importKey' => 'fixture-start-background']);
        self::assertSame('fixture-background', $config->getCharacterBackground()->getSlug());
        self::assertNull($config->getCharacterClass());
        self::assertSame(1500, $config->getEntries()[0]->getAmountCopper());
        self::assertCount(2, $config->getEntries()[1]->getCandidates());
        $before = $this->snapshot();
        $this->em->clear();
        $second = $this->runImport(false, $rows);
        self::assertSame(0, $second->getStatusCode(), $second->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testMissingReferenceInLaterConfigurationRollsBackEverything(): void
    {
        $bad = $this->backgroundRow();
        $bad['entries'][1]['candidates'][] = 'missing-test-item';
        $before = $this->snapshot();
        $result = $this->runImport(false, [...$this->definitions(), $bad]);
        self::assertSame(1, $result->getStatusCode());
        self::assertStringContainsString('missing-test-item', $result->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testEmptyDynamicPoolFailsValidation(): void
    {
        $this->items['weapon-longsword']->configureWeaponProfile(null);
        $this->items['weapon-longbow']->configureWeaponProfile(null);
        $this->em->flush();
        $before = $this->snapshot();
        $result = $this->runImport(true);
        self::assertSame(1, $result->getStatusCode());
        self::assertStringContainsString('Catalogue insuffisant', $result->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testDifferentExistingConfigurationIsNotOverwritten(): void
    {
        $result = $this->runImport();
        self::assertSame(0, $result->getStatusCode(), $result->getDisplay());
        $this->db->executeStatement("UPDATE starting_equipment_entry SET quantity=21 WHERE key='arrows'");
        $this->em->clear();
        $before = $this->snapshot();
        $result = $this->runImport();
        self::assertSame(1, $result->getStatusCode());
        self::assertStringContainsString('Configuration existante différente', $result->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testDifferentOfficialKeyForSameSourceIsRejected(): void
    {
        $config = new StartingEquipment('other-official-key', $this->fighter);
        $config->addEntry(StartingEquipmentEntry::item('torch', $this->items['gear-torch']));
        $this->em->persist($config);
        $this->em->flush();
        $before = $this->snapshot();
        $result = $this->runImport();
        self::assertSame(1, $result->getStatusCode());
        self::assertStringContainsString('Conflit entre clé et source', $result->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testPrivateConfigurationForSameSourceAndKeyIsPreserved(): void
    {
        $owner = (new User())->setEmail('starting-equipment@example.invalid')->setPassword('unused');
        $this->em->persist($owner);
        $private = new StartingEquipment('phb2014-start-fighter', $this->fighter, $owner);
        $private->addEntry(StartingEquipmentEntry::item('torch', $this->items['gear-torch'], 3));
        $this->em->persist($private);
        $this->em->flush();
        $before = $this->snapshot();
        $result = $this->runImport();
        self::assertSame(0, $result->getStatusCode(), $result->getDisplay());
        $after = $this->snapshot();
        self::assertCount(2, $after['starting_equipment']);
        self::assertSame($before['starting_equipment'][0], $after['starting_equipment'][0]);
        self::assertSame($before['starting_equipment_entry'][0], $after['starting_equipment_entry'][0]);
    }

    public function testAmbiguousOfficialItemIsRejected(): void
    {
        $this->makeItem('gear-arrow');
        $this->em->flush();
        $before = $this->snapshot();
        $result = $this->runImport();
        self::assertSame(1, $result->getStatusCode());
        self::assertStringContainsString('phb2014-gear-arrow', $result->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testInvalidQuantityIsRejected(): void
    {
        $rows = $this->definitions();
        $rows[0]['groups'][0]['options'][0]['entries'][0]['quantity'] = '1';
        $before = $this->snapshot();
        $result = $this->runImport(false, $rows);
        self::assertSame(1, $result->getStatusCode());
        self::assertStringContainsString('Entier positif invalide : quantity', $result->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testUnknownJsonFieldIsRejected(): void
    {
        $rows = $this->definitions();
        $rows[0]['groups'][0]['options'][0]['entries'][0]['quantitty'] = 1;
        $before = $this->snapshot();
        $result = $this->runImport(true, $rows);
        self::assertSame(1, $result->getStatusCode());
        self::assertStringContainsString('Champs JSON invalides', $result->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testMissingPackIsRejected(): void
    {
        $rows = $this->definitions();
        $rows[0]['groups'][3]['options'][1]['entries'][0]['pack'] = 'missing-test-pack';
        $before = $this->snapshot();
        $result = $this->runImport(false, $rows);
        self::assertSame(1, $result->getStatusCode());
        self::assertStringContainsString('missing-test-pack', $result->getDisplay());
        self::assertSame($before, $this->snapshot());
    }


    public function testFullClassFileImportsTwelveMoreAndPreservesFighter(): void
    {
        // Start from the deployed pilot, rather than a completely blank table.
        $pilot = $this->runImport();
        self::assertSame(0, $pilot->getStatusCode(), $pilot->getDisplay());

        // Independent expected roster, not generated from the file being tested.
        $classes = [
            'artificer' => ['Artificier', 8, 3],
            'barbarian' => ['Barbare', 12, 3],
            'bard' => ['Barde', 8, 3],
            'cleric' => ['Clerc', 8, 1],
            'druid' => ['Druide', 8, 2],
            'monk' => ['Moine', 8, 3],
            'paladin' => ['Paladin', 10, 3],
            'ranger' => ['Rôdeur', 10, 3],
            'rogue' => ['Roublard', 8, 3],
            'sorcerer' => ['Ensorceleur', 6, 1],
            'warlock' => ['Occultiste', 8, 1],
            'wizard' => ['Magicien', 6, 2],
        ];
        foreach ($classes as $slug => [$name, $hitDie, $subclassLevel]) {
            $this->em->persist(new CharacterClass($slug, $name, $hitDie, $subclassLevel));
        }

        // Real import keys; the mechanical fixtures are deliberately minimal.
        $additionalItems = [
            'armor-scale-mail', 'armor-studded-leather',
            'gear-amulet', 'gear-component-pouch', 'gear-crystal', 'gear-emblem', 'gear-orb',
            'gear-quiver', 'gear-reliquary', 'gear-rod', 'gear-spellbook', 'gear-sprig-of-mistletoe',
            'gear-staff', 'gear-totem', 'gear-wand', 'gear-wooden-staff', 'gear-yew-wand',
            'tool-bagpipes', 'tool-drum', 'tool-dulcimer', 'tool-flute', 'tool-horn', 'tool-lute',
            'tool-lyre', 'tool-pan-flute', 'tool-shawm', 'tool-thieves', 'tool-viol',
            'weapon-dagger', 'weapon-dart', 'weapon-greataxe', 'weapon-javelin', 'weapon-mace',
            'weapon-quarterstaff', 'weapon-rapier', 'weapon-scimitar', 'weapon-shortbow',
            'weapon-shortsword', 'weapon-warhammer',
        ];
        foreach ($additionalItems as $key) {
            $this->items[$key] = $this->makeItem($key);
        }
        foreach (['burglar', 'diplomat', 'entertainer', 'priest', 'scholar'] as $slug) {
            $pack = new EquipmentPack('phb2014-pack-'.$slug, $slug);
            $pack->addItem($this->items['gear-torch'], 1);
            $this->em->persist($pack);
        }
        $this->em->flush();
        $this->em->clear();
        $before = $this->snapshot();

        // No --file: exercise the command's actual default JSON.
        $dryRun = new CommandTester(new SeedStartingEquipmentCommand($this->em, $this->validator));
        $dryRun->execute(['--dry-run' => true]);
        self::assertSame(0, $dryRun->getStatusCode(), $dryRun->getDisplay());
        self::assertStringContainsString('Configurations créées : 12 ; inchangées : 1', $dryRun->getDisplay());
        self::assertSame($before, $this->snapshot());

        $first = new CommandTester(new SeedStartingEquipmentCommand($this->em, $this->validator));
        $first->execute([]);
        self::assertSame(0, $first->getStatusCode(), $first->getDisplay());
        self::assertStringContainsString('Configurations créées : 12 ; inchangées : 1', $first->getDisplay());

        $after = $this->snapshot();
        self::assertCount(13, $after['starting_equipment']);
        self::assertCount(36, $after['starting_equipment_group']);
        self::assertCount(75, $after['starting_equipment_option']);
        self::assertCount(113, $after['starting_equipment_entry']);
        self::assertCount(34, $after['starting_equipment_entry_candidate']);

        foreach (['starting_equipment', 'starting_equipment_group', 'starting_equipment_option', 'starting_equipment_entry'] as $table) {
            // Existing rows retain IDs, foreign keys, content and order.
            self::assertSame($before[$table], array_slice($after[$table], 0, count($before[$table])), $table);
        }
        foreach (['magic_item', 'equipment_pack', 'equipment_pack_item', 'character_magic_item', 'character_wallet'] as $table) {
            self::assertSame($before[$table], $after[$table], $table);
        }

        $this->em->clear();
        $second = new CommandTester(new SeedStartingEquipmentCommand($this->em, $this->validator));
        $second->execute([]);
        self::assertSame(0, $second->getStatusCode(), $second->getDisplay());
        self::assertStringContainsString('Configurations créées : 0 ; inchangées : 13', $second->getDisplay());
        self::assertSame($after, $this->snapshot());

        $configs = [];
        foreach ($this->em->getRepository(StartingEquipment::class)->findBy(['origin' => ReferenceOrigin::Official]) as $configuration) {
            self::assertNull($configuration->getCharacterBackground());
            self::assertSame('2014', $configuration->getEdition());
            $configs[$configuration->getCharacterClass()->getSlug()] = $configuration;
        }
        $expectedSlugs = ['fighter', ...array_keys($classes)];
        sort($expectedSlugs);
        $actualSlugs = array_keys($configs);
        sort($actualSlugs);
        self::assertSame($expectedSlugs, $actualSlugs);

        $artificerWeapons = $configs['artificer']->getEntries()[0];
        self::assertSame(2, $artificerWeapons->getSelectionCount());
        self::assertSame(1, $artificerWeapons->getQuantity());
        self::assertTrue($artificerWeapons->allowsDuplicates());
        self::assertSame('simple-weapons', $artificerWeapons->getWeaponGroup());

        $ranger = $configs['ranger'];
        self::assertSame(['phb2014-weapon-longbow', 'phb2014-gear-quiver', 'phb2014-gear-arrow'],
            array_map(static fn ($entry) => $entry->getItem()->getImportKey(), $ranger->getEntries()));
        self::assertSame(20, $ranger->getEntries()[2]->getQuantity());
        $twoMelee = $ranger->getGroups()[1]->getOptions()[1]->getEntries()[0];
        self::assertSame(2, $twoMelee->getSelectionCount());
        self::assertSame('melee', $twoMelee->getWeaponMode());
        self::assertSame('simple-weapons', $twoMelee->getWeaponGroup());
        self::assertTrue($twoMelee->allowsDuplicates());

        $rogueBow = $configs['rogue']->getGroups()[1]->getOptions()[0]->getEntries();
        self::assertSame(['phb2014-weapon-shortbow', 'phb2014-gear-quiver', 'phb2014-gear-arrow'],
            array_map(static fn ($entry) => $entry->getItem()->getImportKey(), $rogueBow));
        self::assertSame(20, $rogueBow[2]->getQuantity());
        self::assertCount(3, $configs['rogue']->getGroups()[2]->getOptions());

        self::assertSame(10, $configs['monk']->getEntries()[0]->getQuantity());
        self::assertSame('phb2014-gear-spellbook', $configs['wizard']->getEntries()[0]->getItem()->getImportKey());
        self::assertCount(5, $configs['wizard']->getGroups()[1]->getOptions()[1]->getEntries()[0]->getCandidates());
        self::assertCount(9, $configs['bard']->getGroups()[2]->getOptions()[1]->getEntries()[0]->getCandidates());
        self::assertCount(4, $configs['druid']->getEntries()[2]->getCandidates());
        self::assertCount(3, $configs['cleric']->getEntries()[1]->getCandidates());
        self::assertSame('warhammer', $configs['cleric']->getGroups()[0]->getOptions()[1]->getKey());
        self::assertStringContainsString('si maîtrisé', $configs['cleric']->getGroups()[0]->getOptions()[1]->getLabel());
        self::assertSame('chain-mail', $configs['cleric']->getGroups()[1]->getOptions()[2]->getKey());
    }

    public function testOfficialBackgroundFileImportsWithoutChangingClassOrInventory(): void
    {
        $pilot = $this->runImport();
        self::assertSame(0, $pilot->getStatusCode(), $pilot->getDisplay());

        // Independent expected roster and values, in copper.
        $expected = [
            'criminal-phb' => 1500,
            'courtier-scag' => 500,
            'folk-hero-phb' => 1000,
            'hermit-phb' => 500,
            'rune-carver-bgg' => 1000,
            'urban-bounty-hunter-scag' => 2000,
        ];
        foreach ($expected as $slug => $copper) {
            $this->em->persist(new CharacterBackground($slug, $slug));
        }
        $artisanTools = [
            'tool-alchemist', 'tool-brewer', 'tool-calligrapher', 'tool-carpenter',
            'tool-cartographer', 'tool-cobbler', 'tool-cook', 'tool-glassblower',
            'tool-jeweler', 'tool-leatherworker', 'tool-mason', 'tool-painter',
            'tool-potter', 'tool-smith', 'tool-tinker', 'tool-weaver', 'tool-woodcarver',
        ];
        $clothing = ['gear-clothes-common', 'gear-clothes-costume', 'gear-clothes-fine', 'gear-clothes-travelers'];
        foreach ([
            ...$artisanTools, ...$clothing, 'gear-crowbar', 'gear-pouch',
            'gear-shovel', 'gear-pot-iron', 'gear-case-map-or-scroll', 'gear-blanket',
            'tool-herbalism', 'gear-small-knife', 'gear-whetstone',
        ] as $key) {
            $this->items[$key] = $this->makeItem($key);
        }
        // Unrelated tool present in the catalogue: must not enter the explicit choice.
        $this->makeItem('tool-dice');
        $this->em->flush();
        $this->em->clear();
        $before = $this->snapshot();

        $file = dirname(__DIR__, 2).'/data/starting-equipment-backgrounds-2014.json';
        $rows = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        // Keep the original six-background regression independent of subsequent definitions.
        $pilot = array_values(array_filter($rows, static fn (array $row) => isset($expected[$row['sourceSlug']])));
        self::assertCount(6, $pilot);
        $run = fn (bool $dryRun = false): CommandTester => $this->runImport($dryRun, $pilot);
        $dryRun = $run(true);
        self::assertSame(0, $dryRun->getStatusCode(), $dryRun->getDisplay());
        self::assertStringContainsString('Configurations créées : 6 ; inchangées : 0', $dryRun->getDisplay());
        self::assertSame($before, $this->snapshot());

        $first = $run();
        self::assertSame(0, $first->getStatusCode(), $first->getDisplay());
        self::assertStringContainsString('Configurations créées : 6 ; inchangées : 0', $first->getDisplay());
        $after = $this->snapshot();
        self::assertCount(7, $after['starting_equipment']);
        self::assertCount(39, $after['starting_equipment_entry']);
        self::assertCount(38, $after['starting_equipment_entry_candidate']);
        foreach (['starting_equipment', 'starting_equipment_entry'] as $table) {
            self::assertSame($before[$table], array_slice($after[$table], 0, count($before[$table])), $table);
        }
        foreach (['starting_equipment_group', 'starting_equipment_option', 'magic_item', 'equipment_pack',
            'equipment_pack_item', 'character_magic_item', 'character_wallet'] as $table) {
            self::assertSame($before[$table], $after[$table], $table);
        }

        $this->em->clear();
        $second = $run();
        self::assertSame(0, $second->getStatusCode(), $second->getDisplay());
        self::assertStringContainsString('Configurations créées : 0 ; inchangées : 6', $second->getDisplay());
        self::assertSame($after, $this->snapshot());

        $configs = [];
        foreach ($this->em->getRepository(StartingEquipment::class)->findBy(['origin' => ReferenceOrigin::Official]) as $config) {
            if ($config->getCharacterBackground() !== null) {
                $configs[$config->getCharacterBackground()->getSlug()] = $config;
            }
        }
        self::assertCount(6, $configs);
        foreach ($expected as $slug => $copper) {
            self::assertArrayHasKey($slug, $configs);
            $config = $configs[$slug];
            self::assertSame('phb2014-start-'.$slug, $config->getImportKey());
            self::assertNull($config->getCharacterClass());
            self::assertSame('2014', $config->getEdition());
            self::assertSame([], $config->getGroups());
            $entries = $config->getEntries();
            self::assertSame($copper, $entries[count($entries) - 1]->getAmountCopper());
        }
        $expectedItems = [
            'criminal-phb' => ['gear-crowbar', 'gear-clothes-common', 'gear-pouch'],
            'courtier-scag' => ['gear-clothes-fine', 'gear-pouch'],
            'folk-hero-phb' => ['gear-shovel', 'gear-pot-iron', 'gear-clothes-common', 'gear-pouch'],
            'hermit-phb' => ['gear-case-map-or-scroll', 'gear-blanket', 'gear-clothes-common', 'tool-herbalism'],
            'rune-carver-bgg' => ['gear-small-knife', 'gear-whetstone', 'gear-clothes-common', 'gear-pouch'],
            'urban-bounty-hunter-scag' => ['gear-pouch'],
        ];
        foreach ($expectedItems as $slug => $items) {
            $actual = [];
            foreach ($configs[$slug]->getEntries() as $entry) {
                if ($entry->getItem() !== null) {
                    self::assertSame(1, $entry->getQuantity());
                    $actual[] = $entry->getItem()->getImportKey();
                }
            }
            self::assertSame(array_map(static fn ($key) => 'phb2014-'.$key, $items), $actual, $slug);
        }
        foreach (['folk-hero-phb' => $artisanTools, 'rune-carver-bgg' => $artisanTools,
            'urban-bounty-hunter-scag' => $clothing] as $slug => $choices) {
            $entry = $configs[$slug]->getEntries()[0];
            self::assertSame(1, $entry->getSelectionCount());
            self::assertSame(1, $entry->getQuantity());
            self::assertFalse($entry->allowsDuplicates());
            $actual = array_map(static fn ($item) => $item->getImportKey(), $entry->getCandidates());
            $expectedKeys = array_map(static fn ($key) => 'phb2014-'.$key, $choices);
            sort($actual);
            sort($expectedKeys);
            self::assertSame($expectedKeys, $actual, $slug);
        }
    }

    public function testFullBackgroundCataloguePackAndConfigurationsAreAdditive(): void
    {
        $data = dirname(__DIR__, 2).'/data/';
        $expected = [
            'criminal-phb' => 1500, 'courtier-scag' => 500, 'folk-hero-phb' => 1000,
            'hermit-phb' => 500, 'rune-carver-bgg' => 1000, 'urban-bounty-hunter-scag' => 2000,
            'acolyte-phb' => 1500, 'faction-agent-scag' => 1500, 'clan-crafter-scag' => 500,
            'guild-artisan-phb' => 1500, 'entertainer-phb' => 1500, 'charlatan-phb' => 1500,
            'knight-of-the-order-scag' => 1000, 'witchlight-hand-wbtw' => 800,
            'urchin-phb' => 1000, 'investigator-vrgr' => 1000,
            'city-watch-investigator-scag' => 1000, 'city-watch-scag' => 1000,
            'giant-foundling-bgg' => 1000, 'haunted-one-cos' => 10, 'inheritor-scag' => 1500,
            'sailor-phb' => 1000, 'uthgardt-tribe-member-scag' => 1000,
            'mercenary-veteran-scag' => 1000, 'noble-phb' => 2500, 'waterdhavian-noble-scag' => 2000,
            'sage-phb' => 1000, 'outlander-phb' => 1000, 'soldier-phb' => 1000,
            'far-traveler-scag' => 500, 'feylost-wbtw' => 800, 'cloistered-scholar-scag' => 1000,
        ];
        foreach (array_keys($expected) as $slug) {
            $this->em->persist(new CharacterBackground($slug, $slug));
        }
        // Real keys from the catalogue before this lot, not generated from the JSON.
        foreach ([
            'tool-alchemist', 'tool-brewer', 'tool-calligrapher', 'tool-carpenter',
            'tool-cartographer', 'tool-cobbler', 'tool-cook', 'tool-glassblower',
            'tool-jeweler', 'tool-leatherworker', 'tool-mason', 'tool-painter',
            'tool-potter', 'tool-smith', 'tool-tinker', 'tool-weaver', 'tool-woodcarver',
            'tool-bagpipes', 'tool-drum', 'tool-dulcimer', 'tool-flute', 'tool-horn',
            'tool-lute', 'tool-lyre', 'tool-pan-flute', 'tool-shawm', 'tool-viol',
            'tool-dice', 'tool-cards', 'tool-herbalism', 'tool-disguise',
            'gear-clothes-common', 'gear-clothes-costume', 'gear-clothes-fine', 'gear-clothes-travelers',
            'gear-crowbar', 'gear-pouch', 'gear-shovel', 'gear-pot-iron', 'gear-case-map-or-scroll',
            'gear-blanket', 'gear-small-knife', 'gear-whetstone', 'gear-amulet', 'gear-emblem',
            'gear-reliquary', 'gear-vestments', 'gear-signet-ring', 'gear-magnifying-glass',
            'gear-manacles', 'gear-backpack', 'gear-rope-silk', 'gear-hunting-trap', 'gear-ink', 'gear-ink-pen',
            'gear-robes', 'gear-parchment', 'gear-book', 'gear-chest', 'gear-hammer', 'gear-holy-water',
            'gear-mirror-steel', 'gear-oil', 'gear-tinderbox', 'weapon-club', 'weapon-quarterstaff', 'weapon-dagger',
        ] as $key) {
            $this->items[$key] = $this->makeItem($key);
        }
        $this->em->flush();
        $this->em->clear();
        $beforeGear = $this->snapshot();

        // Use the two actual new files and the existing importers, with their new --file option.
        $gearRun = function (bool $dry = false) use ($data): CommandTester {
            $tester = new CommandTester(new SeedAdventuringEquipmentCommand($this->em));
            $arguments = ['--file' => $data.'background-equipment-2014.json'];
            if ($dry) $arguments['--dry-run'] = true;
            $tester->execute($arguments);

            return $tester;
        };
        $simulation = $gearRun(true);
        self::assertSame(0, $simulation->getStatusCode(), $simulation->getDisplay());
        self::assertStringContainsString('Objets créés : 34 ; mis à jour : 0 ; inchangés : 0', $simulation->getDisplay());
        self::assertSame($beforeGear, $this->snapshot());
        $created = $gearRun();
        self::assertSame(0, $created->getStatusCode(), $created->getDisplay());
        self::assertStringContainsString('Objets créés : 34 ; mis à jour : 0 ; inchangés : 0', $created->getDisplay());
        $afterGear = $this->snapshot();
        self::assertCount(count($beforeGear['magic_item']) + 34, $afterGear['magic_item']);
        self::assertSame($beforeGear['magic_item'], array_slice($afterGear['magic_item'], 0, count($beforeGear['magic_item'])));
        foreach (array_diff(array_keys($beforeGear), ['magic_item']) as $table) {
            self::assertSame($beforeGear[$table], $afterGear[$table], $table);
        }
        $this->em->clear();
        $gem = $this->em->getRepository(MagicItem::class)->findOneBy(['importKey' => 'phb2014-gear-gem-10-gp']);
        self::assertSame(1000, $gem->getPriceCopper());
        self::assertSame('2014', $gem->getEdition());
        self::assertStringContainsString('modèle générique', $gem->getSourceReference());
        self::assertNull($gem->getWeightGrams());
        $again = $gearRun();
        self::assertSame(0, $again->getStatusCode(), $again->getDisplay());
        self::assertStringContainsString('Objets créés : 0 ; mis à jour : 0 ; inchangés : 34', $again->getDisplay());
        self::assertSame($afterGear, $this->snapshot());

        $packRun = function (bool $dry = false) use ($data): CommandTester {
            $tester = new CommandTester(new SeedEquipmentPacksCommand($this->em));
            $arguments = ['--file' => $data.'background-equipment-packs-2014.json'];
            if ($dry) $arguments['--dry-run'] = true;
            $tester->execute($arguments);

            return $tester;
        };
        $simulation = $packRun(true);
        self::assertSame(0, $simulation->getStatusCode(), $simulation->getDisplay());
        self::assertSame($afterGear, $this->snapshot());
        $created = $packRun();
        self::assertSame(0, $created->getStatusCode(), $created->getDisplay());
        self::assertStringContainsString('Packs créés : 1 ; inchangés : 0', $created->getDisplay());
        $afterPack = $this->snapshot();
        self::assertCount(count($afterGear['equipment_pack']) + 1, $afterPack['equipment_pack']);
        self::assertCount(count($afterGear['equipment_pack_item']) + 11, $afterPack['equipment_pack_item']);
        foreach (array_diff(array_keys($afterGear), ['equipment_pack', 'equipment_pack_item']) as $table) {
            self::assertSame($afterGear[$table], $afterPack[$table], $table);
        }
        $this->em->clear();
        $again = $packRun();
        self::assertSame(0, $again->getStatusCode(), $again->getDisplay());
        self::assertStringContainsString('Packs créés : 0 ; inchangés : 1', $again->getDisplay());
        self::assertSame($afterPack, $this->snapshot());

        // Deploy the validated fighter and six pilot rows first, as in the local database.
        $rows = json_decode((string) file_get_contents($data.'starting-equipment-backgrounds-2014.json'), true, 512, JSON_THROW_ON_ERROR);
        $pilotSlugs = array_slice(array_keys($expected), 0, 6);
        $pilot = array_values(array_filter($rows, static fn (array $row) => in_array($row['sourceSlug'], $pilotSlugs, true)));
        self::assertCount(6, $pilot);
        $previous = $this->runImport(false, [...$this->definitions(), ...$pilot]);
        self::assertSame(0, $previous->getStatusCode(), $previous->getDisplay());
        $this->em->clear();
        $before = $this->snapshot();
        $run = function (bool $dry = false) use ($data): CommandTester {
            $tester = new CommandTester(new SeedStartingEquipmentCommand($this->em, $this->validator));
            $arguments = ['--file' => $data.'starting-equipment-backgrounds-2014.json'];
            if ($dry) $arguments['--dry-run'] = true;
            $tester->execute($arguments);

            return $tester;
        };
        $simulation = $run(true);
        self::assertSame(0, $simulation->getStatusCode(), $simulation->getDisplay());
        self::assertStringContainsString('Configurations créées : 26 ; inchangées : 6', $simulation->getDisplay());
        self::assertSame($before, $this->snapshot());
        $first = $run();
        self::assertSame(0, $first->getStatusCode(), $first->getDisplay());
        self::assertStringContainsString('Configurations créées : 26 ; inchangées : 6', $first->getDisplay());
        $after = $this->snapshot();
        self::assertCount(33, $after['starting_equipment']);
        self::assertCount(6, $after['starting_equipment_group']);
        self::assertCount(14, $after['starting_equipment_option']);
        self::assertCount(179, $after['starting_equipment_entry']);
        self::assertCount(147, $after['starting_equipment_entry_candidate']);
        foreach (['starting_equipment', 'starting_equipment_group', 'starting_equipment_option',
            'starting_equipment_entry', 'starting_equipment_entry_candidate'] as $table) {
            self::assertSame($before[$table], array_slice($after[$table], 0, count($before[$table])), $table);
        }
        foreach (['magic_item', 'equipment_pack', 'equipment_pack_item', 'character_magic_item', 'character_wallet'] as $table) {
            self::assertSame($before[$table], $after[$table], $table);
        }
        $this->em->clear();
        $repeat = $run();
        self::assertSame(0, $repeat->getStatusCode(), $repeat->getDisplay());
        self::assertStringContainsString('Configurations créées : 0 ; inchangées : 32', $repeat->getDisplay());
        self::assertSame($after, $this->snapshot());

        $configs = [];
        foreach ($this->em->getRepository(StartingEquipment::class)->findBy(['origin' => ReferenceOrigin::Official]) as $config) {
            if ($config->getCharacterBackground() !== null) {
                $configs[$config->getCharacterBackground()->getSlug()] = $config;
            }
        }
        self::assertCount(32, $configs);
        foreach ($expected as $slug => $copper) {
            self::assertArrayHasKey($slug, $configs);
            self::assertNull($configs[$slug]->getCharacterClass());
            $entries = $configs[$slug]->getEntries();
            self::assertSame($copper, $entries[count($entries) - 1]->getAmountCopper(), $slug);
        }
        $acolyte = $configs['acolyte-phb']->getEntries();
        self::assertCount(3, $acolyte[0]->getCandidates());
        self::assertCount(2, $acolyte[1]->getCandidates());
        self::assertSame(5, $acolyte[2]->getQuantity());
        $con = $configs['charlatan-phb']->getGroups()[0]->getOptions();
        self::assertCount(4, $con);
        self::assertSame(10, $con[0]->getEntries()[0]->getQuantity());
        $sailor = $configs['sailor-phb']->getEntries();
        self::assertSame('phb2014-weapon-club', $sailor[0]->getItem()->getImportKey());
        self::assertSame('phb2014-gear-rope-silk', $sailor[1]->getItem()->getImportKey());
        self::assertSame(15, $sailor[1]->getQuantity());
        $hunter = $configs['haunted-one-cos']->getEntries()[0]->getPack();
        self::assertSame('phb2014-pack-monster-hunter', $hunter->getImportKey());
        self::assertCount(11, $hunter->getItems());
        self::assertSame('phb2014-gear-wooden-stake', $hunter->getItems()[3]->getItem()->getImportKey());
        self::assertSame(3, $hunter->getItems()[3]->getQuantity());
        self::assertSame(3, $hunter->getItems()[10]->getQuantity());

        // Pending requirements are data for the next lot, not phantom granted possessions.
        $deferred = json_decode((string) file_get_contents($data.'starting-equipment-background-deferred-2014.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(8, $deferred);
        $bySource = array_column($deferred, null, 'sourceSlug');
        self::assertCount(8, $bySource);
        foreach ($bySource as $slug => $requirement) {
            self::assertArrayHasKey($slug, $configs);
            self::assertGreaterThan(0, $requirement['selectionCount']);
        }
        self::assertSame(3, $bySource['feylost-wbtw']['selectionCount']);
        self::assertSame('feywild', $bySource['witchlight-hand-wbtw']['tableKey']);
        self::assertSame('gothic', $bySource['haunted-one-cos']['tableKey']);
        self::assertSame('horror', $bySource['investigator-vrgr']['tableKey']);
        self::assertSame('general', $bySource['sailor-phb']['tableKey']);
        self::assertSame('companion', $bySource['urchin-phb']['kind']);
        self::assertSame('gm-defined-item', $bySource['inheritor-scag']['kind']);
        self::assertSame('tattoo', $bySource['uthgardt-tribe-member-scag']['narrativeAlternative']);
    }

}
