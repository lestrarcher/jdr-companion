<?php

declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterActiveEffect, CharacterClass, CharacterClassLevel, CharacterSessionState, CharacterSpellAcquisition, GameSession, SpellDefinition, SpellcastingPolicyDefinition, User, MagicItem, CharacterMagicItem, MagicItemSpellGrant};
use App\Enum\{Ability, HitPointGainMethod, SpellSchool, SpellcastingProgressionType};
use App\Service\{CharacterSpellCastExecutor, CharacterSessionStateSerializer, CharacterActiveEffectService, CharacterProfileSerializer, CharacterRestService};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class MageArmorCastingTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private CharacterSessionState $caster;
    private CharacterSessionState $target;
    private SpellDefinition $spell;
    private string $source;
    private int $request = 0;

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
        $owner = (new User())->setEmail('mage-armor@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'mage-armor', 'Mage armor');
        $wizard = new CharacterClass('wizard', 'Wizard', 6, 2, SpellcastingProgressionType::Full);
        $a = new Character($campaign, 'caster', 'Caster', Character::TYPE_PLAYER);
        $b = new Character($campaign, 'target', 'Target', Character::TYPE_PLAYER);
        $a->getAbilityScore(Ability::Dexterity)->setBaseValue(16);
        $b->getAbilityScore(Ability::Dexterity)->setBaseValue(16);
        $level = new CharacterClassLevel($a, $wizard, 1, null, 6, HitPointGainMethod::FirstLevel);
        $otherLevel = new CharacterClassLevel($b, $wizard, 1, null, 6, HitPointGainMethod::FirstLevel);
        $a->addClassLevel($level); $b->addClassLevel($otherLevel);
        $policy = new SpellcastingPolicyDefinition($wizard, new \App\Dto\SpellcastingPolicy('fixture-mage', 1, Ability::Intelligence, 'known',
            array_fill(0, 20, ['maxSpellLevel'=>1, 'cantrips'=>0, 'known'=>1, 'bookAdditions'=>0, 'replacements'=>0, 'preparationBase'=>null]), 'Fixture'));
        $this->spell = (new SpellDefinition('mage-armor', 'Armure de mage', 1, SpellSchool::Abjuration, '1 action', 'contact', '8 heures', 'Fixture'))
            ->setImportKey('aidedd-2014:armure-de-mage')->setComponents(true, true, true, 'Un morceau de cuir tanné');
        $acquisition = new CharacterSpellAcquisition($a, $this->spell, $policy, $level, $owner, 'manual-reconciliation', 'known', 'Fixture');
        $game = (new GameSession($campaign, 'live', 'Live'))->setStatus(GameSession::STATUS_LIVE);
        $state = ['hitPoints'=>['current'=>6, 'temporary'=>0, 'maximumAdjustment'=>0], 'resources'=>[['id'=>'spell-slot-1', 'currentValue'=>2]]];
        $this->caster = new CharacterSessionState($game, $a, $state);
        $this->target = new CharacterSessionState($game, $b, $state);
        foreach ([$owner,$campaign,$wizard,$a,$b,$level,$otherLevel,$policy,$this->spell,$acquisition,$game,$this->caster,$this->target] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->source = 'acquisition:'.$acquisition->getId();
        $this->db->commit(); // Only temporary fixtures: executor owns its transaction.
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) { while ($this->db->isTransactionActive()) $this->db->rollBack(); $this->db->close(); }
        if (isset($this->em)) $this->em->clear();
        $this->kernel->shutdown();
    }

    private function command(?CharacterSessionState $target = null, array $overrides = []): array
    {
        return array_replace(['revision'=>$this->caster->getRevision(), 'requestId'=>sprintf('22222222-2222-4222-8222-%012d', ++$this->request),
            'sourceKey'=>$this->source, 'method'=>'standard-slot', 'castingLevel'=>1,
            'targetCharacterIds'=>[($target ?? $this->target)->getCharacter()->getId()]], $overrides);
    }

    private function cast(array $command): array { return $this->service(CharacterSpellCastExecutor::class)->execute($this->caster, $command); }
    private function view(CharacterSessionState $state): array { return $this->service(CharacterSessionStateSerializer::class)->serialize($state); }
    private function effects(): int { return (int)$this->db->fetchOne('SELECT count(*) FROM character_active_effect'); }

    private function equip(Character $character, string $category): CharacterMagicItem
    {
        $item = new MagicItem($character->getCampaign(), $category, null);
        $item->classify($category, false, true, $category === 'shield' ? 'hand' : 'armor', $category === 'shield' ? 'one' : null);
        $item->configureArmor($category === 'shield' ? 'shield' : 'light', $category === 'shield' ? 2 : 11);
        $owned = new CharacterMagicItem($character, $item); $character->addMagicItem($owned); $owned->setEquipped(true);
        $this->em->persist($item); $this->em->persist($owned); $this->em->flush();
        return $owned;
    }

    public function testRageBlocksSpellsBeforeCostAndRemovalRestoresCasting(): void
    {
        $effect = new CharacterActiveEffect($this->caster->getCharacter(), $this->caster->getCharacter(), 'rage', 0, 1, $this->caster->getGameSession());
        $this->em->persist($effect); $this->em->flush();
        $before = $this->caster->getState();
        $this->reject($this->command(), 'temporary_effect_spellcasting_blocked');
        self::assertSame($before, $this->caster->getState());
        $directory = $this->service(\App\Service\PlayerSpellDirectory::class)->forCharacter($this->caster->getCharacter(), $before);
        self::assertNotEmpty($directory);
        foreach ($directory as $entry) {
            self::assertFalse($entry['castingEligibility']['canCastNormally']);
            foreach ($entry['castingAvailability']['methods'] as $method) self::assertSame('temporary_effect_spellcasting_blocked', $method['reason']);
        }
        $this->em->wrapInTransaction(fn () => $this->service(CharacterActiveEffectService::class)->remove($this->caster, $effect->getId()));
        $this->cast($this->command());
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
    }

    public function testSelfCastIsAtomicAndReplayDoesNotCreateAnotherOccurrence(): void
    {
        self::assertSame(13, $this->view($this->caster)['character']['armorClass']['value']);
        $command = $this->command($this->caster);
        $this->cast($command);
        $view = $this->view($this->caster);
        self::assertSame(16, $view['character']['armorClass']['value']);
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(['CA : 13 + DEX (formule alternative)'], $view['activeEffects'][0]['benefits']);
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame(1, $this->effects());
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
        $this->reject(array_replace($command, ['targetCharacterIds'=>[$this->target->getCharacter()->getId()]]), 'request_id_conflict');
        $this->cast($this->command($this->caster));
        self::assertSame(2, $this->effects());
        self::assertSame(16, $this->view($this->caster)['character']['armorClass']['value']);
        self::assertSame(13, $this->service(CharacterProfileSerializer::class)->serialize($this->caster->getCharacter())['armorClass']['value']);
    }

    public function testOtherTargetRefreshShieldPersistenceAndRemoval(): void
    {
        $this->equip($this->target->getCharacter(), 'shield');
        $revision = $this->target->getRevision();
        $this->cast($this->command());
        self::assertGreaterThan($revision, $this->target->getRevision());
        self::assertSame(18, $this->view($this->target)['character']['armorClass']['value']);
        self::assertSame(13, $this->view($this->caster)['character']['armorClass']['value']);
        $id = $this->target->getId(); $this->em->detach($this->target);
        $this->target = $this->em->find(CharacterSessionState::class, $id);
        $view = $this->view($this->target);
        self::assertSame(18, $view['character']['armorClass']['value']);
        $this->em->wrapInTransaction(fn () => $this->service(CharacterActiveEffectService::class)->remove($this->target, $view['activeEffects'][0]['id']));
        self::assertSame(15, $this->view($this->target)['character']['armorClass']['value']);
        self::assertSame(1, $this->caster->getState()['resources'][0]['currentValue']);
    }

    public function testInvalidTargetsAndArmorAreRejectedBeforeAnyCost(): void
    {
        $this->reject($this->command(null, ['targetCharacterIds'=>[2147483647]]), 'invalid_spell_target');
        $this->reject($this->command(null, ['targetCharacterIds'=>[$this->target->getCharacter()->getId(), $this->caster->getCharacter()->getId()]]), 'invalid_spell_targets');
        $this->target->setParticipating(false); $this->em->flush();
        $this->reject($this->command(), 'invalid_spell_target');
        $this->target->setParticipating(true); $this->em->flush();
        $this->equip($this->target->getCharacter(), 'armor');
        $this->reject($this->command());
    }

    public function testRestAndEquipmentEndTheEffectPermanently(): void
    {
        $this->cast($this->command());
        $rest = $this->service(CharacterRestService::class);
        $this->em->wrapInTransaction(fn () => $rest->apply($this->target, 'short-rest'));
        self::assertSame(16, $this->view($this->target)['character']['armorClass']['value']);
        $this->em->wrapInTransaction(fn () => $rest->apply($this->target, 'long-rest'));
        self::assertSame(13, $this->view($this->target)['character']['armorClass']['value']);
        $this->cast($this->command());
        $armor = $this->equip($this->target->getCharacter(), 'armor');
        $this->em->wrapInTransaction(fn () => $this->service(CharacterActiveEffectService::class)->onEquipmentChanged($this->target->getCharacter()));
        $armor->setEquipped(false); $this->em->flush();
        self::assertSame(0, $this->effects());
        self::assertSame(13, $this->view($this->target)['character']['armorClass']['value']);
    }

    public function testItemChargeCastingUsesTheSameEffectTransaction(): void
    {
        $item = (new MagicItem($this->caster->getCharacter()->getCampaign(), 'Wand', null))->setMaximumCharges(3);
        $owned = (new CharacterMagicItem($this->caster->getCharacter(), $item))->setCurrentCharges(3);
        $this->caster->getCharacter()->addMagicItem($owned);
        $grant = new MagicItemSpellGrant($item, $this->spell, 'possession', 'charges');
        $item->addSpellGrant($grant);
        foreach ([$item,$owned,$grant] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $command = $this->command(null, ['sourceKey'=>'item:'.$owned->getId().':'.$grant->getId(), 'method'=>'item-charges']);
        $this->cast($command);
        self::assertSame(2, $owned->getCurrentCharges());
        self::assertSame(2, $this->caster->getState()['resources'][0]['currentValue']);
        self::assertSame(16, $this->view($this->target)['character']['armorClass']['value']);
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame(2, $owned->getCurrentCharges());
    }

    private function reject(array $command, ?string $reason = null): void
    {
        $before = $this->db->fetchAllAssociative('SELECT id, state, revision FROM character_session_state ORDER BY id');
        $effects = $this->effects();
        try { $this->cast($command); self::fail('Invalid cast accepted.'); }
        catch (HttpExceptionInterface $error) { if ($reason !== null) self::assertSame($reason, $error->getMessage()); }
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT id, state, revision FROM character_session_state ORDER BY id'));
        self::assertSame($effects, $this->effects());
    }
}
