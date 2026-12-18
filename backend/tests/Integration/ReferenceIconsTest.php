<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\{CommonActionIconController, ReferenceIconController, TemporaryEffectLibraryController};
use App\Entity\{SpellDefinition, User};
use App\Enum\SpellSchool;
use App\Service\{CommonActionIconCatalogue, MediaStorageService, ReferenceIconLibrary, SpellCatalogue};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\{Request, File\UploadedFile};
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class ReferenceIconsTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private User $admin;
    private User $gm;
    private string $root;

    private function service(string $id): object { return $this->kernel->getContainer()->get('test.service_container')->get($id); }
    private function login(?User $user): void { $this->service('security.token_storage')->setToken($user ? new UsernamePasswordToken($user, 'main', $user->getRoles()) : null); }
    private function request(array $data): Request { return new Request(content: json_encode($data, JSON_THROW_ON_ERROR)); }

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true); $this->kernel->boot();
        $this->em = $this->service('doctrine')->getManager(); $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($metadata) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        foreach ($metadata as $mapping) self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$mapping->getTableName()]));
        foreach (['Version20261108020000', 'Version20261215010000'] as $version) {
            require_once __DIR__.'/../../migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            foreach ($class::statements() as $sql) $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql));
        }
        $this->admin = (new User())->setEmail('icons-admin@example.invalid')->setPassword('unused')->setRoles(['ROLE_REFERENCE_ADMIN']);
        $this->gm = (new User())->setEmail('icons-gm@example.invalid')->setPassword('unused');
        $this->em->persist($this->admin); $this->em->persist($this->gm); $this->em->flush();
        $this->login($this->admin);
        $this->root = sys_get_temp_dir().'/reference-icons-'.bin2hex(random_bytes(8)); mkdir($this->root);
    }

    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->db->close(); $this->em->clear(); $this->kernel->shutdown();
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($this->root);
    }

    private function file(string $format = 'png', int $width = 16): UploadedFile
    {
        $path = $this->root.'/upload-'.bin2hex(random_bytes(4));
        $image = imagecreatetruecolor($width, 16);
        match ($format) { 'png' => imagepng($image, $path), 'jpg' => imagejpeg($image, $path), 'webp' => imagewebp($image, $path), 'gif' => imagegif($image, $path) };
        imagedestroy($image);
        return new UploadedFile($path, 'untrusted.svg', test: true);
    }

    private function import(string $format = 'png', string $name = 'Protection'): array
    {
        $request = new Request(request: ['name'=>$name, 'category'=>'spell'], files: ['file'=>$this->file($format)]);
        $response = $this->service(ReferenceIconController::class)->upload($request, $this->db, new MediaStorageService($this->root));
        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    public function testCommonActionIconsArePublicButOnlyAdminsCanChangeThem(): void
    {
        $icon = $this->import()[1]['item'];
        $catalogue = new CommonActionIconCatalogue($this->db, new ReferenceIconLibrary($this->db));
        $controller = $this->service(CommonActionIconController::class);
        $getRow = static function (array $items, string $key): array {
            return array_values(array_filter($items, static fn (array $item): bool => $item['key'] === $key))[0];
        };
        $this->login(null);
        $list = json_decode($controller->list($catalogue)->getContent(), true);
        self::assertNull($getRow($list['items'], 'action-dash')['iconId']);
        $this->login($this->gm);
        try {
            $controller->update('action-dash', $this->request(['iconId'=>$icon['id']]), $catalogue);
            self::fail('Non-admin edited an official action');
        } catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {}
        $this->login($this->admin);
        self::assertSame(422, $controller->update('action-dash', $this->request(['iconId'=>null, 'name'=>'Not editable']), $catalogue)->getStatusCode());
        try {
            $catalogue->set('not-a-real-action', $icon['id']);
            self::fail('Unknown action accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {}
        try {
            $catalogue->set('action-dash', 999999);
            self::fail('Unknown icon accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        $saved = json_decode($controller->update('action-dash', $this->request(['iconId'=>$icon['id']]), $catalogue)->getContent(), true);
        self::assertSame($icon['url'], $saved['item']['iconUrl']);
        self::assertNull($getRow($catalogue->all(), 'bonus-dash')['iconId']);
        $catalogue->set('bonus-dash', $icon['id']);
        $uses = (new ReferenceIconLibrary($this->db))->usages($icon['id'], $this->gm);
        self::assertCount(2, array_filter($uses['items'], static fn (array $item): bool => $item['type'] === 'action'));
        $this->db->beginTransaction();
        self::assertSame(409, $this->service(ReferenceIconController::class)->delete($icon['id'], $this->db)->getStatusCode());
        $this->db->rollBack();
        self::assertNull($catalogue->set('action-dash', null)['iconId']);
        self::assertSame($icon['id'], $getRow($catalogue->all(), 'bonus-dash')['iconId']);
        $catalogue->set('bonus-dash', null);
        self::assertSame(200, $this->service(ReferenceIconController::class)->delete($icon['id'], $this->db)->getStatusCode());
    }

    public function testImportActionIconsIsRepeatableAndPreservesExistingIconMetadataAndAssociations(): void
    {
        $directory = $this->root.'/actions';
        mkdir($directory);
        $files = [
            'attack.webp', 'dash.webp', 'disengage.webp', 'dodge.png', 'help.webp', 'hide.webp',
            'search.webp', 'off-hand-attack.webp', 'jump.webp', 'difficult-terrain.webp',
            'shove.webp', 'unarmed-strike.webp', 'improvised-weapon.webp', 'action.webp',
            'bonus-action.webp', 'reaction.webp', 'movement.webp', 'bonus-dash.webp',
        ];
        foreach ($files as $index => $file) {
            $image = imagecreatetruecolor(16 + $index, 16);
            imagefill($image, 0, 0, imagecolorallocate($image, $index * 10, 0, 0));
            str_ends_with($file, '.png') ? imagepng($image, $directory.'/'.$file) : imagewebp($image, $directory.'/'.$file);
            imagedestroy($image);
        }
        $storage = new MediaStorageService($this->root);
        $copy = $this->root.'/existing-hide.webp';
        copy($directory.'/hide.webp', $copy);
        $controller = $this->service(ReferenceIconController::class);
        $response = $controller->upload(new Request(request: ['name'=>'Ruse — Se cacher', 'category'=>'feature'], files: [
            'file'=>new UploadedFile($copy, 'hide.webp', test: true),
        ]), $this->db, $storage);
        $existing = json_decode($response->getContent(), true)['item'];
        $catalogue = new CommonActionIconCatalogue($this->db, new ReferenceIconLibrary($this->db));
        $catalogue->set('action-dash', $existing['id']);
        $command = new \App\Command\ImportActionIconsCommand($this->db, $storage);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $arguments = ['directory'=>$directory, '--associate'=>true];

        self::assertSame(0, $tester->execute($arguments));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM reference_icon'));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM common_action_icon'));
        self::assertFileExists($directory.'/hide.webp');

        self::assertSame(0, $tester->execute($arguments + ['--apply'=>true]));
        self::assertSame(count($files), (int)$this->db->fetchOne('SELECT COUNT(*) FROM reference_icon'));
        self::assertSame($existing['id'], (int)$this->db->fetchOne("SELECT icon_id FROM common_action_icon WHERE action_key='action-dash'"));
        self::assertSame($existing['id'], (int)$this->db->fetchOne("SELECT icon_id FROM common_action_icon WHERE action_key='bonus-hide'"));
        self::assertSame('feature', $this->db->fetchOne('SELECT category FROM reference_icon WHERE id=?', [$existing['id']]));
        self::assertSame('Ruse — Se cacher', $this->db->fetchOne('SELECT name FROM reference_icon WHERE id=?', [$existing['id']]));
        self::assertSame(0, (int)$this->db->fetchOne("SELECT COUNT(*) FROM common_action_icon WHERE action_key IN ('movement-stand','reaction-opportunity','bonus-disengage','bonus-drink-potion')"));

        $actions = json_decode($controller->list(new Request(query: ['category'=>'action']), $this->db)->getContent(), true);
        self::assertSame(count($files), $actions['total']);
        self::assertContains($existing['id'], array_column($actions['items'], 'id'));
        $features = json_decode($controller->list(new Request(query: ['category'=>'feature']), $this->db)->getContent(), true);
        self::assertSame([$existing['id']], array_column($features['items'], 'id'));

        $associations = (int)$this->db->fetchOne('SELECT COUNT(*) FROM common_action_icon');
        self::assertSame(0, $tester->execute($arguments + ['--apply'=>true]));
        self::assertSame(count($files), (int)$this->db->fetchOne('SELECT COUNT(*) FROM reference_icon'));
        self::assertSame($associations, (int)$this->db->fetchOne('SELECT COUNT(*) FROM common_action_icon'));
        foreach ($files as $file) self::assertFileExists($directory.'/'.$file);

        file_put_contents($directory.'/dash.webp', 'not an image');
        $this->expectException(\InvalidArgumentException::class);
        $tester->execute($arguments + ['--apply'=>true]);
    }

    public function testCommonActionGrantConfigurationsPersistAndReachTheCharacterProfile(): void
    {
        $service = new \App\Service\CustomReferenceFeatureService($this->db);
        $grant = ['action'=>'dash', 'section'=>'bonus', 'cost'=>0, 'condition'=>'', 'effect'=>''];
        $configuration = ['hideParent'=>true, 'grants'=>[$grant]];
        $created = $service->saveEditor(null, ['slug'=>'fixture-grants','name'=>'Fixture', 'commonActionGrants'=>$configuration], $this->admin, true);
        self::assertSame($configuration, $created['commonActionGrants']);
        self::assertSame($configuration, $service->saveEditor($created['id'], ['name'=>'Renamed'], $this->admin, true)['commonActionGrants']);
        $entity = $this->em->find(\App\Entity\CharacterFeatureDefinition::class, $created['id']);
        $class = new \App\Entity\CharacterClass('fixture-grants','Fixture',8,3);
        $this->em->persist($class); $this->em->flush();
        $view = (new \ReflectionMethod(\App\Service\CharacterProfileSerializer::class, 'serializeFeature'))
            ->invoke($this->service(\App\Service\CharacterProfileSerializer::class), \App\Entity\CharacterFeatureRule::forClass($entity,$class,1));
        self::assertSame($configuration, $view['commonActionGrants']);
        try {
            $service->saveEditor($created['id'], ['commonActionGrants'=>['hideParent'=>true,'grants'=>[array_replace($grant,['cost'=>1])]]], $this->admin, true);
            self::fail('Paid action accepted without a counter');
        } catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        self::assertNull($service->saveEditor($created['id'], ['commonActionGrants'=>null], $this->admin, true)['commonActionGrants']);
        $private = $service->create(['name'=>'Private grant','commonActionGrants'=>$configuration], $this->gm);
        self::assertSame($configuration, $private['commonActionGrants']);
        self::assertNull($service->patch($private['id'], ['commonActionGrants'=>null], $this->gm)['commonActionGrants']);

        $catalogue = $this->service(\App\Service\CustomReferenceCatalogueService::class);
        $feat = $catalogue->saveEditor('feats', null, ['slug'=>'fixture-feat-grants','name'=>'Feat'], $this->admin, true);
        $featEntity = $this->em->find(\App\Entity\Feat::class, $feat['id']);
        $this->em->persist(\App\Entity\CharacterFeatureRule::forFeat($entity, $featEntity));
        $this->em->flush();
        $featConfiguration = ['hideParent'=>false, 'grants'=>[$grant]];
        self::assertSame($featConfiguration, $catalogue->saveEditor('feats', $feat['id'], ['commonActionGrants'=>$featConfiguration], $this->admin, true)['commonActionGrants']);
        $campaign = new \App\Entity\Campaign($this->gm, 'grant-campaign', 'Fixture');
        $character = new \App\Entity\Character($campaign, 'grant-character', 'Fixture', \App\Entity\Character::TYPE_PLAYER);
        $view = (new \ReflectionMethod(\App\Service\CharacterProfileSerializer::class, 'serializeFeat'))
            ->invoke($this->service(\App\Service\CharacterProfileSerializer::class), new \App\Entity\CharacterFeat($character, $featEntity));
        self::assertSame($featConfiguration, $view['commonActionGrants']);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
        $service->saveEditor($created['id'], ['commonActionGrants'=>$configuration], $this->gm, false);
    }

    public function testFeatureIconsPreservePermissionsAssociationsAndDeletionGuard(): void
    {
        $this->db->executeStatement('ALTER TABLE character_feature_definition DROP COLUMN icon_id CASCADE');
        require_once __DIR__.'/../../migrations/Version20261214130000.php';
        $migration = new \DoctrineMigrations\Version20261214130000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        $icon = $this->import()[1]['item'];
        $service = new \App\Service\CustomReferenceFeatureService($this->db);
        $feature = $service->saveEditor(null, ['slug'=>'fixture-icon','name'=>'Fixture','iconId'=>$icon['id']], $this->admin, true);
        self::assertSame($icon['url'], $feature['iconUrl']);
        self::assertSame($icon['id'], $service->saveEditor($feature['id'], ['name'=>'Renamed'], $this->admin, true)['iconId']);
        try { $service->saveEditor($feature['id'], ['iconId'=>null], $this->gm, false); self::fail('Official edit accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {}
        foreach ([-1, '1', 999999] as $bad) {
            try { $service->saveEditor($feature['id'], ['iconId'=>$bad], $this->admin, true); self::fail('Invalid icon accepted'); }
            catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        }
        $private = $service->create(['name'=>'Private feature','iconId'=>$icon['id']], $this->gm);
        self::assertSame($icon['id'], $service->patch($private['id'], ['name'=>'Private renamed'], $this->gm)['iconId']);
        $usage = (new ReferenceIconLibrary($this->db))->usages($icon['id'], $this->admin);
        self::assertSame(2, $usage['total']); self::assertSame(1, $usage['hiddenCount']);
        self::assertSame('feature', $usage['items'][0]['type']);
        self::assertStringNotContainsString('Private', json_encode($usage));
        $this->db->beginTransaction();
        self::assertSame(409, $this->service(ReferenceIconController::class)->delete($icon['id'], $this->db)->getStatusCode());
        $this->db->rollBack();
        $entity = $this->em->find(\App\Entity\CharacterFeatureDefinition::class, $feature['id']);
        self::assertSame($icon['id'], $entity->getIcon()->getId());
        $serializer = $this->service(\App\Service\CharacterProfileSerializer::class);
        $method = new \ReflectionMethod($serializer, 'serializeFeature');
        $class = new \App\Entity\CharacterClass('fixture','Fixture',8,3);
        $this->em->persist($class); $this->em->flush();
        $rule = \App\Entity\CharacterFeatureRule::forClass($entity, $class, 1);
        $view = $method->invoke($serializer, $rule, (new ReferenceIconLibrary($this->db))->many([$icon['id']]));
        self::assertSame($icon['url'], $view['iconUrl']);
        self::assertNull($service->saveEditor($feature['id'], ['iconId'=>null], $this->admin, true)['iconId']);
    }

    public function testFeatIconsAllowVisualEditsOnUsedFeatsAndProtectPrivateUsages(): void
    {
        $this->db->executeStatement('ALTER TABLE feat DROP COLUMN icon_id CASCADE');
        require_once __DIR__.'/../../migrations/Version20261217210000.php';
        $migration = new \DoctrineMigrations\Version20261217210000($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());

        $icon = $this->import()[1]['item'];
        $service = $this->service(\App\Service\CustomReferenceCatalogueService::class);
        $official = $service->saveEditor('feats', null, ['slug'=>'fixture-feat-icon','name'=>'Fixture feat','iconId'=>$icon['id']], $this->admin, true);
        self::assertSame($icon['url'], $official['iconUrl']);
        self::assertSame($icon['name'], $official['iconName']);
        $feat = $this->em->find(\App\Entity\Feat::class, $official['id']);
        $feature = new \App\Entity\CharacterFeatureDefinition('fixture-feat-rule', 'Fixture rule');
        $this->em->persist($feature);
        $this->em->persist(\App\Entity\CharacterFeatureRule::forFeat($feature, $feat));
        $this->em->flush();

        self::assertSame($icon['id'], $service->saveEditor('feats', $official['id'], ['name'=>'Renamed feat'], $this->admin, true)['iconId']);
        $cleared = $service->saveEditor('feats', $official['id'], ['iconId'=>null], $this->admin, true);
        self::assertNull($cleared['iconId']);
        self::assertSame(ReferenceIconLibrary::GENERIC_URL, $cleared['iconUrl']);
        $service->saveEditor('feats', $official['id'], ['iconId'=>$icon['id']], $this->admin, true);
        $listed = $service->editorList('feats', $this->admin, true)['feats'][0];
        self::assertSame($icon['url'], $listed['iconUrl']);
        $choices = \App\Service\ReferenceVisibility::choices($this->em, \App\Entity\Feat::class, null);
        self::assertSame($icon['id'], $choices[0]->getIcon()->getId());

        $private = $service->saveEditor('feats', null, ['slug'=>'private-feat-icon','name'=>'Secret feat','iconId'=>$icon['id']], $this->gm, false);
        self::assertSame($icon['id'], $service->saveEditor('feats', $private['id'], ['name'=>'Secret renamed'], $this->gm, false)['iconId']);
        $library = new ReferenceIconLibrary($this->db);
        $usage = $library->usages($icon['id'], $this->admin);
        self::assertSame(2, $usage['total']);
        self::assertSame(1, $usage['hiddenCount']);
        self::assertSame('feat', $usage['items'][0]['type']);
        self::assertStringNotContainsString('Secret', json_encode($usage));
        self::assertSame(0, $library->usages($icon['id'], $this->gm)['hiddenCount']);

        $campaign = new \App\Entity\Campaign($this->gm, 'fixture-campaign', 'Fixture');
        $character = new \App\Entity\Character($campaign, 'fixture-character', 'Fixture', \App\Entity\Character::TYPE_PLAYER);
        $owned = new \App\Entity\CharacterFeat($character, $feat);
        $serializer = $this->service(\App\Service\CharacterProfileSerializer::class);
        $method = new \ReflectionMethod($serializer, 'serializeFeat');
        $view = $method->invoke($serializer, $owned, $library->many([$icon['id']]));
        self::assertSame($icon['url'], $view['iconUrl']);

        $this->db->beginTransaction();
        self::assertSame(409, $this->service(ReferenceIconController::class)->delete($icon['id'], $this->db)->getStatusCode());
        $this->db->rollBack();
        // An editorial icon change must not unlock a feat's mechanics.
        $this->expectException(\Symfony\Component\HttpKernel\Exception\ConflictHttpException::class);
        $service->saveEditor('feats', $official['id'], ['repeatable'=>true], $this->admin, true);
    }

    public function testFeatIconRejectsUnknownReference(): void
    {
        $service = $this->service(\App\Service\CustomReferenceCatalogueService::class);
        $feat = $service->saveEditor('feats', null, ['slug'=>'fixture-feat','name'=>'Fixture'], $this->gm, false);
        self::assertSame(ReferenceIconLibrary::GENERIC_URL, $feat['iconUrl']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
        $service->saveEditor('feats', $feat['id'], ['iconId'=>999999], $this->gm, false);
    }

    public function testGmCannotChangeAnOfficialFeatIcon(): void
    {
        $service = $this->service(\App\Service\CustomReferenceCatalogueService::class);
        $feat = $service->saveEditor('feats', null, ['slug'=>'official-feat','name'=>'Official'], $this->admin, true);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
        $service->saveEditor('feats', $feat['id'], ['iconId'=>null], $this->gm, false);
    }

    public function testFeatureManifestImportIsDryByDefaultDeduplicatedAndPreservesManualAssociations(): void
    {
        foreach (['fixture-one','fixture-two'] as $slug) $this->em->persist(new \App\Entity\CharacterFeatureDefinition($slug, $slug));
        $this->em->flush();
        $file = $this->file(); $path = $file->getPathname(); $hash = hash_file('sha256', $path);
        $manifest = $this->root.'/manifest.json';
        $rows = array_map(fn ($slug) => ['featureSlug'=>$slug,'file'=>basename($path),'sha256'=>$hash], ['fixture-one','fixture-two']);
        file_put_contents($manifest, json_encode($rows));
        $tester = new \Symfony\Component\Console\Tester\CommandTester(new \App\Command\ImportFeatureIconsCommand($this->db, new MediaStorageService($this->root)));
        self::assertSame(0, $tester->execute(['manifest'=>$manifest]));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM reference_icon'));
        self::assertSame(0, $tester->execute(['manifest'=>$manifest,'--apply'=>true]));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM reference_icon'));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(DISTINCT icon_id) FROM character_feature_definition'));
        self::assertFileExists($path);
        $manual = $this->import('jpg')[1]['item']['id'];
        $this->db->executeStatement("UPDATE character_feature_definition SET icon_id=? WHERE slug='fixture-one'", [$manual]);
        $tester->execute(['manifest'=>$manifest,'--apply'=>true]);
        self::assertSame($manual, (int)$this->db->fetchOne("SELECT icon_id FROM character_feature_definition WHERE slug='fixture-one'"));
        $rows[1]['sha256'] = str_repeat('0',64); file_put_contents($manifest, json_encode($rows));
        $this->expectException(\InvalidArgumentException::class);
        $tester->execute(['manifest'=>$manifest,'--apply'=>true]);
    }

    public function testImportDeduplicatesAndUsesPersistentStorageWithSearch(): void
    {
        $this->login($this->gm);
        [$status, $first] = $this->import(); self::assertSame(201, $status); self::assertFalse($first['duplicate']);
        [$status, $second] = $this->import(name: 'Autre nom'); self::assertSame(200, $status); self::assertTrue($second['duplicate']); self::assertSame($first['item'], $second['item']);
        $filename = basename($first['item']['url']);
        self::assertFileExists($this->root.'/var/media/icons/'.$filename);
        self::assertSame(1, count(glob($this->root.'/var/media/icons/*')));
        foreach (['jpg', 'webp'] as $format) self::assertSame(201, $this->import($format)[0]);
        $controller = $this->service(ReferenceIconController::class);
        $list = json_decode($controller->list(new Request(['q'=>'PROTECTION', 'category'=>'spell']), $this->db)->getContent(), true);
        self::assertCount(3, $list['items']); self::assertTrue($list['canUpload']);
        self::assertCount(0, json_decode($controller->list(new Request(['category'=>'other']), $this->db)->getContent(), true)['items']);
        self::assertSame(422, $controller->list(new Request(['category'=>'unknown']), $this->db)->getStatusCode());
        self::assertSame('nosniff', $controller->image($filename, $this->db, new MediaStorageService($this->root))->headers->get('X-Content-Type-Options'));
    }

    public function testInvalidImagesAndAnonymousUploadAreRejected(): void
    {
        $controller = $this->service(ReferenceIconController::class); $storage = new MediaStorageService($this->root);
        $badPath = $this->root.'/invalid'; file_put_contents($badPath, '<svg onload="alert(1)"></svg>');
        $largePath = $this->root.'/large'; file_put_contents($largePath, str_repeat('x', 2 * 1024 * 1024 + 1));
        foreach ([$this->file('gif'), $this->file('png',1025), new UploadedFile($badPath,'fake.png',test:true), new UploadedFile($largePath,'large.png',test:true)] as $file) {
            self::assertSame(422, $controller->upload(new Request(request:['name'=>'Test','category'=>'other'],files:['file'=>$file]),$this->db,$storage)->getStatusCode());
        }
        $this->login(null);
        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $controller->upload(new Request(),$this->db,$storage);
    }

    public function testLibraryMetadataPaginationAndAdministrationPermissions(): void
    {
        $controller=$this->service(ReferenceIconController::class);
        $icon=$this->import()[1]['item'];
        $before=$this->db->fetchAssociative('SELECT filename,sha256 FROM reference_icon WHERE id=?',[$icon['id']]);
        $updated=json_decode($controller->update($icon['id'],$this->request(['name'=>' Renommée ','category'=>'other']),$this->db)->getContent(),true)['item'];
        self::assertSame('Renommée',$updated['name']);self::assertSame('other',$updated['category']);
        self::assertSame($before,$this->db->fetchAssociative('SELECT filename,sha256 FROM reference_icon WHERE id=?',[$icon['id']]));
        foreach ([['name'=>'','category'=>'spell'],['name'=>'Test','category'=>'bad'],['name'=>str_repeat('x',151),'category'=>'spell'],['name'=>'Test','category'=>'spell','filename'=>'other.png']] as $invalid) {
            self::assertSame(422,$controller->update($icon['id'],$this->request($invalid),$this->db)->getStatusCode());
        }
        for($i=0;$i<61;$i++){
            $hash=hash('sha256','page-'.$i);
            $this->db->insert('reference_icon',['name'=>'Page '.$i,'category'=>'spell','filename'=>$hash.'.png','sha256'=>$hash]);
        }
        $first=json_decode($controller->list(new Request(['q'=>'PAGE','category'=>'spell']),$this->db)->getContent(),true);
        self::assertSame(61,$first['total']);self::assertCount(60,$first['items']);self::assertTrue($first['hasMore']);self::assertTrue($first['canManage']);
        $last=json_decode($controller->list(new Request(['q'=>'PAGE','category'=>'spell','page'=>2]),$this->db)->getContent(),true);
        self::assertCount(1,$last['items']);self::assertFalse($last['hasMore']);self::assertSame(61,$last['total']);
        $this->login($this->gm);
        self::assertFalse(json_decode($controller->list(new Request(),$this->db)->getContent(),true)['canManage']);
        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $controller->update($icon['id'],$this->request(['name'=>'Forbidden','category'=>'spell']),$this->db);
    }

    public function testLibraryUsesIncludeInheritedAndHistoricalEffectsWithoutDisclosingPrivateContent(): void
    {
        $icon=$this->import()[1]['item'];$id=$icon['id'];$spell=$this->spell();
        (new SpellCatalogue($this->db))->patch($spell->getId(),['iconId'=>$id],$this->admin,true);
        $private=SpellDefinition::forOwner($this->gm,'private-icon-use','Private spell name',1,SpellSchool::Abjuration,'1 action','Self','1 minute','Private');
        $this->em->persist($private);$this->em->flush();
        (new SpellCatalogue($this->db))->patch($private->getId(),['iconId'=>$id],$this->gm);
        $effects=$this->service(TemporaryEffectLibraryController::class);
        $draft=json_decode($effects->create('official',$this->request(['name'=>'Historical effect']),$this->db)->getContent(),true);
        $this->db->executeStatement('UPDATE temporary_effect_definition SET spell_id=? WHERE effect_key=?',[$spell->getId(),$draft['key']]);
        $this->db->executeStatement('INSERT INTO temporary_effect_definition (effect_key,version,payload,enabled) VALUES (?,2,CAST(? AS jsonb),false)',[$draft['key'],json_encode([...$draft['definition'],'version'=>2])]);
        $controller=$this->service(ReferenceIconController::class);$icons=new ReferenceIconLibrary($this->db);
        $usage=json_decode($controller->usages($id,$this->db,$icons)->getContent(),true);
        self::assertSame(3,$usage['total']);self::assertSame(1,$usage['hiddenCount']);self::assertCount(2,$usage['items']);
        self::assertStringNotContainsString('Private spell name',json_encode($usage));
        self::assertTrue($usage['items'][1]['inherited']);self::assertSame([1],$usage['items'][1]['versions']);
        $effects->saveIcon('official',$draft['key'],$this->request(['iconId'=>$id,'expectedIconId'=>null,'expectedVersion'=>2]),$this->db,$icons);
        $usage=$icons->usages($id,$this->admin);self::assertFalse($usage['items'][1]['inherited']);self::assertSame([2,1],$usage['items'][1]['versions']);
        $this->login($this->gm);$usage=json_decode($controller->usages($id,$this->db,$icons)->getContent(),true);
        self::assertSame(0,$usage['hiddenCount']);self::assertCount(3,$usage['items']);
        $this->login(null);$this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $controller->usages($id,$this->db,$icons);
    }

    private function spell(): SpellDefinition
    {
        $spell = (new SpellDefinition('icon-spell', 'Icon spell', 1, SpellSchool::Abjuration, '1 action', 'Self', '1 minute', 'Unchanged mechanics'))->setImportKey('fixture:icon');
        $this->em->persist($spell); $this->em->flush(); return $spell;
    }

    public function testReadDeleteAndEffectOwnershipPermissions(): void
    {
        $controller=$this->service(ReferenceIconController::class);
        $id=$this->import()[1]['item']['id'];
        $this->login($this->gm);
        try {$controller->delete($id,$this->db);self::fail('GM deleted a shared icon');}
        catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {}
        $effects=$this->service(TemporaryEffectLibraryController::class);
        $draft=json_decode($effects->create('custom',$this->request(['name'=>'Private effect']),$this->db)->getContent(),true);
        $icons=new ReferenceIconLibrary($this->db);
        try {$effects->saveIcon('custom',$draft['key'],$this->request(['iconId'=>999999,'expectedIconId'=>null,'expectedVersion'=>1]),$this->db,$icons);self::fail('Invalid effect icon accepted');}
        catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        $this->login($this->admin);
        try {$effects->saveIcon('custom',$draft['key'],$this->request(['iconId'=>$id,'expectedIconId'=>null,'expectedVersion'=>1]),$this->db,$icons);self::fail('Another owner edited an effect');}
        catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {}
        $this->login(null);
        foreach ([fn()=>$controller->list(new Request(),$this->db)] as $operation) {
            try {$operation();self::fail('Anonymous read allowed');}
            catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {}
        }
        $filename = $this->db->fetchOne('SELECT filename FROM reference_icon WHERE id=?', [$id]);
        self::assertSame(200, $controller->image($filename, $this->db, new MediaStorageService($this->root))->getStatusCode());
        $this->login($this->gm);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $controller->image('../outside.png',$this->db,new MediaStorageService($this->root));
    }

    public function testSpellAssociationsValidateReferencesAndPreservePermissions(): void
    {
        $spell = $this->spell(); $id = $this->import()[1]['item']['id']; $catalogue = new SpellCatalogue($this->db);
        self::assertNull($catalogue->get($spell->getId(),$this->admin,true)['iconId']);
        $before = $catalogue->get($spell->getId(),$this->admin,true);
        $after = $catalogue->patch($spell->getId(),['iconId'=>$id],$this->admin,true);
        self::assertSame($id,$after['iconId']); self::assertSame($before['description'],$after['description']);
        foreach ([-1, '1', 999999] as $bad) {
            try { $catalogue->patch($spell->getId(),['iconId'=>$bad],$this->admin,true); self::fail('Invalid reference accepted'); }
            catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        }
        try { $catalogue->patch($spell->getId(),['iconId'=>null],$this->gm); self::fail('Official modification allowed'); }
        catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {}
        // FK deletion failure is isolated in a savepoint so the test transaction remains usable.
        $this->db->beginTransaction();
        self::assertSame(409,$this->service(ReferenceIconController::class)->delete($id,$this->db)->getStatusCode());
        $this->db->rollBack();
        self::assertNull($catalogue->patch($spell->getId(),['iconId'=>null],$this->admin,true)['iconId']);
        self::assertSame(200,$this->service(ReferenceIconController::class)->delete($id,$this->db)->getStatusCode());
        $custom = SpellDefinition::forOwner($this->gm,'custom-icon','Custom',1,SpellSchool::Abjuration,'1 action','Self','1 minute','Custom mechanics');
        $this->em->persist($custom);$this->em->flush();
        $new = $this->import()[1]['item']['id'];
        self::assertSame($new,$catalogue->patch($custom->getId(),['iconId'=>$new],$this->gm)['iconId']);
        try {$catalogue->patch($custom->getId(),['iconId'=>null],$this->admin);self::fail('Foreign custom spell allowed');}
        catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {}
    }

    public function testFeatureEffectIconsInheritAcrossVersionsAndRespectOverride(): void
    {
        $icon = $this->import()[1]['item'];
        $own = $this->import('jpg')[1]['item'];
        $service = new \App\Service\CustomReferenceFeatureService($this->db);
        $feature = $service->saveEditor(null, ['slug'=>'fixture-effect-icon','name'=>'Fixture','iconId'=>$icon['id']], $this->admin, true);
        $controller = $this->service(TemporaryEffectLibraryController::class);
        $draft = json_decode($controller->create('official', $this->request(['name'=>'Independent']), $this->db)->getContent(), true);
        $key = $draft['key'];
        foreach ([2,3] as $version) {
            $this->db->executeStatement('INSERT INTO temporary_effect_definition (effect_key,version,feature_id,payload,enabled) VALUES (?,?,?,CAST(? AS jsonb),false)', [$key,$version,$feature['id'],json_encode([...$draft['definition'],'version'=>$version])]);
        }
        $library = new ReferenceIconLibrary($this->db);
        $before = $this->db->fetchAllAssociative('SELECT version,payload,enabled FROM temporary_effect_definition WHERE effect_key=? ORDER BY version', [$key]);
        foreach ([2,3] as $version) {
            $visual = $library->effects([$key])[$key.':'.$version];
            self::assertSame('feature', $visual['iconSource']);
            self::assertSame($icon['url'], $visual['iconUrl']);
        }
        $usage = array_values(array_filter($library->usages($icon['id'], $this->admin)['items'], static fn ($item) => $item['type'] === 'effect'));
        self::assertCount(1, $usage);
        self::assertTrue($usage[0]['inherited']);
        self::assertSame([3,2], $usage[0]['versions']);
        $this->db->executeStatement('UPDATE temporary_effect_definition SET icon_id=? WHERE effect_key=? AND version=1', [$own['id'],$key]);
        self::assertSame('effect', $library->effects([$key])[$key.':2']['iconSource']);
        self::assertSame($own['url'], $library->effects([$key])[$key.':3']['iconUrl']);
        $this->db->executeStatement('UPDATE temporary_effect_definition SET icon_id=NULL WHERE effect_key=? AND version=1', [$key]);
        self::assertSame('feature', $library->effects([$key])[$key.':2']['iconSource']);
        $service->saveEditor($feature['id'], ['iconId'=>null], $this->admin, true);
        self::assertSame('generic', $library->effects([$key])[$key.':3']['iconSource']);
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT version,payload,enabled FROM temporary_effect_definition WHERE effect_key=? ORDER BY version', [$key]));
    }

    public function testEffectOverrideInheritanceRemovalAndVersionsLeavePayloadsUntouched(): void
    {
        $spell=$this->spell(); $spellIcon=$this->import()[1]['item']['id']; $ownIcon=$this->import('jpg')[1]['item']['id'];
        (new SpellCatalogue($this->db))->patch($spell->getId(),['iconId'=>$spellIcon],$this->admin,true);
        $controller=$this->service(TemporaryEffectLibraryController::class); $library=new ReferenceIconLibrary($this->db);
        $draft=json_decode($controller->create('official',$this->request(['name'=>'Independent']),$this->db)->getContent(),true);
        $key=$draft['key'];
        self::assertSame('generic',$library->effects([$key])[$key.':1']['iconSource']);
        // Two versions, the second associated with the spell; visuals do not enter either payload.
        $this->db->executeStatement('INSERT INTO temporary_effect_definition (effect_key,version,spell_id,payload,enabled) VALUES (?,2,?,CAST(? AS jsonb),false)',[$key,$spell->getId(),json_encode([...$draft['definition'],'version'=>2])]);
        $before=$this->db->fetchAllAssociative('SELECT version,payload,enabled FROM temporary_effect_definition WHERE effect_key=? ORDER BY version',[$key]);
        self::assertSame('spell',$library->effects([$key])[$key.':2']['iconSource']);
        $response=$controller->saveIcon('official',$key,$this->request(['iconId'=>$ownIcon,'expectedIconId'=>null,'expectedVersion'=>2]),$this->db,$library);
        self::assertSame('effect',json_decode($response->getContent(),true)['iconSource']);
        self::assertSame($ownIcon,$library->effects([$key])[$key.':1']['iconId']);
        self::assertSame($before,$this->db->fetchAllAssociative('SELECT version,payload,enabled FROM temporary_effect_definition WHERE effect_key=? ORDER BY version',[$key]));
        try {$controller->saveIcon('official',$key,$this->request(['iconId'=>null,'expectedIconId'=>null,'expectedVersion'=>2]),$this->db,$library);self::fail('Stale visual edit accepted');}
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {}
        $this->db->beginTransaction();self::assertSame(409,$this->service(ReferenceIconController::class)->delete($ownIcon,$this->db)->getStatusCode());$this->db->rollBack();
        $response=$controller->saveIcon('official',$key,$this->request(['iconId'=>null,'expectedIconId'=>$ownIcon,'expectedVersion'=>2]),$this->db,$library);
        self::assertSame('spell',json_decode($response->getContent(),true)['iconSource']);
        self::assertSame('generic',$library->effects([$key])[$key.':1']['iconSource']);
        (new SpellCatalogue($this->db))->patch($spell->getId(),['iconId'=>null],$this->admin,true);
        self::assertSame('generic',$library->effects([$key])[$key.':2']['iconSource']);
        $this->login($this->gm);
        $custom=json_decode($controller->create('custom',$this->request(['name'=>'My effect']),$this->db)->getContent(),true);
        self::assertSame(200,$controller->saveIcon('custom',$custom['key'],$this->request(['iconId'=>$ownIcon,'expectedIconId'=>null,'expectedVersion'=>1]),$this->db,$library)->getStatusCode());
        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $controller->saveIcon('official',$key,$this->request(['iconId'=>null,'expectedIconId'=>null,'expectedVersion'=>2]),$this->db,$library);
    }
}
