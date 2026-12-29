<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{
    Campaign, CharacterBackground, CharacterClass, EquipmentPack, MagicItem, StartingEquipment,
    StartingEquipmentEntry as Entry, StartingTrinketTable, User
};
use App\Enum\ReferenceOrigin;
use App\Service\{StartingEquipmentEditor, StartingEquipmentMasteries, StartingEquipmentResolver, StartingEquipmentValidator};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException};

final class StartingEquipmentEditorTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private StartingEquipmentEditor $editor;
    private StartingEquipmentResolver $resolver;
    private User $owner;
    private User $other;
    private Campaign $campaign;
    private Campaign $secondCampaign;
    private Campaign $foreignCampaign;
    private CharacterClass $class;
    private CharacterBackground $background;
    private CharacterBackground $foreignBackground;
    private MagicItem $torch;
    private MagicItem $privateItem;
    private MagicItem $campaignItem;
    private MagicItem $foreignItem;
    private EquipmentPack $pack;
    private StartingTrinketTable $table;
    private int $officialId;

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
        foreach (['starting_equipment', 'starting_equipment_trinket_grant', 'magic_item', 'character_magic_item', 'character_wallet'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        }

        $this->owner = (new User())->setEmail('editor@example.invalid')->setPassword('unused');
        $this->other = (new User())->setEmail('foreign@example.invalid')->setPassword('unused');
        $this->campaign = new Campaign($this->owner, 'editor-campaign', 'Editor campaign');
        $this->secondCampaign = new Campaign($this->owner, 'other-editor-campaign', 'Other editor campaign');
        $this->foreignCampaign = new Campaign($this->other, 'foreign-campaign', 'Foreign campaign');
        $this->class = new CharacterClass('fixture-class', 'Classe test', 8, 3);
        $this->background = CharacterBackground::forOwner($this->owner, 'fixture-background', 'Historique test');
        $this->foreignBackground = CharacterBackground::forOwner($this->other, 'foreign-background', 'Historique étranger');
        $this->torch = new MagicItem(null, 'Torche test', null, null, ReferenceOrigin::Official);
        $this->torch->classify('gear', false, false);
        $this->torch->setImportMetadata('phb2014-test-torch', 'test');
        $this->privateItem = new MagicItem(null, 'Objet privé', null, $this->owner);
        $this->privateItem->classify('gear', false, false);
        $this->campaignItem = new MagicItem($this->campaign, 'Objet de campagne', null);
        $this->campaignItem->classify('gear', false, false);
        $this->foreignItem = new MagicItem(null, 'Objet étranger', null, $this->other);
        $this->foreignItem->classify('gear', false, false);
        $this->pack = (new EquipmentPack('fixture-pack', 'Sac test'))->addItem($this->torch, 5);
        $this->table = new StartingTrinketTable('fixture-table', 'Table test', 2, entries: [
            ['key' => 'one', 'from' => 1, 'to' => 1, 'name' => 'Fil de cuivre'],
            ['key' => 'two', 'from' => 2, 'to' => 2, 'name' => 'Grain nacré'],
        ]);
        $official = (new StartingEquipment('fixture-official', $this->class))->addEntry(Entry::item('torch', $this->torch));
        foreach ([$this->owner, $this->other, $this->campaign, $this->secondCampaign, $this->foreignCampaign, $this->class,
            $this->background, $this->foreignBackground, $this->torch, $this->privateItem, $this->campaignItem, $this->foreignItem,
            $this->pack, $this->table, $official] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->officialId = $official->getId();
        $validator = new StartingEquipmentValidator($this->em);
        $this->editor = new StartingEquipmentEditor($this->em, $validator);
        $this->resolver = new StartingEquipmentResolver($this->em, $validator);
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function payload(?int $source = null): array
    {
        return [
            'sourceType' => 'background', 'sourceId' => $source ?? $this->background->getId(), 'revision' => null,
            'entries' => [
                ['key' => 'torch', 'type' => 'item', 'itemId' => $this->torch->getId(), 'quantity' => 2],
                ['key' => 'coins', 'type' => 'currency', 'amountCopper' => 500],
                ['key' => 'pack', 'type' => 'pack', 'packId' => $this->pack->getId(), 'quantity' => 1],
            ],
            'groups' => [
                ['key' => 'choice', 'label' => 'Choix', 'selectionCount' => 1, 'options' => [
                    ['key' => 'first', 'label' => 'Objet choisi', 'entries' => [
                        ['key' => 'selected', 'type' => 'item-choice', 'candidateIds' => [$this->torch->getId(), $this->privateItem->getId()],
                            'selectionCount' => 1, 'quantity' => 1, 'allowDuplicates' => false],
                    ]],
                    ['key' => 'second', 'label' => 'Dans le catalogue', 'entries' => [
                        ['key' => 'catalogue', 'type' => 'catalogue-choice', 'category' => 'gear', 'magical' => false,
                            'selectionCount' => 2, 'quantity' => 1, 'allowDuplicates' => true],
                    ]],
                ]],
            ],
            'trinkets' => [
                ['key' => 'gift', 'tableId' => $this->table->getId(), 'mode' => 'choose-or-roll', 'selectionCount' => 1, 'allowDuplicates' => false],
            ],
        ];
    }

    private function snapshot(array $tables): array
    {
        $result = [];
        foreach ($tables as $table) $result[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        return $result;
    }

    private function immutableState(): array
    {
        return $this->snapshot(['magic_item', 'equipment_pack', 'equipment_pack_item', 'starting_trinket_table', 'character_magic_item', 'character_wallet', 'character_starting_equipment_grant']);
    }

    public function testCatalogueDoesNotExposeForeignOrOtherCampaignReferences(): void
    {
        $private = $this->editor->catalogue($this->owner, false);
        self::assertEqualsCanonicalizing([$this->privateItem->getId(), $this->torch->getId()], array_column($private['items'], 'id'));
        self::assertContains($this->background->getId(), array_column(array_filter($private['sources'], static fn ($s) => $s['type'] === 'background'), 'id'));
        self::assertNotContains($this->foreignBackground->getId(), array_column(array_filter($private['sources'], static fn ($s) => $s['type'] === 'background'), 'id'));
        self::assertNotContains($this->foreignCampaign->getId(), array_column($private['campaigns'], 'id'));
        self::assertSame([], $private['configurations']);
        self::assertContains($this->campaignItem->getId(), array_column($this->editor->catalogue($this->owner, false, $this->campaign->getId())['items'], 'id'));
        self::assertNotContains($this->campaignItem->getId(), array_column($this->editor->catalogue($this->owner, false, $this->secondCampaign->getId())['items'], 'id'));
        $official = $this->editor->catalogue($this->owner, true);
        self::assertSame([$this->torch->getId()], array_column($official['items'], 'id'));
        self::assertSame([$this->officialId], array_column($official['configurations'], 'id'));
        self::assertSame([], $official['campaigns']);
    }

    public function testNormalUserCannotWriteOfficialDefinitions(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->editor->save($this->owner, null, $this->payload(), true);
    }

    public function testOfficialEditionPreservesIdentityAndDoesNotTouchCharacters(): void
    {
        $this->owner->setRoles(['ROLE_REFERENCE_ADMIN']);
        $before = $this->immutableState();
        $row = $this->editor->catalogue($this->owner, true)['configurations'][0];
        $payload = array_intersect_key($row, $this->payload());
        $payload['entries'][0]['quantity'] = 3;
        $saved = $this->editor->save($this->owner, null, $payload, true);
        self::assertSame($this->officialId, $saved['id']);
        self::assertSame($row['importKey'], $saved['importKey']);
        self::assertSame(3, $saved['entries'][0]['quantity']);
        self::assertNotSame($row['revision'], $saved['revision']);
        self::assertSame($before, $this->immutableState());
        self::assertSame([], $this->editor->catalogue($this->owner, false)['configurations']);

        $another = new CharacterClass('another-official-class', 'Autre classe', 8, 3);
        $this->em->persist($another);
        $this->em->flush();
        $payload['sourceId'] = $another->getId();
        $payload['revision'] = null;
        $created = $this->editor->save($this->owner, null, $payload, true);
        $entity = $this->em->find(StartingEquipment::class, $created['id']);
        self::assertSame(ReferenceOrigin::Official, $entity->getOrigin());
        self::assertNull($entity->getOwner());
        self::assertNull($entity->getCampaign());
    }

    public function testOfficialEditionRejectsCustomSource(): void
    {
        $this->owner->setRoles(['ROLE_REFERENCE_ADMIN']);
        $this->expectException(NotFoundHttpException::class);
        $this->editor->save($this->owner, null, $this->payload(), true);
    }

    public function testCreateEditDeletePreservesReferenceIdentityAndDoesNotGrantInventory(): void
    {
        $before = $this->immutableState();
        $payload = $this->payload();
        $created = $this->editor->save($this->owner, null, $payload);
        $id = $created['id'];
        self::assertSame($created, $this->editor->catalogue($this->owner, false)['configurations'][0]);
        $grantId = $this->db->fetchOne('SELECT id FROM starting_equipment_trinket_grant WHERE configuration_id = ?', [$id]);
        $view = $this->resolver->describe($this->campaign, $this->background, $id, new StartingEquipmentMasteries(), true);
        self::assertSame(2, $view['entries'][0]['items'][0]['quantity']);
        self::assertSame(500, $view['entries'][1]['amountCopper']);
        self::assertSame(5, $view['entries'][2]['items'][0]['quantity']);
        self::assertSame(1, $view['groups'][0]['options'][0]['entries'][0]['selectionCount']);
        self::assertTrue($view['deferredRequirements'][0]['tableReady']);
        $resolved = $this->resolver->resolve($this->campaign, $this->class, $this->background, $this->officialId, $id, [],
            ['groups' => ['choice' => ['first']], 'entries' => ['groups/choice/first/selected' => [$this->privateItem->getId()]]],
            new StartingEquipmentMasteries());
        self::assertSame(500, $resolved['amountCopper']);
        self::assertSame(8, array_column($resolved['items'], 'quantity', 'itemId')[$this->torch->getId()]);
        self::assertSame($before, $this->immutableState());

        $payload['revision'] = $created['revision'];
        $payload['entries'][0]['quantity'] = 7;
        $payload['groups'][0]['options'][0]['label'] = 'Alternative renommée';
        $updated = $this->editor->save($this->owner, null, $payload);
        self::assertSame($id, $updated['id']);
        self::assertNotSame($created['revision'], $updated['revision']);
        self::assertSame(7, $updated['entries'][0]['quantity']);
        self::assertSame('Alternative renommée', $updated['groups'][0]['options'][0]['label']);
        self::assertSame($grantId, $this->db->fetchOne('SELECT id FROM starting_equipment_trinket_grant WHERE configuration_id = ?', [$id]));
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM starting_equipment_entry WHERE configuration_id = ?', [$id]));

        // Verify that the revision and the rebuilt children survive rehydration.
        $ownerId = $this->owner->getId();
        $this->em->clear();
        $owner = $this->em->find(User::class, $ownerId);
        self::assertSame($updated, $this->editor->catalogue($owner, false)['configurations'][0]);
        $payload['revision'] = $updated['revision'];
        self::assertSame($updated, $this->editor->save($owner, null, $payload));
        $this->editor->delete($owner, null, array_intersect_key($payload, array_flip(['sourceType', 'sourceId', 'revision'])));
        self::assertSame([], $this->editor->catalogue($owner, false)['configurations']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM starting_equipment'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM starting_equipment_trinket_grant'));
        self::assertSame($before, $this->immutableState());
    }

    public function testCampaignConfigurationDoesNotOverridePrivateOrOfficialConfiguration(): void
    {
        $payload = $this->payload();
        $payload['sourceType'] = 'class';
        $payload['sourceId'] = $this->class->getId();
        $private = $this->editor->save($this->owner, null, $payload);
        $payload['entries'][0]['itemId'] = $this->campaignItem->getId();
        $specific = $this->editor->save($this->owner, $this->campaign->getId(), $payload);
        self::assertNotSame($private['id'], $specific['id']);
        self::assertSame([$this->officialId, $private['id'], $specific['id']], array_column($this->resolver->availableConfigurations($this->campaign, $this->class), 'id'));
        self::assertSame([$this->officialId, $private['id']], array_column($this->resolver->availableConfigurations($this->secondCampaign, $this->class), 'id'));
        self::assertSame([$this->officialId], array_column($this->resolver->availableConfigurations($this->foreignCampaign, $this->class), 'id'));
    }

    public static function invalidChanges(): iterable
    {
        yield 'foreign item' => ['foreign-item'];
        yield 'campaign item in private scope' => ['campaign-item'];
        yield 'invalid count' => ['count'];
        yield 'empty alternative' => ['empty-option'];
        yield 'invalid dynamic criteria' => ['criteria'];
        yield 'invalid trinket mode' => ['trinket'];
        yield 'unexpected scope field' => ['scope'];
    }

    #[DataProvider('invalidChanges')]
    public function testInvalidReplacementDoesNotModifyExistingDefinition(string $change): void
    {
        $payload = $this->payload();
        $created = $this->editor->save($this->owner, null, $payload);
        $payload['revision'] = $created['revision'];
        $payload['entries'][0]['quantity'] = 30;
        switch ($change) {
            case 'foreign-item': $payload['entries'][0]['itemId'] = $this->foreignItem->getId(); break;
            case 'campaign-item': $payload['entries'][0]['itemId'] = $this->campaignItem->getId(); break;
            case 'count': $payload['groups'][0]['selectionCount'] = 3; break;
            case 'empty-option': $payload['groups'][0]['options'][1]['entries'] = []; break;
            case 'criteria': $payload['groups'][0]['options'][1]['entries'][0]['weaponMode'] = 'melee'; break;
            case 'trinket': $payload['trinkets'][0]['mode'] = 'invalid'; break;
            case 'scope': $payload['origin'] = 'OFFICIAL'; break;
        }
        $tables = ['starting_equipment', 'starting_equipment_group', 'starting_equipment_option', 'starting_equipment_entry', 'starting_equipment_trinket_grant'];
        $before = $this->snapshot($tables);
        try {
            $this->editor->save($this->owner, null, $payload);
            self::fail('Modification invalide acceptée.');
        } catch (\DomainException) {
            self::assertSame($before, $this->snapshot($tables));
        }
    }

    public function testStaleRevisionCannotOverwriteChanges(): void
    {
        $payload = $this->payload();
        $first = $this->editor->save($this->owner, null, $payload);
        $payload['revision'] = $first['revision'];
        $payload['entries'][0]['quantity'] = 3;
        $this->editor->save($this->owner, null, $payload);
        $this->expectException(ConflictHttpException::class);
        $this->editor->save($this->owner, null, $payload);
    }

    public function testForeignCampaignIsRejected(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->editor->save($this->owner, $this->foreignCampaign->getId(), $this->payload());
    }

    public function testForeignBackgroundIsRejected(): void
    {
        $this->expectException(NotFoundHttpException::class);
        $this->editor->save($this->owner, null, $this->payload($this->foreignBackground->getId()));
    }
}
