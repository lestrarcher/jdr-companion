<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterBuild, CharacterClass, CharacterClassLevel, CharacterMagicItem, CharacterProgression, CharacterSessionState, GameSession, ProgressionDefinition, User};
use Doctrine\DBAL\{Connection, Schema\Schema};
use Doctrine\ORM\{EntityManagerInterface, OptimisticLockException, Tools\SchemaTool, Tools\SchemaValidator};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CharacterBuildTest extends TestCase
{
    private \App\Kernel $kernel;
    private EntityManagerInterface $em;
    private Connection $db;

    protected function setUp(): void
    {
        if (!getenv('CHARACTER_BUILD_ISOLATED_DATABASE')) {
            self::markTestSkipped('Requires an explicitly named, empty isolated PostgreSQL database.');
        }
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        self::assertSame(getenv('CHARACTER_BUILD_ISOLATED_DATABASE'), $this->db->fetchOne('SELECT current_database()'));
        self::assertSame([], $this->db->createSchemaManager()->listTableNames(), 'The isolated database must be empty.');
        $this->db->beginTransaction();
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
        }
        if (isset($this->em)) $this->em->clear();
        if (isset($this->kernel)) $this->kernel->shutdown();
    }

    private function fixture(array $definition = []): Character
    {
        $owner = (new User())->setEmail('builds@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'builds', 'Builds');
        $character = new Character($campaign, 'original', 'Original', Character::TYPE_PLAYER, $definition);
        foreach ([$owner, $campaign, $character] as $entity) $this->em->persist($entity);
        $this->em->flush();
        return $character;
    }

    public function testRoundTripIndependentReferencesAndOptimisticRevision(): void
    {
        $character = $this->fixture(['portraitUrl' => '/assets/original.webp']);
        $id = $character->getId();
        $initial = $character->getDefaultBuild();
        self::assertNotNull($initial);
        self::assertSame($initial, $character->getActiveBuild());
        self::assertSame($initial, $character->getPhysicalReferenceBuild());
        self::assertSame('/assets/original.webp', $initial->getPortraitUrl());
        self::assertSame(CharacterBuild::STATUS_READY, $initial->getStatus());
        self::assertSame(1, $initial->getRevision());

        $other = new CharacterBuild($character, 'Other');
        $character->setActiveBuild($other);
        $this->em->flush();
        $otherId = $other->getId();
        $initialId = $initial->getId();
        $this->em->clear();
        $character = $this->em->find(Character::class, $id);
        self::assertCount(2, $character->getBuilds());
        self::assertSame($otherId, $character->getActiveBuild()->getId());
        self::assertSame($initialId, $character->getDefaultBuild()->getId());
        self::assertSame($initialId, $character->getPhysicalReferenceBuild()->getId());
        self::assertSame('Original', $character->getName());

        $build = $character->getActiveBuild();
        $build->setName('Renamed');
        $build->setPortraitUrl('/assets/other.webp');
        $build->setStatus(CharacterBuild::STATUS_DRAFT);
        $this->em->flush();
        self::assertSame(2, $build->getRevision());
        $this->em->clear();
        $build = $this->em->find(CharacterBuild::class, $otherId);
        self::assertSame('Renamed', $build->getName());
        self::assertSame('/assets/other.webp', $build->getPortraitUrl());
        self::assertSame(CharacterBuild::STATUS_DRAFT, $build->getStatus());

        // A concurrent metadata write must prevent a stale entity from overwriting it.
        $this->db->executeStatement('UPDATE character_build SET revision = revision + 1 WHERE id = ?', [$otherId]);
        $build->setName('Stale');
        $this->expectException(OptimisticLockException::class);
        $this->em->flush();
    }

    public function testReferencesRejectAnotherCharactersBuild(): void
    {
        $character = $this->fixture();
        $other = new Character($character->getCampaign(), 'other', 'Other', Character::TYPE_NPC);
        $initial = $character->getDefaultBuild();
        foreach (['addBuild', 'setDefaultBuild', 'setActiveBuild', 'setPhysicalReferenceBuild'] as $method) {
            try {
                $character->$method($other->getDefaultBuild());
                self::fail('A foreign build was accepted by '.$method);
            } catch (\InvalidArgumentException) {
                self::assertCount(1, $character->getBuilds());
                self::assertSame($initial, $character->getDefaultBuild());
                self::assertSame($initial, $character->getActiveBuild());
                self::assertSame($initial, $character->getPhysicalReferenceBuild());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $initial->setStatus('unknown');
    }

    public function testDeletingCharacterCascadesBuildsWithoutBreakingTheReferenceCycle(): void
    {
        $character = $this->fixture();
        new CharacterBuild($character, 'Other');
        $this->em->flush();
        $id = $character->getId();
        $this->em->remove($character);
        $this->em->flush();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM character_build WHERE character_id = ?', [$id]));
    }

    public function testMigrationPreservesLegacyRowsAndInitializesEveryCharacter(): void
    {
        $character = $this->fixture(['portraitUrl' => '/assets/original.webp', 'legacy' => ['unchanged' => true]]);
        $campaign = $character->getCampaign();
        foreach ([[], ['portraitUrl' => null], ['portraitUrl' => ['invalid' => true]]] as $index => $definition) {
            $this->em->persist(new Character($campaign, 'other-'.$index, 'Other '.$index, Character::TYPE_NPC, $definition));
        }
        $class = new CharacterClass('fixture-class', 'Fixture', 8, 3);
        $level = new CharacterClassLevel($character, $class, 1);
        $character->addClassLevel($level);
        $progression = new ProgressionDefinition('fixture-progression', 'Progression');
        $assignment = new CharacterProgression($character, $progression);
        $session = new GameSession($campaign, 'fixture', 'Fixture');
        $state = new CharacterSessionState($session, $character, [
            'hitPoints' => ['current' => 17, 'temporary' => 4],
            'resources' => [['id' => 'legacy-resource', 'currentValue' => 2]],
            'progressions' => [['id' => 'fixture-progression', 'currentValue' => 5]],
            'preparedSpells' => ['123' => [456]],
        ]);
        $item = CharacterMagicItem::custom($character, 'Existing item', null, 2);
        foreach ([$class, $level, $progression, $assignment, $session, $state, $item] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->em->clear();

        // Recreate the legacy shape, then execute the migration's actual SQL unchanged.
        $this->restoreLegacyOwnership();
        $this->db->executeStatement('ALTER TABLE character DROP COLUMN default_build_id, DROP COLUMN active_build_id, DROP COLUMN physical_reference_build_id');
        $this->db->executeStatement('DROP TABLE character_build');
        $before = $this->legacyRows();
        require_once dirname(__DIR__, 2).'/migrations/Version20261222010000.php';
        $migration = new \DoctrineMigrations\Version20261222010000($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        self::assertSame($before, $this->legacyRows());
        self::assertSame(4, (int) $this->db->fetchOne('SELECT count(*) FROM character_build'));
        self::assertSame(0, (int) $this->db->fetchOne(<<<'SQL'
            SELECT count(*) FROM character c LEFT JOIN character_build b ON b.id = c.default_build_id
            WHERE b.id IS NULL OR b.character_id <> c.id OR b.name <> c.name
                OR c.active_build_id IS DISTINCT FROM b.id OR c.physical_reference_build_id IS DISTINCT FROM b.id
                OR b.status <> 'ready' OR b.revision <> 1
            SQL));
        self::assertSame(['/assets/original.webp', null, null, null], $this->db->fetchFirstColumn('SELECT portrait_url FROM character_build ORDER BY character_id'));
        $this->migrateScores();
        self::assertSame($before, $this->legacyRows(true), 'Both migrations preserve every legacy value and identifier.');
        $validator = new SchemaValidator($this->em);
        self::assertSame([], $validator->validateMapping());
        // This historical test stops before the feature-choice scope migration
        // (Version20261223040000), which introduces the composite unique index.
        self::assertSame(
            ['CREATE UNIQUE INDEX uniq_build_character ON character_build (id, character_id)'],
            (new SchemaTool($this->em))->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()),
            'Only the later feature-choice scope index may be missing.',
        );
        $reloaded = $this->em->find(Character::class, $character->getId());
        self::assertSame($reloaded->getDefaultBuild(), $reloaded->getActiveBuild());
        self::assertSame($reloaded->getDefaultBuild(), $reloaded->getPhysicalReferenceBuild());
    }

    public function testActiveBuildScoresAndBackgroundAreIndependent(): void
    {
        $character = $this->fixture();
        $background = \App\Entity\CharacterBackground::forOwner($character->getCampaign()->getOwner(), 'custom-history', 'History');
        $this->em->persist($background);
        $character->setBackground($background);
        foreach (\App\Enum\Ability::cases() as $index => $ability) {
            $character->getAbilityScore($ability)->setBaseValue(11 + $index);
        }
        $second = new CharacterBuild($character, 'Second');
        $character->setActiveBuild($second);
        self::assertNull($character->getBackground());
        foreach (\App\Enum\Ability::cases() as $index => $ability) {
            self::assertSame(10, $character->getAbilityScore($ability)->getBaseValue());
            $character->getAbilityScore($ability)->setBaseValue(5 + $index);
        }
        $this->em->flush();
        $id = $character->getId();
        $backgroundId = $background->getId();
        $owner = $character->getCampaign()->getOwner();
        $this->em->clear();
        $character = $this->em->find(Character::class, $id);
        self::assertCount(6, $character->getAbilityScores());
        foreach (\App\Enum\Ability::cases() as $index => $ability) {
            self::assertSame(5 + $index, $character->getAbilityScore($ability)->getBaseValue());
            self::assertSame(11 + $index, $character->getDefaultBuild()->getAbilityScore($ability)->getBaseValue());
        }
        self::assertNull($character->getBackground());
        $service = new \App\Service\CustomReferenceBackgroundService($this->db);
        self::assertTrue($service->get($backgroundId, $owner)['mechanicsLocked']);
        $character->setActiveBuild($character->getDefaultBuild());
        self::assertSame($backgroundId, $character->getBackground()->getId());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        $service->delete($backgroundId, $owner);
    }

    public function testScoreMigrationPreservesValuesIdsAndBackground(): void
    {
        $character = $this->fixture();
        $feat = new \App\Entity\Feat('legacy-feat', 'Legacy feat');
        $this->em->persist($feat);
        $character->addFeat((new \App\Entity\CharacterFeat($character, $feat))->setAcquiredAtLevel(4));
        foreach ([\App\Enum\AbilityAdjustmentSource::AbilityScoreImprovement, \App\Enum\AbilityAdjustmentSource::Narrative, \App\Enum\AbilityAdjustmentSource::Other] as $source) {
            $character->addAbilityAdjustment(new \App\Entity\CharacterAbilityAdjustment($character, \App\Enum\Ability::Constitution,
                \App\Enum\AbilityAdjustmentOperation::Increase, 1, $source, 'Preserved '.$source->value, 4));
        }
        $background = new \App\Entity\CharacterBackground('history', 'History');
        $this->em->persist($background);
        $character->setBackground($background);
        foreach (\App\Enum\Ability::cases() as $index => $ability) {
            $character->getAbilityScore($ability)->setBaseValue(8 + $index);
            $character->getAbilityScore($ability)->setMaximumValue(22);
        }
        $this->em->flush();
        $this->em->clear();
        $this->restoreLegacyOwnership();
        $allBefore = $this->legacyRows();
        $inactiveId = (int) $this->db->fetchOne("INSERT INTO character_build (character_id, name, status, revision) VALUES (?, 'Other', 'ready', 1) RETURNING id", [$character->getId()]);
        $this->db->executeStatement('UPDATE character SET active_build_id = ? WHERE id = ?', [$inactiveId, $character->getId()]);
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_ability_score ORDER BY id');
        $this->migrateScores();
        self::assertSame($allBefore, $this->legacyRows(true));
        $after = $this->db->fetchAllAssociative('SELECT s.id, s.ability, s.base_value, s.maximum_value, s.updated_at, b.character_id FROM character_ability_score s JOIN character_build b ON b.id = s.build_id ORDER BY s.id');
        self::assertEquals($before, $after);
        self::assertSame($background->getId(), (int) $this->db->fetchOne('SELECT background_id FROM character_build WHERE id = ?', [$character->getDefaultBuild()->getId()]));
        self::assertArrayNotHasKey('background_id', $this->db->createSchemaManager()->listTableColumns('character'));
        self::assertArrayNotHasKey('character_id', $this->db->createSchemaManager()->listTableColumns('character_ability_score'));
        self::assertArrayNotHasKey('character_id', $this->db->createSchemaManager()->listTableColumns('character_feat'));
        self::assertSame($inactiveId, (int) $this->db->fetchOne('SELECT active_build_id FROM character WHERE id = ?', [$character->getId()]));
        self::assertSame($character->getDefaultBuild()->getId(), (int) $this->db->fetchOne('SELECT build_id FROM character_feat'));
        self::assertSame($character->getDefaultBuild()->getId(), (int) $this->db->fetchOne("SELECT build_id FROM character_ability_adjustment WHERE source = 'ability-score-improvement'"));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM character_ability_adjustment WHERE character_id IS NOT NULL AND build_id IS NOT NULL'));
        self::assertSame([], (new SchemaTool($this->em))->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()));
    }

    private function migrateScores(): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261223010000.php';
        $migration = new \DoctrineMigrations\Version20261223010000($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        require_once dirname(__DIR__, 2).'/migrations/Version20261223020000.php';
        $migration = new \DoctrineMigrations\Version20261223020000($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
    }

    private function restoreLegacyOwnership(): void
    {
        $this->db->executeStatement('ALTER TABLE character_feat ADD character_id INT REFERENCES character(id) ON DELETE CASCADE');
        $this->db->executeStatement('UPDATE character_feat f SET character_id = b.character_id FROM character_build b WHERE b.id = f.build_id');
        $this->db->executeStatement('ALTER TABLE character_feat ALTER character_id SET NOT NULL');
        $this->db->executeStatement('ALTER TABLE character_feat DROP COLUMN build_id');
        $this->db->executeStatement('UPDATE character_ability_adjustment a SET character_id = b.character_id FROM character_build b WHERE b.id = a.build_id');
        $this->db->executeStatement('ALTER TABLE character_ability_adjustment DROP COLUMN build_id');
        $this->db->executeStatement('ALTER TABLE character_ability_adjustment ALTER character_id SET NOT NULL');
        $this->db->executeStatement('ALTER TABLE character ADD background_id INT DEFAULT NULL REFERENCES character_background(id) ON DELETE RESTRICT');
        $this->db->executeStatement('UPDATE character c SET background_id = b.background_id FROM character_build b WHERE b.id = c.default_build_id');
        $this->db->executeStatement('ALTER TABLE character_ability_score ADD character_id INT REFERENCES character(id) ON DELETE CASCADE');
        $this->db->executeStatement('UPDATE character_ability_score s SET character_id = b.character_id FROM character_build b WHERE b.id = s.build_id');
        $this->db->executeStatement('ALTER TABLE character_ability_score ALTER character_id SET NOT NULL');
        $this->db->executeStatement('CREATE UNIQUE INDEX uniq_character_ability ON character_ability_score(character_id, ability)');
        $this->db->executeStatement('ALTER TABLE character_ability_score DROP COLUMN build_id');
        $this->db->executeStatement('ALTER TABLE character_build DROP COLUMN background_id');
    }

    /** Compare every pre-existing table, including IDs, tokens, JSON and construction rows. */
    private function legacyRows(bool $buildOwnership = false): array
    {
        $rows = [];
        foreach ($this->db->fetchFirstColumn('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename') as $table) {
            if ($table === 'character_build') continue;
            $quoted = $this->db->quoteIdentifier($table);
            $projection = $table === 'character'
                ? "to_jsonb(t) - 'default_build_id' - 'active_build_id' - 'physical_reference_build_id'"
                : 'to_jsonb(t)';
            if ($buildOwnership && $table === 'character') {
                $projection = "($projection) || jsonb_build_object('background_id', (SELECT b.background_id FROM character_build b WHERE b.id = t.default_build_id))";
            }
            if ($buildOwnership && $table === 'character_ability_score') {
                $projection = "(to_jsonb(t) - 'build_id') || jsonb_build_object('character_id', (SELECT b.character_id FROM character_build b WHERE b.id = t.build_id))";
            }
            if ($buildOwnership && in_array($table, ['character_feat', 'character_ability_adjustment'], true)) {
                $owner = $table === 'character_feat' ? '(SELECT b.character_id FROM character_build b WHERE b.id = t.build_id)' : 'COALESCE(t.character_id, (SELECT b.character_id FROM character_build b WHERE b.id = t.build_id))';
                $projection = "(to_jsonb(t) - 'build_id') || jsonb_build_object('character_id', $owner)";
            }
            $rows[$table] = $this->db->fetchFirstColumn("SELECT ($projection)::text FROM $quoted t ORDER BY 1");
        }
        ksort($rows);
        return $rows;
    }
}
