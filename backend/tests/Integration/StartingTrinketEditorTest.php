<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, CharacterBackground, StartingEquipment, StartingEquipmentEntry, StartingEquipmentTrinketGrant, StartingTrinketTable, User};
use App\Enum\StartingTrinketMode;
use App\Service\{StartingEquipmentEditor, StartingEquipmentValidator, StartingTrinketEditor};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException};

final class StartingTrinketEditorTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private StartingTrinketEditor $editor;
    private User $owner;
    private User $other;
    private Campaign $campaign;
    private Campaign $foreignCampaign;
    private StartingTrinketTable $official;
    private StartingTrinketTable $foreign;
    private StartingTrinketTable $used;
    private StartingEquipmentTrinketGrant $grant;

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
        foreach (['starting_equipment', 'starting_trinket_table', 'starting_equipment_trinket_grant', 'character_magic_item', 'character_wallet', 'character_starting_equipment_grant'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        }

        $this->owner = (new User())->setEmail('trinkets@example.invalid')->setPassword('unused');
        $this->other = (new User())->setEmail('foreign@example.invalid')->setPassword('unused');
        $this->campaign = new Campaign($this->owner, 'trinket-campaign', 'Campagne test');
        $this->foreignCampaign = new Campaign($this->other, 'foreign-campaign', 'Campagne étrangère');
        $background = CharacterBackground::forOwner($this->owner, 'fixture-background', 'Historique test');
        $config = (new StartingEquipment('fixture-config', $background, $this->owner))->addEntry(StartingEquipmentEntry::currency('coins', 100));
        $entries = $this->payload()['entries'];
        $this->official = new StartingTrinketTable('fixture-official', 'Officielle', 4, entries: $entries);
        $officialDraft = new StartingTrinketTable('fixture-official-draft', 'Brouillon officiel', 4);
        $this->foreign = new StartingTrinketTable('fixture-foreign', 'Étrangère', 4, owner: $this->other, entries: $entries);
        $this->used = new StartingTrinketTable('fixture-used', 'Utilisée', 4, owner: $this->owner, entries: $entries);
        $this->grant = new StartingEquipmentTrinketGrant($config, $this->used, 'gift', StartingTrinketMode::ChooseOrRoll, 2, false);
        foreach ([$this->owner, $this->other, $this->campaign, $this->foreignCampaign, $background, $config,
            $this->official, $officialDraft, $this->foreign, $this->used, $this->grant] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->editor = new StartingTrinketEditor($this->em);
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear();
        $this->kernel->shutdown();
    }

    private function payload(): array
    {
        return [
            'id' => null, 'revision' => null, 'campaignId' => null, 'name' => 'Table personnelle', 'dieSides' => 4,
            'sourceReference' => null, 'entries' => [
                ['key' => 'first', 'from' => 1, 'to' => 2, 'name' => 'Fil'],
                ['key' => 'second', 'from' => 3, 'to' => 4, 'name' => 'Caillou'],
            ],
        ];
    }

    private function tablePayload(array $table): array
    {
        return array_intersect_key($table, $this->payload());
    }

    private function snapshot(array $tables): array
    {
        $snapshot = [];
        foreach ($tables as $table) $snapshot[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        return $snapshot;
    }

    public function testOfficialAndPrivateCataloguesAreSeparated(): void
    {
        $official = $this->editor->catalogue($this->owner, true);
        self::assertSame([$this->official->getId()], array_column($official['tables'], 'id'));
        self::assertNull($official['tables'][0]['usageCount']);
        self::assertSame([], $official['campaigns']);
        $custom = $this->editor->catalogue($this->owner, false);
        self::assertSame([$this->used->getId()], array_column($custom['tables'], 'id'));
        self::assertSame(1, $custom['tables'][0]['usageCount']);
        self::assertSame([$this->campaign->getId()], array_column($custom['campaigns'], 'id'));
        self::assertSame([$this->foreign->getId()], array_column($this->editor->catalogue($this->other, false)['tables'], 'id'));
    }

    public function testNormalUserCannotWriteOfficialDefinitions(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->editor->save($this->owner, $this->payload(), true);
    }

    public function testOfficialEditionCanPublishDraftAndPreservesScope(): void
    {
        $this->owner->setRoles(['ROLE_REFERENCE_ADMIN']);
        $all = $this->editor->catalogue($this->owner, true, true)['tables'];
        self::assertCount(2, $all);
        $draft = array_values(array_filter($all, static fn ($row) => !$row['ready']))[0];
        $payload = $this->tablePayload($draft);
        $payload['entries'] = $this->payload()['entries'];
        $published = $this->editor->save($this->owner, $payload, true);
        self::assertSame($draft['id'], $published['id']);
        self::assertSame($draft['importKey'], $published['importKey']);
        self::assertTrue($published['ready']);
        self::assertNull($published['usageCount']);
        self::assertNull($published['campaignId']);
        self::assertCount(2, $this->editor->catalogue($this->owner, true)['tables']);
        $payload = $this->payload();
        $created = $this->editor->save($this->owner, $payload, true);
        self::assertNull($this->em->find(StartingTrinketTable::class, $created['id'])->getOwner());
        self::assertCount(3, $this->editor->catalogue($this->owner, true)['tables']);
        self::assertCount(1, $this->editor->catalogue($this->owner, false)['tables']);
    }

    public function testOfficialEditionRejectsCustomTable(): void
    {
        $this->owner->setRoles(['ROLE_REFERENCE_ADMIN']);
        $payload = $this->tablePayload($this->editor->catalogue($this->owner, false)['tables'][0]);
        $this->expectException(NotFoundHttpException::class);
        $this->editor->save($this->owner, $payload, true);
    }

    public function testDraftPublicationAndDeletionPreserveAllCharacterState(): void
    {
        $before = $this->snapshot(['starting_equipment', 'starting_equipment_trinket_grant', 'character_magic_item', 'character_wallet', 'character_starting_equipment_grant']);
        $payload = $this->payload();
        $payload['campaignId'] = $this->campaign->getId();
        $payload['entries'] = [];
        $draft = $this->editor->save($this->owner, $payload);
        self::assertFalse($draft['ready']);
        self::assertSame(0, $draft['usageCount']);
        $equipment = new StartingEquipmentEditor($this->em, new StartingEquipmentValidator($this->em));
        self::assertNotContains($draft['id'], array_column($equipment->catalogue($this->owner, false)['tables'], 'id'));
        $campaignTables = array_column($equipment->catalogue($this->owner, false, $this->campaign->getId())['tables'], null, 'id');
        self::assertFalse($campaignTables[$draft['id']]['ready']);

        $payload = $this->tablePayload($draft);
        $payload['entries'] = array_reverse($this->payload()['entries']);
        $published = $this->editor->save($this->owner, $payload);
        self::assertTrue($published['ready']);
        self::assertSame($draft['id'], $published['id']);
        self::assertSame($draft['importKey'], $published['importKey']);
        self::assertNotSame($draft['revision'], $published['revision']);
        self::assertSame(['first', 'second'], array_column($published['entries'], 'key'));
        self::assertSame('second', $this->em->find(StartingTrinketTable::class, $draft['id'])->resolveRoll(4)['key']);
        $ownerId = $this->owner->getId();
        $campaignId = $this->campaign->getId();
        $this->em->clear();
        $owner = $this->em->find(User::class, $ownerId);
        $catalogue = array_column($this->editor->catalogue($owner, false)['tables'], null, 'id');
        self::assertSame($published, $catalogue[$published['id']]);
        $campaignTables = array_column($equipment->catalogue($owner, false, $campaignId)['tables'], null, 'id');
        self::assertTrue($campaignTables[$published['id']]['ready']);
        $this->editor->delete($owner, ['id' => $published['id'], 'revision' => $published['revision']]);
        self::assertNotContains($published['id'], array_column($this->editor->catalogue($owner, false)['tables'], 'id'));
        self::assertSame($before, $this->snapshot(array_keys($before)));
    }

    public function testEditingUsedTableKeepsGrantAndResultKeys(): void
    {
        $before = $this->snapshot(['starting_equipment_trinket_grant', 'character_magic_item', 'character_wallet', 'character_starting_equipment_grant']);
        $table = $this->editor->catalogue($this->owner, false)['tables'][0];
        $payload = $this->tablePayload($table);
        $payload['entries'][0]['name'] = 'Fil de cuivre';
        $updated = $this->editor->save($this->owner, $payload);
        self::assertSame($table['id'], $updated['id']);
        self::assertSame(1, $updated['usageCount']);
        self::assertSame(['first', 'second'], array_column($updated['entries'], 'key'));
        self::assertSame('Fil de cuivre', $this->grant->getTrinketTable()->resolveRoll(1)['name']);
        self::assertSame($before, $this->snapshot(array_keys($before)));
    }

    public static function invalidChanges(): iterable
    {
        yield 'used cannot be emptied' => ['empty-used', ConflictHttpException::class];
        yield 'used needs enough distinct results' => ['too-few', ConflictHttpException::class];
        yield 'used cannot be deleted' => ['delete-used', ConflictHttpException::class];
        yield 'stale revision' => ['stale', ConflictHttpException::class];
        yield 'official cannot be edited' => ['official', NotFoundHttpException::class];
        yield 'foreign cannot be deleted' => ['foreign', NotFoundHttpException::class];
        yield 'foreign campaign' => ['foreign-campaign', NotFoundHttpException::class];
        yield 'immutable scope' => ['scope', \DomainException::class];
        yield 'gap' => ['gap', \DomainException::class];
        yield 'overlap' => ['overlap', \DomainException::class];
        yield 'duplicate key' => ['duplicate', \DomainException::class];
    }

    #[DataProvider('invalidChanges')]
    public function testInvalidChangesAreRejectedWithoutWrites(string $case, string $exception): void
    {
        $before = $this->snapshot(['starting_trinket_table', 'starting_equipment_trinket_grant', 'character_magic_item', 'character_wallet', 'character_starting_equipment_grant']);
        $table = $this->editor->catalogue($this->owner, false)['tables'][0];
        $payload = $this->tablePayload($table);
        switch ($case) {
            case 'empty-used': $payload['entries'] = []; break;
            case 'too-few': $payload['entries'] = [['key' => 'first', 'from' => 1, 'to' => 4, 'name' => 'Fil']]; break;
            case 'stale': $payload['revision'] = 'old'; break;
            case 'official': $payload['id'] = $this->official->getId(); break;
            case 'foreign-campaign': $payload = $this->payload(); $payload['campaignId'] = $this->foreignCampaign->getId(); break;
            case 'scope': $payload['campaignId'] = $this->campaign->getId(); break;
            case 'gap': $payload['entries'][0]['to'] = 1; break;
            case 'overlap': $payload['entries'][0]['to'] = 3; break;
            case 'duplicate': $payload['entries'][1]['key'] = 'first'; break;
        }
        try {
            if ($case === 'delete-used') {
                $this->editor->delete($this->owner, ['id' => $table['id'], 'revision' => $table['revision']]);
            } elseif ($case === 'foreign') {
                $this->editor->delete($this->owner, ['id' => $this->foreign->getId(), 'revision' => 'unknown']);
            } else {
                $this->editor->save($this->owner, $payload);
            }
            self::fail('La mutation aurait dû être refusée.');
        } catch (\Exception $error) {
            self::assertInstanceOf($exception, $error);
        }
        self::assertSame($before, $this->snapshot(array_keys($before)));
    }
}
