<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Command\SeedEquipmentPacksCommand;
use App\Entity\EquipmentPack;
use App\Entity\MagicItem;
use App\Enum\ReferenceOrigin;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedEquipmentPacksCommandTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();

        $this->em = $this->kernel
            ->getContainer()
            ->get('doctrine')
            ->getManager();

        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();

        foreach (
            (new SchemaTool($this->em))->getCreateSchemaSql(
                $this->em->getMetadataFactory()->getAllMetadata()
            ) as $sql
        ) {
            $this->db->executeStatement(preg_replace(
                ['/^CREATE TABLE /', '/^CREATE SEQUENCE /'],
                ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '],
                $sql
            ));
        }

        foreach (
            ['magic_item', 'equipment_pack', 'equipment_pack_item']
            as $table
        ) {
            self::assertSame(
                't',
                $this->db->fetchOne(
                    'SELECT relpersistence FROM pg_class
                     WHERE oid=to_regclass(?)',
                    [$table]
                )
            );
        }
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }

        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function definitions(): array
    {
        return json_decode(
            (string) file_get_contents(
                dirname(__DIR__, 2).'/data/equipment-packs-2014.json'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    private function seedCatalogue(?string $excluded = null): void
    {
        $keys = [];

        foreach ($this->definitions() as $pack) {
            foreach ($pack['items'] as $line) {
                $keys[$line['importKey']] = true;
            }
        }

        foreach (array_keys($keys) as $key) {
            if ($key === $excluded) {
                continue;
            }

            $item = new MagicItem(
                null,
                $key,
                null,
                null,
                ReferenceOrigin::Official
            );

            $item->classify('gear', false, false);
            $item->setImportMetadata($key, 'Test');
            $item->setReferenceDetails($key, null, null);

            $this->em->persist($item);
        }

        $this->em->flush();
    }

    private function runImport(bool $dry = false): CommandTester
    {
        $tester = new CommandTester(
            new SeedEquipmentPacksCommand($this->em)
        );

        $tester->execute($dry ? ['--dry-run' => true] : []);

        return $tester;
    }

    private function snapshot(): array
    {
        return [
            'packs' => $this->db->fetchAllAssociative(
                'SELECT * FROM equipment_pack ORDER BY id'
            ),
            'items' => $this->db->fetchAllAssociative(
                'SELECT * FROM equipment_pack_item ORDER BY id'
            ),
        ];
    }

    public function testDryRunAndRepeatedImports(): void
    {
        $this->seedCatalogue();

        self::assertSame(0, $this->runImport(true)->getStatusCode());

        self::assertSame(
            ['packs' => [], 'items' => []],
            $this->snapshot()
        );

        self::assertSame(0, $this->runImport()->getStatusCode());

        $before = $this->snapshot();

        self::assertCount(7, $before['packs']);
        self::assertCount(66, $before['items']);

        $this->em->clear();

        $second = $this->runImport();

        self::assertSame(0, $second->getStatusCode());
        self::assertStringContainsString(
            'Packs créés : 0 ; inchangés : 7',
            $second->getDisplay()
        );

        self::assertSame($before, $this->snapshot());
    }

    public function testContentsMatchJson(): void
    {
        $this->seedCatalogue();

        self::assertSame(0, $this->runImport()->getStatusCode());

        $this->em->clear();

        foreach ($this->definitions() as $definition) {
            $pack = $this->em
                ->getRepository(EquipmentPack::class)
                ->findOneBy([
                    'importKey' => $definition['importKey'],
                ]);

            self::assertNotNull($pack);
            self::assertSame($definition['name'], $pack->getName());
            self::assertSame(
                $definition['description'],
                $pack->getDescription()
            );

            self::assertSame(
                ReferenceOrigin::Official,
                $pack->getOrigin()
            );

            self::assertSame('2014', $pack->getEdition());

            $items = $pack->getItems();

            self::assertCount(count($definition['items']), $items);

            foreach ($definition['items'] as $order => $expected) {
                self::assertSame(
                    $expected['importKey'],
                    $items[$order]->getItem()->getImportKey()
                );

                self::assertSame(
                    $expected['quantity'],
                    $items[$order]->getQuantity()
                );

                self::assertSame(
                    $order,
                    $items[$order]->getDisplayOrder()
                );
            }
        }
    }

    public function testMissingReferenceAbortsEntireImport(): void
    {
        // Référence du dernier pack : les six premiers sont valides.
        $this->seedCatalogue('phb2014-gear-small-knife');

        $before = $this->snapshot();

        $result = $this->runImport();

        self::assertSame(1, $result->getStatusCode());

        self::assertStringContainsString(
            'phb2014-gear-small-knife',
            $result->getDisplay()
        );

        self::assertSame($before, $this->snapshot());
    }

    public function testDifferentExistingPackIsNotOverwritten(): void
    {
        $this->seedCatalogue();

        $item = $this->em
            ->getRepository(MagicItem::class)
            ->findOneBy([
                'importKey' => 'phb2014-gear-backpack',
            ]);

        $pack = new EquipmentPack(
            'phb2014-pack-scholar',
            'Pack existant à préserver'
        );

        $pack->addItem($item, 2, 0);

        $this->em->persist($pack);
        $this->em->flush();

        $before = $this->snapshot();

        $result = $this->runImport();

        self::assertSame(1, $result->getStatusCode());

        self::assertStringContainsString(
            'Pack existant différent',
            $result->getDisplay()
        );

        self::assertSame($before, $this->snapshot());
    }
}
