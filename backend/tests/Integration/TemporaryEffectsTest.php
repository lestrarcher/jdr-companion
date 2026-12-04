<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Dto\TemporaryEffectContext;
use App\Entity\{Campaign, Character, CharacterActiveEffect, CharacterClass, CharacterClassLevel, CharacterMagicItem, CharacterSessionState, GameSession, MagicItem, User};
use App\Enum\HitPointGainMethod;
use App\Service\{CharacterActiveEffectService, CharacterActiveEffectSerializer, CharacterHitPointBoostService, CharacterRestService, TemporaryEffectResolver};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

/** All application tables are shadowed in pg_temp and rolled back. No DEV data is migrated. */
final class TemporaryEffectsTest extends TestCase
{
    private \App\Kernel $kernel;
    private EntityManagerInterface $em;
    private Connection $db;
    private CharacterSessionState $state;
    private CharacterSessionState $otherState;
    private Character $source;
    private CharacterActiveEffectService $effects;

    private function service(string $class): object
    {
        return $this->kernel->getContainer()->get('test.service_container')->get($class);
    }

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->service('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($metadata) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        foreach (['Version20261108020000', 'Version20261108030000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            foreach ($class::statements() as $sql) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql));
        }
        foreach (['Version20261022220000', 'Version20261023001000'] as $version) {
            require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            $migration = new $class($this->db, new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $query) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $query->getStatement()));
        }
        $this->db->executeStatement('ALTER TABLE feature_spell_grant ADD enabled BOOLEAN DEFAULT TRUE, ADD casting_ability VARCHAR(10), ADD casting_rules JSONB, ADD resource_definition_id INT, ADD managed_resource_id INT');
        foreach ($metadata as $mapping) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$mapping->getTableName()]));
        }
        $owner = (new User())->setEmail('temporary-effects@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'effects', 'Effects');
        $target = new Character($campaign, 'target', 'Target', Character::TYPE_PLAYER);
        $this->source = new Character($campaign, 'source', 'Source', Character::TYPE_PLAYER);
        $class = new CharacterClass('fighter', 'Fighter', 10, 1);
        $level = new CharacterClassLevel($target, $class, 1, null, 10, HitPointGainMethod::FirstLevel);
        $target->addClassLevel($level);
        $game = (new GameSession($campaign, 'first', 'First'))->setStatus(GameSession::STATUS_LIVE);
        $otherGame = (new GameSession($campaign, 'second', 'Second'))->setStatus(GameSession::STATUS_LIVE);
        $initial = ['hitPoints' => ['current' => 10, 'temporary' => 0, 'maximumAdjustment' => 0],
            'resources' => [['id' => 'spent-resource', 'currentValue' => 0]], 'progressions' => [['id' => 'story', 'currentValue' => 5]]];
        $this->state = new CharacterSessionState($game, $target, $initial);
        $this->otherState = new CharacterSessionState($otherGame, $target, $initial);
        foreach ([$owner, $campaign, $target, $this->source, $class, $level, $game, $otherGame, $this->state, $this->otherState] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->effects = $this->service(CharacterActiveEffectService::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) while ($this->db->isTransactionActive()) $this->db->rollBack();
        if (isset($this->em)) $this->em->clear();
        if (isset($this->kernel)) $this->kernel->shutdown();
    }

    private function apply(string $key): CharacterActiveEffect
    {
        $effect = $this->effects->apply($this->state, $key === 'bladesong' ? $this->state->getCharacter() : $this->source,
            $this->state->getGameSession(), $key, 1);
        $this->em->flush();
        return $effect;
    }

    private function rows(): array
    {
        return $this->em->getRepository(CharacterActiveEffect::class)->findBy(['targetCharacter' => $this->state->getCharacter()], ['id' => 'ASC']);
    }

    public function testPersistenceCharacterScopeOriginAndNoPermanentMutation(): void
    {
        $before = $this->state->getState();
        $effect = $this->apply('mage-armor');
        $id = $effect->getId();
        $origin = $this->state->getGameSession()->getId();
        $this->em->detach($effect);
        $reloaded = $this->em->find(CharacterActiveEffect::class, $id);
        self::assertSame(1, $reloaded->getDefinitionVersion());
        self::assertSame($origin, $reloaded->getOriginSession()->getId());
        self::assertSame($this->source, $reloaded->getSourceCharacter());
        self::assertSame($before, $this->state->getState());
        self::assertCount(0, $this->state->getCharacter()->getAbilityAdjustments());
        // The same character can inspect and remove the occurrence from another session.
        $context = TemporaryEffectContext::fromEquipment($this->otherState->getCharacter());
        $serialized = $this->service(CharacterActiveEffectSerializer::class)->serialize($this->rows(), $context);
        self::assertSame($origin, $serialized['activeEffects'][0]['originSessionId']);
        self::assertCount(1, $serialized['activeEffectModifiers']['contributions']);
        self::assertTrue($this->effects->remove($this->otherState, $id));
        $this->em->flush();
        self::assertSame([], $this->rows());
        self::assertSame($before, $this->otherState->getState());
    }

    public function testIndependentOccurrencesNonStackingAndIdempotentRemoval(): void
    {
        $first = $this->apply('bladesong');
        $second = $this->apply('bladesong');
        $this->apply('mage-armor');
        $context = new TemporaryEffectContext($this->state->getCharacter(), ['intelligence' => 4]);
        $resolver = $this->service(TemporaryEffectResolver::class);
        $resolved = $resolver->resolve($this->rows(), $context);
        self::assertCount(5, $resolved['contributions']);
        self::assertSame($second->getId(), $resolved['excluded'][0]['effectId']);
        $id = $first->getId();
        self::assertTrue($this->effects->remove($this->state, $id));
        self::assertFalse($this->effects->remove($this->state, $id));
        $this->em->flush();
        self::assertFalse($this->effects->remove($this->state, $id));
        $resolved = $resolver->resolve($this->rows(), $context);
        self::assertCount(5, $resolved['contributions']);
        self::assertSame([], $resolved['excluded']);
        self::assertSame($second->getId(), $resolved['contributions'][0]['effectId']);
        self::assertSame(0, $this->state->getState()['resources'][0]['currentValue']);
    }

    public function testLegacyHpEffectsAndSelectiveRestPolicies(): void
    {
        $boost = $this->service(CharacterHitPointBoostService::class);
        $boost->applyHitPointBoost($this->source, $this->state, 'aid', 5);
        $this->em->flush();
        $boost->applyHitPointBoost($this->source, $this->state, 'aid', 3);
        $boost->applyHitPointBoost($this->source, $this->state, 'heroes-feast', 7);
        $this->em->flush();
        self::assertCount(2, $this->rows());
        self::assertSame(12, $this->state->getState()['hitPoints']['maximumAdjustment']);
        $this->apply('mage-armor');
        $this->apply('bladesong');
        $rest = $this->service(CharacterRestService::class);
        $rest->apply($this->state, 'short-rest');
        $this->em->flush();
        self::assertSame(['aid', 'heroes-feast', 'mage-armor'], array_map(fn ($e) => $e->getType(), $this->rows()));
        self::assertSame(12, $this->state->getState()['hitPoints']['maximumAdjustment']);
        $rest->apply($this->state, 'long-rest');
        $this->em->flush();
        self::assertSame(['heroes-feast'], array_map(fn ($e) => $e->getType(), $this->rows()));
        self::assertSame(7, $this->state->getState()['hitPoints']['maximumAdjustment']);
        self::assertSame([['id' => 'story', 'currentValue' => 5]], $this->state->getState()['progressions']);
        $feast = $this->rows()[0];
        $this->effects->terminate($this->state, $feast);
        $this->effects->terminate($this->state, $feast);
        self::assertSame(0, $this->state->getState()['hitPoints']['maximumAdjustment']);
        self::assertSame(0, $this->state->getState()['resources'][0]['currentValue']);
    }

    public function testInvalidTargetDoesNotConsumeOrPersistAnything(): void
    {
        $before = $this->state->getState();
        try {
            $this->effects->apply($this->state, $this->source, $this->state->getGameSession(), 'bladesong', 1);
            self::fail('Self-only effect accepted another source.');
        } catch (\DomainException) {
            self::assertSame([], $this->rows());
            self::assertSame($before, $this->state->getState());
        }
    }

    public function testRemovalRejectsAnotherCharacterAndResolverRejectsForeignEffects(): void
    {
        $effect = $this->apply('mage-armor');
        $foreign = new CharacterSessionState($this->state->getGameSession(), $this->source);
        try {
            $this->effects->remove($foreign, $effect->getId());
            self::fail('Removal accepted another character.');
        } catch (\DomainException) {
            self::assertCount(1, $this->rows());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->service(TemporaryEffectResolver::class)->resolve([$effect], new TemporaryEffectContext($this->source));
    }

    public function testUnflushedApplicationsParticipateInRestEvents(): void
    {
        $effect = $this->effects->apply($this->state, $this->state->getCharacter(), $this->state->getGameSession(), 'bladesong', 1);
        self::assertNull($effect->getId());
        self::assertSame(1, $this->effects->removeOnEvent($this->state, 'short-rest'));
        self::assertSame(0, $this->effects->removeOnEvent($this->state, 'short-rest'));
        $this->em->flush();
        self::assertSame([], $this->rows());
    }

    public function testDeletingOriginSessionDoesNotDeleteCharacterEffects(): void
    {
        $effect = $this->apply('mage-armor');
        $id = $effect->getId();
        $this->db->executeStatement('DELETE FROM game_session WHERE id = ?', [$this->state->getGameSession()->getId()]);
        $this->em->detach($effect);
        $effect = $this->em->find(CharacterActiveEffect::class, $id);
        self::assertNotNull($effect);
        self::assertNull($effect->getOriginSession());
        self::assertSame($this->otherState->getCharacter(), $effect->getTargetCharacter());
    }

    public function testEquipmentEventPermanentlyRemovesOccurrences(): void
    {
        $this->apply('mage-armor');
        $this->apply('bladesong');
        $item = new MagicItem($this->state->getCharacter()->getCampaign(), 'Armor', null);
        $item->classify('armor', false, true, 'armor');
        $item->configureArmor('heavy', 16);
        $owned = new CharacterMagicItem($this->state->getCharacter(), $item);
        $owned->setEquipped(true);
        $this->state->getCharacter()->addMagicItem($owned);
        $this->em->persist($item);
        $this->em->persist($owned);
        $this->em->flush();
        self::assertSame(2, $this->effects->removeOnEvent($this->state, 'equipment-changed'));
        $this->em->flush();
        $owned->setEquipped(false);
        self::assertSame(0, $this->effects->removeOnEvent($this->state, 'equipment-changed'));
        self::assertSame([], $this->rows());
    }

    public function testMigrationPreservesHistoricalRowsAndTheirUniqueness(): void
    {
        $effect = new CharacterActiveEffect($this->state->getCharacter(), $this->source, 'aid', 5);
        $this->em->persist($effect);
        $this->em->flush();
        $before = $this->db->fetchAllAssociative('SELECT id, target_character_id, source_character_id, effect_type, amount, created_at FROM character_active_effect');
        // Recreate the old shape on the verified temporary table, then run the real migration.
        self::assertSame('t', $this->db->fetchOne("SELECT relpersistence FROM pg_class WHERE oid=to_regclass('character_active_effect')"));
        $this->db->executeStatement('ALTER TABLE pg_temp.character_active_effect DROP COLUMN origin_session_id, DROP COLUMN definition_version');
        $this->db->executeStatement('CREATE UNIQUE INDEX uniq_character_active_effect_target_type ON character_active_effect (target_character_id, effect_type)');
        require_once dirname(__DIR__, 2).'/migrations/Version20261204010000.php';
        $migration = new \DoctrineMigrations\Version20261204010000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT id, target_character_id, source_character_id, effect_type, amount, created_at FROM character_active_effect'));
        self::assertNull($this->db->fetchOne('SELECT definition_version FROM character_active_effect'));
        self::assertNull($this->db->fetchOne('SELECT origin_session_id FROM character_active_effect'));
        $this->apply('mage-armor');
        $this->apply('mage-armor');
        self::assertCount(3, $this->rows());
        $this->db->createSavepoint('duplicate_legacy');
        try {
            $this->db->executeStatement("INSERT INTO character_active_effect (target_character_id, source_character_id, effect_type, amount, created_at) SELECT target_character_id, source_character_id, effect_type, amount, created_at FROM character_active_effect WHERE effect_type='aid'");
            self::fail('Historical uniqueness was lost.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            $this->db->rollbackSavepoint('duplicate_legacy');
        }
    }
}
