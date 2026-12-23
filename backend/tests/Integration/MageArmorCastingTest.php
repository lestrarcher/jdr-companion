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
    use \App\Tests\TemporaryEffectFixtures;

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
        foreach (['Version20261108020000', 'Version20261108030000', 'Version20261215010000'] as $version) {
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
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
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
        $this->seedEffectDefinitions($this->em, $this->spell);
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
        $previousId = $view['activeEffects'][0]['id'];
        $this->cast($this->command($this->caster));
        self::assertSame(1, $this->effects());
        self::assertNotSame($previousId, $this->view($this->caster)['activeEffects'][0]['id']);
        self::assertSame(0, $this->caster->getState()['resources'][0]['currentValue']);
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

    public static function chargedEffects(): array { return [[false], [true]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('chargedEffects')]
    public function testItemChargeCastingUsesTheSameEffectTransaction(bool $bless): void
    {
        if ($bless) $this->prepareBless();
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
        self::assertSame($bless ? 13 : 16, $this->view($this->target)['character']['armorClass']['value']);
        self::assertSame($bless ? 'bless' : 'mage-armor', $this->view($this->target)['activeEffects'][0]['type']);
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame(2, $owned->getCurrentCharges());
    }

    private function prepareBless(): array
    {
        $character = $this->caster->getCharacter();
        $previous = $this->em->find(CharacterSpellAcquisition::class, (int) substr($this->source, strlen('acquisition:')));
        $this->spell = $this->em->getRepository(SpellDefinition::class)->findOneBy(['importKey' => 'aidedd-2014:benediction']);
        $acquisition = new CharacterSpellAcquisition($character, $this->spell, $previous->getPolicyDefinition(), $previous->getClassLevel(),
            $character->getCampaign()->getOwner(), 'manual-reconciliation', 'known', 'Fixture');
        $this->em->remove($previous); $this->em->persist($this->spell); $this->em->persist($acquisition);
        $class = $character->getClassLevels()->first()->getCharacterClass();
        for ($i = 2; $i <= 5; ++$i) {
            $level = new CharacterClassLevel($character, $class, $i, null, 4, HitPointGainMethod::Average);
            $character->addClassLevel($level); $this->em->persist($level);
        }
        $state = $this->caster->getState();
        $state['resources'] = array_map(fn ($level) => ['id'=>'spell-slot-'.$level, 'currentValue'=>2], [1,2,3]);
        $this->caster->setState($state);
        $targets = [$this->caster, $this->target];
        for ($i = 1; $i <= 4; ++$i) {
            $target = new Character($character->getCampaign(), 'blessed-'.$i, 'Blessed '.$i, Character::TYPE_PLAYER);
            $session = new CharacterSessionState($this->caster->getGameSession(), $target, $this->target->getState());
            $this->em->persist($target); $this->em->persist($session); $targets[] = $session;
        }
        $this->em->flush();
        $this->source = 'acquisition:'.$acquisition->getId();
        return $targets;
    }

    public static function blessingLevels(): array { return [[1,3], [2,4], [3,5]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('blessingLevels')]
    public function testBlessTargetsReplayAndUnchangedStatistics(int $level, int $maximum): void
    {
        $targets = $this->prepareBless();
        $ids = array_map(fn ($s) => $s->getCharacter()->getId(), $targets);
        $overrides = ['castingLevel'=>$level, 'targetCharacterIds'=>array_slice($ids, 0, $maximum)];
        $this->reject($this->command(null, array_replace($overrides, ['targetCharacterIds'=>array_slice($ids, 0, $maximum + 1)])), 'invalid_spell_targets');
        $this->reject($this->command(null, array_replace($overrides, ['targetCharacterIds'=>[$ids[0], $ids[0]]])), 'duplicate_targets');
        $this->reject($this->command(null, array_replace($overrides, ['targetCharacterIds'=>[$ids[0], 2147483647]])), 'invalid_spell_target');
        $this->target->setParticipating(false); $this->em->flush();
        $this->reject($this->command(null, $overrides), 'invalid_spell_target');
        $this->target->setParticipating(true); $this->em->flush();
        $directory = $this->service(\App\Service\PlayerSpellDirectory::class)->forCharacter($this->caster->getCharacter(), $this->caster->getState());
        self::assertEquals(['importKey'=>'aidedd-2014:benediction', 'baseLevel'=>1, 'maximumTargets'=>3, 'additionalTargetsPerLevel'=>1], $directory[0]['temporaryEffect']['targeting']);
        $before = $this->view($this->target)['character'];
        $revision = $this->target->getRevision();
        $command = $this->command(null, $overrides);
        $this->cast($command);
        self::assertSame($maximum, $this->effects());
        self::assertGreaterThan($revision, $this->target->getRevision());
        self::assertSame(1, $this->caster->getState()['resources'][$level - 1]['currentValue']);
        self::assertTrue($this->cast($command)['replayed']);
        self::assertSame($maximum, $this->effects());
        self::assertSame(1, $this->caster->getState()['resources'][$level - 1]['currentValue']);
        self::assertSame($before, $this->view($this->target)['character']);
        $id = $this->target->getId(); $this->em->detach($this->target);
        $this->target = $this->em->find(CharacterSessionState::class, $id);
        $view = $this->view($this->target);
        self::assertSame('Bénédiction', $view['activeEffects'][0]['name']);
        self::assertTrue($view['activeEffects'][0]['concentration']);
        self::assertSame([], $view['activeEffects'][0]['contributions']);
        self::assertStringContainsString('1d4', $view['activeEffects'][0]['informationalBenefits'][0]);
        self::assertSame([], $view['activeEffectModifiers']['contributions'] ?? []);
    }

    public function testBlessOccurrencesManualRemovalAndBothRests(): void
    {
        $this->prepareBless();
        $command = $this->command(); $this->cast($command);
        $this->cast($this->command());
        $view = $this->view($this->target);
        self::assertCount(1, $view['activeEffects']); // Recasting ends the previous concentration.
        $concentration = $this->caster->getCharacter()->getConcentration();
        $this->em->wrapInTransaction(fn () => $this->service(CharacterActiveEffectService::class)->remove($this->target, $view['activeEffects'][0]['id']));
        self::assertSame([], $this->view($this->target)['activeEffects']);
        self::assertSame($concentration, $this->caster->getCharacter()->getConcentration());
        self::assertSame(0, $this->caster->getState()['resources'][0]['currentValue']);
        $this->em->wrapInTransaction(fn () => $this->service(CharacterRestService::class)->apply($this->target, 'short-rest'));
        self::assertSame([], $this->view($this->target)['activeEffects']);
        $this->cast($this->command(null, ['castingLevel'=>2]));
        $this->em->wrapInTransaction(fn () => $this->service(CharacterRestService::class)->apply($this->target, 'long-rest'));
        self::assertSame([], $this->view($this->target)['activeEffects']);
        self::assertSame(1, $this->caster->getState()['resources'][1]['currentValue']);
    }

    public function testConcentrationReplacementReplayRefusalAndIndependentOccurrences(): void
    {
        $targets = $this->prepareBless();
        $ids = array_map(fn ($s) => $s->getCharacter()->getId(), array_slice($targets, 0, 3));
        $first = $this->command(null, ['targetCharacterIds'=>$ids]);
        $this->cast($first);
        $old = $this->caster->getCharacter()->getConcentration();
        self::assertCount(3, $old['effectIds']);
        $this->em->refresh($this->caster->getCharacter());
        self::assertSame($old, $this->caster->getCharacter()->getConcentration());
        self::assertSame('Bénédiction', $this->view($this->caster)['concentration']['name']);
        self::assertArrayNotHasKey('effectIds', $this->view($this->caster)['concentration']);
        $this->reject($this->command(null, ['targetCharacterIds'=>[2147483647]]), 'invalid_spell_target');
        self::assertSame($old, $this->caster->getCharacter()->getConcentration());
        $foreign = $independent = null;
        $this->em->wrapInTransaction(function () use (&$foreign, &$independent): void {
            $effects = $this->service(CharacterActiveEffectService::class);
            $foreign = $effects->apply($this->target, $this->target->getCharacter(), $this->target->getGameSession(), 'bless', 1);
            $independent = $effects->apply($this->target, $this->caster->getCharacter(), $this->caster->getGameSession(), 'mage-armor', 1);
            $this->em->flush();
            $this->service(\App\Service\CharacterConcentration::class)->start($this->target, $this->spell, '33333333-3333-4333-8333-333333333333', [$foreign]);
        });
        $other = $this->target->getCharacter()->getConcentration();
        $this->cast($this->command());
        $current = $this->caster->getCharacter()->getConcentration();
        self::assertNotSame($old['id'], $current['id']);
        self::assertSame(3, $this->effects()); // New Bless, other caster's Bless, independent Mage Armor.
        foreach ($old['effectIds'] as $id) self::assertNull($this->em->find(CharacterActiveEffect::class, $id));
        self::assertTrue($this->cast($first)['replayed']);
        self::assertSame($current, $this->caster->getCharacter()->getConcentration());
        $service = $this->service(\App\Service\CharacterConcentration::class);
        $this->em->wrapInTransaction(fn () => $service->end($this->caster, $old['id']));
        self::assertSame($current, $this->caster->getCharacter()->getConcentration());
        $this->em->wrapInTransaction(fn () => $service->end($this->caster, $current['id']));
        $this->em->wrapInTransaction(fn () => $service->end($this->caster, $current['id']));
        self::assertNull($this->caster->getCharacter()->getConcentration());
        self::assertSame(2, $this->effects());
        self::assertSame($other, $this->target->getCharacter()->getConcentration());
        self::assertNotNull($this->em->find(CharacterActiveEffect::class, $independent->getId()));
    }

    public static function concentrationRests(): array { return [['short-rest'], ['long-rest']]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('concentrationRests')]
    public function testCasterRestEndsEffectsOnOtherBeneficiaries(string $rest): void
    {
        $targets = $this->prepareBless();
        $this->cast($this->command(null, ['targetCharacterIds'=>[$this->target->getCharacter()->getId(), $targets[2]->getCharacter()->getId()]]));
        $this->em->wrapInTransaction(fn () => $this->service(CharacterRestService::class)->apply($this->caster, $rest));
        self::assertNull($this->caster->getCharacter()->getConcentration());
        self::assertSame(0, $this->effects());
    }

    public function testConcentrationMetadataWithoutImplementedEffectAndNonConcentrationCast(): void
    {
        $this->prepareBless(); $this->cast($this->command());
        $current = $this->caster->getCharacter()->getConcentration();
        // A second acquired spell has no catalogue effect; metadata alone controls concentration.
        $previous = $this->em->find(CharacterSpellAcquisition::class, (int) substr($this->source, strlen('acquisition:')));
        $spell = new SpellDefinition('informative-only', 'Sort sans effet implémenté', 1, SpellSchool::Divination, '1 action', 'soi', '1 minute', 'Fixture');
        $acquisition = new CharacterSpellAcquisition($this->caster->getCharacter(), $spell, $previous->getPolicyDefinition(), $previous->getClassLevel(),
            $this->caster->getCharacter()->getCampaign()->getOwner(), 'manual-reconciliation', 'known', 'Fixture');
        $this->em->remove($previous); $this->em->persist($spell); $this->em->persist($acquisition); $this->em->flush();
        $this->source = 'acquisition:'.$acquisition->getId();
        $command = $this->command(); unset($command['targetCharacterIds']);
        $this->cast($command);
        self::assertSame($current, $this->caster->getCharacter()->getConcentration());
        $spell->setConcentration(true); $this->em->flush();
        $command = $this->command(null, ['castingLevel'=>2]); unset($command['targetCharacterIds']);
        $this->cast($command);
        self::assertSame(0, $this->effects());
        self::assertSame([], $this->caster->getCharacter()->getConcentration()['effectIds']);
        self::assertSame($spell->getName(), $this->view($this->caster)['concentration']['name']);
    }

    public function testFailurePersistingConcentrationRollsBackCostsReceiptsAndEffects(): void
    {
        $this->prepareBless(); $this->cast($this->command());
        $before = $this->db->fetchAllAssociative('SELECT id, state, revision FROM character_session_state ORDER BY id');
        $previous = $this->db->fetchOne('SELECT concentration::text FROM character WHERE id = ?', [$this->caster->getCharacter()->getId()]);
        $effects = $this->db->fetchAllAssociative('SELECT * FROM character_active_effect ORDER BY id');
        // Temporary table constraint fails on replacement, after effects and costs were flushed.
        $this->db->executeStatement("ALTER TABLE character ADD CHECK (concentration IS NULL OR concentration->>'id' = '".$this->caster->getCharacter()->getConcentration()['id']."')");
        try { $this->cast($this->command()); self::fail('Constraint must reject replacement'); }
        catch (\Doctrine\DBAL\Exception\DriverException) {}
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT id, state, revision FROM character_session_state ORDER BY id'));
        self::assertSame($previous, $this->db->fetchOne('SELECT concentration::text FROM character WHERE id = ?', [$this->caster->getCharacter()->getId()]));
        self::assertSame($effects, $this->db->fetchAllAssociative('SELECT * FROM character_active_effect ORDER BY id'));
    }

    public function testConcentrationEndpointsRespectAccessAndOnlyTerminateTheRequestedCaster(): void
    {
        $this->prepareBless(); $this->cast($this->command());
        $id = $this->caster->getCharacter()->getConcentration()['id'];
        $controller = $this->service(\App\Controller\CharacterConcentrationController::class);
        $access = $this->service(\App\Service\PlayerCharacterAccess::class);
        // A beneficiary cannot terminate the source concentration through their own token.
        $controller->player($this->target->getAccessToken(), $id, $access);
        self::assertSame(1, $this->effects());
        $response = $controller->player($this->caster->getAccessToken(), $id, $access);
        self::assertNull(json_decode($response->getContent(), true)['concentration']);
        self::assertSame(0, $this->effects());
        $this->cast($this->command());
        $new = $this->caster->getCharacter()->getConcentration()['id'];
        $controller->player($this->caster->getAccessToken(), $id, $access);
        self::assertSame($new, $this->caster->getCharacter()->getConcentration()['id']);
        $tokens = $this->service('security.token_storage');
        $foreign = (new User())->setEmail('foreign-concentration@example.invalid')->setPassword('unused');
        $this->em->persist($foreign); $this->em->flush();
        $tokens->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($foreign, 'main', ['ROLE_USER']));
        $sessions = $this->service(\App\Repository\GameSessionRepository::class);
        $states = $this->service(\App\Repository\CharacterSessionStateRepository::class);
        try { $controller->gm($this->caster->getGameSession()->getId(), $this->caster->getCharacter()->getId(), $new, $sessions, $states); self::fail('Foreign GM accepted'); }
        catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {}
        self::assertSame(1, $this->effects());
        $tokens->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($this->caster->getCharacter()->getCampaign()->getOwner(), 'main', ['ROLE_USER']));
        $response = $controller->gm($this->caster->getGameSession()->getId(), $this->caster->getCharacter()->getId(), $new, $sessions, $states);
        self::assertNull(json_decode($response->getContent(), true)['concentration']);
        self::assertSame(0, $this->effects());
        self::assertSame(0, $this->caster->getState()['resources'][0]['currentValue']);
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
