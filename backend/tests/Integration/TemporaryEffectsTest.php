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
    use \App\Tests\TemporaryEffectFixtures;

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
        $this->seedEffectDefinitions($this->em);
        $this->effects = $this->service(CharacterActiveEffectService::class);
    }

    public function testCatalogueReadsEnabledVersionsFromDatabase(): void
    {
        $catalogue = new \App\Service\TemporaryEffectCatalogue($this->db);
        self::assertSame(2, $catalogue->activatable()[1]->version);
        self::assertSame(1, $catalogue->get('rage', 1)->version);
        $this->db->executeStatement("UPDATE temporary_effect_definition SET enabled = false WHERE effect_key = 'rage'");
        $this->db->executeStatement("UPDATE temporary_effect_definition SET enabled = true WHERE effect_key = 'rage' AND version = 1");
        $catalogue->reset();
        self::assertSame(1, $catalogue->activatable()[1]->version);
        self::assertSame(2, $catalogue->get('rage', 2)->version);
        $this->db->executeStatement("UPDATE temporary_effect_definition SET enabled = false WHERE effect_key = 'mage-armor'");
        $catalogue->reset();
        self::assertNull($catalogue->forSpell('aidedd-2014:armure-de-mage'));
        self::assertSame(1, $catalogue->get('mage-armor', 1)->version);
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

    private function grantBardicInspiration(int $level = 1, array $variants = []): CharacterSessionState
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261213010000.php';
        $class = new CharacterClass('bard', 'Barde', 8, 1);
        $resource = new \App\Entity\TrackableResourceDefinition('bardic-inspiration-uses', 'Inspirations bardiques', \App\Enum\ResourceRechargeType::LongRest, baseMaximum: 3);
        $feature = (new \App\Entity\CharacterFeatureDefinition('bardic-inspiration', 'Inspiration bardique'))
            ->setActivationType(\App\Enum\FeatureActivationType::BonusAction)->setResourceDefinition($resource);
        $rule = \App\Entity\CharacterFeatureRule::forClass($feature, $class, 1);
        $definition = new \App\Entity\TemporaryEffectDefinition(\DoctrineMigrations\Version20261213010000::definition(), null, $feature, true);
        $session = new CharacterSessionState($this->state->getGameSession(), $this->source, $this->state->getState());
        foreach ([$class, $resource, $feature, $rule, $definition, $session] as $entity) $this->em->persist($entity);
        for ($i = 1; $i <= $level; ++$i) {
            $row = new CharacterClassLevel($this->source, $class, $i);
            $this->source->addClassLevel($row); $this->em->persist($row);
        }
        foreach ($variants as $slug) {
            $variant = new \App\Entity\CharacterFeatureDefinition($slug, $slug);
            $this->em->persist($variant);
            $this->em->persist(\App\Entity\CharacterFeatureRule::forClass($variant, $class, 1));
        }
        $this->em->flush();
        $this->service(\App\Service\TemporaryEffectCatalogue::class)->reset();
        return $session;
    }

    public static function bardRechargeCases(): iterable
    {
        yield 'minimum' => [1, 0, 8, 1, false];
        yield 'before font' => [4, 0, 18, 4, false];
        yield 'font' => [5, 0, 18, 4, true];
        yield 'higher level' => [10, 0, 20, 5, true];
        yield 'multiclass below threshold' => [3, 5, 16, 3, false];
        yield 'multiclass at threshold' => [5, 3, 16, 3, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bardRechargeCases')]
    public function testBardicRechargeUsesClassLevelAndCharisma(int $bardLevel, int $fighterLevel, int $charisma, int $maximum, bool $shortRest): void
    {
        $session = $this->grantBardicInspiration($bardLevel);
        $character = $session->getCharacter();
        $bard = $character->getClassLevels()->first()->getCharacterClass();
        $fighter = $this->state->getCharacter()->getClassLevels()->first()->getCharacterClass();
        for ($i = 1; $i <= $fighterLevel; ++$i) {
            $level = new CharacterClassLevel($character, $fighter, $bardLevel + $i);
            $character->addClassLevel($level);
            $this->em->persist($level);
        }
        $character->getAbilityScore(\App\Enum\Ability::Charisma)->setBaseValue($charisma);
        $resource = $this->em->getRepository(\App\Entity\TrackableResourceDefinition::class)->findOneBy(['slug' => 'bardic-inspiration-uses']);
        $this->db->executeStatement("UPDATE trackable_resource_definition SET maximum_type = 'ability-modifier', base_maximum = 0, multiplier = 1, minimum_maximum = 1, scaling_ability = 'charisma' WHERE id = ?", [$resource->getId()]);
        $this->em->refresh($resource);
        $this->em->persist(\App\Entity\TrackableResourceRule::forClass($resource, $bard, 1));
        $this->em->persist(\App\Entity\TrackableResourceRule::forClass($resource, $bard, 5)->setRechargeTypeOverride(\App\Enum\ResourceRechargeType::ShortRest));
        $this->em->flush();

        $slug = 'bardic-inspiration-uses';
        $expectedRecharge = $shortRest ? 'short-rest' : 'long-rest';
        $resolved = $this->service(\App\Service\CharacterResourceResolver::class)->resolve($character)[$slug];
        self::assertSame($maximum, $resolved->getMaximum());
        self::assertSame($expectedRecharge, $resolved->getRechargeType()->value);
        $profile = $this->service(\App\Service\CharacterProfileSerializer::class)->serializeForDashboard($character);
        $profileResources = array_column($profile['resources'], null, 'slug');
        self::assertSame($expectedRecharge, $profileResources[$slug]['rechargeType']);
        self::assertSame($maximum, $profileResources[$slug]['maximum']);

        $rest = $this->service(CharacterRestService::class);
        foreach (['short-rest' => $shortRest ? $maximum : 0, 'long-rest' => $maximum] as $type => $expected) {
            $state = $session->getState();
            $state['resources'] = [['id' => $slug, 'currentValue' => 0]];
            $session->setState($state);
            $rest->apply($session, $type);
            $this->em->flush();
            self::assertSame($expected, array_column($session->getState()['resources'], 'currentValue', 'id')[$slug]);
        }
    }

    public static function bardLevels(): iterable
    {
        foreach ([1=>'d6',4=>'d6',5=>'d8',9=>'d8',10=>'d10',14=>'d10',15=>'d12',20=>'d12'] as $level=>$die) yield [$level, $die];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bardLevels')]
    public function testBardicGrantSnapshotsDieAndSpendsExactlyOnce(int $level, string $die): void
    {
        $source = $this->grantBardicInspiration($level);
        $this->state->getCharacter()->setInspiration(true);
        $activation = $this->service(\App\Service\CharacterTemporaryEffectActivation::class);
        self::assertSame($die, $activation->available($source)['bardic-inspiration']['die']);
        $activation->activate($source, 'bardic-inspiration', $this->state, true); $this->em->flush();
        self::assertSame(2, $activation->available($source)['bardic-inspiration']['current']);
        $row = $this->rows()[0];
        self::assertSame($this->source, $row->getSourceCharacter());
        self::assertSame($die, $row->getGrantSnapshot()['die']);
        self::assertTrue($this->state->getCharacter()->hasInspiration());
        $view = $this->service(CharacterActiveEffectSerializer::class)->serialize([$row], TemporaryEffectContext::fromEquipment($this->state->getCharacter()))['activeEffects'][0];
        self::assertTrue($view['consumable']); self::assertSame($die, $view['die']);
        self::assertSame('Source', $view['sourceCharacter']['name']);
        self::assertStringContainsString('10 minutes', $view['durationLabel']);
        self::assertStringContainsString($die, implode(' ', $view['informationalBenefits']));
        // The recipient's die survives subsequent source-level changes and a reload.
        $this->source->getClassLevels()->clear();
        self::assertSame($die, $row->getGrantSnapshot()['die']);
        $this->em->refresh($row);
        self::assertSame($die, $row->getGrantSnapshot()['die']);
    }

    public function testBardicNonStackingConsumptionAndManualRemovalUseOneState(): void
    {
        $source = $this->grantBardicInspiration();
        $secondBard = new Character($this->source->getCampaign(), 'second-bard', 'Other bard', Character::TYPE_PLAYER);
        $level = new CharacterClassLevel($secondBard, $this->source->getClassLevels()->first()->getCharacterClass(), 1);
        $secondBard->addClassLevel($level);
        $second = new CharacterSessionState($source->getGameSession(), $secondBard, $source->getState());
        foreach ([$secondBard, $level, $second] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $activation = $this->service(\App\Service\CharacterTemporaryEffectActivation::class);
        $activation->activate($source, 'bardic-inspiration', $this->state, true); $this->em->flush();
        foreach ([$source, $second] as $caster) {
            $before = $caster->getState();
            try { $activation->activate($caster, 'bardic-inspiration', $this->state, true); self::fail('Duplicate accepted'); }
            catch (\DomainException) { self::assertSame($before, $caster->getState()); }
        }
        self::assertCount(1, $this->rows());
        $id = $this->rows()[0]->getId();
        $this->effects->remove($this->state, $id); $this->em->flush();
        $this->effects->remove($this->state, $id); $this->em->flush();
        self::assertCount(0, $this->rows());
        self::assertSame(2, $activation->available($source)['bardic-inspiration']['current']);
        $activation->activate($second, 'bardic-inspiration', $this->state, true); $this->em->flush();
        self::assertSame($secondBard, $this->rows()[0]->getSourceCharacter());
        self::assertSame(2, $activation->available($second)['bardic-inspiration']['current']);
        // Receiving inspiration does not block the bard from granting one to someone else.
        $activation->activate($second, 'bardic-inspiration', $source, true); $this->em->flush();
        self::assertNull($activation->available($source)['bardic-inspiration']['unavailableReason']);
    }

    public function testBardicInvalidTargetsAndMissingConfirmationDoNotSpendResources(): void
    {
        $source = $this->grantBardicInspiration();
        $activation = $this->service(\App\Service\CharacterTemporaryEffectActivation::class);
        foreach ([[null,true],[$source,true],[$this->otherState,true],[$this->state,false]] as [$target,$confirmed]) {
            $before = $source->getState();
            try { $activation->activate($source, 'bardic-inspiration', $target, $confirmed); self::fail('Invalid grant accepted'); }
            catch (\DomainException) { self::assertSame($before, $source->getState()); }
        }
        $this->state->setParticipating(false);
        try { $activation->activate($source, 'bardic-inspiration', $this->state, true); self::fail('Absent target accepted'); }
        catch (\DomainException) { self::assertSame(3, $activation->available($source)['bardic-inspiration']['current']); }
        self::assertCount(0, $this->rows());
        $this->state->setParticipating(true);
        $source->setState(['resources'=>[['id'=>'bardic-inspiration-uses','currentValue'=>0]]]);
        try { $activation->activate($source, 'bardic-inspiration', $this->state, true); self::fail('Empty resource accepted'); }
        catch (\DomainException) { self::assertCount(0, $this->rows()); }
    }

    public function testBardicSubclassBenefitsAreCapturedAndRestDoesNotExpireEffect(): void
    {
        $source = $this->grantBardicInspiration(6, ['college-of-valor-combat-inspiration', 'unfailing-inspiration']);
        $this->service(\App\Service\CharacterTemporaryEffectActivation::class)->activate($source, 'bardic-inspiration', $this->state, true);
        $this->em->flush();
        $info = implode(' ', $this->rows()[0]->getGrantSnapshot()['informationalBenefits']);
        self::assertStringContainsString('Inspiration au combat', $info);
        self::assertStringContainsString('Inspiration infaillible', $info);
        foreach (['short-rest','long-rest'] as $rest) {
            $this->service(CharacterRestService::class)->apply($this->state, $rest); $this->em->flush();
            self::assertCount(1, $this->rows());
        }
    }

    public function testBardicControllerGrantsToExplicitRecipientAndRejectsStaleReplay(): void
    {
        $source = $this->grantBardicInspiration();
        $controller = $this->service(\App\Controller\PublicCharacterTemporaryEffectActivationController::class);
        $request = new \Symfony\Component\HttpFoundation\Request(content: json_encode(['revision'=>$source->getRevision(), 'targetCharacterId'=>$this->state->getCharacter()->getId(), 'checksConfirmed'=>true]));
        $args = [$source->getAccessToken(), 'bardic-inspiration', $request, $this->service(\App\Service\PlayerCharacterAccess::class), $this->em,
            $this->service(\App\Service\CharacterTemporaryEffectActivation::class), $this->service(\App\Service\CharacterSessionStateSerializer::class)];
        self::assertSame(200, $controller->activate(...$args)->getStatusCode());
        self::assertCount(1, $this->rows());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        $controller->activate(...$args);
    }

    public function testBardicVersionsAndRecipientRemovalPreserveSourceResourceAndGmInspiration(): void
    {
        $source = $this->grantBardicInspiration(5);
        $this->state->getCharacter()->setInspiration(true);
        $activation = $this->service(\App\Service\CharacterTemporaryEffectActivation::class);
        $activation->activate($source, 'bardic-inspiration', $this->state, true); $this->em->flush();
        $effect = $this->rows()[0];
        $owner = $this->source->getCampaign()->getOwner()->setRoles([\App\Service\SpellCatalogue::ADMIN_ROLE]);
        $feature = $this->em->getRepository(\App\Entity\CharacterFeatureDefinition::class)->findOneBy(['slug'=>'bardic-inspiration']);
        $payload = \DoctrineMigrations\Version20261213010000::definition();
        $payload['informationalBenefits'] = ['Description révisée : {die}.'];
        $saved = $this->service(\App\Service\FeatureTemporaryEffectEditor::class)->save($feature->getId(), $owner, true, ['expectedVersion'=>1, 'enabled'=>true, 'definition'=>$payload]);
        self::assertSame(2, $saved['version']);
        self::assertSame('other-character', $saved['definition']['target']);
        self::assertEquals($payload['grant'], $saved['definition']['grant']);
        self::assertSame(1, $effect->getDefinitionVersion());
        self::assertSame('d8', $effect->getGrantSnapshot()['die']);
        self::assertStringNotContainsString('révisée', implode(' ', $effect->getGrantSnapshot()['informationalBenefits']));
        $controller = $this->service(\App\Controller\PublicCharacterActiveEffectController::class);
        $args = [$this->state->getAccessToken(), $effect->getId(), $this->service(\App\Service\PlayerCharacterAccess::class), $this->effects,
            $this->service(\App\Service\CharacterSessionStateSerializer::class), $this->em];
        self::assertSame(200, $controller->remove(...$args)->getStatusCode());
        self::assertSame(200, $controller->remove(...$args)->getStatusCode());
        self::assertCount(0, $this->rows());
        self::assertTrue($this->state->getCharacter()->hasInspiration());
        self::assertSame(2, $activation->available($source)['bardic-inspiration']['current']);
        $activation->activate($source, 'bardic-inspiration', $this->state, true); $this->em->flush();
        self::assertSame(2, $this->rows()[0]->getDefinitionVersion());
    }

    public static function refusedBardicRequests(): iterable
    {
        foreach (['self','missing','unknown','unconfirmed','invalid-type','absent'] as $case) yield [$case];
    }

    public function testBardicMigrationSeedsWithoutOverwritingExistingConfiguration(): void
    {
        $this->grantBardicInspiration();
        $this->db->executeStatement("DELETE FROM temporary_effect_definition WHERE effect_key='bardic-inspiration'");
        $migration = new \DoctrineMigrations\Version20261213010000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        // SchemaTool already created the new nullable column in pg_temp.
        $query = $migration->getSql()[1];
        $this->db->executeStatement($query->getStatement(), $query->getParameters());
        $payload = json_decode($this->db->fetchOne("SELECT payload FROM temporary_effect_definition WHERE effect_key='bardic-inspiration'"), true);
        self::assertEquals(\DoctrineMigrations\Version20261213010000::definition(), $payload);
        $this->db->executeStatement("UPDATE temporary_effect_definition SET enabled=false WHERE effect_key='bardic-inspiration'");
        $this->db->executeStatement($query->getStatement(), $query->getParameters());
        self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM temporary_effect_definition WHERE effect_key='bardic-inspiration'"));
        self::assertFalse((bool) $this->db->fetchOne("SELECT enabled FROM temporary_effect_definition WHERE effect_key='bardic-inspiration'"));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedBardicRequests')]
    public function testBardicControllerRejectsInvalidGrantWithoutSpending(string $case): void
    {
        $source = $this->grantBardicInspiration();
        $before = $source->getState();
        $data = ['revision'=>$source->getRevision(), 'targetCharacterId'=>$this->state->getCharacter()->getId(), 'checksConfirmed'=>true];
        if ($case === 'self') $data['targetCharacterId'] = $this->source->getId();
        if ($case === 'missing') unset($data['targetCharacterId']);
        if ($case === 'unknown') $data['targetCharacterId'] = 999999;
        if ($case === 'unconfirmed') $data['checksConfirmed'] = false;
        if ($case === 'invalid-type') $data['targetCharacterId'] = (string) $data['targetCharacterId'];
        if ($case === 'absent') { $this->state->setParticipating(false); $this->em->flush(); }
        $response = $this->service(\App\Controller\PublicCharacterTemporaryEffectActivationController::class)->activate(
            $source->getAccessToken(), 'bardic-inspiration', new \Symfony\Component\HttpFoundation\Request(content: json_encode($data)),
            $this->service(\App\Service\PlayerCharacterAccess::class), $this->em, $this->service(\App\Service\CharacterTemporaryEffectActivation::class), $this->service(\App\Service\CharacterSessionStateSerializer::class));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame($before, $source->getState());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM character_active_effect'));
        self::assertSame($before['resources'], json_decode($this->db->fetchOne('SELECT state FROM character_session_state WHERE id=?', [$source->getId()]), true)['resources']);
    }

    private function grantRage(int $level = 1): void
    {
        $character = $this->state->getCharacter();
        if ($level === 20) {
            foreach ($character->getClassLevels()->toArray() as $row) { $character->getClassLevels()->removeElement($row); $this->em->remove($row); }
            $this->em->flush();
        }
        $class = new CharacterClass('barbarian', 'Barbare', 12, 1);
        $this->em->persist($class);
        for ($i = 1; $i <= $level; ++$i) {
            $row = new CharacterClassLevel($character, $class, $character->getClassLevels()->count() + 1);
            $character->addClassLevel($row); $this->em->persist($row);
        }
        $resource = new \App\Entity\TrackableResourceDefinition('rage', 'Rage', \App\Enum\ResourceRechargeType::LongRest, baseMaximum: 2);
        $feature = $this->em->getRepository(\App\Entity\CharacterFeatureDefinition::class)->findOneBy(['slug' => 'rage'])->setResourceDefinition($resource);
        $rule = \App\Entity\CharacterFeatureRule::forClass($feature, $class, 1);
        foreach ([$resource, $feature, $rule] as $entity) $this->em->persist($entity);
        foreach ([1=>2, 3=>3, 6=>4, 12=>5, 17=>6] as $threshold => $maximum) {
            $this->em->persist(\App\Entity\TrackableResourceRule::forClass($resource, $class, $threshold, $maximum));
        }
        $this->em->flush();
    }

    public function testRageActivationDuplicateExhaustionAndRestLifecycle(): void
    {
        $this->grantRage();
        $activation = $this->service(\App\Service\CharacterTemporaryEffectActivation::class);
        $uses = fn () => $activation->available($this->state)['rage']['current'];
        self::assertSame(2, $uses()); // Retroactive missing counter starts full.
        $activation->activate($this->state, 'rage'); $this->em->flush();
        self::assertSame(1, $uses()); self::assertCount(1, $this->rows());
        try { $activation->activate($this->state, 'rage'); self::fail('Duplicate accepted'); }
        catch (\DomainException $e) { self::assertSame('Effet déjà actif.', $e->getMessage()); }
        self::assertSame(1, $uses());
        $this->service(CharacterRestService::class)->apply($this->state, 'short-rest'); $this->em->flush();
        self::assertSame(1, $uses()); self::assertCount(0, $this->rows());
        $activation->activate($this->state, 'rage'); $this->em->flush();
        $this->effects->remove($this->state, $this->rows()[0]->getId()); $this->em->flush();
        self::assertSame(0, $uses());
        try { $activation->activate($this->state, 'rage'); self::fail('Exhausted accepted'); }
        catch (\DomainException $e) { self::assertSame('Utilisations épuisées.', $e->getMessage()); }
        self::assertCount(0, $this->rows());
        $this->service(CharacterRestService::class)->apply($this->state, 'long-rest'); $this->em->flush();
        self::assertSame(2, $uses());
        $activation->activate($this->state, 'rage'); $this->em->flush();
        $view = $this->service(\App\Service\CharacterSessionStateSerializer::class)->serialize($this->state);
        self::assertCount(2, array_filter($view['character']['conditionalModifiers'], fn ($r) => $r['source'] === 'Rage'));
        self::assertCount(3, $view['character']['damageResistances']);
        self::assertSame('1+2 contondant', array_column($view['character']['weapons'], null, 'id')['attack:unarmed']['damage']);
        $this->service(CharacterRestService::class)->apply($this->state, 'long-rest'); $this->em->flush();
        self::assertSame(2, $uses()); self::assertCount(0, $this->rows());
    }

    public function testRageEndsConcentrationAndRemoteEffectsOnlyAfterSuccessfulActivation(): void
    {
        $this->grantRage();
        $remote = new CharacterSessionState($this->state->getGameSession(), $this->source, $this->state->getState());
        $spell = (new \App\Entity\SpellDefinition('concentration-test', 'Concentration', 1, \App\Enum\SpellSchool::Enchantment, '1 action', '9 m', '1 minute', 'Fixture'))->setConcentration(true);
        $this->em->persist($remote); $this->em->persist($spell);
        $effect = $this->effects->apply($remote, $this->state->getCharacter(), $this->state->getGameSession(), 'bless', 1);
        $independent = $this->effects->apply($remote, $this->source, $this->state->getGameSession(), 'mage-armor', 1);
        $this->em->flush();
        $concentration = $this->service(\App\Service\CharacterConcentration::class);
        $concentration->start($this->state, $spell, '44444444-4444-4444-8444-444444444444', [$effect]); $this->em->flush();
        $before = $this->state->getCharacter()->getConcentration();
        $state = $this->state->getState(); $state['resources'][] = ['id'=>'rage', 'currentValue'=>0];
        $this->state->setState($state); $this->em->flush();
        $activation = $this->service(\App\Service\CharacterTemporaryEffectActivation::class);
        try { $activation->activate($this->state, 'rage'); self::fail('Exhausted Rage accepted'); }
        catch (\DomainException) {}
        self::assertSame($before, $this->state->getCharacter()->getConcentration());
        self::assertNotNull($this->em->find(CharacterActiveEffect::class, $effect->getId()));
        $state['resources'][array_key_last($state['resources'])]['currentValue'] = 1;
        $this->state->setState($state); $this->em->flush();
        $effectId = $effect->getId();
        $activation->activate($this->state, 'rage'); $this->em->flush();
        self::assertNull($this->state->getCharacter()->getConcentration());
        self::assertNull($this->em->find(CharacterActiveEffect::class, $effectId));
        self::assertNotNull($this->em->find(CharacterActiveEffect::class, $independent->getId()));
    }

    public function testRageActivationRollsBackCostAndEffectTogether(): void
    {
        $this->grantRage();
        $before = $this->state->getState(); $id = $this->state->getId();
        $this->db->beginTransaction();
        \App\Service\PlayerCharacterAccess::lockForMutation($this->em, $this->state);
        $this->service(\App\Service\CharacterTemporaryEffectActivation::class)->activate($this->state, 'rage'); $this->em->flush();
        self::assertCount(1, $this->rows());
        $this->db->rollBack(); $this->em->clear();
        $this->state = $this->em->find(CharacterSessionState::class, $id);
        self::assertSame($before, $this->state->getState()); self::assertCount(0, $this->rows());
    }

    public function testHeavyArmorSuspendsRageBenefitsButBearResistanceRemains(): void
    {
        $this->grantRage(9);
        $character = $this->state->getCharacter();
        $this->service(\App\Service\CharacterTemporaryEffectActivation::class)->activate($this->state, 'rage'); $this->em->flush();
        $view = fn () => $this->service(\App\Service\CharacterSessionStateSerializer::class)->serialize($this->state);
        self::assertCount(3, $view()['character']['damageResistances']);
        $item = new MagicItem($character->getCampaign(), 'Heavy armor', null);
        $item->classify('armor', false, true, 'armor'); $item->configureArmor('heavy', 16);
        $owned = new CharacterMagicItem($character, $item); $character->addMagicItem($owned); $owned->setEquipped(true);
        $this->em->persist($item); $this->em->persist($owned); $this->em->flush();
        $this->effects->onEquipmentChanged($character); $this->em->flush();
        self::assertCount(1, $this->rows());
        self::assertSame([], $view()['character']['damageResistances']);
        self::assertCount(2, $view()['character']['temporaryRestrictions']);
        self::assertSame('1 contondant', array_column($view()['character']['weapons'], null, 'id')['attack:unarmed']['damage']);
        $bear = new \App\Entity\CharacterFeatureDefinition('totem-warrior-bear', 'Totem de l’ours');
        $assignment = new \App\Entity\CharacterFeatureAssignment($character, $bear);
        $this->em->persist($bear); $this->em->persist($assignment); $this->em->flush();
        self::assertCount(12, $view()['character']['damageResistances']);
        $owned->setEquipped(false); $this->em->flush();
        self::assertSame('1+3 contondant', array_column($view()['character']['weapons'], null, 'id')['attack:unarmed']['damage']);
        self::assertCount(12, $view()['character']['damageResistances']);
    }

    public function testLevelTwentyRageDoesNotConsumeEvenAnEmptyCounter(): void
    {
        $this->grantRage(20);
        $state = $this->state->getState(); $state['resources'][] = ['id'=>'rage', 'currentValue'=>0]; $this->state->setState($state);
        $activation = $this->service(\App\Service\CharacterTemporaryEffectActivation::class);
        self::assertTrue($activation->available($this->state)['rage']['unlimited']);
        foreach ([1, 2] as $_) {
            $activation->activate($this->state, 'rage'); $this->em->flush();
            self::assertSame($state['resources'], $this->state->getState()['resources']);
            $this->effects->remove($this->state, $this->rows()[0]->getId()); $this->em->flush();
        }
    }

    private function grantBladesong(): \App\Entity\CharacterFeatureDefinition
    {
        $feature = $this->em->getRepository(\App\Entity\CharacterFeatureDefinition::class)->findOneBy(['slug' => 'bladesinging-bladesong']);
        $rule = \App\Entity\CharacterFeatureRule::forClass($feature, $this->state->getCharacter()->getClassLevels()->first()->getCharacterClass(), 1);
        $this->em->persist($feature); $this->em->persist($rule); $this->em->flush();
        // Execute the prepared migration ONLY against the temporary fixture tables, twice to check reuse.
        require_once dirname(__DIR__, 2).'/migrations/Version20261204020000.php';
        $migration = new \DoctrineMigrations\Version20261204020000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ([1, 2] as $_) foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        $this->em->refresh($feature);
        self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM trackable_resource_definition WHERE slug='bladesong'"));
        return $feature;
    }

    private function activateBladesong(): void
    {
        $this->service(\App\Service\CharacterTemporaryEffectActivation::class)->activate($this->state, 'bladesong');
        $this->em->flush();
    }

    private function bladesongUses(): int
    {
        foreach ($this->state->getState()['resources'] as $row) if ($row['id'] === 'bladesong') return $row['currentValue'];
        return -1;
    }

    public function testBladesongActivationRetroactiveResourceAndRestLifecycle(): void
    {
        $this->grantBladesong();
        $this->activateBladesong();
        self::assertSame(1, $this->bladesongUses());
        self::assertCount(1, $this->rows());
        $before = $this->state->getState();
        try { $this->activateBladesong(); self::fail('Duplicate activation accepted'); }
        catch (\DomainException $e) { self::assertSame('Effet déjà actif.', $e->getMessage()); }
        self::assertSame($before, $this->state->getState());
        $this->service(CharacterRestService::class)->apply($this->state, 'short-rest'); $this->em->flush();
        self::assertSame(1, $this->bladesongUses()); self::assertCount(0, $this->rows());
        $this->activateBladesong();
        $this->effects->remove($this->state, $this->rows()[0]->getId()); $this->em->flush();
        self::assertSame(0, $this->bladesongUses());
        try { $this->activateBladesong(); self::fail('Exhausted activation accepted'); }
        catch (\DomainException $e) { self::assertSame('Utilisations épuisées.', $e->getMessage()); }
        $this->service(CharacterRestService::class)->apply($this->state, 'long-rest'); $this->em->flush();
        self::assertSame(2, $this->bladesongUses());
        $this->activateBladesong();
        $this->service(CharacterRestService::class)->apply($this->state, 'long-rest'); $this->em->flush();
        self::assertSame(2, $this->bladesongUses()); self::assertCount(0, $this->rows());
        self::assertCount(1, array_filter($this->state->getState()['resources'], fn ($r) => $r['id'] === 'bladesong'));
    }

    public function testBladesongDynamicProfileAndIndependentMageArmor(): void
    {
        $this->grantBladesong();
        $character = $this->state->getCharacter();
        $character->getAbilityScore(\App\Enum\Ability::Dexterity)->setBaseValue(16);
        $race = (new \App\Entity\CharacterRace('test-mobile', 'Mobile'))->setWalkingSpeed(9)->setMovementSpeeds(['swim' => 6, 'fly' => 12]);
        $character->setRace($race); $this->em->persist($race); $this->em->flush();
        $mage = $this->apply('mage-armor');
        $this->activateBladesong();
        $serializer = $this->service(\App\Service\CharacterSessionStateSerializer::class);
        foreach ([8 => 1, 10 => 1, 18 => 4] as $score => $bonus) {
            $character->getAbilityScore(\App\Enum\Ability::Intelligence)->setBaseValue($score); $this->em->flush();
            $view = $serializer->serialize($this->state);
            self::assertSame(16 + $bonus, $view['character']['armorClass']['value']);
            self::assertEquals(12, $view['character']['movement']['walkingSpeed']);
            self::assertEquals(['swim' => 6, 'fly' => 12], $view['character']['movement']['movementSpeeds']);
            $conditional = $view['character']['conditionalModifiers'];
            self::assertCount(2, $conditional);
            self::assertSame('acrobatics', $conditional[0]['scope']);
            self::assertSame('constitution:concentration', $conditional[1]['scope']);
            self::assertSame($bonus, $conditional[1]['value']);
        }
        $id = $this->state->getId(); $this->em->clear();
        $this->state = $this->em->find(CharacterSessionState::class, $id);
        self::assertSame(20, $serializer->serialize($this->state)['character']['armorClass']['value']);
        $this->effects->remove($this->state, $mage->getId()); $this->em->flush();
        self::assertSame(17, $serializer->serialize($this->state)['character']['armorClass']['value']);
        self::assertSame(1, $this->bladesongUses());
        $this->effects->remove($this->state, $this->rows()[0]->getId()); $this->em->flush();
        $view = $serializer->serialize($this->state)['character'];
        self::assertSame(13, $view['armorClass']['value']); self::assertEquals(9, $view['movement']['walkingSpeed']);
        self::assertSame([], $view['conditionalModifiers']);
    }

    public function testBladesongEquipmentRefusalAndDefinitiveEnd(): void
    {
        $this->grantBladesong();
        foreach (['medium', 'heavy', 'shield', 'light'] as $type) {
            $character = $this->state->getCharacter();
            $item = new MagicItem($character->getCampaign(), $type, null);
            $item->classify($type === 'shield' ? 'shield' : 'armor', false, true, $type === 'shield' ? 'hand' : 'armor', $type === 'shield' ? 'one' : null);
            $item->configureArmor($type, $type === 'shield' ? 2 : 12);
            $owned = new CharacterMagicItem($character, $item); $character->addMagicItem($owned); $owned->setEquipped(true);
            $this->em->persist($item); $this->em->persist($owned); $this->em->flush();
            if ($type === 'light') {
                $this->activateBladesong(); self::assertSame(1, $this->bladesongUses());
                $item->configureArmor('medium', 12); $this->em->flush();
                $this->effects->onEquipmentChanged($character); $this->em->flush();
                self::assertCount(0, $this->rows());
            } else {
                $before = $this->state->getState();
                try { $this->activateBladesong(); self::fail('Incompatible equipment accepted'); }
                catch (\DomainException $e) { self::assertSame('Équipement incompatible.', $e->getMessage()); }
                self::assertSame($before, $this->state->getState());
            }
            $owned->setEquipped(false); $this->em->flush(); self::assertCount(0, $this->rows());
        }
    }

    public function testBladesongUsesScaleAndEffectiveIntelligenceIsReadDynamically(): void
    {
        $this->grantBladesong();
        $character = $this->state->getCharacter();
        $class = $character->getClassLevels()->first()->getCharacterClass();
        foreach (range(2, 5) as $position) {
            $level = new CharacterClassLevel($character, $class, $position, null, 6, HitPointGainMethod::Average);
            $character->addClassLevel($level); $this->em->persist($level);
        }
        $character->getAbilityScore(\App\Enum\Ability::Intelligence)->setBaseValue(10);
        $adjustment = new \App\Entity\CharacterAbilityAdjustment($character, \App\Enum\Ability::Intelligence,
            \App\Enum\AbilityAdjustmentOperation::Increase, 6, \App\Enum\AbilityAdjustmentSource::Narrative, 'Test INT');
        $character->addAbilityAdjustment($adjustment); $this->em->persist($adjustment); $this->em->flush();
        $this->activateBladesong(); self::assertSame(2, $this->bladesongUses());
        $view = $this->service(\App\Service\CharacterSessionStateSerializer::class)->serialize($this->state);
        self::assertSame(3, $view['character']['features'][0]['temporaryEffect']['maximum']);
        self::assertSame(3, $view['character']['conditionalModifiers'][1]['value']);
        self::assertSame(10, $character->getAbilityScore(\App\Enum\Ability::Intelligence)->getBaseValue());
    }

    public function testBladesongTransactionRollbackLeavesNeitherCostNorEffect(): void
    {
        $this->grantBladesong();
        $before = $this->state->getState(); $id = $this->state->getId();
        $this->db->beginTransaction();
        \App\Service\PlayerCharacterAccess::lockForMutation($this->em, $this->state);
        $this->activateBladesong();
        self::assertCount(1, $this->rows());
        $this->db->rollBack(); $this->em->clear();
        $this->state = $this->em->find(CharacterSessionState::class, $id);
        self::assertSame($before, $this->state->getState()); self::assertCount(0, $this->rows());
    }

    public function testBladesongRequiresTheFeatureAndShieldOnlyEndsBladesong(): void
    {
        $before = $this->state->getState();
        try { $this->activateBladesong(); self::fail('Unowned capability accepted'); }
        catch (\DomainException $e) { self::assertSame('Cette capacité n’est pas disponible.', $e->getMessage()); }
        self::assertSame($before, $this->state->getState()); self::assertCount(0, $this->rows());
        $this->grantBladesong();
        $mage = $this->apply('mage-armor'); $this->activateBladesong();
        $character = $this->state->getCharacter();
        $item = new MagicItem($character->getCampaign(), 'Shield', null);
        $item->classify('shield', false, true, 'hand', 'one'); $item->configureArmor('shield', 2);
        $owned = new CharacterMagicItem($character, $item); $character->addMagicItem($owned); $owned->setEquipped(true);
        $this->em->persist($item); $this->em->persist($owned); $this->em->flush();
        self::assertSame(1, $this->effects->onEquipmentChanged($character)); $this->em->flush();
        self::assertSame([$mage], $this->rows()); self::assertSame(1, $this->bladesongUses());
        $owned->setEquipped(false); $this->em->flush(); self::assertSame([$mage], $this->rows());
    }

    public function testBladesongEndpointRejectsStaleReplayEvenAfterRemoval(): void
    {
        $this->grantBladesong();
        $controller = $this->service(\App\Controller\PublicCharacterTemporaryEffectActivationController::class);
        $revision = $this->state->getRevision();
        $request = \Symfony\Component\HttpFoundation\Request::create('/', 'POST', content: json_encode(['revision' => $revision]));
        $access = $this->service(\App\Service\PlayerCharacterAccess::class);
        $activation = $this->service(\App\Service\CharacterTemporaryEffectActivation::class);
        $serializer = $this->service(\App\Service\CharacterSessionStateSerializer::class);
        $response = $controller->activate($this->state->getAccessToken(), 'bladesong', $request, $access, $this->em, $activation, $serializer);
        self::assertSame(200, $response->getStatusCode()); self::assertSame(1, $this->bladesongUses());
        $this->effects->remove($this->state, $this->rows()[0]->getId()); $this->em->flush();
        try {
            $controller->activate($this->state->getAccessToken(), 'bladesong', $request, $access, $this->em, $activation, $serializer);
            self::fail('Stale replay accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM character_active_effect'));
            $stored = json_decode($this->db->fetchOne('SELECT state FROM character_session_state WHERE id=?', [$this->state->getId()]), true);
            self::assertSame(1, array_values(array_filter($stored['resources'], fn ($r) => $r['id'] === 'bladesong'))[0]['currentValue']);
        }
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

    public function testApplicationRejectsDuplicateFeature(): void
    {
        $this->apply('bladesong');
        $this->expectException(\DomainException::class);
        $this->apply('bladesong');
    }

    public function testReplacementIncludesUnflushedApplications(): void
    {
        $first = $this->effects->apply($this->state, $this->source, $this->state->getGameSession(), 'mage-armor', 1);
        $second = $this->effects->apply($this->state, $this->state->getCharacter(), $this->state->getGameSession(), 'mage-armor', 1);
        $this->em->flush();
        self::assertNull($first->getId());
        self::assertCount(1, $this->rows());
        self::assertSame($second->getId(), $this->rows()[0]->getId());
    }

    public function testIndependentOccurrencesNonStackingAndIdempotentRemoval(): void
    {
        $first = $this->apply('bladesong');
        // Historical duplicate: bypass application policy to exercise resolver safety.
        $second = new CharacterActiveEffect($this->state->getCharacter(), $this->state->getCharacter(), 'bladesong', 0, 1, $this->state->getGameSession());
        $this->em->persist($second);
        $this->em->flush();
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
        self::assertCount(2, $this->rows());
        $this->db->createSavepoint('duplicate_legacy');
        try {
            $this->db->executeStatement("INSERT INTO character_active_effect (target_character_id, source_character_id, effect_type, amount, created_at) SELECT target_character_id, source_character_id, effect_type, amount, created_at FROM character_active_effect WHERE effect_type='aid'");
            self::fail('Historical uniqueness was lost.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            $this->db->rollbackSavepoint('duplicate_legacy');
        }
    }
}
