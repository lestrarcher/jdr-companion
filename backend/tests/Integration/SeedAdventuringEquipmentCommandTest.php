<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Command\SeedAdventuringEquipmentCommand;
use App\Entity\{Campaign, Character, CharacterMagicItem, MagicItem, User};
use App\Enum\{MagicItemRarity, ReferenceOrigin};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedAdventuringEquipmentCommandTest extends TestCase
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
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        self::assertSame('t', $this->db->fetchOne("SELECT relpersistence FROM pg_class WHERE oid=to_regclass('magic_item')"));
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function runImport(bool $dry = false): CommandTester
    {
        $tester = new CommandTester(new SeedAdventuringEquipmentCommand($this->em));
        $tester->execute($dry ? ['--dry-run'=>true] : []);
        return $tester;
    }

    private function snapshot(): array { return $this->db->fetchAllAssociative('SELECT * FROM magic_item ORDER BY id'); }

    private function item(string $english, ?string $key = null, string $category = 'gear'): MagicItem
    {
        $item = new MagicItem(null, 'Nom conservé', $category === 'potion' ? MagicItemRarity::Common : null, null, ReferenceOrigin::Official);
        $item->classify($category, $category === 'potion', false);
        $item->setReferenceDetails($english, null, null);
        if ($key !== null) $item->setImportMetadata($key, 'Source conservée');
        $this->em->persist($item);
        return $item;
    }

    public function testFullCatalogueDryRunAndTwoImportsAreIdempotent(): void
    {
        self::assertSame(0, $this->runImport(true)->getStatusCode());
        self::assertSame([], $this->snapshot());
        self::assertSame(0, $this->runImport()->getStatusCode());
        $before = $this->snapshot();
        self::assertCount($this->catalogueCount(), $before);
        self::assertSame($this->catalogueCount() - 1, (int) $this->db->fetchOne("SELECT count(*) FROM magic_item WHERE category='gear' AND NOT magical"));
        self::assertSame($this->catalogueCount(), (int) $this->db->fetchOne('SELECT count(DISTINCT import_key) FROM magic_item'));
        foreach (['phb2014-gear-staff','phb2014-gear-wooden-staff','phb2014-gear-scale-merchants','phb2014-gear-pick-miners','phb2014-gear-perfume'] as $key) {
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM magic_item WHERE import_key=?', [$key]));
        }
        $potion = $this->db->fetchAssociative("SELECT * FROM magic_item WHERE category='potion'");
        self::assertSame('srd-5.1:magic-item:potion-of-healing-common', $potion['import_key']);
        self::assertTrue($potion['magical']);
        self::assertSame('common', $potion['rarity']);
        self::assertSame(5000, $potion['price_copper']);
        self::assertSame(250, $potion['weight_grams']);
        $second = $this->runImport();
        self::assertSame(0, $second->getStatusCode());
        self::assertStringContainsString('mis à jour : 0 ; inchangés : '.$this->catalogueCount(), $second->getDisplay());
        self::assertSame($before, $this->snapshot(), 'Includes timestamps: the second import must not write.');
    }

    public function testLegacyNamesKeysMetadataUnitsAndAssociationsArePreserved(): void
    {
        $staff = $this->item('Staff');
        $staff->setName('Bâton');
        $wood = $this->item('Wooden staff');
        $wood->setName('Bâton');
        $arrows = $this->item('Arrow', 'phb2014-gear-arrow');
        $arrows->setReferenceDetails('Arrow', 5, 25);
        $rope = $this->item('Rope, hempen', 'phb2014-gear-rope-hempen');
        $rope->setReferenceDetails('Rope, hempen', 7, 333);
        $chain = $this->item('Chain', 'phb2014-gear-chain');
        $chain->setReferenceDetails('Chain', 167, null);
        $kit = $this->item('Climber’s Kit', 'phb2014-tool-climber');
        $potion = $this->item('Potion of Healing', 'srd-5.1:magic-item:potion-of-healing-common', 'potion');
        $acid = $this->item('Historical English label', 'phb2014-gear-acid');
        $user = (new User())->setEmail('equipment@example.invalid')->setPassword('unused');
        $campaign = new Campaign($user, 'equipment', 'Equipment');
        $character = new Character($campaign, 'equipment', 'Equipment', Character::TYPE_PLAYER);
        $owned = new CharacterMagicItem($character, $arrows);
        $custom = new MagicItem(null, 'Bâton', null, $user);
        $custom->setReferenceDetails('Staff', 123, 456);
        $local = new MagicItem($campaign, 'Bâton', null);
        $local->setReferenceDetails('Wooden staff', 456, 789);
        foreach ([$user, $campaign, $character, $owned, $custom, $local] as $entity) $this->em->persist($entity);
        $this->em->flush();
        // Existing source metadata without a key must survive key completion.
        $this->db->update('magic_item', ['source_reference'=>'Historical source'], ['id'=>$staff->getId()]);
        $this->em->refresh($staff);
        $protected = $this->db->fetchAllAssociative("SELECT * FROM magic_item WHERE origin='CUSTOM' ORDER BY id");
        $associations = $this->db->fetchAllAssociative('SELECT * FROM character_magic_item ORDER BY id');
        self::assertSame(0, $this->runImport()->getStatusCode());
        self::assertSame('Historical source', $staff->getSourceReference());
        self::assertSame('phb2014-gear-staff', $staff->getImportKey());
        self::assertSame('phb2014-gear-wooden-staff', $wood->getImportKey());
        self::assertSame('phb2014-tool-climber', $kit->getImportKey());
        self::assertSame('Source conservée', $kit->getSourceReference());
        self::assertSame('Source conservée', $potion->getSourceReference());
        self::assertSame('Historical English label', $acid->getEnglishName());
        self::assertSame(5, $arrows->getPriceCopper());
        self::assertSame(25, $arrows->getWeightGrams());
        self::assertSame(7, $rope->getPriceCopper());
        self::assertSame(333, $rope->getWeightGrams());
        self::assertNull($chain->getWeightGrams(), 'Do not fill an unknown unit-weight with the pack-weight.');
        self::assertSame($protected, $this->db->fetchAllAssociative("SELECT * FROM magic_item WHERE origin='CUSTOM' ORDER BY id"));
        self::assertSame($associations, $this->db->fetchAllAssociative('SELECT * FROM character_magic_item ORDER BY id'));
        self::assertCount($this->catalogueCount() + 2, $this->snapshot());
        $before = $this->snapshot();
        self::assertSame(0, $this->runImport()->getStatusCode());
        self::assertSame($before, $this->snapshot());
    }

    public static function conflicts(): iterable
    {
        foreach (['name', 'key', 'key-versus-name', 'category', 'edition', 'rarity'] as $case) yield $case => [$case];
    }

    #[DataProvider('conflicts')]
    public function testAmbiguityOrIncompatibleKeyAbortsEverything(string $case): void
    {
        $this->item('Acid'); // A missing key must not be filled if a later row is ambiguous.
        $first = $this->item('Staff', $case === 'name' ? null : 'phb2014-gear-staff');
        if ($case === 'name') $this->item('Staff');
        if ($case === 'key') $this->item('Other', 'phb2014-gear-staff');
        if ($case === 'key-versus-name') $this->item('Staff', 'other-key');
        if ($case === 'category') $first->classify('other', false, false);
        if ($case === 'rarity') $first->setRarity(MagicItemRarity::Rare);
        $this->em->flush();
        if ($case === 'edition') {
            $this->db->update('magic_item', ['edition'=>'2024'], ['id'=>$first->getId()]);
            $this->em->refresh($first);
        }
        $before = $this->snapshot();
        self::assertSame(1, $this->runImport()->getStatusCode());
        self::assertSame($before, $this->snapshot());
    }

    private function catalogueCount(): int
    {
        return count(json_decode(
            (string) file_get_contents(
                dirname(__DIR__, 2).'/data/adventuring-equipment-2014.json'
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        ));
    }
}
