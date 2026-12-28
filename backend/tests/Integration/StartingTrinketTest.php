<?php
declare(strict_types=1);
namespace App\Tests\Integration;

use App\Command\SeedStartingTrinketsCommand;
use App\Entity\{Campaign, CharacterBackground, StartingEquipment, StartingEquipmentEntry, StartingEquipmentTrinketGrant, StartingTrinketTable, User};
use App\Enum\StartingTrinketMode;
use App\Service\StartingTrinketSelection;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class StartingTrinketTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $new = [StartingTrinketTable::class, StartingEquipmentTrinketGrant::class];
        $old = array_values(array_filter($this->em->getMetadataFactory()->getAllMetadata(), static fn ($m) => !in_array($m->name, $new, true)));
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($old) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /','/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ','CREATE TEMP SEQUENCE '], $sql));
        }
        foreach (['witchlight-hand-wbtw','feylost-wbtw','haunted-one-cos','investigator-vrgr','sailor-phb'] as $slug) {
            $source = new CharacterBackground($slug, $slug);
            $this->em->persist($source);
            $this->em->persist((new StartingEquipment('phb2014-start-'.$slug, $source))->addEntry(StartingEquipmentEntry::currency('coins', 100)));
        }
        $this->em->flush();
        $before = $this->snapshot(false);
        require_once dirname(__DIR__, 2).'/migrations/Version20261228160000.php';
        $migration = new \DoctrineMigrations\Version20261228160000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $query->getStatement()));
        }
        self::assertSame($before, $this->snapshot(false));
        foreach (['starting_equipment','starting_trinket_table','starting_equipment_trinket_grant','character_magic_item','character_wallet'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        }
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function snapshot(bool $includeNew = true): array
    {
        $tables = ['starting_equipment','starting_equipment_entry','magic_item','character_magic_item','character_wallet'];
        if ($includeNew) $tables = [...$tables, 'starting_trinket_table','starting_equipment_trinket_grant'];
        $result = [];
        foreach ($tables as $table) $result[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        return $result;
    }

    private function runImport(bool $dry = false, ?array $rows = null): CommandTester
    {
        $tester = new CommandTester(new SeedStartingTrinketsCommand($this->em));
        $args = $dry ? ['--dry-run'=>true] : [];
        $path = null;
        try {
            if ($rows !== null) {
                $path = tempnam(sys_get_temp_dir(), 'trinket-test-');
                self::assertNotFalse($path);
                file_put_contents($path, json_encode($rows, JSON_THROW_ON_ERROR));
                $args['--file'] = $path;
            }
            $tester->execute($args);
            return $tester;
        } finally {
            if (is_string($path)) unlink($path);
        }
    }

    private function tableRows(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/data/starting-trinket-tables-2014.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function fixtureRows(int $max = 100): array
    {
        // Original synthetic entries: not content from any published table.
        return [
            ['key'=>'amber-thread','from'=>1,'to'=>1,'name'=>'Fil d’ambre','description'=>'Un fil lisse et translucide.'],
            ['key'=>'woven-circle','from'=>2,'to'=>$max,'name'=>'Cercle tressé','description'=>null],
        ];
    }

    private function grants(): array
    {
        $this->em->clear();
        $result = [];
        foreach ($this->em->getRepository(StartingEquipmentTrinketGrant::class)->findAll() as $grant) {
            $result[$grant->getConfiguration()->getCharacterBackground()->getSlug()] = $grant;
        }
        return $result;
    }

    public function testDefaultSeedCreatesFourTablesAndFiveGrantsWithoutInventoryWrites(): void
    {
        $before = $this->snapshot();
        $dry = $this->runImport(true);
        self::assertSame(0, $dry->getStatusCode(), $dry->getDisplay());
        self::assertStringContainsString('Tables créées : 4 ; complétées : 0 ; inchangées : 0. Règles créées : 5 ; inchangées : 0.', $dry->getDisplay());
        self::assertSame($before, $this->snapshot());
        $real = $this->runImport();
        self::assertSame(0, $real->getStatusCode(), $real->getDisplay());
        $after = $this->snapshot();
        self::assertCount(4, $after['starting_trinket_table']);
        self::assertCount(5, $after['starting_equipment_trinket_grant']);
        foreach (array_keys($this->snapshot(false)) as $table) self::assertSame($before[$table], $after[$table], $table);
        $grants = $this->grants();
        foreach ([
            'witchlight-hand-wbtw'=>['feywild', 1, StartingTrinketMode::Roll, true],
            'feylost-wbtw'=>['feywild', 3, StartingTrinketMode::Roll, true],
            'haunted-one-cos'=>['horror', 1, StartingTrinketMode::ChooseOrRoll, false],
            'investigator-vrgr'=>['horror', 1, StartingTrinketMode::ChoosePersonalOrRoll, false],
            'sailor-phb'=>['general', 1, StartingTrinketMode::ChoosePersonalOrRoll, false],
        ] as $slug => [$table, $count, $mode, $duplicates]) {
            $grant = $grants[$slug];
            self::assertSame('phb2014-trinkets-'.$table, $grant->getTrinketTable()->getImportKey());
            self::assertSame($count, $grant->getSelectionCount());
            self::assertSame($mode, $grant->getMode());
            self::assertSame($duplicates, $grant->allowsDuplicates());
            self::assertTrue($grant->isReady());
        }
        foreach (['general'=>'sailor-phb', 'horror'=>'investigator-vrgr', 'feywild'=>'feylost-wbtw'] as $prefix => $slug) {
            $table = $grants[$slug]->getTrinketTable();
            self::assertCount(100, $table->getEntries());
            foreach (range(1, 100) as $roll) {
                $entry = $table->resolveRoll($roll);
                self::assertSame(sprintf('%s-%03d', $prefix, $roll), $entry['key']);
                self::assertSame($roll, $entry['from']);
                self::assertSame($roll, $entry['to']);
                self::assertNotSame('', $entry['name']);
            }
        }
        self::assertSame($grants['investigator-vrgr']->getTrinketTable(), $grants['haunted-one-cos']->getTrinketTable());
        $gothic = $this->em->getRepository(StartingTrinketTable::class)->findOneBy(['importKey'=>'phb2014-trinkets-gothic']);
        self::assertNotNull($gothic);
        self::assertSame([], $gothic->getEntries());
        $again = $this->runImport();
        self::assertSame(0, $again->getStatusCode(), $again->getDisplay());
        self::assertStringContainsString('Tables créées : 0 ; complétées : 0 ; inchangées : 4. Règles créées : 0 ; inchangées : 5.', $again->getDisplay());
        self::assertSame($after, $this->snapshot());
    }

    public function testFillDraftPreservesExistingRulesAndDefaultSeedNeverClearsIt(): void
    {
        // Simulate the catalogue after lot 6C: horror filled, general and Feywild still drafts.
        $draftRows = $this->tableRows();
        $draftRows[0]['entries'] = [];
        $draftRows[3]['entries'] = [];
        $seed = $this->runImport(false, $draftRows);
        self::assertSame(0, $seed->getStatusCode(), $seed->getDisplay());
        $before = $this->snapshot();
        $grants = $this->grants();
        self::assertFalse($grants['sailor-phb']->isReady());
        self::assertFalse($grants['feylost-wbtw']->isReady());
        self::assertTrue($grants['haunted-one-cos']->isReady());
        $dry = $this->runImport(true);
        self::assertSame(0, $dry->getStatusCode(), $dry->getDisplay());
        self::assertStringContainsString('Tables créées : 0 ; complétées : 2 ; inchangées : 2. Règles créées : 0 ; inchangées : 5.', $dry->getDisplay());
        self::assertSame($before, $this->snapshot());
        $fill = $this->runImport();
        self::assertSame(0, $fill->getStatusCode(), $fill->getDisplay());
        self::assertStringContainsString('Tables créées : 0 ; complétées : 2 ; inchangées : 2. Règles créées : 0 ; inchangées : 5.', $fill->getDisplay());
        $after = $this->snapshot();
        foreach ($before as $table => $records) {
            if ($table !== 'starting_trinket_table') self::assertSame($records, $after[$table], $table);
        }
        self::assertSame(array_column($before['starting_trinket_table'],'id'), array_column($after['starting_trinket_table'],'id'));
        foreach ($before['starting_trinket_table'] as $index => $record) {
            if (in_array($record['import_key'], ['phb2014-trinkets-horror', 'phb2014-trinkets-gothic'], true)) {
                self::assertSame($record, $after['starting_trinket_table'][$index]);
            }
        }
        $grants = $this->grants();
        $table = $grants['feylost-wbtw']->getTrinketTable();
        self::assertSame('feywild-001', $table->resolveRoll(1)['key']);
        self::assertSame('feywild-100', $table->resolveRoll(100)['key']);
        self::assertTrue($grants['sailor-phb']->isReady());
        self::assertSame('general-100', $grants['sailor-phb']->getTrinketTable()->resolveRoll(100)['key']);
        self::assertTrue($grants['witchlight-hand-wbtw']->isReady());
        self::assertTrue($grants['feylost-wbtw']->isReady());
        self::assertTrue($grants['haunted-one-cos']->isReady());
        $selection = new StartingTrinketSelection();
        $results = $selection->draw($grants['feylost-wbtw']);
        self::assertCount(3, $results);
        foreach ($results as $result) self::assertSame($table->resolveRoll($result['roll']), $result['entry']);
        self::assertSame(['name'=>'Petit souvenir','description'=>null], $selection->personal($grants['sailor-phb'], 'Petit souvenir'));
        $defaultAgain = $this->runImport(false, $draftRows);
        self::assertSame(0, $defaultAgain->getStatusCode(), $defaultAgain->getDisplay());
        self::assertSame($after, $this->snapshot());
        $sameAgain = $this->runImport();
        self::assertSame(0, $sameAgain->getStatusCode(), $sameAgain->getDisplay());
        self::assertSame($after, $this->snapshot());
        $row = $this->tableRows()[3];
        $row['entries'][0]['name'] = 'Autre objet';
        $different = $this->runImport(false, [$row]);
        self::assertSame(1, $different->getStatusCode());
        self::assertStringContainsString('Table existante différente', $different->getDisplay());
        self::assertSame($after, $this->snapshot());
    }

    public function testHauntedOneMigrationRepointsOnlyTheOldOfficialGrant(): void
    {
        $seed = $this->runImport();
        self::assertSame(0, $seed->getStatusCode(), $seed->getDisplay());
        $grants = $this->grants();
        $hauntedId = $grants['haunted-one-cos']->getId();
        $horrorId = $grants['investigator-vrgr']->getTrinketTable()->getId();
        $gothicId = (int) $this->db->fetchOne("SELECT id FROM starting_trinket_table WHERE import_key = 'phb2014-trinkets-gothic' AND origin = 'OFFICIAL'");
        $this->db->update('starting_equipment_trinket_grant', ['trinket_table_id'=>$gothicId], ['id'=>$hauntedId]);
        $this->em->clear();
        $before = $this->snapshot();
        require_once dirname(__DIR__, 2).'/migrations/Version20261228180000.php';
        $migration = new \DoctrineMigrations\Version20261228180000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        $expected = $before;
        foreach ($expected['starting_equipment_trinket_grant'] as &$row) {
            if ((int) $row['id'] === $hauntedId) $row['trinket_table_id'] = $horrorId;
        }
        unset($row);
        self::assertSame($expected, $this->snapshot());
        $again = $this->runImport();
        self::assertSame(0, $again->getStatusCode(), $again->getDisplay());
        self::assertSame($expected, $this->snapshot());
        $grants = $this->grants();
        self::assertSame($hauntedId, $grants['haunted-one-cos']->getId());
        self::assertSame($grants['investigator-vrgr']->getTrinketTable(), $grants['haunted-one-cos']->getTrinketTable());
        self::assertSame(StartingTrinketMode::ChooseOrRoll, $grants['haunted-one-cos']->getMode());
    }

    public function testInvalidLaterTableAbortsWholeImport(): void
    {
        $draft = $this->tableRows();
        $draft[0]['entries'] = [];
        $seed = $this->runImport(false, $draft);
        self::assertSame(0, $seed->getStatusCode(), $seed->getDisplay());
        $before = $this->snapshot();
        $rows = $this->tableRows();
        $rows[0]['entries'] = $this->fixtureRows();
        $rows[1]['entries'] = $this->fixtureRows(99);
        $attempt = $this->runImport(false, $rows);
        self::assertSame(1, $attempt->getStatusCode());
        self::assertStringContainsString('Plage finale de la table incomplète', $attempt->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    public function testMissingHistoricalConfigurationDoesNotCreatePartialTables(): void
    {
        $this->db->executeStatement("DELETE FROM starting_equipment WHERE import_key = 'phb2014-start-sailor-phb'");
        $this->em->clear();
        $before = $this->snapshot();
        $attempt = $this->runImport();
        self::assertSame(1, $attempt->getStatusCode());
        self::assertStringContainsString('sailor-phb', $attempt->getDisplay());
        self::assertSame($before, $this->snapshot());
    }

    private function reject(callable $action): void
    {
        try {
            $action();
            self::fail('DomainException attendue');
        } catch (\DomainException $e) {
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testTableCoverageKeysModesAndDistinctSampling(): void
    {
        $source = new CharacterBackground('test-choice', 'Test');
        $config = (new StartingEquipment('test-choice', $source))->addEntry(StartingEquipmentEntry::currency('coins', 100));
        $table = new StartingTrinketTable('fixture-d4', 'Fixture', 4, entries: $this->fixtureRows(4));
        $mode = StartingTrinketMode::ChooseOrRoll;
        $grant = new StartingEquipmentTrinketGrant($config, $table, 'choice', $mode, 2);
        $service = new StartingTrinketSelection();
        $before = $this->snapshot();
        $draw = $service->draw($grant);
        self::assertCount(2, $draw);
        self::assertNotSame($draw[0]['entry']['key'], $draw[1]['entry']['key']);
        self::assertSame(['woven-circle','amber-thread'], array_column($service->choose($grant, ['woven-circle','amber-thread']), 'key'));
        $this->reject(fn () => $service->choose($grant, ['woven-circle','woven-circle']));
        $this->reject(fn () => $service->choose($grant, ['woven-circle','unknown']));
        $this->reject(fn () => $service->personal($grant, 'A'));
        $this->reject(fn () => new StartingEquipmentTrinketGrant($config, $table, 'too-many', $mode, 3));
        $this->reject(fn () => $table->resolveRoll(0));
        $this->reject(fn () => $table->resolveRoll(5));
        $draft = new StartingTrinketTable('draft', 'Draft', 4);
        $this->reject(fn () => $service->draw(new StartingEquipmentTrinketGrant($config, $draft, 'roll', StartingTrinketMode::Roll, 1)));
        $this->reject(fn () => $service->choose(new StartingEquipmentTrinketGrant($config, $table, 'roll-only', StartingTrinketMode::Roll, 1), ['woven-circle']));
        $this->reject(fn () => $service->draw(new StartingEquipmentTrinketGrant($config, $table, 'choose-only', StartingTrinketMode::Choose, 1)));
        $this->reject(fn () => new StartingTrinketTable('invalid', 'Invalid', 4, entries: $this->fixtureRows(3)));
        $invalid = $this->fixtureRows(4);
        $invalid[1]['from'] = 1;
        $this->reject(fn () => new StartingTrinketTable('overlap', 'Invalid', 4, entries: $invalid));
        $invalid = $this->fixtureRows(4);
        $invalid[1]['key'] = $invalid[0]['key'];
        $this->reject(fn () => new StartingTrinketTable('duplicate', 'Invalid', 4, entries: $invalid));
        self::assertSame($before, $this->snapshot());
    }

    public function testPrivateAndCampaignTablesCannotLeakAcrossScopes(): void
    {
        $a = new User();
        $b = new User();
        $campaign = new Campaign($a, 'scope-a', 'A');
        $otherCampaign = new Campaign($a, 'scope-b', 'B');
        $source = new CharacterBackground('private-fixture', 'Fixture');
        $official = (new StartingEquipment('official', $source))->addEntry(StartingEquipmentEntry::currency('coins', 100));
        $private = (new StartingEquipment('private', $source, $a))->addEntry(StartingEquipmentEntry::currency('coins', 100));
        $campaignConfig = (new StartingEquipment('campaign', $source, $a, $campaign))->addEntry(StartingEquipmentEntry::currency('coins', 100));
        $globalTable = new StartingTrinketTable('global', 'Global', 4);
        $privateTable = new StartingTrinketTable('private', 'Private', 4, owner: $a);
        $foreignTable = new StartingTrinketTable('foreign', 'Foreign', 4, owner: $b);
        $campaignTable = new StartingTrinketTable('campaign', 'Campaign', 4, campaign: $campaign);
        $otherTable = new StartingTrinketTable('other', 'Other campaign', 4, campaign: $otherCampaign);
        $grant = static fn ($config, $table) => new StartingEquipmentTrinketGrant($config, $table, 'gift', StartingTrinketMode::Roll, 1);
        self::assertInstanceOf(StartingEquipmentTrinketGrant::class, $grant($official, $globalTable));
        self::assertInstanceOf(StartingEquipmentTrinketGrant::class, $grant($private, $privateTable));
        self::assertInstanceOf(StartingEquipmentTrinketGrant::class, $grant($campaignConfig, $campaignTable));
        $this->reject(fn () => $grant($official, $privateTable));
        $this->reject(fn () => $grant($private, $foreignTable));
        $this->reject(fn () => $grant($private, $campaignTable));
        $this->reject(fn () => $grant($campaignConfig, $otherTable));
    }
}
