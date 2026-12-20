<?php
declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Beast, Campaign, Character, CharacterFeatureDefinition, User};
use App\Enum\CreatureType;
use App\Repository\BeastRepository;
use App\Service\{BeastEditor, BeastSerializer, BeastCatalogue, WildShapeRules2014, WildShapeSessionService, MediaStorageService};
use App\Controller\BeastFeatureAdminController;
use Doctrine\ORM\{EntityManagerInterface, Tools\SchemaTool};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, ConflictHttpException};

final class BeastAdministrationTest extends TestCase
{
    private \App\Kernel $kernel;
    private EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private BeastRepository $beasts;
    private BeastEditor $editor;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()) as $sql) {
            $sql = preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql);
            $sql = preg_replace('/^CREATE SEQUENCE /', 'CREATE TEMP SEQUENCE ', $sql);
            $this->db->executeStatement($sql);
        }
        $this->db->executeStatement('CREATE TEMP TABLE character_seen_beast (character_id INT NOT NULL, beast_id INT NOT NULL REFERENCES beast(id), PRIMARY KEY(character_id,beast_id))');
        foreach (['beast','beast_feature','beast_natural_weapon','beast_habitat','character_seen_beast','character_session_state'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid = to_regclass(?)', [$table]));
        }
        $this->beasts = $this->em->getRepository(Beast::class);
        $this->editor = new BeastEditor($this->em, $this->beasts);
    }
    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear(); $this->kernel->shutdown();
    }
    private function data(string $slug = 'test-beast'): array
    {
        return ['slug'=>$slug,'name'=>'Bête de test','challengeRating'=>'1','sourceUrl'=>null,
            'statBlock'=>['armorClass'=>14,'hitPoints'=>37,'hitDice'=>'5d10+10','size'=>'Large',
                'abilities'=>['str'=>17,'dex'=>15,'con'=>15,'int'=>3,'wis'=>12,'cha'=>7], 'speed'=>['walk'=>15], 'source'=>['keep'=>'metadata']],
            'habitats'=>['foret'], 'naturalWeapons'=>[['name'=>'Morsure','attackType'=>'melee','attackBonus'=>5,
                'damageComponents'=>[['dice'=>'2d6+3','type'=>'piercing']], 'description'=>'Allonge 1,50 m. La cible tombe à terre.']]];
    }
    private function fixture(): Beast
    {
        $beast = new Beast('test-beast'); $this->editor->save($beast, $this->data()); return $beast;
    }
    private function owner(): User
    {
        $owner = $this->em->getRepository(User::class)->findOneBy(['email'=>'owner@example.invalid']);
        if (!$owner) {
            $owner = (new User())->setEmail('owner@example.invalid')->setPassword('unused');
            $this->em->persist($owner); $this->em->flush();
        }
        return $owner;
    }
    private function characterFor(User $owner, string $slug = 'beast-catalogue'): Character
    {
        $campaign = new Campaign($owner, $slug, 'Campagne test');
        $character = new Character($campaign, 'druid', 'Druide', 'player');
        $this->em->persist($campaign); $this->em->persist($character); $this->em->flush();
        return $character;
    }
    private function controller(bool $allowed = true, ?string $projectDir = null, ?User $user = null): BeastFeatureAdminController
    {
        $controller = new BeastFeatureAdminController($this->em, $this->beasts, $this->editor, new BeastSerializer(), new MediaStorageService($projectDir ?? dirname(__DIR__,2)));
        $container = new Container();
        $storage = new TokenStorage(); $storage->setToken(new UsernamePasswordToken($user ?? $this->owner(), 'test', ['ROLE_USER']));
        $container->set('security.token_storage', $storage);
        $auth = $this->createMock(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->with('ROLE_REFERENCE_ADMIN')->willReturn($allowed);
        $container->set('security.authorization_checker', $auth);
        $controller->setContainer($container); return $controller;
    }
    public function testCrudRelationsIdentifiersAndPublicContract(): void
    {
        $feature = new CharacterFeatureDefinition('beast-test-trait', 'Trait partagé');
        $this->em->persist($feature); $this->em->flush();
        $response = $this->controller()->create(Request::create('/', 'POST', content: json_encode($this->data()+['featureIds'=>[$feature->getId()]])));
        self::assertSame(201, $response->getStatusCode());
        $record = json_decode($response->getContent(), true)['beast']; $id = $record['id'];
        $weaponId = $record['naturalWeapons'][0]['id'];
        $this->em->clear();
        $beast = $this->beasts->find($id);
        self::assertSame('foret', $beast->getHabitats()->first()->getHabitat());
        self::assertSame($feature->getId(), $beast->getFeatures()->first()->getDefinition()->getId());
        $record['name'] = 'Nom corrigé'; $record['habitats'] = ['marais','foret'];
        $record['naturalWeapons'][0]['description'] = 'Portée et effet corrigés.';
        $this->controller()->edit($id, Request::create('/', 'PUT', content: json_encode($record)));
        $this->em->clear(); $beast = $this->beasts->find($id);
        self::assertSame($weaponId, $beast->getNaturalWeapons()->first()->getId());
        self::assertSame(['keep'=>'metadata'], $beast->getStatBlock()['source']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM beast'));
        $catalogue = new BeastCatalogue($this->db, $this->beasts, new BeastSerializer());
        $character = $this->characterFor($this->owner());
        $catalogue->setSeen($character, $id, true);
        $row = $catalogue->listForCharacter($character)[0];
        self::assertTrue($row['seen']); self::assertSame($id, $row['id']);
        self::assertSame(['foret','marais'], $row['habitats']);
        $service = new WildShapeSessionService(new WildShapeRules2014());
        $state = $service->transform(['hitPoints'=>['current'=>20]], $row, 2, true, true, 'merge', 50);
        self::assertSame(60, $state['wildShape']['active']['hitPoints']['maximum']);
        self::assertSame(1, $state['wildShape']['usesRemaining']);
        $state = $service->transform($state, $row, 2, true, true, 'merge');
        self::assertSame(0, $state['wildShape']['usesRemaining']);
        self::assertNull($service->revert($state)['wildShape']['active']);
        self::assertSame(20, $state['hitPoints']['current']);
        try { $this->controller()->delete($id); self::fail('Observed beast deleted'); }
        catch (ConflictHttpException) { self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM beast')); }
    }
    public function testAssignmentsRemainAvailableToTheTransformedDruid(): void
    {
        $beast = $this->fixture();
        $beast->markCustom($this->owner());
        $existing = new CharacterFeatureDefinition('existing-trait', 'Odorat');
        $added = new CharacterFeatureDefinition('added-trait', 'Tactique');
        foreach ([$existing, $added] as $feature) $this->em->persist($feature);
        $this->em->flush();
        $this->editor->replaceFeatures($beast, [$existing->getId()]);
        $id = $beast->getId();
        $ids = [$existing->getId(), $added->getId()];
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->controller()->replace($id, Request::create('/', 'PUT', content: json_encode(['featureIds'=>$ids])), 'custom');
        }
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM beast_feature WHERE beast_id = ?', [$id]));
        $row = (new BeastSerializer())->catalogue($beast);
        self::assertEqualsCanonicalizing($ids, array_column($row['features'], 'id'));
        $rules = new WildShapeRules2014();
        $service = new WildShapeSessionService($rules);
        $state = $service->transform(['hitPoints'=>['current'=>20]], $row, 2, true, true, 'merge');
        $user = $this->owner();
        $campaign = new \App\Entity\Campaign($user, 'assignments', 'Test');
        $character = new \App\Entity\Character($campaign, 'druid', 'Druide', 'player');
        $session = new \App\Entity\GameSession($campaign, 'session', 'Test');
        $sessionState = new \App\Entity\CharacterSessionState($session, $character, $state);
        foreach ([$user,$campaign,$character,$session,$sessionState] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $public = new \App\Controller\PublicWildShapeController(
            new \App\Service\PlayerCharacterAccess($this->em->getRepository(\App\Entity\CharacterSessionState::class)),
            $service, $rules, $this->em, $this->db,
            new \App\Service\BeastNaturalWeaponCatalogue($this->beasts), $this->beasts, new BeastSerializer(),
        );
        $public->setContainer(new Container());
        $features = json_decode($public->features($sessionState->getAccessToken())->getContent(), true)['features'];
        self::assertEqualsCanonicalizing($ids, array_column($features, 'id'));
        $this->controller()->replace($id, Request::create('/', 'PUT', content: json_encode(['featureIds'=>[$existing->getId()]])), 'custom');
        $features = json_decode($public->features($sessionState->getAccessToken())->getContent(), true)['features'];
        self::assertSame([$existing->getId()], array_column($features, 'id'));
        self::assertNotNull($this->em->find(CharacterFeatureDefinition::class, $added->getId()));
    }
    public function testCustomAssignmentScopeKeepsEditedOfficialBeastsProtected(): void
    {
        $official = $this->fixture(); // Editing an official beast does not change its origin.
        $feature = new CharacterFeatureDefinition('official-trait', 'Trait officiel');
        $this->em->persist($feature); $this->em->flush();
        $this->editor->replaceFeatures($official, [$feature->getId()]);
        $response = $this->controller()->create(Request::create('/', 'POST', content: json_encode($this->data('custom-created'))));
        $custom = json_decode($response->getContent(), true)['beast'];
        self::assertSame('CUSTOM', $custom['origin']);
        $this->em->clear();
        $list = json_decode($this->controller()->list('custom')->getContent(), true);
        self::assertSame([$custom['id']], array_column($list['beasts'], 'id'));
        $officialList = json_decode($this->controller()->list('official')->getContent(), true);
        self::assertSame([$official->getId()], array_column($officialList['beasts'], 'id'));
        try {
            $this->controller()->replace($official->getId(), Request::create('/', 'PUT', content:'{"featureIds":[]}'), 'custom');
            self::fail('Official attribution modified through custom scope');
        } catch (AccessDeniedException) {}
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM beast_feature WHERE beast_id = ?', [$official->getId()]));
        self::assertSame('OFFICIAL', $this->beasts->find($official->getId())->getOrigin()->value);
    }

    public function testOriginMigrationPreservesExistingAssignments(): void
    {
        $beast = $this->fixture();
        $feature = new CharacterFeatureDefinition('migration-trait', 'Trait');
        $this->em->persist($feature); $this->em->flush();
        $this->editor->replaceFeatures($beast, [$feature->getId()]);
        $before = $this->db->fetchAllAssociative('SELECT * FROM beast_feature');
        $this->db->executeStatement("INSERT INTO beast (id,slug,customized) VALUES (104,'confirmed-custom-fixture',TRUE)");
        $this->db->executeStatement('ALTER TABLE pg_temp.beast DROP COLUMN origin');
        require_once dirname(__DIR__,2).'/migrations/Version20261122010000.php';
        $migration = new \DoctrineMigrations\Version20261122010000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        self::assertSame('OFFICIAL', $this->db->fetchOne('SELECT origin FROM beast WHERE id = 1'));
        self::assertSame('CUSTOM', $this->db->fetchOne('SELECT origin FROM beast WHERE id = 104'));
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM beast_feature'));
    }
    public function testCustomBeastsBelongToTheirCreatorAndRejectOtherUsers(): void
    {
        $response = $this->controller()->create(Request::create('/', 'POST', content:json_encode($this->data('owned-beast') + ['ownerId'=>999])));
        $record = json_decode($response->getContent(), true)['beast'];
        self::assertSame($this->owner()->getId(), $record['ownerId']);
        $other = (new User())->setEmail('other@example.invalid')->setPassword('unused');
        $this->em->persist($other); $this->em->flush();
        $controller = $this->controller(true, null, $other);
        self::assertSame([], json_decode($controller->list('custom')->getContent(), true)['beasts']);
        foreach (['detail','replace','edit','uploadImage','deleteImage','delete'] as $action) {
            try {
                if ($action === 'replace') $controller->replace($record['id'], Request::create('/', 'PUT', content:'{"featureIds":[]}'), 'custom');
                elseif ($action === 'edit') $controller->edit($record['id'], Request::create('/', 'PUT', content:json_encode($this->data('owned-beast'))));
                elseif ($action === 'uploadImage') $controller->uploadImage($record['id'], Request::create('/', 'POST'));
                else $controller->$action($record['id']);
                self::fail('Another user accessed a private beast');
            } catch (AccessDeniedException) {}
        }
        $this->em->clear();
        self::assertSame($record['ownerId'], $this->beasts->find($record['id'])->getOwner()->getId());
        self::assertSame([$record['id']], array_column(json_decode($this->controller()->list('custom')->getContent(), true)['beasts'], 'id'));
        $this->controller()->delete($record['id']);
        self::assertSame([], json_decode($this->controller()->list('custom')->getContent(), true)['beasts']);
    }

    public function testOwnershipMigrationEnforcesCustomOwnerInvariant(): void
    {
        $owner = $this->owner();
        self::assertSame(1, $owner->getId());
        $beast = $this->fixture(); $beast->markCustom($owner); $this->em->flush();
        $this->db->executeStatement('ALTER TABLE pg_temp.beast DROP COLUMN owner_id CASCADE');
        require_once dirname(__DIR__,2).'/migrations/Version20261122020000.php';
        $migration = new \DoctrineMigrations\Version20261122020000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        self::assertSame(1, $this->db->fetchOne('SELECT owner_id FROM beast WHERE id = ?', [$beast->getId()]));
        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->db->executeStatement('UPDATE beast SET owner_id = NULL WHERE id = ?', [$beast->getId()]);
    }
    public function testUnreferencedDeletionRemovesOnlyOwnedRelations(): void
    {
        $beast = $this->fixture(); $id = $beast->getId();
        self::assertSame(200, $this->controller()->delete($id)->getStatusCode());
        foreach (['beast','beast_habitat','beast_natural_weapon'] as $table) self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM '.$table));
    }
    public function testRejectsDuplicateAndInvalidProfilesWithoutChangingData(): void
    {
        $beast = $this->fixture(); $invalid = $this->data(); $invalid['statBlock']['abilities']['str'] = 99;
        try { $this->editor->save($beast, $invalid); self::fail('Invalid stats accepted'); }
        catch (BadRequestHttpException) { self::assertSame(17, $beast->getStatBlock()['abilities']['str']); }
        $this->expectException(ConflictHttpException::class); $this->editor->save(new Beast('test-beast'), $this->data());
    }
    public function testImportsPreserveEditedStatsWeaponsAndRemovedTraits(): void
    {
        $beast = $this->fixture(); $id = $beast->getId();
        $block = $beast->getStatBlock();
        $block['actions'] = [['name'=>'Ancienne action importée','description'=>'Ancien texte','attackBonus'=>9,'damage'=>[]]];
        $block['traits'] = [['name'=>'Old trait','desc'=>'Must not be restored after a GM removal.']];
        $beast->edit($beast->getSlug(),$beast->getName(),$beast->getChallengeRating(),null,$block); $this->em->flush();
        $root = sys_get_temp_dir().'/beast-import-'.bin2hex(random_bytes(6)); mkdir($root); mkdir($root.'/data');
        try {
            $data = $this->data(); $data['name'] = 'Import must not win'; $data['statBlock']['actions'] = [];
            file_put_contents($root.'/data/beasts-2014-stats.json', json_encode([$data]));
            file_put_contents($root.'/data/beasts-2014-habitats.json', json_encode([['slug'=>'test-beast','habitat'=>'plaine']]));
            file_put_contents($root.'/data/beasts-2014-seed.json', json_encode([['slug'=>'test-beast','sourceUrl'=>'https://example.invalid']]));
            foreach ([new \App\Command\EnrichBeastCatalogue2014Command($this->db,$root), new \App\Command\ImportBeastHabitats2014Command($this->db,$root), new \App\Command\ImportBeastNaturalWeapons2014Command($this->db), new \App\Command\ImportBeastTraits2014Command($this->db)] as $command) {
                $options = ['--apply'=>true];
                if ($command->getDefinition()->hasOption('replace-unmanaged')) $options['--replace-unmanaged'] = true;
                $tester = new CommandTester($command); self::assertSame(0, $tester->execute($options), $tester->getDisplay());
                self::assertSame(0, $tester->execute($options), $tester->getDisplay());
            }
            (new CommandTester(new \App\Command\ImportBeastCatalogue2014Command($this->db,$root)))->execute([]);
            self::assertSame('Bête de test', $this->db->fetchOne('SELECT name FROM beast WHERE id = ?',[$id]));
            self::assertSame(['foret'], $this->db->fetchFirstColumn('SELECT habitat FROM beast_habitat WHERE beast_id = ?',[$id]));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM beast_natural_weapon'));
            self::assertSame('Morsure', $this->db->fetchOne('SELECT name FROM beast_natural_weapon'));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM beast_feature'));
            self::assertSame($block, json_decode($this->db->fetchOne('SELECT stat_block FROM beast WHERE id = ?',[$id]),true));
            self::assertNull($this->db->fetchOne('SELECT source_url FROM beast WHERE id = ?',[$id]));
        } finally {
            foreach (glob($root.'/data/*') as $file) unlink($file); rmdir($root.'/data'); rmdir($root);
        }
    }
    public function testAdministratorRoleRequired(): void
    {
        $this->expectException(AccessDeniedException::class); $this->controller(false)->list();
    }
    public function testActiveSessionPreventsDeletionWithoutObservation(): void
    {
        $beast = $this->fixture();
        $user = (new User())->setEmail('beast@example.invalid')->setPassword('unused');
        $campaign = new \App\Entity\Campaign($user, 'beast-test', 'Test');
        $character = new \App\Entity\Character($campaign, 'druid-test', 'Druide', 'player');
        $session = new \App\Entity\GameSession($campaign, 'test-session', 'Test');
        $state = new \App\Entity\CharacterSessionState($session, $character, ['wildShape'=>['active'=>['beastId'=>$beast->getId()]]]);
        foreach ([$user,$campaign,$character,$session,$state] as $entity) $this->em->persist($entity);
        $this->em->flush();
        self::assertTrue($this->beasts->isReferenced($beast->getId()));
        $this->expectException(ConflictHttpException::class); $this->controller()->delete($beast->getId());
    }
    public function testAdditiveMigrationPreservesEveryExistingValue(): void
    {
        $this->fixture();
        // Only a temporary fixture table is brought back to the pre-migration shape.
        $this->db->executeStatement('ALTER TABLE pg_temp.beast DROP COLUMN customized');
        $before = $this->db->fetchAllAssociative('SELECT * FROM pg_temp.beast');
        require_once dirname(__DIR__,2).'/migrations/Version20261121010000.php';
        $migration = new \DoctrineMigrations\Version20261121010000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement(),$query->getParameters(),$query->getTypes());
        $after = $this->db->fetchAllAssociative('SELECT * FROM pg_temp.beast');
        foreach ($after as &$row) { self::assertFalse($row['customized']); unset($row['customized']); } unset($row);
        self::assertSame($before, $after);
    }
    public function testCreatureClassificationMigrationPreservesLegacyRowsAndRelations(): void
    {
        $this->fixture();
        $this->db->executeStatement("INSERT INTO beast (slug) VALUES ('incomplete')");
        $this->db->executeStatement('ALTER TABLE pg_temp.beast DROP COLUMN creature_type, DROP COLUMN creature_subtypes');
        $before = $this->db->fetchAllAssociative('SELECT * FROM pg_temp.beast ORDER BY id');
        $relations = $this->db->fetchAllAssociative('SELECT * FROM pg_temp.beast_natural_weapon ORDER BY id');
        require_once dirname(__DIR__,2).'/migrations/Version20261218220000.php';
        $migration = new \DoctrineMigrations\Version20261218220000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        $after = $this->db->fetchAllAssociative('SELECT * FROM pg_temp.beast ORDER BY id');
        foreach ($after as &$row) {
            self::assertSame('beast', $row['creature_type']);
            self::assertSame([], json_decode($row['creature_subtypes'], true));
            unset($row['creature_type'], $row['creature_subtypes']);
        } unset($row);
        self::assertSame($before, $after);
        self::assertSame($relations, $this->db->fetchAllAssociative('SELECT * FROM pg_temp.beast_natural_weapon ORDER BY id'));
    }

    public function testNonBeastProfilesCanBeEditedWithoutChangingTheirIdentity(): void
    {
        $beast = new Beast('test-fiend');
        $data = $this->data('test-fiend') + ['creatureType'=>'fiend', 'creatureSubtypes'=>['demon'], 'familiarEligibility'=>'chain'];
        $this->editor->save($beast, $data);
        $id = $beast->getId();
        $this->em->clear();
        $beast = $this->beasts->find($id);
        self::assertSame(CreatureType::Fiend, $beast->getCreatureType());
        $dto = (new BeastSerializer())->detail($beast);
        self::assertSame('fiend', $dto['creatureType']);
        self::assertSame(['demon'], $dto['creatureSubtypes']);
        self::assertSame('chain', $dto['familiarEligibility']);
        foreach ([
            ['creatureType'=>'unknown'],
            ['creatureSubtypes'=>['demon','demon']],
            ['creatureSubtypes'=>['Bad tag']],
            ['creatureSubtypes'=>null],
        ] as $invalid) {
            try {
                $this->editor->save($beast, array_replace($data, $invalid));
                self::fail('Invalid classification accepted');
            } catch (BadRequestHttpException) {
                self::assertSame(CreatureType::Fiend, $beast->getCreatureType());
                self::assertSame(['demon'], $beast->getCreatureSubtypes());
            }
        }
        $this->editor->save($beast, array_replace($dto, ['name'=>'Créature renommée']));
        self::assertSame($id, $beast->getId());
        self::assertSame('test-fiend', $beast->getSlug());
        self::assertSame(['demon'], $beast->getCreatureSubtypes());
    }

    public function testSpiritProfilePersistsScalingAndCannotBeObservedForWildShape(): void
    {
        $ordinary = $this->fixture();
        $owner = $this->owner();
        $character = $this->characterFor($owner);
        $spirit = new Beast('fixture-spirit');
        $data = array_replace($this->data('fixture-spirit'),['challengeRating'=>null,
            'spiritScaling'=>['baseLevel'=>2,'hitPointsPerLevel'=>5,'armorClassPerLevel'=>1,
                'multiattack'=>'half-level','useCasterAttackBonus'=>true,'useCasterSaveDc'=>true]]);
        $data['naturalWeapons'][0]['damageComponents'][0]['perLevel'] = 1;
        $this->editor->save($spirit,$data);
        $dto = (new BeastSerializer())->detail($spirit);
        self::assertSame($data['spiritScaling'],$dto['spiritScaling']);
        self::assertNull($dto['statBlock']['hitDice']);
        self::assertSame(1,$dto['naturalWeapons'][0]['damageComponents'][0]['perLevel']);
        self::assertEquals($data['spiritScaling'],json_decode($this->db->fetchOne('SELECT spirit_scaling FROM beast WHERE id=?',[$spirit->getId()]),true));
        $catalogue = new \App\Service\BeastCatalogue($this->db,$this->beasts,new BeastSerializer());
        self::assertSame([$ordinary->getId()],array_column($catalogue->listForCharacter($character),'id'));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $catalogue->setSeen($character,$spirit->getId(),true);
    }

    public function testWildShapeCatalogueAndObservationsRejectForeignAndNonBeastReferences(): void
    {
        $official = $this->fixture();
        $owner = $this->owner();
        $other = (new User())->setEmail('catalogue-other@example.invalid')->setPassword('unused');
        $this->em->persist($other); $this->em->flush();
        $character = $this->characterFor($owner);
        $mine = new Beast('mine'); $mine->markCustom($owner);
        $this->editor->save($mine, $this->data('mine'));
        $foreign = new Beast('foreign'); $foreign->markCustom($other);
        $this->editor->save($foreign, $this->data('foreign'));
        $fiend = new Beast('fiend'); $this->editor->save($fiend, $this->data('fiend') + ['creatureType'=>'fiend']);
        $catalogue = new BeastCatalogue($this->db, $this->beasts, new BeastSerializer());
        self::assertEqualsCanonicalizing([$official->getId(), $mine->getId()], array_column($catalogue->listForCharacter($character), 'id'));
        foreach ([$foreign, $fiend] as $disallowed) {
            try {
                $catalogue->setSeenBulk($character, [$mine->getId(), $disallowed->getId()], true);
                self::fail('Inaccessible creature observed');
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
                self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_seen_beast'));
            }
            try {
                $catalogue->setSeen($character, $disallowed->getId(), true);
                self::fail('Direct observation bypassed validation');
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {}
        }
        self::assertSame(2, $catalogue->setSeenBulk($character, [$mine->getId(), $official->getId()], true));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_seen_beast'));
        $this->expectException(ConflictHttpException::class);
        $this->editor->save($official, $this->data() + ['creatureType'=>'dragon']);
    }

    public function testForgedTransformOfObservedNonBeastReturnsErrorWithoutSpendingUse(): void
    {
        $owner = $this->owner();
        $character = $this->characterFor($owner);
        $druid = new \App\Entity\CharacterClass('druid', 'Druide', 8, 2);
        $this->em->persist($druid);
        for ($i = 1; $i <= 2; ++$i) {
            $level = new \App\Entity\CharacterClassLevel($character, $druid, $i);
            $character->addClassLevel($level); $this->em->persist($level);
        }
        $session = new \App\Entity\GameSession($character->getCampaign(), 'session', 'Test');
        $session->setStatus(\App\Entity\GameSession::STATUS_LIVE);
        $state = new \App\Entity\CharacterSessionState($session, $character, ['wildShape'=>['usesRemaining'=>2,'active'=>null]]);
        $this->em->persist($session); $this->em->persist($state); $this->em->flush();
        $fiend = new Beast('forged-fiend');
        $this->editor->save($fiend, array_replace($this->data('forged-fiend'), ['challengeRating'=>'1/4', 'creatureType'=>'fiend']));
        // Simulate an old or fabricated observation in the database; it must never be enough.
        $this->db->executeStatement('INSERT INTO character_seen_beast (character_id, beast_id) VALUES (?, ?)', [$character->getId(), $fiend->getId()]);
        $rules = new WildShapeRules2014();
        $public = new \App\Controller\PublicWildShapeController(
            new \App\Service\PlayerCharacterAccess($this->em->getRepository(\App\Entity\CharacterSessionState::class)),
            new WildShapeSessionService($rules), $rules, $this->em, $this->db,
            new \App\Service\BeastNaturalWeaponCatalogue($this->beasts), $this->beasts, new BeastSerializer(),
        );
        $public->setContainer(new Container());
        $response = $public->mutate($state->getAccessToken(), 'transform', Request::create('/', 'POST', content:json_encode(['beastId'=>$fiend->getId(),'equipment'=>'merge'])));
        self::assertSame(422, $response->getStatusCode());
        $saved = json_decode($this->db->fetchOne('SELECT state FROM character_session_state WHERE id = ?', [$state->getId()]), true);
        self::assertSame(2, $saved['wildShape']['usesRemaining']);
        self::assertNull($saved['wildShape']['active']);
    }

    public function testAnonymousImageRouteCannotExposeNonBeast(): void
    {
        $fiend = new Beast('private-fiend');
        $this->editor->save($fiend, $this->data('private-fiend') + ['creatureType'=>'fiend']);
        $filename = str_repeat('b', 32).'.png';
        $fiend->setImageFilename($filename); $this->em->flush();
        $public = new \App\Controller\PublicBeastImageController($this->beasts, new MediaStorageService(dirname(__DIR__,2)));
        $container = new Container();
        $container->set('security.token_storage', new TokenStorage());
        $public->setContainer($container);
        foreach (['show','thumbnail'] as $action) {
            try {
                $public->$action($filename);
                self::fail('Unauthenticated creature image allowed');
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $error) {
                self::assertSame('Illustration inconnue.', $error->getMessage());
            }
        }
    }

    public function testImageUploadReplacementThumbnailAndDeletion(): void
    {
        self::assertTrue(extension_loaded('gd'), 'GD must be installed to serve thumbnails.');
        $root = sys_get_temp_dir().'/beast-image-'.bin2hex(random_bytes(6)); mkdir($root);
        $beast = $this->fixture(); $id = $beast->getId();
        $controller = $this->controller(true, $root);
        $upload = function () use ($root, $controller, $id): string {
            $image = imagecreatetruecolor(1024,512); imagepng($image,$root.'/upload.png'); imagedestroy($image);
            $file = new \Symfony\Component\HttpFoundation\File\UploadedFile($root.'/upload.png','beast.png','image/png',null,true);
            $response = $controller->uploadImage($id,Request::create('/','POST',files:['image'=>$file]));
            self::assertSame(200,$response->getStatusCode());
            return basename(json_decode($response->getContent(),true)['imageUrl']);
        };
        try {
            $first = $upload();
            $public = new \App\Controller\PublicBeastImageController($this->beasts,new MediaStorageService($root));
            self::assertSame('image/png',$public->show($first)->headers->get('Content-Type'));
            $response = $public->thumbnail($first);
            self::assertSame('image/webp',$response->headers->get('Content-Type'));
            $thumbnail = $response->getFile()->getPathname();
            self::assertSame([256,128], array_slice(getimagesize($thumbnail),0,2));
            self::assertSame([1024,512], array_slice(getimagesize($root.'/var/media/beasts/'.$first),0,2));
            self::assertFileDoesNotExist($root.'/public/uploads/beasts/'.$first);
            // Old installations keep this location; the API still serves and removes it.
            mkdir($root.'/public/uploads/beasts', 0775, true);
            rename($root.'/var/media/beasts/'.$first, $root.'/public/uploads/beasts/'.$first);
            self::assertSame('image/png',$public->show($first)->headers->get('Content-Type'));
            $second = $upload(); self::assertNotSame($first,$second);
            self::assertFileDoesNotExist($root.'/var/media/beasts/'.$first); self::assertFileDoesNotExist($root.'/public/uploads/beasts/'.$first); self::assertFileDoesNotExist($thumbnail);
            $controller->deleteImage($id); self::assertNull($beast->getImageFilename());
            self::assertFileDoesNotExist($root.'/var/media/beasts/'.$second);
        } finally {
            foreach (['/var/media/beasts','/public/uploads/beasts'] as $dir) {
                foreach (glob($root.$dir.'/thumbnails/*') ?: [] as $file) unlink($file);
                foreach (glob($root.$dir.'/*') ?: [] as $file) if (is_file($file)) unlink($file);
            }
            foreach (['/var/media/beasts/thumbnails','/var/media/beasts','/var/media','/var','/public/uploads/beasts/thumbnails','/public/uploads/beasts','/public/uploads','/public',''] as $suffix) if (is_dir($root.$suffix)) rmdir($root.$suffix);
        }
    }
    public function testRemovingRelationsKeepsSharedDefinitionsAndOtherBeasts(): void
    {
        $beast = $this->fixture(); $id = $beast->getId();
        $feature = new CharacterFeatureDefinition('shared-trait', 'Trait partagé');
        $this->em->persist($feature); $this->em->flush();
        $this->editor->replaceFeatures($beast, [$feature->getId()]);
        $other = new Beast('other'); $this->editor->save($other, $this->data('other')+['featureIds'=>[$feature->getId()]]);
        $data = $this->data(); $data['habitats'] = []; $data['naturalWeapons'] = []; $data['featureIds'] = [];
        $this->editor->save($beast, $data);
        $this->em->clear(); $beast = $this->beasts->find($id);
        self::assertCount(0,$beast->getHabitats()); self::assertCount(0,$beast->getFeatures()); self::assertCount(0,$beast->getNaturalWeapons());
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_definition WHERE id = ?',[$feature->getId()]));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM beast_feature'));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM beast_natural_weapon'));
        $data['slug'] = 'renamed';
        $this->expectException(BadRequestHttpException::class); $this->editor->save($beast,$data);
    }
}
