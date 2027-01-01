<?php

declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterClass, CharacterClassLevel, CharacterFeatureDefinition, CharacterFeatureRule, CharacterFeatureAssignment, User};
use App\Service\{CharacterFeatureChoices, CharacterFeatureResolver, FeatureChoiceReader};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class CharacterFeatureChoicesTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private CharacterFeatureChoices $service;
    private CharacterFeatureResolver $resolver;
    private Character $character;
    private CharacterClass $class;
    private User $owner;
    private array $features = [];

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->em = $container->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($this->em->getMetadataFactory()->getAllMetadata()) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /','/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ','CREATE TEMP SEQUENCE '], $sql));
        }
        require_once dirname(__DIR__,2).'/migrations/Version20261108020000.php';
        foreach (\DoctrineMigrations\Version20261108020000::statements() as $sql) {
            $this->db->executeStatement(preg_replace('/^CREATE TABLE /','CREATE TEMP TABLE ', $sql));
        }
        require_once dirname(__DIR__,2).'/migrations/Version20261215010000.php';
        foreach (\DoctrineMigrations\Version20261215010000::statements() as $sql) {
            $this->db->executeStatement(preg_replace('/^CREATE TABLE /','CREATE TEMP TABLE ', $sql));
        }
        require_once dirname(__DIR__,2).'/migrations/Version20261108030000.php';
        foreach (\DoctrineMigrations\Version20261108030000::statements() as $sql) {
            $this->db->executeStatement(preg_replace('/^CREATE TABLE /','CREATE TEMP TABLE ', $sql));
        }
        foreach (['Version20261022220000','Version20261023001000'] as $version) {
            require_once dirname(__DIR__,2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            $migration = new $class($this->db,new \Psr\Log\NullLogger());
            $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $query) $this->db->executeStatement(preg_replace('/^CREATE TABLE /','CREATE TEMP TABLE ',$query->getStatement()));
        }
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        $this->db->executeStatement('ALTER TABLE feature_spell_grant ADD enabled BOOLEAN DEFAULT TRUE, ADD casting_ability VARCHAR(10), ADD casting_rules JSONB, ADD resource_definition_id INT, ADD managed_resource_id INT');
        \App\Tests\SpellBuildScopeSchema::install($this->db);
        foreach (['character','character_feature_definition','character_feature_rule','character_feature_choice','feature_choice_group','feature_choice_option','feature_choice_grant','feature_spell_grant','character_feature_spell','post_rest_choice_definition','character_post_rest_choice_state','post_rest_choice_icon'] as $table) {
            self::assertSame('t',$this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)',[$table]));
        }
        $this->service = $container->get(CharacterFeatureChoices::class);
        $this->resolver = $container->get(CharacterFeatureResolver::class);
        $this->owner = (new User())->setEmail('choices@example.invalid')->setPassword('unused');
        $campaign = new Campaign($this->owner,'choices','Choices');
        $this->character = new Character($campaign,'hero','Hero',Character::TYPE_PLAYER);
        $this->class = new CharacterClass('fixture-class','Fixture',8,3);
        foreach ([$this->owner,$campaign,$this->character,$this->class] as $entity) $this->em->persist($entity);
        $this->addLevel();
        foreach (['source','a','b','c'] as $slug) {
            $this->features[$slug] = new CharacterFeatureDefinition($slug,strtoupper($slug));
            $this->em->persist($this->features[$slug]);
        }
        $this->em->flush();
        $this->db->insert('feature_choice_group',['key'=>'family','name'=>'Family']);
        foreach (['a','b','c'] as $key) $this->db->insert('feature_choice_option',['key'=>$key,'group_key'=>'family','feature_id'=>$this->features[$key]->getId()]);
        $this->grant('first',1,1);
    }
    protected function tearDown(): void
    {
        while ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->em->clear(); $this->kernel->shutdown();
    }
    private function addLevel(?CharacterClass $class = null): CharacterClassLevel
    {
        $level = new CharacterClassLevel($this->character,$class ?? $this->class,$this->character->getNextLevelPosition());
        $this->character->addClassLevel($level); $this->em->persist($level); $this->em->flush();
        return $level;
    }
    private function grant(string $key,int $level,int $count): void
    {
        $rule = CharacterFeatureRule::forClass($this->features['source'],$this->class,$level);
        $this->em->persist($rule); $this->em->flush();
        $this->db->insert('feature_choice_grant',['key'=>$key,'group_key'=>'family','rule_id'=>$rule->getId(),'choice_count'=>$count]);
    }
    private function save(array $rows): array
    {
        return $this->service->regularize($this->character,$this->owner,$this->service->preview($this->character)['fingerprint'],$rows,'Test repair');
    }
    private function selection(string $option='a',string $grant='first',int $slot=1): array
    {
        return ['grantKey'=>$grant,'optionKey'=>$option,'slot'=>$slot];
    }

    public function testConditionalIconsFollowValidChoicesAndFallBackWithoutMutatingDefinitions(): void
    {
        $library = new \App\Service\ReferenceIconLibrary($this->db);
        $icons = new \App\Service\CharacterFeatureIcons($this->db, $library, $this->resolver, new FeatureChoiceReader($this->em));
        $editor = new \App\Service\FeatureChoiceIconEditor($this->db, $library);
        $this->owner->setRoles(['ROLE_USER', \App\Service\SpellCatalogue::ADMIN_ROLE]);
        $ids = [];
        foreach (['static','conditional','other'] as $name) {
            $ids[$name] = (int)$this->db->fetchOne('INSERT INTO reference_icon(name,category,filename,sha256) VALUES (?,?,?,?) RETURNING id', [$name,'feature',$name.'.png',hash('sha256',$name)]);
        }
        $feature = $this->features['source'];
        $feature->setIcon($this->em->find(\App\Entity\ReferenceIcon::class, $ids['static']));
        $resource = new \App\Entity\TrackableResourceDefinition('fixture-resource', 'Fixture resource', \App\Enum\ResourceRechargeType::LongRest, \App\Enum\ResourceMaximumType::Fixed, 1);
        $this->em->persist($resource);
        $feature->setResourceDefinition($resource);
        $this->em->flush();
        $editor->save($feature->getId(), $this->owner, ['optionKey'=>'a', 'iconId'=>$ids['conditional']]);
        $read = fn () => $icons->resolve($this->character, $this->resolver->resolve($this->character))['source'];
        self::assertSame($ids['static'], $read()['iconId']);
        $this->save([$this->selection()]);
        self::assertSame($ids['conditional'], $read()['iconId']);
        self::assertSame('choice', $read()['iconSource']);
        self::assertSame($ids['static'], $feature->getIcon()->getId());
        self::assertSame($resource, $feature->getResourceDefinition());
        $serializer = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterProfileSerializer::class);
        $dashboard = $serializer->serializeForDashboard($this->character);
        $projectedResource = array_values(array_filter($dashboard['resources'], static fn ($row) => $row['slug'] === 'fixture-resource'))[0];
        self::assertSame($ids['conditional'], $projectedResource['iconId']);
        self::assertSame(1, $projectedResource['maximum']);
        self::assertSame('long-rest', $projectedResource['rechargeType']);
        $method = new \ReflectionMethod($serializer, 'serializeFeature');
        $projectedFeature = $method->invoke($serializer, $this->resolver->resolve($this->character)['source'], [], ['source'=>$read()]);
        self::assertSame($ids['conditional'], $projectedFeature['iconId']);
        self::assertSame('class', $projectedFeature['sourceType']);
        self::assertSame(1, $library->usages($ids['conditional'], $this->owner)['total']);
        $history = $this->db->fetchAllAssociative('SELECT * FROM character_feature_choice');
        $editor->save($feature->getId(), $this->owner, ['optionKey'=>'a', 'iconId'=>$ids['other']]);
        self::assertSame($ids['other'], $read()['iconId']);
        self::assertSame($history, $this->db->fetchAllAssociative('SELECT * FROM character_feature_choice'));
        $editor->save($feature->getId(), $this->owner, ['optionKey'=>'b', 'iconId'=>$ids['conditional']]);
        $this->db->executeStatement("UPDATE feature_choice_grant SET choice_count=2 WHERE key='first'");
        $this->save([$this->selection('b', 'first', 2)]);
        self::assertSame($ids['static'], $read()['iconId'], 'Conflicting active icons fall back deterministically.');
        $editor->save($feature->getId(), $this->owner, ['optionKey'=>'b', 'iconId'=>$ids['other']]);
        self::assertSame($ids['other'], $read()['iconId'], 'Matching active icons are unambiguous.');
        $editor->save($feature->getId(), $this->owner, ['optionKey'=>'b', 'iconId'=>null]);
        $this->db->executeStatement("UPDATE feature_choice_option SET prerequisites=? WHERE key='a'", [json_encode(['features'=>['missing']])]);
        self::assertSame($ids['static'], $read()['iconId']);
        $this->db->executeStatement("UPDATE feature_choice_option SET prerequisites='{}', enabled=false WHERE key='a'");
        self::assertSame($ids['static'], $read()['iconId']);
        $this->db->executeStatement("UPDATE feature_choice_option SET enabled=true WHERE key='a'");
        self::assertSame($ids['other'], $read()['iconId']);
        $this->db->executeStatement("UPDATE feature_choice_grant SET enabled=false WHERE key='first'");
        self::assertSame($ids['static'], $read()['iconId']);
        $this->db->executeStatement("UPDATE feature_choice_grant SET enabled=true WHERE key='first'");
        $otherOwner = (new User())->setEmail('icons-other@example.invalid')->setPassword('unused');
        $this->em->persist($otherOwner); $this->em->flush();
        $this->db->update('feature_choice_group', ['owner_id'=>$otherOwner->getId()], ['key'=>'family']);
        self::assertSame($ids['static'], $read()['iconId'], 'Inaccessible choices cannot select an icon.');
        self::assertSame([], $editor->get($feature->getId(), $this->owner)['options']);
        $this->db->update('feature_choice_group', ['owner_id'=>null], ['key'=>'family']);
        $this->db->executeStatement('UPDATE character_feature_choice SET active=false');
        self::assertSame($ids['static'], $read()['iconId']);
        $feature->setIcon(null);
        self::assertSame(\App\Service\ReferenceIconLibrary::GENERIC_URL, $read()['iconUrl']);
        $editor->save($feature->getId(), $this->owner, ['optionKey'=>'a','iconId'=>null]);
        self::assertSame([], $editor->get($feature->getId(), $this->owner)['mappings']);
    }

    public function testPostRestIconsAreIndependentOfProgressionOptionsAndFollowConfirmedState(): void
    {
        $library = new \App\Service\ReferenceIconLibrary($this->db);
        $icons = new \App\Service\CharacterFeatureIcons($this->db, $library, $this->resolver, new FeatureChoiceReader($this->em));
        $editor = new \App\Service\FeatureChoiceIconEditor($this->db, $library);
        $feature = $this->features['source'];
        $definition = new \App\Entity\PostRestChoiceDefinition('season-fixture', $feature, 'Saison', [
            ['key'=>'a','label'=>'Printemps'], ['key'=>'b','label'=>'Hiver'],
        ]);
        $other = new \App\Entity\PostRestChoiceDefinition('other-fixture', $this->features['b'], 'Autre', [
            ['key'=>'a','label'=>'A'], ['key'=>'b','label'=>'B'],
        ]);
        $resource = new \App\Entity\TrackableResourceDefinition('rest-icon-resource', 'Fixture resource', \App\Enum\ResourceRechargeType::LongRest, \App\Enum\ResourceMaximumType::Fixed, 1);
        $feature->setResourceDefinition($resource);
        foreach ([$definition, $other, $resource] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $ids = [];
        foreach (['static','spring','winter'] as $name) {
            $ids[$name] = (int)$this->db->fetchOne('INSERT INTO reference_icon(name,category,filename,sha256) VALUES (?,?,?,?) RETURNING id', [$name,'feature',$name.'.png',hash('sha256',$name)]);
        }
        $feature->setIcon($this->em->find(\App\Entity\ReferenceIcon::class, $ids['static']));
        $this->em->flush();

        $payload = ['choiceKey'=>'season-fixture','optionKey'=>'a','iconId'=>$ids['spring']];
        try {
            $editor->save($feature->getId(), $this->owner, $payload);
            self::fail('Official changes require an administrator.');
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {}
        $this->owner->setRoles(['ROLE_USER', \App\Service\SpellCatalogue::ADMIN_ROLE]);
        foreach ([['choiceKey'=>'other-fixture'], ['optionKey'=>'unknown'], ['iconId'=>0]] as $bad) {
            try { $editor->save($feature->getId(), $this->owner, array_replace($payload, $bad)); self::fail('Invalid association accepted.'); }
            catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        }
        $view = $editor->save($feature->getId(), $this->owner, $payload);
        self::assertSame($ids['spring'], $view['postRestGroups'][0]['options'][0]['iconId']);
        self::assertNull($view['postRestGroups'][0]['options'][1]['iconId']);
        self::assertSame([], $view['mappings']);
        $editor->save($feature->getId(), $this->owner, array_replace($payload, ['optionKey'=>'b','iconId'=>$ids['winter']]));
        self::assertSame(1, $library->usages($ids['spring'], $this->owner)['total']);
        try {
            $this->db->transactional(fn () => $this->db->delete('reference_icon', ['id'=>$ids['spring']]));
            self::fail('An in-use post-rest icon must not be deleted.');
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) {}

        $read = fn () => $icons->resolve($this->character, $this->resolver->resolve($this->character))['source'];
        $service = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterPostRestChoices::class);
        self::assertSame($ids['static'], $read()['iconId']);
        $service->afterLongRest($this->character);
        $this->em->flush();
        $window = $service->view($this->character);
        self::assertSame('/api/reference/icons/image/spring.png', $window['states'][0]['options'][0]['iconUrl']);
        self::assertNull($window['states'][0]['selected']);
        self::assertSame($ids['static'], $read()['iconId']);
        $service->confirm($this->character, $window['token'], [['key'=>'season-fixture','optionKey'=>'a']], []);
        $this->em->flush();
        self::assertSame($ids['spring'], $read()['iconId']);
        self::assertSame('choice', $read()['iconSource']);
        $serializer = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterProfileSerializer::class);
        $projected = array_values(array_filter($serializer->serializeForDashboard($this->character)['resources'], static fn ($row) => $row['slug'] === 'rest-icon-resource'))[0];
        self::assertSame($ids['spring'], $projected['iconId']);
        self::assertSame(1, $projected['maximum']);

        // An unrelated level-up option with the same key remains an independent mapping.
        $editor->save($feature->getId(), $this->owner, ['optionKey'=>'a','iconId'=>$ids['winter']]);
        $this->save([$this->selection()]);
        self::assertSame($ids['static'], $read()['iconId'], 'Conflicting mappings fall back to the static icon.');
        $editor->save($feature->getId(), $this->owner, ['optionKey'=>'a','iconId'=>null]);
        $service->afterLongRest($this->character);
        $this->em->flush();
        $window = $service->view($this->character);
        self::assertSame('a', $window['states'][0]['selected']);
        self::assertSame($ids['spring'], $read()['iconId']);
        $service->confirm($this->character, $window['token'], [['key'=>'season-fixture','optionKey'=>'b']], []);
        $this->em->flush();
        self::assertSame($ids['winter'], $read()['iconId']);
        $editor->save($feature->getId(), $this->owner, array_replace($payload, ['optionKey'=>'b','iconId'=>null]));
        self::assertSame($ids['static'], $read()['iconId']);
        self::assertSame('b', $service->view($this->character)['states'][0]['selected']);
        self::assertSame($ids['static'], $feature->getIcon()->getId());
        self::assertSame(0, $library->usages($ids['winter'], $this->owner)['total']);
    }

    public function testPostRestDescriptionsFollowConfirmedChoiceAndTotalLevelWithoutAnIcon(): void
    {
        $library = new \App\Service\ReferenceIconLibrary($this->db);
        $editor = new \App\Service\FeatureChoiceIconEditor($this->db, $library);
        $presenter = new \App\Service\CharacterFeatureIcons($this->db, $library, $this->resolver, new FeatureChoiceReader($this->em));
        $feature = $this->features['source'];
        $feature->setDescription('Téléportation de base.');
        $resource = new \App\Entity\TrackableResourceDefinition('rest-description-resource', 'Fixture resource', \App\Enum\ResourceRechargeType::LongRest, \App\Enum\ResourceMaximumType::ProficiencyBonus, 0);
        $feature->setResourceDefinition($resource);
        $definition = new \App\Entity\PostRestChoiceDefinition('season-description-fixture', $feature, 'Saison', [
            ['key'=>'a','label'=>'Printemps','description'=>'Effet printanier.','minimumCharacterLevel'=>3],
            ['key'=>'b','label'=>'Hiver','description'=>'Effet hivernal.','minimumCharacterLevel'=>3],
        ]);
        foreach ([$resource,$definition] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $service = $container->get(\App\Service\CharacterPostRestChoices::class);
        $serializer = $container->get(\App\Service\CharacterProfileSerializer::class);
        $serializeFeature = new \ReflectionMethod($serializer, 'serializeFeature');
        $read = function () use ($presenter, $serializeFeature, $serializer): array {
            $rules = $this->resolver->resolve($this->character);
            $resolved = $presenter->resolve($this->character, $rules);
            $feature = $serializeFeature->invoke($serializer, $rules['source'], [], $resolved);
            $resource = array_values(array_filter($serializer->serializeForDashboard($this->character)['resources'],
                static fn ($row) => $row['slug'] === 'rest-description-resource'))[0];
            return [$feature, $resource];
        };
        $body = ['choiceKey'=>'season-description-fixture','optionKey'=>'b','description'=>'Texte édité.','minimumCharacterLevel'=>3];
        try { $editor->save($feature->getId(), $this->owner, $body); self::fail('Official changes require an administrator.'); }
        catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {}
        $this->owner->setRoles(['ROLE_USER',\App\Service\SpellCatalogue::ADMIN_ROLE]);
        foreach ([['choiceKey'=>'missing'], ['optionKey'=>'missing'], ['minimumCharacterLevel'=>0], ['minimumCharacterLevel'=>21],
            ['minimumCharacterLevel'=>'3'], ['iconId'=>null], ['description'=>str_repeat('x',4001)]] as $bad) {
            try { $editor->save($feature->getId(), $this->owner, array_replace($body, $bad)); self::fail('Invalid presentation accepted.'); }
            catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) {}
        }
        $view = $editor->save($feature->getId(), $this->owner, $body);
        self::assertSame('Texte édité.', $view['postRestGroups'][0]['options'][1]['description']);
        self::assertNull($view['postRestGroups'][0]['options'][1]['iconId']);
        self::assertSame('Effet printanier.', $view['postRestGroups'][0]['options'][0]['description']);
        $this->em->refresh($definition);

        self::assertSame('Téléportation de base.', $read()[0]['description']);
        $service->afterLongRest($this->character);
        $this->em->flush();
        $window = $service->view($this->character);
        self::assertFalse($window['states'][0]['options'][1]['descriptionUnlocked']);
        self::assertSame('Texte édité.', $window['states'][0]['options'][1]['description']);
        $service->confirm($this->character, $window['token'], [['key'=>'season-description-fixture','optionKey'=>'b']], []);
        $this->em->flush();
        [$projectedFeature, $projectedResource] = $read();
        self::assertSame('Téléportation de base.', $projectedFeature['description']);
        self::assertSame('Téléportation de base.', $projectedResource['description']);
        self::assertSame(2, $projectedResource['maximum']);
        $otherClass = new CharacterClass('fixture-secondary-class', 'Secondary', 8, 3);
        $this->em->persist($otherClass);
        $this->em->flush();
        $this->addLevel($otherClass);
        self::assertSame('Téléportation de base.', $read()[0]['description']);
        $this->addLevel($otherClass);
        self::assertSame(1, $this->character->getLevelInClass($this->class));
        self::assertTrue($service->view($this->character)['states'][0]['options'][1]['descriptionUnlocked']);
        $expected = "Téléportation de base.\n\nHiver — Texte édité.";
        [$projectedFeature, $projectedResource] = $read();
        self::assertSame($expected, $projectedFeature['description']);
        self::assertSame($expected, $projectedResource['description']);
        self::assertSame(2, $projectedResource['maximum']);
        self::assertSame(\App\Service\ReferenceIconLibrary::GENERIC_URL, $projectedFeature['iconUrl']);
        self::assertArrayNotHasKey('descriptionAppendix', $projectedFeature);

        $service->afterLongRest($this->character);
        $this->em->flush();
        $window = $service->view($this->character);
        self::assertSame('b', $window['states'][0]['selected']);
        self::assertSame($expected, $read()[0]['description']);
        $service->confirm($this->character, $window['token'], [['key'=>'season-description-fixture','optionKey'=>'a']], []);
        $this->em->flush();
        self::assertSame("Téléportation de base.\n\nPrintemps — Effet printanier.", $read()[0]['description']);
        self::assertSame('Téléportation de base.', $feature->getDescription());
        self::assertNull($resource->getDescription());
        $resource->setDescription('Réserve dédiée.');
        $this->em->flush();
        self::assertSame("Réserve dédiée.\n\nPrintemps — Effet printanier.", $read()[1]['description']);
        $shared = $this->features['c'];
        $shared->setResourceDefinition($resource);
        $this->em->persist(CharacterFeatureRule::forClass($shared, $this->class, 1));
        $this->em->flush();
        self::assertSame('Réserve dédiée.', $read()[1]['description']);

        // Remove the descriptive supplement without altering the selected state.
        $editor->save($feature->getId(), $this->owner, array_replace($body, ['optionKey'=>'a','description'=>'']));
        $this->em->refresh($definition);
        self::assertSame('Téléportation de base.', $read()[0]['description']);
        self::assertSame('a', $service->summary($this->character)['states'][0]['optionKey']);
    }

    public function testConditionalIconOptionsExposeStableGroupKeysForHomonymousGroups(): void
    {
        $editor = new \App\Service\FeatureChoiceIconEditor($this->db, new \App\Service\ReferenceIconLibrary($this->db));
        $this->db->insert('feature_choice_group', ['key'=>'second-family', 'name'=>'Family']);
        $this->db->update('feature_choice_option', ['group_key'=>'second-family'], ['key'=>'c']);
        $view = $editor->get($this->features['source']->getId(), $this->owner);
        $options = array_column($view['options'], null, 'key');
        self::assertSame(['key'=>'a', 'name'=>'A', 'groupName'=>'Family', 'groupKey'=>'family'], $options['a']);
        self::assertSame('Family', $options['c']['groupName']);
        self::assertSame('second-family', $options['c']['groupKey']);
        self::assertSame([], $view['mappings']);
    }

    public function testConditionalIconConfigurationRejectsUnknownOptionsAndOfficialWritesByNonAdmin(): void
    {
        $editor = new \App\Service\FeatureChoiceIconEditor($this->db, new \App\Service\ReferenceIconLibrary($this->db));
        try {
            $editor->save($this->features['source']->getId(), $this->owner, ['optionKey'=>'a','iconId'=>null]);
            self::fail('Official changes require an administrator.');
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {}
        $this->owner->setRoles([\App\Service\SpellCatalogue::ADMIN_ROLE]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
        $editor->save($this->features['source']->getId(), $this->owner, ['optionKey'=>'missing-production-option','iconId'=>null]);
    }
    private function catalogue(bool $apply = true): \App\Service\Catalogue\FeatureChoiceCatalogue
    {
        $catalogue = new \App\Service\Catalogue\FeatureChoiceCatalogue($this->db, dirname(__DIR__, 2));
        $this->em->persist(new \App\Entity\TrackableResourceDefinition('sorcery-points','Sorcery points',\App\Enum\ResourceRechargeType::LongRest,\App\Enum\ResourceMaximumType::Fixed,20));
        $this->em->flush();
        foreach ($catalogue->load()['grants'] as $grant) {
            $class = $this->em->getRepository(CharacterClass::class)->findOneBy(['slug'=>$grant['class']]);
            if (!$class) { $class = new CharacterClass($grant['class'], $grant['class'], 8, 3); $this->em->persist($class); $this->em->flush(); }
            if ($grant['subclass'] && !$this->em->getRepository(\App\Entity\CharacterSubclass::class)->findOneBy(['slug'=>$grant['subclass']])) {
                $this->em->persist(new \App\Entity\CharacterSubclass($class, $grant['subclass'], $grant['subclass']));
            }
            if (!$this->em->getRepository(CharacterFeatureDefinition::class)->findOneBy(['slug'=>$grant['feature']])) {
                $this->em->persist(new CharacterFeatureDefinition($grant['feature'], $grant['feature']));
            }
            $this->em->flush();
        }
        // Existing level-3 identities, as in the real class catalogue; no automatic option rules by default.
        foreach (['bear','eagle','wolf','elk','tiger'] as $animal) {
            $this->em->persist(new CharacterFeatureDefinition('totem-warrior-'.$animal, $animal));
        }
        $this->em->flush();
        if ($apply) $catalogue->run(true);
        return $catalogue;
    }

    private function levels(string $slug, int $count, ?string $subclass = null): void
    {
        $class = $this->em->getRepository(CharacterClass::class)->findOneBy(['slug'=>$slug]);
        $sub = $subclass ? $this->em->getRepository(\App\Entity\CharacterSubclass::class)->findOneBy(['slug'=>$subclass]) : null;
        for ($i=0; $i<$count; ++$i) {
            $level = new CharacterClassLevel($this->character, $class, $this->character->getNextLevelPosition(), $sub);
            $this->character->addClassLevel($level); $this->em->persist($level);
        }
        $this->em->flush();
    }

    private function pick(string $group, int $level, string $feature, int $slot = 1): array
    {
        return ['grantKey'=>$group.'-'.$level, 'optionKey'=>$group.'-'.$feature, 'slot'=>$slot];
    }

    /** Real 2014 spell policy and catalogue, isolated in the temporary database. */
    private function invocationSpellFixture(string $required, array $invocations, bool $tasha = false): array
    {
        $this->catalogue();
        foreach ($this->character->getClassLevels()->toArray() as $level) {
            $this->character->getClassLevels()->removeElement($level); $this->em->remove($level);
        }
        $this->em->flush();
        $this->levels('warlock', 7);
        $class = $this->character->getClassLevels()->last()->getCharacterClass();
        $subclass = new \App\Entity\CharacterSubclass($class,'fixture-patron','Fixture patron');
        $this->em->persist($subclass);
        $this->character->getClassLevels()->first()->setSubclass($subclass);
        $this->owner->setRoles(['ROLE_REFERENCE_ADMIN']);
        $acquisitions = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterSpellAcquisitions::class);
        $preset = \App\Service\Dnd2014AdvancedSpellPolicies::warlock($class, $tasha);
        $policy = $acquisitions->defineAdvancedPolicy($class, $preset['policy'], $this->owner, $preset['rules']);
        $rules = [];
        foreach ($this->em->getRepository(\App\Entity\SpellPolicyChoiceRule::class)->findBy(['policy'=>$policy]) as $rule) $rules[$rule->getKey()] = $rule->getId();
        $catalogue = new \App\Service\SpellCatalogue($this->db);
        $spells = [];
        foreach ([0=>5, 1=>12] as $spellLevel=>$count) for ($i=0;$i<$count;++$i) {
            $slug = $i === 0 ? ($spellLevel === 0 ? 'eldritch-blast' : 'hex') : 'fixture-spell-'.$spellLevel.'-'.$i;
            $spells[$spellLevel][] = $catalogue->create(['slug'=>$slug,'name'=>$slug,'level'=>$spellLevel,'school'=>'enchantment',
                'castingTime'=>'1 action','range'=>'18 m','duration'=>'1 minute','description'=>'Fixture','classIds'=>[$class->getId()]], $this->owner, true);
        }
        $used = [0=>0,1=>0]; $old = [];
        foreach (array_values($this->character->getClassLevels()->toArray()) as $index=>$level) {
            $choices = [];
            foreach ([0=>'cantrips',1=>'known'] as $spellLevel=>$bucket) {
                $target = $preset['policy']->levels[$index][$bucket];
                while ($used[$spellLevel] < $target) $choices[] = ['spellId'=>$spells[$spellLevel][$used[$spellLevel]++]['id'],
                    'classLevelId'=>$level->getId(),'ruleId'=>$rules[$spellLevel === 0 ? 'cantrips' : 'ordinary']];
            }
            if ($choices) {
                $ids = $acquisitions->acquire($this->character,$policy->getId(),$choices,'level-history','Fixture',$this->owner);
                foreach ($choices as $i=>$choice) $old[$choice['spellId']] = $ids[$i];
            }
        }
        $rows = [];
        foreach ($invocations as $i=>$slug) $rows[] = $this->pick('eldritch-invocations',2,'eldritch-invocation-'.$slug,$i+1);
        $view = $this->save($rows);
        usort($view['history'], static fn ($a,$b) => $a['slot'] <=> $b['slot']);
        $spellLevel = $required === 'eldritch-blast' ? 0 : 1;
        $replacement = ['policyId'=>$policy->getId(),'ruleId'=>$rules[$spellLevel === 0 ? 'cantrips' : 'ordinary'],
            'spellId'=>$spells[$spellLevel][$used[$spellLevel]+($spellLevel === 1 ? 1 : 0)]['id'],
            'replacesAcquisitionId'=>$old[$spells[$spellLevel][0]['id']], 'replacementConfirmed'=>true];
        // Warlock 8 learns one additional known spell, independently of replacement.
        $learning = ['policyId'=>$policy->getId(),'ruleId'=>$rules['ordinary'],'spellId'=>$spells[1][$used[1]]['id']];
        $session = new \App\Entity\GameSession($this->character->getCampaign(),'invocation-test','Fixture');
        $session->setStatus(\App\Entity\GameSession::STATUS_LIVE);
        $state = new \App\Entity\CharacterSessionState($session,$this->character,['resources'=>[['id'=>'fixture','currentValue'=>1]],'progressions'=>[['id'=>'fixture','currentValue'=>5]]]);
        $state->setLevelUpAllowed(true);
        $this->em->persist($session); $this->em->persist($state); $this->em->flush();
        return ['class'=>$class,'spells'=>[$learning,$replacement],'selected'=>$view['history'],'state'=>$state];
    }

    private function invocationSnapshot(): array
    {
        $result = [];
        $tables = array_map(fn ($m) => $m->getTableName(), $this->em->getMetadataFactory()->getAllMetadata());
        $tables = array_unique([...$tables,'character_feature_choice','feature_spell_grant','character_feature_spell']);
        foreach ($tables as $table) {
            self::assertSame('t',$this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)',[$table]));
            $result[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$this->db->quoteIdentifier($table).' ORDER BY row_to_json('.$this->db->quoteIdentifier($table).')::text');
        }
        return $result;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInvocationSpellChanges')]
    public function testInvocationSpellLossRollsBackEntireLevel(string $spell, array $invocations, bool $tasha, bool $replaceOne): void
    {
        $f = $this->invocationSpellFixture($spell,$invocations,$tasha);
        $choices = $replaceOne ? [$this->pick('eldritch-invocations',2,'eldritch-invocation-devils-sight') + ['replacesKey'=>$f['selected'][0]['key']]] : [];
        $before = $this->invocationSnapshot();
        try {
            $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
                ->levelUp($this->character,$f['class'],authorization:$f['state'],spellChoices:$f['spells'],featureChoices:$choices);
            self::fail('Dependent invocation was silently invalidated');
        } catch (\DomainException $e) {
            self::assertStringContainsString('dépendante',$e->getMessage());
            self::assertSame($before,$this->invocationSnapshot());
        }
    }

    public static function invalidInvocationSpellChanges(): array
    {
        return [
            'known spell'=>['hex',['maddening-hex'],false,false],
            'two known dependencies'=>['hex',['maddening-hex','relentless-hex'],false,true],
            'Tasha cantrip'=>['eldritch-blast',['agonizing-blast'],true,false],
            'two cantrip dependencies'=>['eldritch-blast',['agonizing-blast','repelling-blast'],true,true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legalInvocationSpellChanges')]
    public function testInvocationAndKnownSpellCanBeReplacedTogether(string $spell, array $invocations, bool $tasha): void
    {
        $f = $this->invocationSpellFixture($spell,$invocations,$tasha);
        $choices = [];
        foreach ($f['selected'] as $row) $choices[] = $this->pick('eldritch-invocations',2,
            'eldritch-invocation-'.($row['slot'] === 1 ? 'devils-sight' : 'armor-of-shadows'),$row['slot']) + ['replacesKey'=>$row['key']];
        $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
            ->levelUp($this->character,$f['class'],authorization:$f['state'],spellChoices:$f['spells'],featureChoices:$choices);
        self::assertSame(8,$this->character->getTotalLevel());
        self::assertSame([],$this->service->preview($this->character)['issues']);
        self::assertArrayNotHasKey('eldritch-invocation-maddening-hex',$this->resolver->resolve($this->character));
        self::assertArrayHasKey('eldritch-invocation-devils-sight',$this->resolver->resolve($this->character));
    }

    public static function legalInvocationSpellChanges(): array
    {
        return [
            'known spell'=>['hex',['maddening-hex'],false],
            'Tasha cantrip'=>['eldritch-blast',['agonizing-blast'],true],
            'Tasha mandatory dependent replacements'=>['eldritch-blast',['agonizing-blast','repelling-blast'],true],
        ];
    }

    public function testCantripReplacementWithoutTashaIsRejectedAndRolledBack(): void
    {
        $f = $this->invocationSpellFixture('eldritch-blast',['agonizing-blast']);
        $before = $this->invocationSnapshot();
        try {
            $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
                ->levelUp($this->character,$f['class'],spellChoices:$f['spells'],featureChoices:[
                    $this->pick('eldritch-invocations',2,'eldritch-invocation-devils-sight') + ['replacesKey'=>$f['selected'][0]['key']]]);
            self::fail('PHB cantrip replacement accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            self::assertStringContainsString('remplacement',$e->getMessage());
            self::assertSame($before,$this->invocationSnapshot());
        }
    }

    public function testHexLossKeepsInvocationWhenSignOfIllOmenStillQualifies(): void
    {
        $f = $this->invocationSpellFixture('hex',['maddening-hex','sign-of-ill-omen']);
        $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
            ->levelUp($this->character,$f['class'],spellChoices:$f['spells']);
        self::assertSame([],$this->service->preview($this->character)['issues']);
        self::assertArrayHasKey('eldritch-invocation-maddening-hex',$this->resolver->resolve($this->character));
    }

    public function testCatalogueSpellPrerequisitesDistinguishHexFromBestowCurse(): void
    {
        $catalogue = $this->catalogue(false)->load();
        $options = array_column(array_column($catalogue['groups'],null,'key')['eldritch-invocations']['options'],null,'feature');
        foreach (['agonizing-blast','eldritch-spear','repelling-blast','grasp-of-hadar','lance-of-lethargy'] as $slug) {
            self::assertSame(['spellsKnown'=>['eldritch-blast']],$options['eldritch-invocation-'.$slug]['prerequisites']);
        }
        foreach (['maddening-hex'=>5,'relentless-hex'=>7] as $slug=>$level) {
            self::assertSame(['classLevels'=>['warlock'=>$level],'anyOf'=>[
                ['spellsKnown'=>['hex']],['features'=>['hexblades-curse']],['features'=>['eldritch-invocation-sign-of-ill-omen']],
            ]],$options['eldritch-invocation-'.$slug]['prerequisites']);
        }
        self::assertSame(['classLevels'=>['warlock'=>5]],$options['eldritch-invocation-sign-of-ill-omen']['prerequisites']);
    }

    public function testKnownSpellChangeDoesNotOpenMultipleInvocationReplacements(): void
    {
        $f = $this->invocationSpellFixture('hex',['maddening-hex','relentless-hex'],true);
        $before = $this->invocationSnapshot();
        $choices = [];
        foreach ($f['selected'] as $row) $choices[] = $this->pick('eldritch-invocations',2,
            'eldritch-invocation-'.($row['slot'] === 1 ? 'devils-sight' : 'armor-of-shadows'),$row['slot']) + ['replacesKey'=>$row['key']];
        try {
            $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
                ->levelUp($this->character,$f['class'],spellChoices:$f['spells'],featureChoices:$choices);
            self::fail('Known spell change opened the Tasha cantrip exception');
        } catch (\DomainException $e) {
            self::assertStringContainsString('déjà utilisé',$e->getMessage());
            self::assertSame($before,$this->invocationSnapshot());
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ordinaryReplacementCounts')]
    public function testTashaDependentRepairsPreserveOnlyOneOrdinaryReplacement(int $count): void
    {
        $f = $this->invocationSpellFixture('eldritch-blast',['agonizing-blast','repelling-blast'],true);
        $rows = [$this->pick('eldritch-invocations',5,'eldritch-invocation-beast-speech')];
        if ($count === 2) $rows[] = $this->pick('eldritch-invocations',7,'eldritch-invocation-eyes-of-the-rune-keeper');
        $history = $this->save($rows)['history'];
        $choices = [];
        $targets = ['devils-sight','armor-of-shadows','mask-of-many-faces','misty-visions'];
        foreach ($history as $i=>$row) $choices[] = ['grantKey'=>$row['grant_key'],'slot'=>$row['slot'],
            'optionKey'=>'eldritch-invocations-eldritch-invocation-'.$targets[$i], 'replacesKey'=>$row['key']];
        $snapshot = $this->invocationSnapshot();
        try {
            $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
                ->levelUp($this->character,$f['class'],spellChoices:$f['spells'],featureChoices:$choices);
            self::assertSame(1,$count,'Two unrelated replacements were accepted');
            self::assertSame([],$this->service->preview($this->character)['issues']);
        } catch (\DomainException $e) {
            self::assertSame(2,$count,$e->getMessage());
            self::assertStringContainsString('déjà utilisé',$e->getMessage());
            self::assertSame($snapshot,$this->invocationSnapshot());
        }
    }

    public static function ordinaryReplacementCounts(): array { return [[1],[2]]; }

    public function testLossOfGrantedSpellRejectsDependentInvocationAndRollsBack(): void
    {
        $this->catalogue(); $this->levels('warlock',2);
        $spell = new \App\Entity\SpellDefinition('eldritch-blast','Fixture blast',0,\App\Enum\SpellSchool::Evocation,'1 action','36 m','Instant','Fixture');
        $this->em->persist($spell); $this->em->flush();
        $this->db->insert('feature_spell_grant',['feature_id'=>$this->features['source']->getId(),'spell_id'=>$spell->getId(),'mode'=>'fixed','casting_ability'=>'CHA']);
        $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterFeatureSpellService::class)->synchronize($this->character);
        $this->save([$this->pick('eldritch-invocations',2,'eldritch-invocation-agonizing-blast')]);
        $before = $this->service->preview($this->character);
        $snapshot = $this->invocationSnapshot();
        try {
            $this->db->transactional(function () use ($before): void {
                $this->db->executeStatement('UPDATE feature_spell_grant SET enabled=false');
                $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterFeatureSpellService::class)->synchronize($this->character);
                $level = $this->addLevel();
                $this->service->applyLevel($this->character,$level,$before,[]);
            });
            self::fail('Loss of granted spell accepted');
        } catch (\DomainException $e) {
            self::assertStringContainsString('dépendante',$e->getMessage());
            self::assertSame($snapshot,$this->invocationSnapshot());
        }
    }

    public function testKnowingBestowCurseAloneDoesNotReplaceTheHexPrerequisite(): void
    {
        $f = $this->invocationSpellFixture('hex',['maddening-hex']);
        // A spell learned from another source is not the warlock feature Sign of Ill Omen.
        $spell = new \App\Entity\SpellDefinition('bestow-curse','Fixture curse',3,\App\Enum\SpellSchool::Necromancy,'1 action','Touch','1 minute','Fixture');
        $this->em->persist($spell); $this->em->flush();
        $this->db->insert('feature_spell_grant',['feature_id'=>$this->features['source']->getId(),'spell_id'=>$spell->getId(),'mode'=>'fixed','casting_ability'=>'CHA']);
        // Explicit source acquired by the fixture; no character-specific inference.
        $this->em->persist(new CharacterFeatureAssignment($this->character,$this->features['source'])); $this->em->flush();
        $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterFeatureSpellService::class)->synchronize($this->character);
        $snapshot = $this->invocationSnapshot();
        try {
            $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
                ->levelUp($this->character,$f['class'],spellChoices:$f['spells']);
            self::fail('Bestow Curse accepted as a warlock feature');
        } catch (\DomainException $e) {
            self::assertStringContainsString('dépendante',$e->getMessage());
            self::assertSame($snapshot,$this->invocationSnapshot());
        }
    }

    private function pactBookFixture(bool $inscribed = false): \App\Entity\CharacterMagicItem
    {
        $definition = new \App\Entity\MagicItem($this->character->getCampaign(),'Fixture book',null);
        $definition->classify('spellbook',false,false);
        $book = new \App\Entity\CharacterMagicItem($this->character,$definition);
        $this->character->addMagicItem($book);
        $this->em->persist($definition); $this->em->persist($book);
        if ($inscribed) {
            $spell = new \App\Entity\SpellDefinition('fixture-book-cantrip','Fixture',0,\App\Enum\SpellSchool::Evocation,'1 action','18 m','Instant','Fixture');
            $this->em->persist($spell);
            $this->em->persist(new \App\Entity\PactTomeEntry($book,$spell,'cantrip'));
        }
        $this->em->flush();
        return $book;
    }

    public function testPactBookCreatedOnceAndWizardBookPreserved(): void
    {
        $this->catalogue(); $this->levels('warlock',3);
        $wizard = $this->pactBookFixture();
        $before = $this->db->fetchAssociative('SELECT * FROM character_magic_item WHERE id=?',[$wizard->getId()]);
        $this->save([$this->pick('pact-boon',3,'pact-of-the-tome')]);
        $book = $this->em->getRepository(\App\Entity\CharacterMagicItem::class)->findOneBy(['pactOwner'=>$this->character]);
        self::assertNotNull($book); self::assertNotSame($wizard,$book);
        self::assertSame($this->character,$book->getCharacter());
        self::assertSame(1,$book->getQuantity());
        self::assertSame('Livre des ombres',$book->getMagicItem()->getName());
        self::assertSame(['ownedItemId'=>$book->getId(),'choiceKey'=>$book->getPactChoiceKey(),'holderCharacterId'=>$this->character->getId()],$this->service->preview($this->character)['pactTome']);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice WHERE key=? AND character_id=? AND active',[$book->getPactChoiceKey(),$this->character->getId()]));
        $this->save([]); $this->save([]);
        self::assertSame(2,(int)$this->db->fetchOne('SELECT count(*) FROM character_magic_item'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM pact_tome_entry'));
        self::assertSame($before,$this->db->fetchAssociative('SELECT * FROM character_magic_item WHERE id=?',[$wizard->getId()]));
    }

    public function testPactBuildIsolationKeepsPhysicalInventoryAndCreatesNothingOnSwitch(): void
    {
        $this->catalogue(); $this->levels('warlock',3);
        $this->save([$this->pick('pact-boon',3,'pact-of-the-tome')]);
        $a=$this->character->getActiveBuild();
        $book=$this->em->getRepository(\App\Entity\CharacterMagicItem::class)->findOneBy(['pactBuild'=>$a]);
        $b=new \App\Entity\CharacterBuild($this->character,'Other'); $this->character->addBuild($b); $this->em->persist($b); $this->em->flush();
        $library=$this->kernel->getContainer()->get('test.service_container')->get(\App\Service\PactTomeLibrary::class);
        $spell=new \App\Entity\SpellDefinition('pact-build-cantrip','Pact cantrip',0,\App\Enum\SpellSchool::Evocation,'1 action','18 m','Instant','Fixture');
        $this->em->persist($spell); $library->inscribe($book,$spell,'cantrip'); $this->em->flush();
        $entries=$this->db->fetchAllAssociative('SELECT * FROM pact_tome_entry');
        self::assertTrue($library->canUse($this->character,$book,$a));
        self::assertFalse($library->canUse($this->character,$book,$b));
        self::assertNull($this->service->preview($this->character,$b)['pactTome']);
        $directory=$this->kernel->getContainer()->get('test.service_container')->get(\App\Service\PlayerSpellDirectory::class);
        $key='pact-tome:'.$book->getId().':'.$spell->getId();
        self::assertContains($key,array_column($directory->forCharacter($this->character,build:$a),'key'));
        self::assertNotContains($key,array_column($directory->forCharacter($this->character,build:$b),'key'));
        $before=$this->db->fetchAllAssociative('SELECT * FROM character_magic_item');
        $this->character->setActiveBuild($b);
        self::assertFalse($library->canUse($this->character,$book));
        self::assertSame($this->character,$book->getCharacter());
        self::assertContains($book,$this->character->getMagicItems()->toArray());
        $this->service->preview($this->character); $directory->forCharacter($this->character);
        self::assertSame($before,$this->db->fetchAllAssociative('SELECT * FROM character_magic_item'));
        self::assertSame($entries,$this->db->fetchAllAssociative('SELECT * FROM pact_tome_entry'));
        $this->character->setActiveBuild($a);
        $view=$this->service->preview($this->character,$b);
        $this->service->regularize($this->character,$this->owner,$view['fingerprint'],[$this->pick('pact-boon',3,'pact-of-the-tome')],'Explicit other pact',build:$b);
        $second=$this->em->getRepository(\App\Entity\CharacterMagicItem::class)->findOneBy(['pactBuild'=>$b]);
        self::assertNotNull($second); self::assertNotSame($book,$second);
        self::assertSame($a,$this->character->getActiveBuild());
        self::assertSame($before[0],$this->db->fetchAssociative('SELECT * FROM character_magic_item WHERE id=?',[$book->getId()]));
        $foreign=new Character($this->character->getCampaign(),'foreign-pact','Foreign',Character::TYPE_PLAYER);
        try { $library->canUse($this->character,$book,$foreign->getDefaultBuild()); self::fail('Foreign build accepted'); }
        catch (\InvalidArgumentException) { self::assertTrue(true); }
        try { $book->bindPact($this->character,$book->getPactChoiceKey(),$b); self::fail('Other build rebound book'); }
        catch (\DomainException) { self::assertTrue(true); }
    }

    public function testPactBuildRitualCopyUsesOnlyItsOwnBinding(): void
    {
        $this->catalogue(); $this->levels('warlock',3);
        $picks=[$this->pick('pact-boon',3,'pact-of-the-tome'),$this->pick('eldritch-invocations',2,'eldritch-invocation-book-of-ancient-secrets')];
        $this->save($picks); $a=$this->character->getActiveBuild();
        $bookA=$this->em->getRepository(\App\Entity\CharacterMagicItem::class)->findOneBy(['pactBuild'=>$a]);
        $b=new \App\Entity\CharacterBuild($this->character,'Second pact'); $this->character->addBuild($b); $this->em->persist($b); $this->em->flush();
        $this->service->regularize($this->character,$this->owner,$this->service->preview($this->character,$b)['fingerprint'],$picks,'Other pact',build:$b);
        $bookB=$this->em->getRepository(\App\Entity\CharacterMagicItem::class)->findOneBy(['pactBuild'=>$b]);
        $source=$this->pactBookFixture(false);
        $spell=(new \App\Entity\SpellDefinition('copy-build-ritual','Ritual',1,\App\Enum\SpellSchool::Evocation,'1 action','18 m','Instant','Fixture'))->setRitual(true);
        $this->em->persist($spell); $this->em->flush();
        $container=$this->kernel->getContainer()->get('test.service_container');
        $container->get(\App\Service\SpellbookLibrary::class)->inscribe($source,$spell); $this->em->flush();
        $copy=$container->get(\App\Service\PactRitualCopy::class);
        self::assertSame(1,$copy->quote($this->character,$source->getId(),$bookA->getId(),$spell->getId(),$a)['spellLevel']);
        try { $copy->quote($this->character,$source->getId(),$bookA->getId(),$spell->getId(),$b); self::fail('Other build copied into pact book'); }
        catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) { self::assertTrue(true); }
        $copy->execute($this->character,['sourceOwnedItemId'=>$source->getId(),'destinationOwnedItemId'=>$bookB->getId(),'spellId'=>$spell->getId(),'confirmed'=>true],$b);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM pact_tome_entry WHERE owned_item_id=?',[$bookA->getId()]));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM pact_tome_entry WHERE owned_item_id=?',[$bookB->getId()]));
        self::assertSame($a,$this->character->getActiveBuild());
    }

    public function testPactBuildMigrationPreservesTransferredBookAndInscriptions(): void
    {
        $this->catalogue(); $this->levels('warlock',3);
        $book=$this->pactBookFixture(true);
        $this->service->regularize($this->character,$this->owner,$this->service->preview($this->character)['fingerprint'],[$this->pick('pact-boon',3,'pact-of-the-tome')],'Historical book',$book->getId());
        $holder=new Character($this->character->getCampaign(),'holder','Holder',Character::TYPE_PLAYER);
        $this->em->persist($holder); $book->transferTo($holder); $this->em->flush();
        self::assertSame('jdr_companion_test',$this->db->fetchOne('SELECT current_database()'));
        self::assertSame('t',$this->db->fetchOne("SELECT relpersistence FROM pg_class WHERE oid='character_magic_item'::regclass"));
        $this->db->executeStatement('ALTER TABLE character_magic_item DROP COLUMN pact_build_id CASCADE');
        $this->db->executeStatement('CREATE UNIQUE INDEX uniq_pact_tome_owner ON character_magic_item(pact_owner_id)');
        $before=$this->db->fetchAllAssociative('SELECT * FROM character_magic_item');
        $entries=$this->db->fetchAllAssociative('SELECT * FROM pact_tome_entry');
        require_once dirname(__DIR__,2).'/migrations/Version20270101020000.php';
        $migration=new \DoctrineMigrations\Version20270101020000($this->db,new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        $this->db->createSavepoint('ambiguous_pact');
        $this->db->executeStatement("UPDATE character_feature_definition SET slug='ambiguous-pact' WHERE slug='pact-of-the-tome'");
        try {
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
            self::fail('Ambiguous pact migrated');
        } catch (\Doctrine\DBAL\Exception $error) { self::assertStringContainsString('Ambiguous or foreign',$error->getMessage()); }
        finally { $this->db->rollbackSavepoint('ambiguous_pact'); }
        self::assertSame($before,$this->db->fetchAllAssociative('SELECT * FROM character_magic_item'));
        foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        $after=$this->db->fetchAllAssociative('SELECT * FROM character_magic_item');
        foreach ($after as &$row) { self::assertSame($this->character->getDefaultBuild()->getId(),$row['pact_build_id']); unset($row['pact_build_id']); }
        unset($row); self::assertSame($before,$after); self::assertSame($entries,$this->db->fetchAllAssociative('SELECT * FROM pact_tome_entry'));
        $this->db->createSavepoint('foreign_pact');
        try { $this->db->executeStatement('UPDATE character_magic_item SET pact_build_id=? WHERE id=?',[$holder->getDefaultBuild()->getId(),$book->getId()]); self::fail('Foreign build accepted by SQL'); }
        catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) { self::assertTrue(true); }
        finally { $this->db->rollbackSavepoint('foreign_pact'); }
    }

    public function testPactBookCreatedDuringActualLevelUp(): void
    {
        $this->catalogue(); $this->levels('warlock',2);
        $class = $this->character->getClassLevels()->last()->getCharacterClass();
        $subclass = new \App\Entity\CharacterSubclass($class,'fixture-book-patron','Patron');
        $this->em->persist($subclass); $this->em->flush();
        $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
            ->levelUp($this->character,$class,subclass:$subclass,featureChoices:[$this->pick('pact-boon',3,'pact-of-the-tome')]);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM character_magic_item WHERE pact_owner_id=?',[$this->character->getId()]));
    }

    public function testPactBookTransferDoesNotChangeOriginalBindingOrRecreateBook(): void
    {
        $this->catalogue(); $this->levels('warlock',3);
        $this->save([$this->pick('pact-boon',3,'pact-of-the-tome')]);
        $book = $this->em->getRepository(\App\Entity\CharacterMagicItem::class)->findOneBy(['pactOwner'=>$this->character]);
        $key = $book->getPactChoiceKey();
        $other = new Character($this->character->getCampaign(),'pact-book-holder','Holder',Character::TYPE_PLAYER);
        $this->em->persist($other); $book->transferTo($other); $this->em->flush();
        $this->save([]);
        self::assertSame($key,$book->getPactChoiceKey());
        self::assertSame($this->character,$book->getPactOwner());
        self::assertSame($other,$book->getCharacter());
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM character_magic_item'));
    }

    public function testPactBookAttachmentRequiresCampaignOwner(): void
    {
        $this->catalogue(); $this->levels('warlock',3); $book = $this->pactBookFixture(true);
        $other = (new User())->setEmail('pact-other@example.invalid')->setPassword('unused');
        $this->em->persist($other); $this->em->flush();
        $before = $this->invocationSnapshot();
        try {
            $this->service->regularize($this->character,$other,$this->service->preview($this->character)['fingerprint'],
                [$this->pick('pact-boon',3,'pact-of-the-tome')],'Unauthorized',$book->getId());
            self::fail('Foreign MJ attached book');
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) { self::assertSame($before,$this->invocationSnapshot()); }
    }

    public function testExistingPactBookCanBeAttachedWithoutChangingInscriptions(): void
    {
        $this->catalogue(); $this->levels('warlock',3);
        $book = $this->pactBookFixture(true);
        $entries = $this->db->fetchAllAssociative('SELECT * FROM pact_tome_entry');
        $this->service->regularize($this->character,$this->owner,$this->service->preview($this->character)['fingerprint'],
            [$this->pick('pact-boon',3,'pact-of-the-tome')],'Historical book',$book->getId());
        $this->service->regularize($this->character,$this->owner,$this->service->preview($this->character)['fingerprint'],[],'Repeat',$book->getId());
        self::assertSame($this->character,$book->getPactOwner());
        self::assertSame($entries,$this->db->fetchAllAssociative('SELECT * FROM pact_tome_entry'));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM character_magic_item'));
    }

    public function testUnboundExistingPactBookRequiresExplicitAttachment(): void
    {
        $this->catalogue(); $this->levels('warlock',3); $this->pactBookFixture(true);
        $before = $this->invocationSnapshot();
        try { $this->save([$this->pick('pact-boon',3,'pact-of-the-tome')]); self::fail('Duplicate book created'); }
        catch (\DomainException $e) {
            self::assertStringContainsString('rattachement',$e->getMessage());
            self::assertSame($before,$this->invocationSnapshot());
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPactBookAttachments')]
    public function testInvalidPactBookAttachmentRollsBack(string $case): void
    {
        $this->catalogue(); $this->levels('warlock',3);
        $book = $this->pactBookFixture($case !== 'wizard');
        if ($case === 'foreign') {
            $other = new Character($this->character->getCampaign(),'other-book-owner','Other',Character::TYPE_PLAYER);
            $this->em->persist($other); $book->transferTo($other); $this->em->flush();
        }
        $before = $this->invocationSnapshot();
        try {
            $this->service->regularize($this->character,$this->owner,$this->service->preview($this->character)['fingerprint'],
                $case === 'no-pact' ? [] : [$this->pick('pact-boon',3,'pact-of-the-tome')],'Invalid attachment',$book->getId());
            self::fail('Invalid book attached');
        } catch (\DomainException) { self::assertSame($before,$this->invocationSnapshot()); }
    }
    public static function invalidPactBookAttachments(): array { return [['wizard'],['foreign'],['no-pact']]; }

    public function testEmptyPactBookIsNeverUsedByWizardWriter(): void
    {
        $this->catalogue(); $this->levels('warlock',3);
        $this->save([$this->pick('pact-boon',3,'pact-of-the-tome')]);
        $book = $this->em->getRepository(\App\Entity\CharacterMagicItem::class)->findOneBy(['pactOwner'=>$this->character]);
        $spell = new \App\Entity\SpellDefinition('fixture-wizard-spell','Fixture',1,\App\Enum\SpellSchool::Evocation,'1 action','18 m','Instant','Fixture');
        $this->em->persist($spell); $this->em->flush();
        (new \App\Service\WizardSpellbookWriter($this->em))->record($this->character,$spell->getId());
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM spellbook_entry WHERE owned_item_id=?',[$book->getId()]));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM spellbook_entry'));
    }

    public function testPactBindingMigrationIsAdditiveAndPreservesInventory(): void
    {
        $book = $this->pactBookFixture(true);
        // Reconstruct the previous shape only in verified temporary tables.
        self::assertSame('t',$this->db->fetchOne("SELECT relpersistence FROM pg_class WHERE oid=to_regclass('character_magic_item')"));
        $this->db->executeStatement('ALTER TABLE character_magic_item DROP COLUMN pact_owner_id, DROP COLUMN pact_choice_key');
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_magic_item');
        $entries = $this->db->fetchAllAssociative('SELECT * FROM pact_tome_entry');
        require_once dirname(__DIR__,2).'/migrations/Version20261109010000.php';
        $migration = new \DoctrineMigrations\Version20261109010000($this->db,new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $this->db->executeStatement($query->getStatement());
        $after = $this->db->fetchAllAssociative('SELECT * FROM character_magic_item');
        foreach ($after as &$row) { self::assertNull($row['pact_owner_id']); self::assertNull($row['pact_choice_key']); unset($row['pact_owner_id'],$row['pact_choice_key']); }
        self::assertSame($before,$after); self::assertSame($entries,$this->db->fetchAllAssociative('SELECT * FROM pact_tome_entry'));
        $this->catalogue(); $this->levels('warlock',3);
        $this->service->regularize($this->character,$this->owner,$this->service->preview($this->character)['fingerprint'],
            [$this->pick('pact-boon',3,'pact-of-the-tome')],'Migration validation',$book->getId());
        self::assertNotNull($book->getPactChoiceKey());
    }

    private function infusion(string $name, int $slot = 1, int $level = 2): array
    {
        return $this->pick('artificer-infusions', $level, 'artificer-infusion-'.$name, $slot);
    }

    private function initialInfusions(): array
    {
        return array_map(fn ($name, $slot) => $this->infusion($name, $slot),
            ['enhanced-defense','enhanced-weapon','enhanced-arcane-focus','returning-weapon'], [1,2,3,4]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInfusions')]
    public function testInfusionInitialLevelRefusesIncompleteDuplicateOrPrematureChoices(string $invalid): void
    {
        $this->catalogue(); $this->levels('artificer', 1);
        $choices = $this->initialInfusions();
        if ($invalid === 'missing') array_pop($choices);
        elseif ($invalid === 'duplicate') $choices[3] = $this->infusion('enhanced-defense', 4);
        else $choices[3] = $this->infusion('helm-of-awareness', 4);
        $class = $this->em->getRepository(CharacterClass::class)->findOneBy(['slug'=>'artificer']);
        $id = $this->character->getId();
        try {
            $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
                ->levelUp($this->character, $class, featureChoices:$choices);
            self::fail('Invalid infusions accepted');
        } catch (\DomainException $error) {
            self::assertSame(2, (int)$this->db->fetchOne('SELECT count(*) FROM character_class_level WHERE character_id=?', [$id]));
            self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
        }
    }

    public static function invalidInfusions(): array { return [['missing'],['duplicate'],['prerequisite']]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('infusionReplacement')]
    public function testInfusionAcquisitionReplacementAndMulticlassProgression(bool $replace): void
    {
        $this->catalogue(); $this->levels('artificer', 1);
        $class = $this->em->getRepository(CharacterClass::class)->findOneBy(['slug'=>'artificer']);
        $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class)
            ->levelUp($this->character, $class, featureChoices:$this->initialInfusions());
        self::assertSame(3, $this->character->getTotalLevel()); // Only two artificer levels.
        $before = $this->service->preview($this->character);
        $old = array_values(array_filter($before['history'], fn ($row) => $row['slot'] === 1))[0];
        $this->levels('artificer',1);
        $this->service->applyLevel($this->character,$this->character->getClassLevels()->last(),$before,
            $replace ? [$this->infusion('mind-sharpener')+['replacesKey'=>$old['key']]] : []);
        self::assertSame(4, (int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice WHERE active'));
        self::assertArrayHasKey('artificer-infusion-'.($replace ? 'mind-sharpener' : 'enhanced-defense'), $this->resolver->resolve($this->character));
        // Gaining another class level must not open an artificer replacement.
        $before = $this->service->preview($this->character);
        $current = array_values(array_filter($before['history'], fn ($row) => $row['active'] && $row['slot'] === 1))[0];
        $otherLevel = $this->addLevel();
        try {
            $this->service->applyLevel($this->character,$otherLevel,$before,[$this->infusion('repeating-shot')+['replacesKey'=>$current['key']]]);
            self::fail('Replacement on another class accepted');
        } catch (\DomainException $error) { self::assertStringContainsString('non autorisé',$error->getMessage()); }
        $this->levels('artificer',2);
        $before = $this->service->preview($this->character);
        $this->levels('artificer',1);
        $level = $this->character->getClassLevels()->last();
        $this->service->applyLevel($this->character,$level,$before,[
            $this->infusion('boots-of-the-winding-path',1,6), $this->infusion('radiant-weapon',2,6),
            $this->infusion('repeating-shot')+['replacesKey'=>$current['key']],
        ]);
        self::assertSame(6, (int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice WHERE active'));
        $profile = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterProfileSerializer::class)->serialize($this->character);
        self::assertStringContainsString('artificer-infusion-radiant-weapon', json_encode($profile['features']));
        $active = array_values(array_filter($this->service->preview($this->character)['history'], fn ($row) => $row['active'] && $row['grant_key'] === 'artificer-infusions-6'))[0];
        try {
            $this->service->applyLevel($this->character,$level,$before,[$this->infusion('resistant-armor',$active['slot'],6)+['replacesKey'=>$active['key']]]);
            self::fail('Second replacement in same level accepted');
        } catch (\DomainException $error) { self::assertStringContainsString('déjà utilisé',$error->getMessage()); }
        $this->levels('artificer',12);
        $grants = array_filter($this->service->preview($this->character)['grants'], fn ($g) => $g['classKey'] === 'artificer');
        self::assertSame(12,array_sum(array_column($grants,'choice_count')));
    }

    public static function infusionReplacement(): array { return [[false],[true]]; }

    public function testLevelUpReplacementRetiresActiveInfusion(): void
    {
        $this->catalogue(); $this->levels('artificer', 1);
        $class = $this->em->getRepository(CharacterClass::class)->findOneBy(['slug'=>'artificer']);
        $levelUp = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class);
        $levelUp->levelUp($this->character, $class, featureChoices:$this->initialInfusions());
        require_once dirname(__DIR__,2).'/migrations/Version20261114020000.php';
        foreach (\DoctrineMigrations\Version20261114020000::guards() as $sql) {
            $this->db->executeStatement(str_replace('FUNCTION retire_item_infusions()', 'FUNCTION pg_temp.retire_item_infusions()', $sql));
        }
        $old = array_values(array_filter($this->service->preview($this->character)['history'], fn ($row) => $row['slot'] === 1))[0];
        $definition = new \App\Entity\MagicItem($this->character->getCampaign(), 'Test shield', null);
        $item = new \App\Entity\CharacterMagicItem($this->character, $definition);
        $this->em->persist($definition); $this->em->persist($item); $this->em->flush();
        $this->db->insert('character_item_infusion', ['creator_id'=>$this->character->getId(), 'build_id'=>$this->character->getActiveBuild()->getId(), 'item_id'=>$item->getId(), 'choice_key'=>$old['key'], 'item_name'=>'Test shield', 'created_at'=>'2026-01-01 00:00:00', 'active'=>true]);
        $subclass = new \App\Entity\CharacterSubclass($class, 'fixture-artificer', 'Test artificer');
        $this->em->persist($subclass); $this->em->flush();
        $levelUp->levelUp($this->character, $class, subclass:$subclass, featureChoices:[$this->infusion('mind-sharpener')+['replacesKey'=>$old['key']]]);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM character_item_infusion WHERE active'));
        self::assertSame('choice_lost', $this->db->fetchOne('SELECT end_reason FROM character_item_infusion'));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT count(*) FROM character_magic_item WHERE id=?', [$item->getId()]));
    }

    public function testTashaReplicasUseExistingQuotasAndClassLevelPrerequisites(): void
    {
        $catalogue = $this->catalogue();
        $group = array_values(array_filter($catalogue->load()['groups'], fn ($g) => $g['key'] === 'artificer-infusions'))[0];
        $replicas = array_values(array_filter($group['options'], fn ($o) => str_starts_with($o['key'], 'artificer-infusions-replicate-')));
        self::assertCount(49, $replicas);
        self::assertCount(49, array_unique(array_column($replicas, 'feature')));
        $counts = [];
        foreach ($replicas as $option) {
            $minimum = $option['prerequisites']['classLevels']['artificer'];
            $counts[$minimum] = ($counts[$minimum] ?? 0) + 1;
        }
        self::assertSame([2=>8,6=>8,10=>21,14=>12], $counts);
        self::assertSame([], $catalogue->run()['created']);
        // A high total level must not unlock a higher artificer table.
        for ($i=0; $i<5; ++$i) $this->addLevel();
        $this->levels('artificer',2);
        $pick = static fn ($key, $slot) => ['grantKey'=>'artificer-infusions-2','optionKey'=>'artificer-infusions-replicate-'.$key,'slot'=>$slot];
        $this->save([$pick('bag-of-holding',1),$pick('alchemy-jug',2),$this->infusion('enhanced-defense',3),$this->infusion('enhanced-weapon',4)]);
        self::assertSame(4,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice WHERE active'));
        self::assertArrayHasKey('artificer-infusion-replicate-bag-of-holding',$this->resolver->resolve($this->character));
        $before = $this->service->preview($this->character);
        $old = array_values(array_filter($before['history'], fn ($row) => $row['slot'] === 1))[0];
        $this->levels('artificer',1);
        $this->service->applyLevel($this->character,$this->character->getClassLevels()->last(),$before,[$pick('wand-of-secrets',1)+['replacesKey'=>$old['key']]]);
        self::assertSame(4,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice WHERE active'));
        self::assertArrayNotHasKey('artificer-infusion-replicate-bag-of-holding',$this->resolver->resolve($this->character));
        foreach ([3,5,6,9,10,13,14] as $level) {
            while ($this->character->getLevelInClass($this->em->getRepository(CharacterClass::class)->findOneBy(['slug'=>'artificer'])) < $level) $this->levels('artificer',1);
            $grant = array_column($this->service->preview($this->character)['grants'],null,'key')['artificer-infusions-2'];
            $options = array_column($grant['options'],null,'key');
            foreach ($replicas as $replica) {
                self::assertSame($level < $replica['prerequisites']['classLevels']['artificer'],
                    in_array('classLevels:artificer',$options[$replica['key']]['reasons'],true),$replica['key'].' at '.$level);
            }
        }
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM character_magic_item'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM magic_item'));
        self::assertSame(0,(int)$this->db->fetchOne("SELECT count(*) FROM character_feature_definition WHERE slug LIKE 'artificer-infusion-replicate-%' AND (armor_class_effects IS NOT NULL OR resource_definition_id IS NOT NULL)"));
        $this->expectException(\DomainException::class);
        $this->save([['grantKey'=>'artificer-infusions-6','optionKey'=>'artificer-infusions-replicate-alchemy-jug','slot'=>1]]);
    }

    public function testReplicatedItemsCanUseDistinctFeatureOptionsWithoutInventoryChanges(): void
    {
        $this->catalogue(); $this->levels('artificer',2);
        foreach (['fixture-bag','fixture-jug'] as $key) {
            $definition = new CharacterFeatureDefinition('artificer-infusion-replicate-'.$key,'Objet magique reproduit : '.$key);
            $this->em->persist($definition); $this->em->flush();
            $this->db->insert('feature_choice_option',['key'=>$key,'group_key'=>'artificer-infusions','feature_id'=>$definition->getId(),
                'prerequisites'=>'{"classLevels":{"artificer":2}}','source_code'=>'TCE']);
        }
        $this->save([
            ['grantKey'=>'artificer-infusions-2','optionKey'=>'fixture-bag','slot'=>1],
            ['grantKey'=>'artificer-infusions-2','optionKey'=>'fixture-jug','slot'=>2],
        ]);
        self::assertArrayHasKey('artificer-infusion-replicate-fixture-bag',$this->resolver->resolve($this->character));
        self::assertArrayHasKey('artificer-infusion-replicate-fixture-jug',$this->resolver->resolve($this->character));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM character_magic_item'));
        $this->expectException(\DomainException::class);
        $this->save([['grantKey'=>'artificer-infusions-2','optionKey'=>'fixture-bag','slot'=>3]]);
    }

    public function testConcreteCatalogueIsReadOnlyInPreviewAndIdempotentAfterInstallation(): void
    {
        $catalogue = $this->catalogue(false);
        $before = $this->db->fetchOne('SELECT count(*) FROM character_feature_definition');
        self::assertNotEmpty($catalogue->run()['created']);
        self::assertSame($before, $this->db->fetchOne('SELECT count(*) FROM character_feature_definition'));
        $catalogue->run(true);
        self::assertSame([], $catalogue->run()['created']);
        self::assertSame([], $catalogue->run(true)['created']);
        self::assertSame(54, (int)$this->db->fetchOne("SELECT count(*) FROM feature_choice_option WHERE group_key='eldritch-invocations'"));
        self::assertSame(10, (int)$this->db->fetchOne("SELECT count(*) FROM feature_choice_option WHERE group_key='metamagic'"));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
    }

    public function testCatalogueConflictDoesNotOverwritePersonalConfiguration(): void
    {
        $catalogue = $this->catalogue();
        $this->db->executeStatement("UPDATE feature_choice_group SET replacement='class-level' WHERE key='metamagic'");
        $this->expectException(\DomainException::class);
        $catalogue->run(true);
    }

    public function testConcreteStylesExcludeOtherClassOptionsAndDeduplicateManualDefense(): void
    {
        $this->catalogue(); $this->levels('paladin', 2);
        $feature = $this->em->getRepository(CharacterFeatureDefinition::class)->findOneBy(['slug'=>'fighting-style-defense']);
        $this->em->persist(new CharacterFeatureAssignment($this->character, $feature)); $this->em->flush();
        $this->save([$this->pick('fighting-style-paladin', 2, 'fighting-style-defense')]);
        $resolved = $this->resolver->resolve($this->character);
        self::assertArrayHasKey('fighting-style-defense', $resolved);
        self::assertCount(1, array_filter($resolved, fn ($r) => $r->getFeatureDefinition() === $feature));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT count(*) FROM character_feature_assignment'));
        $grants = array_column($this->service->preview($this->character)['grants'], null, 'key');
        self::assertNotContains('fighting-style-archery', array_column($grants['fighting-style-paladin-2']['options'], 'featureKey'));
        self::assertSame(['armor'], $feature->getArmorClassEffects()[0]['conditions']);
        $profile = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterProfileSerializer::class);
        self::assertSame(10, $profile->serialize($this->character)['armorClass']['value']);
        $armor = new \App\Entity\MagicItem(null, 'Fixture armor', null, $this->owner);
        $armor->classify('armor', true, true, 'armor', null);
        $armor->configureArmor('light',11);
        $owned = new \App\Entity\CharacterMagicItem($this->character, $armor);
        $this->character->addMagicItem($owned); $owned->setEquipped(true);
        $this->em->persist($armor); $this->em->persist($owned); $this->em->flush();
        self::assertSame(12, $profile->serialize($this->character)['armorClass']['value']);
        $owned->setEquipped(false);
        self::assertSame(10, $profile->serialize($this->character)['armorClass']['value']);
    }

    public function testInvocationCantripPrerequisiteUsesActiveFeatureSpellAcquisition(): void
    {
        $this->catalogue(); $this->levels('warlock',2);
        $spell = new \App\Entity\SpellDefinition('eldritch-blast','Fixture blast',0,\App\Enum\SpellSchool::cases()[0],'1 action','36 m','Instant','Fixture');
        $this->em->persist($spell); $this->em->flush();
        $this->db->insert('feature_spell_grant',['feature_id'=>$this->features['source']->getId(),'spell_id'=>$spell->getId(),'mode'=>'fixed','casting_ability'=>'CHA']);
        $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterFeatureSpellService::class)->synchronize($this->character);
        $this->save([$this->pick('eldritch-invocations',2,'eldritch-invocation-agonizing-blast'),$this->pick('eldritch-invocations',2,'eldritch-invocation-repelling-blast',2)]);
        self::assertArrayHasKey('eldritch-invocation-agonizing-blast',$this->resolver->resolve($this->character));
        $this->db->executeStatement('UPDATE feature_spell_grant SET enabled=false');
        self::assertArrayNotHasKey('eldritch-invocation-agonizing-blast',$this->resolver->resolve($this->character));
        self::assertCount(2,$this->service->preview($this->character)['issues']);
        self::assertSame(2,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
    }

    public function testInvocationReplacementAtNewWarlockLevelPreservesItsHistory(): void
    {
        $this->catalogue(); $this->levels('warlock',2);
        $result = $this->save([$this->pick('eldritch-invocations',2,'eldritch-invocation-armor-of-shadows'),$this->pick('eldritch-invocations',2,'eldritch-invocation-devils-sight',2)]);
        $old = array_values(array_filter($result['history'], fn ($r) => $r['slot']===1))[0];
        $before = $this->service->preview($this->character);
        $this->levels('warlock',1);
        $level = $this->character->getClassLevels()->last();
        $this->service->applyLevel($this->character,$level,$before,[
            $this->pick('pact-boon',3,'pact-of-the-chain'),
            $this->pick('eldritch-invocations',2,'eldritch-invocation-voice-of-the-chain-master')+['replacesKey'=>$old['key']],
        ]);
        self::assertArrayNotHasKey('eldritch-invocation-armor-of-shadows',$this->resolver->resolve($this->character));
        self::assertArrayHasKey('eldritch-invocation-voice-of-the-chain-master',$this->resolver->resolve($this->character));
        self::assertTrue((new \App\Service\PactInvocationAccess($this->db,$this->resolver))->hasChainPact($this->character));
        self::assertFalse($this->db->fetchOne('SELECT active FROM character_feature_choice WHERE key=?',[$old['key']]));
        self::assertSame(4,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
    }

    public function testMetamagicQuotasAndOptionalReplacementWindow(): void
    {
        $this->catalogue(); $this->levels('sorcerer', 3);
        $saved = $this->save([$this->pick('metamagic', 3, 'metamagic-subtle-spell'), $this->pick('metamagic', 3, 'metamagic-quickened-spell', 2)]);
        $reader = new FeatureChoiceReader($this->em);
        $this->levels('sorcerer', 1);
        $g = array_column($this->service->preview($this->character)['grants'], null, 'key')['metamagic-3'];
        self::assertFalse($reader->replacementAllowed($this->character, $g, 'sorcerer', [], [$g]));
        $flag = $this->em->getRepository(CharacterFeatureDefinition::class)->findOneBy(['slug'=>'sorcerous-versatility']);
        $this->em->persist(new CharacterFeatureAssignment($this->character, $flag)); $this->em->flush();
        $g = array_column($this->service->preview($this->character)['grants'], null, 'key')['metamagic-3'];
        self::assertTrue($reader->replacementAllowed($this->character, $g, 'sorcerer', [], [$g]));
        $this->levels('sorcerer', 6);
        $grants = array_filter($this->service->preview($this->character)['grants'], fn ($r) => $r['group_key']==='metamagic');
        self::assertSame(3, array_sum(array_column($grants, 'choice_count')));
        $this->levels('sorcerer', 7);
        $grants = array_filter($this->service->preview($this->character)['grants'], fn ($r) => $r['group_key']==='metamagic');
        self::assertSame(4, array_sum(array_column($grants, 'choice_count')));
    }

    public function testInvocationPactDependenciesAndClassLevelQuotas(): void
    {
        $this->catalogue(); $this->levels('warlock', 5);
        $this->save([$this->pick('pact-boon',3,'pact-of-the-blade'),
            $this->pick('eldritch-invocations',2,'eldritch-invocation-thirsting-blade'),
            $this->pick('eldritch-invocations',2,'eldritch-invocation-armor-of-shadows',2),
            $this->pick('eldritch-invocations',5,'eldritch-invocation-improved-pact-weapon')]);
        self::assertArrayHasKey('eldritch-invocation-thirsting-blade',$this->resolver->resolve($this->character));
        $g = array_column($this->service->preview($this->character)['grants'], null, 'key')['eldritch-invocations-2'];
        $opts = array_column($g['options'], null, 'featureKey');
        self::assertContains('classLevels:warlock', $opts['eldritch-invocation-lifedrinker']['reasons']);
        self::assertContains('spellsKnown:eldritch-blast', $opts['eldritch-invocation-agonizing-blast']['reasons']);
        self::assertContains('features:pact-of-the-chain', $opts['eldritch-invocation-voice-of-the-chain-master']['reasons']);
        $this->levels('warlock',13);
        $grants = array_filter($this->service->preview($this->character)['grants'], fn ($r) => $r['group_key']==='eldritch-invocations');
        self::assertSame(8, array_sum(array_column($grants,'choice_count')));
    }

    public function testTotemChoicesAreIndependentAtEachTier(): void
    {
        $this->catalogue(); $this->levels('barbarian',14,'totem-warrior');
        $this->save([$this->pick('totem-3',3,'totem-warrior-bear'), $this->pick('totem-6',6,'totem-warrior-eagle-6'), $this->pick('totem-14',14,'totem-warrior-wolf-14')]);
        $resolved = $this->resolver->resolve($this->character);
        foreach (['totem-warrior-bear','totem-warrior-eagle-6','totem-warrior-wolf-14'] as $key) self::assertArrayHasKey($key,$resolved);
        self::assertArrayNotHasKey('totem-warrior-tiger',$resolved);
        foreach ($this->service->preview($this->character)['grants'] as $g) if (str_starts_with($g['key'],'totem-')) {
            self::assertCount(5,$g['options']); self::assertSame('none',$g['replacement']);
        }
    }

    public function testChampionAndFighterShareOneOptionalReplacementPerLevel(): void
    {
        $this->catalogue(); $this->levels('fighter',11,'champion');
        $saved = $this->save([$this->pick('fighting-style-fighter',1,'fighting-style-defense'),$this->pick('fighting-style-champion',10,'fighting-style-dueling')]);
        $flag = $this->em->getRepository(CharacterFeatureDefinition::class)->findOneBy(['slug'=>'martial-versatility-fighter']);
        $this->em->persist(new CharacterFeatureAssignment($this->character,$flag)); $this->em->flush();
        $before = $this->service->preview($this->character);
        $this->levels('fighter',1,'champion');
        $old = array_column($saved['history'], null, 'grant_key');
        try {
            $this->service->applyLevel($this->character,$this->character->getClassLevels()->last(),$before,[
                $this->pick('fighting-style-fighter',1,'fighting-style-archery')+['replacesKey'=>$old['fighting-style-fighter-1']['key']],
                $this->pick('fighting-style-champion',10,'fighting-style-great-weapon-fighting')+['replacesKey'=>$old['fighting-style-champion-10']['key']],
            ]);
            self::fail('Two style replacements accepted');
        } catch (\DomainException $error) {
            self::assertStringContainsString('déjà utilisé',$error->getMessage());
            self::assertSame(2,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice WHERE active'));
            self::assertSame(2,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
        }
    }

    public function testLegacyAutomaticTotemsArePreservedUntilExplicitRegularization(): void
    {
        $catalogue = $this->catalogue(false); $this->levels('barbarian',3,'totem-warrior');
        $sub = $this->em->getRepository(\App\Entity\CharacterSubclass::class)->findOneBy(['slug'=>'totem-warrior']);
        foreach (['bear','wolf'] as $animal) {
            $feature = $this->em->getRepository(CharacterFeatureDefinition::class)->findOneBy(['slug'=>'totem-warrior-'.$animal]);
            $this->em->persist(CharacterFeatureRule::forSubclass($feature,$sub,3));
        }
        $this->em->flush(); $catalogue->run(true);
        self::assertSame(2,(int)$this->db->fetchOne('SELECT count(*) FROM feature_choice_legacy_rule'));
        self::assertArrayHasKey('totem-warrior-wolf',$this->resolver->resolve($this->character));
        $this->save([$this->pick('totem-3',3,'totem-warrior-bear')]);
        self::assertArrayNotHasKey('totem-warrior-wolf',$this->resolver->resolve($this->character));
        self::assertArrayHasKey('totem-warrior-bear',$this->resolver->resolve($this->character));
        self::assertSame([], $catalogue->run()['created']);
        self::assertSame(2,(int)$this->db->fetchOne('SELECT count(*) FROM feature_choice_legacy_rule'));
    }

    public function testTransientBuilderCharacterCanPreviewFirstLevelChoicesWithoutWrites(): void
    {
        $character = new Character($this->character->getCampaign(),'preview','Preview',Character::TYPE_PLAYER);
        $character->addClassLevel(new CharacterClassLevel($character,$this->class,1));
        $before = $this->db->fetchOne('SELECT count(*) FROM character');
        $view = $this->service->preview($character);
        self::assertSame(['first'],$view['missing']);
        self::assertNull($character->getId());
        self::assertSame($before,$this->db->fetchOne('SELECT count(*) FROM character'));
        self::assertSame([], $view['history']);
    }

    public function testFirstLevelChoiceCanBeSavedForANewCharacter(): void
    {
        $character = new Character($this->character->getCampaign(),'new-hero','New hero',Character::TYPE_PLAYER);
        $this->em->persist($character);
        $service = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class);
        $service->levelUp($character,$this->class,featureChoices:[$this->selection()]);
        self::assertSame(1,$character->getTotalLevel());
        self::assertSame([], $this->service->preview($character)['missing']);
        self::assertArrayHasKey('a',$this->resolver->resolve($character));
    }

    public function testExistingCharacterPreviewDoesNotWriteAndSingleChoiceFlowsToBothResolvers(): void
    {
        self::assertSame(['first'],$this->service->preview($this->character)['missing']);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
        $result=$this->save([$this->selection()]);
        self::assertSame([],$result['missing']);
        self::assertArrayHasKey('a',$this->resolver->resolve($this->character));
        self::assertCount(2,$this->resolver->acquisitionRules($this->character));
        self::assertNotNull($this->resolver->resolve($this->character)['a']->getChoiceProvenance());
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_assignment'));
    }
    public function testCumulativeRightsUseClassLevelNotGlobalLevel(): void
    {
        $this->grant('second',2,2);
        $other = new CharacterClass('other','Other',8,3); $this->em->persist($other);
        $this->addLevel($other);
        self::assertCount(1,$this->service->preview($this->character)['grants']);
        $this->addLevel();
        self::assertCount(2,$this->service->preview($this->character)['grants']);
        $this->save([$this->selection(),$this->selection('b','second',1),$this->selection('c','second',2)]);
        self::assertCount(4,$this->resolver->resolve($this->character));
    }
    public function testDuplicateOptionIsRejectedAtomically(): void
    {
        $this->db->update('feature_choice_grant',['choice_count'=>2],['key'=>'first']);
        try { $this->save([$this->selection(),$this->selection('a','first',2)]); self::fail(); }
        catch (\DomainException) { self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice')); }
    }
    public function testStaleDoubleSubmissionIsRejected(): void
    {
        $fingerprint=$this->service->preview($this->character)['fingerprint'];
        $this->save([$this->selection()]);
        $this->expectException(ConflictHttpException::class);
        $this->service->regularize($this->character,$this->owner,$fingerprint,[$this->selection()],'duplicate');
    }
    public function testPrerequisitesPermitSameBatchDependenciesButRejectCycles(): void
    {
        $this->db->update('feature_choice_grant',['choice_count'=>2],['key'=>'first']);
        $this->db->update('feature_choice_option',['prerequisites'=>'{"features":["a"],"classLevels":{"fixture-class":1}}'],['key'=>'b']);
        $this->save([$this->selection('b','first',1),$this->selection('a','first',2)]);
        self::assertArrayHasKey('b',$this->resolver->resolve($this->character));
        $this->db->update('feature_choice_option',['prerequisites'=>'{"features":["b"]}'],['key'=>'a']);
        self::assertArrayNotHasKey('a',$this->resolver->resolve($this->character));
        self::assertArrayNotHasKey('b',$this->resolver->resolve($this->character));
        self::assertCount(2,$this->service->preview($this->character)['issues']);
    }
    public function testSpellFactsFollowGrowingKnownFeaturesAndAreFreshAfterMutation(): void
    {
        $spell = new \App\Entity\SpellDefinition('fixture-spell','Fixture',0,\App\Enum\SpellSchool::cases()[0],'1 action','36 m','Instant','Fixture');
        $this->em->persist($spell); $this->em->flush();
        $this->db->insert('feature_spell_grant',['feature_id'=>$this->features['a']->getId(),'spell_id'=>$spell->getId(),'mode'=>'fixed','casting_ability'=>'CHA']);
        $grantId = $this->db->fetchOne('SELECT id FROM feature_spell_grant WHERE feature_id=?',[$this->features['a']->getId()]);
        $this->db->insert('character_feature_spell',['character_id'=>$this->character->getId(),'grant_id'=>$grantId,'spell_id'=>$spell->getId()]);
        $this->db->update('feature_choice_grant',['choice_count'=>2],['key'=>'first']);
        $this->db->update('feature_choice_option',['prerequisites'=>'{"anyOf":[{"spellsKnown":["fixture-spell"]},{"features":["missing"]}]}'],['key'=>'b']);
        // B is considered before A; its cached spell sources must be rechecked against the growing fixed point.
        $this->save([$this->selection('b','first',1),$this->selection('a','first',2)]);
        $reader = new FeatureChoiceReader($this->em);
        $base = $this->resolver->applicableRules($this->character,[],false);
        $full = $reader->evaluate($this->character,$base);
        self::assertCount(2,$full['valid']);
        self::assertSame(['already_selected'],$full['grants']['first']['options']['b']['reasons']);
        self::assertSame(array_column(array_values($full['valid']),'featureKey'),array_map(static fn ($r) => $r->getFeatureDefinition()->getSlug(),array_slice($reader->selectedRules($this->character,$base),count($base))));
        $this->db->executeStatement('UPDATE feature_spell_grant SET enabled=false WHERE id=?',[$grantId]);
        $fresh = $reader->evaluate($this->character,$base);
        self::assertCount(1,$fresh['valid']);
        self::assertSame(['anyOf'],$fresh['grants']['first']['options']['b']['reasons']);
        self::assertCount(count($base)+1,$reader->selectedRules($this->character,$base));
        $this->db->executeStatement('UPDATE feature_spell_grant SET enabled=true WHERE id=?',[$grantId]);
        self::assertCount(2,$reader->evaluate($this->character,$base)['valid']);
        $other = new Character($this->character->getCampaign(),'other','Other',Character::TYPE_PLAYER);
        self::assertSame(['spellsKnown:fixture-spell'],$reader->reasons($other,['spellsKnown'=>['fixture-spell']],['a'=>true]));
        self::assertSame([],$reader->reasons($this->character,['spellsKnown'=>['fixture-spell']],['a'=>true]));
        self::assertSame(['spellsKnown:fixture-spell'],$reader->reasons($this->character,['spellsKnown'=>['fixture-spell']],[]));
    }

    public function testSourceRetirementPreservesManualProvenanceAndHistory(): void
    {
        $this->save([$this->selection()]);
        $this->em->persist(new CharacterFeatureAssignment($this->character,$this->features['a']));
        $this->em->flush();
        self::assertCount(2,$this->resolver->resolve($this->character));
        $this->db->update('feature_choice_grant',['enabled'=>false],['key'=>'first'],['enabled'=>'boolean']);
        self::assertArrayHasKey('a',$this->resolver->resolve($this->character));
        self::assertCount(1,$this->service->preview($this->character)['history']);
        self::assertCount(1,$this->service->preview($this->character)['issues']);
    }
    public function testTwoBuildsShareDefinitionsButNotChoicesOrReplacementBudgets(): void
    {
        $first = $this->character->getDefaultBuild();
        $second = new \App\Entity\CharacterBuild($this->character, 'Second');
        $this->em->flush();
        $oldFirst = $this->save([$this->selection('a')])['history'][0]['key'];
        $view = $this->service->preview($this->character, $second);
        self::assertSame([], $view['history']);
        $secondView = $this->service->regularize($this->character, $this->owner, $view['fingerprint'], [$this->selection('b')], 'Second choice', build: $second);
        $oldSecond = $secondView['history'][0]['key'];
        self::assertSame($first, $this->character->getActiveBuild());
        self::assertArrayHasKey('a', $this->resolver->resolve($this->character, build: $first));
        self::assertArrayNotHasKey('b', $this->resolver->resolve($this->character, build: $first));
        self::assertArrayHasKey('b', $this->resolver->resolve($this->character, build: $second));
        self::assertArrayNotHasKey('a', $this->resolver->resolve($this->character, build: $second));
        $this->db->update('feature_choice_group', ['replacement'=>'class-level'], ['key'=>'family']);
        $beforeFirst = $this->service->preview($this->character, $first);
        $beforeSecond = $this->service->preview($this->character, $second);
        $level = $this->addLevel();
        $this->service->applyLevel($this->character, $level, $beforeFirst, [$this->selection('b') + ['replacesKey'=>$oldFirst]]);
        $this->character->setActiveBuild($second);
        $this->em->flush();
        $this->service->applyLevel($this->character, $level, $beforeSecond, [$this->selection('a') + ['replacesKey'=>$oldSecond]]);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM character_feature_choice WHERE event_key IS NOT NULL'));
        self::assertArrayHasKey('b', $this->resolver->resolve($this->character, build: $first));
        self::assertArrayNotHasKey('a', $this->resolver->resolve($this->character, build: $first));
        self::assertArrayHasKey('a', $this->resolver->resolve($this->character, build: $second));
        self::assertArrayNotHasKey('b', $this->resolver->resolve($this->character, build: $second));
        self::assertCount(2, $this->service->preview($this->character, $first)['history']);
        self::assertCount(2, $this->service->preview($this->character, $second)['history']);
        // A key from the other build is never a replacement candidate.
        $foreignKey = $this->db->fetchOne('SELECT key FROM character_feature_choice WHERE build_id=? AND active', [$first->getId()]);
        $this->expectException(\DomainException::class);
        $this->service->applyLevel($this->character, $level, $this->service->preview($this->character), [$this->selection('c') + ['replacesKey'=>$foreignKey]]);
    }

    public function testBackgroundChoicesLegacyRightsAndReplacementsAreBuildScoped(): void
    {
        $background = new \App\Entity\CharacterBackground('choices-background', 'Background');
        $first = $this->character->getDefaultBuild();
        $second = new \App\Entity\CharacterBuild($this->character, 'Second');
        foreach ([$first, $second] as $build) $build->setBackground($background);
        $rule = CharacterFeatureRule::forBackground($this->features['source'], $background);
        $legacyRule = CharacterFeatureRule::forBackground($this->features['a'], $background);
        $this->em->persist($background); $this->em->persist($rule); $this->em->persist($legacyRule); $this->em->flush();
        $this->db->update('feature_choice_grant', ['rule_id'=>$rule->getId()], ['key'=>'first']);
        $this->db->insert('feature_choice_rule_gate', ['rule_id'=>$legacyRule->getId(), 'group_key'=>'family']);
        foreach ([$first, $second] as $build) $this->db->insert('feature_choice_legacy_rule', [
            'character_id'=>$this->character->getId(), 'rule_id'=>$legacyRule->getId(), 'build_id'=>$build->getId(),
        ]);
        $reader = new FeatureChoiceReader($this->em);
        self::assertTrue(FeatureChoiceReader::isBuildScoped($rule));
        self::assertCount(1, $reader->legacyAttributions($this->character, $second));
        $firstView = $this->save([$this->selection('a')]);
        $firstFingerprint = $firstView['fingerprint'];
        $firstHistory = $firstView['history'];
        self::assertSame([], $reader->legacyAttributions($this->character, $first));
        self::assertCount(1, $reader->legacyAttributions($this->character, $second));
        $secondBefore = $this->service->preview($this->character, $second);
        self::assertNotSame($firstFingerprint, $secondBefore['fingerprint']);
        $secondView = $this->service->regularize($this->character, $this->owner, $secondBefore['fingerprint'], [$this->selection('b')], 'Background choice', build: $second);
        self::assertSame([], $reader->legacyAttributions($this->character, $second));
        self::assertSame($firstFingerprint, $this->service->preview($this->character, $first)['fingerprint']);
        self::assertSame($firstHistory, $this->service->preview($this->character, $first)['history']);
        self::assertArrayHasKey('a', $this->resolver->resolve($this->character));
        self::assertArrayNotHasKey('b', $this->resolver->resolve($this->character));
        self::assertArrayHasKey('b', $this->resolver->resolve($this->character, build: $second));
        self::assertArrayNotHasKey('a', $this->resolver->resolve($this->character, build: $second));
        $old = $secondView['history'][0];
        $secondView = $this->service->regularize($this->character, $this->owner, $secondView['fingerprint'], [
            $this->selection('c') + ['replacesKey'=>$old['key']],
        ], 'Background replacement', build: $second);
        self::assertCount(2, $secondView['history']);
        $replacement = array_values(array_filter($secondView['history'], static fn ($row) => $row['option_key'] === 'c'))[0];
        self::assertSame($old['key'], $replacement['replaces_key']);
        self::assertSame($old['provenance'], $replacement['provenance']);
        self::assertSame($second->getId(), $replacement['build_id']);
        self::assertSame($firstHistory, $reader->history($this->character, $first));
        self::assertSame($first, $this->character->getActiveBuild());
        $second->setBackground(null);
        self::assertArrayNotHasKey('c', $this->resolver->resolve($this->character, build: $second));
        self::assertCount(2, $reader->history($this->character, $second), 'Losing a background must not delete history.');
        $second->setBackground($background);
        $this->em->flush();
        $this->expectException(\DomainException::class);
        $this->service->regularize($this->character, $this->owner, $this->service->preview($this->character, $second)['fingerprint'], [
            $this->selection('b') + ['replacesKey'=>$firstHistory[0]['key']],
        ], 'Invalid cross-build replacement', build: $second);
    }

    public function testBackgroundScopeRejectsAmbiguousSources(): void
    {
        $background = new \App\Entity\CharacterBackground('ambiguous-background', 'Background');
        $rule = CharacterFeatureRule::forBackground($this->features['source'], $background);
        (new \ReflectionProperty($rule, 'characterClass'))->setValue($rule, $this->class);
        $this->expectException(\DomainException::class);
        FeatureChoiceReader::isBuildScoped($rule);
    }

    public function testCommonProgressionChoicesRemainSharedBetweenBuilds(): void
    {
        $progression = new \App\Entity\ProgressionDefinition('shared-choices', 'Shared choices');
        $assignment = new \App\Entity\CharacterProgression($this->character, $progression);
        $this->character->addProgression($assignment);
        $rule = CharacterFeatureRule::forProgression($this->features['source'], $progression, 1);
        $second = new \App\Entity\CharacterBuild($this->character, 'Second');
        foreach ([$progression, $assignment, $rule] as $entity) $this->em->persist($entity);
        $this->em->flush();
        self::assertFalse(FeatureChoiceReader::isBuildScoped($rule));
        $this->db->insert('feature_choice_grant', ['key'=>'progression', 'group_key'=>'family', 'rule_id'=>$rule->getId(), 'choice_count'=>1]);
        // Acquisitions use irreversible progression history, without an implicit session.
        $progression->setIrreversible(true);
        $assignment->recordReachedValue(1);
        $this->em->flush();
        $this->save([$this->selection('c', 'progression')]);
        foreach ([$this->character->getDefaultBuild(), $second] as $build) {
            $history = $this->service->preview($this->character, $build)['history'];
            self::assertCount(1, $history);
            self::assertNull($history[0]['build_id']);
            self::assertArrayHasKey('c', $this->resolver->resolve($this->character, build: $build));
        }
    }

    public function testCommonRaceChoiceAndExplicitForeignBuildGuard(): void
    {
        $race = new \App\Entity\CharacterRace('shared', 'Shared');
        $this->character->setRace($race);
        $rule = CharacterFeatureRule::forRace($this->features['source'], $race);
        $this->em->persist($race); $this->em->persist($rule);
        $second = new \App\Entity\CharacterBuild($this->character, 'Second');
        $this->em->flush();
        $this->db->insert('feature_choice_grant', ['key'=>'shared', 'group_key'=>'family', 'rule_id'=>$rule->getId(), 'choice_count'=>1]);
        $this->save([$this->selection('a'), $this->selection('c', 'shared')]);
        $view = $this->service->preview($this->character, $second);
        self::assertCount(1, $view['history']);
        self::assertNull($view['history'][0]['build_id']);
        self::assertArrayHasKey('c', $this->resolver->resolve($this->character, build: $second));
        self::assertArrayNotHasKey('a', $this->resolver->resolve($this->character, build: $second));
        $this->service->regularize($this->character, $this->owner, $view['fingerprint'], [
            $this->selection('b', 'shared') + ['replacesKey'=>$view['history'][0]['key']],
        ], 'Shared replacement from inactive build', build: $second);
        foreach ([$this->character->getDefaultBuild(), $second] as $build) {
            self::assertArrayHasKey('b', $this->resolver->resolve($this->character, build: $build));
            self::assertArrayNotHasKey('c', $this->resolver->resolve($this->character, build: $build));
        }
        $foreign = new Character($this->character->getCampaign(), 'foreign', 'Foreign', Character::TYPE_PLAYER);
        $this->expectException(\InvalidArgumentException::class);
        $this->service->preview($this->character, $foreign->getDefaultBuild());
    }

    private function restoreUnscopedChoiceSchema(): void
    {
        $this->db->executeStatement('ALTER TABLE character_feature_choice DROP COLUMN build_id');
        $this->db->executeStatement('ALTER TABLE feature_choice_legacy_rule DROP COLUMN build_id');
        $this->db->executeStatement('CREATE UNIQUE INDEX uniq_feature_choice_slot ON character_feature_choice(character_id,grant_key,slot) WHERE active');
        $this->db->executeStatement('CREATE UNIQUE INDEX uniq_feature_choice_event ON character_feature_choice(character_id,event_key) WHERE event_key IS NOT NULL');
        $this->db->executeStatement('ALTER TABLE feature_choice_legacy_rule ADD PRIMARY KEY(character_id,rule_id)');
    }

    public function testScopeMigrationPreservesAcquisitionsAndLegacyRights(): void
    {
        $old = $this->save([$this->selection('a')])['history'][0]['key'];
        $this->save([$this->selection('b') + ['replacesKey'=>$old]]);
        $ruleId = $this->db->fetchOne("SELECT rule_id FROM feature_choice_grant WHERE key='first'");
        $this->db->insert('feature_choice_legacy_rule', ['character_id'=>$this->character->getId(), 'rule_id'=>$ruleId, 'build_id'=>$this->character->getDefaultBuild()->getId()]);
        $this->restoreUnscopedChoiceSchema();
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_feature_choice ORDER BY key');
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        $after = $this->db->fetchAllAssociative('SELECT * FROM character_feature_choice ORDER BY key');
        foreach ($after as &$row) {
            self::assertSame($this->character->getDefaultBuild()->getId(), $row['build_id']);
            unset($row['build_id']);
        }
        unset($row);
        self::assertSame($before, $after);
        self::assertSame($this->character->getDefaultBuild()->getId(), $this->db->fetchOne('SELECT build_id FROM feature_choice_legacy_rule'));
    }

    public function testScopeMigrationClassifiesEveryRepresentedSource(): void
    {
        $race = new \App\Entity\CharacterRace('scope-race', 'Race');
        $feat = new \App\Entity\Feat('scope-feat', 'Feat');
        $subclass = new \App\Entity\CharacterSubclass($this->class, 'scope-subclass', 'Subclass');
        $progression = new \App\Entity\ProgressionDefinition('scope-progression', 'Progression');
        $rules = [
            'race'=>CharacterFeatureRule::forRace($this->features['source'], $race),
            'feat'=>CharacterFeatureRule::forFeat($this->features['source'], $feat),
            'subclass'=>CharacterFeatureRule::forSubclass($this->features['source'], $subclass, 1),
            'progression'=>CharacterFeatureRule::forProgression($this->features['source'], $progression, 1),
        ];
        foreach ([$race, $feat, $subclass, $progression, ...array_values($rules)] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->restoreUnscopedChoiceSchema();
        foreach ($rules as $source => $rule) {
            $this->db->insert('feature_choice_grant', ['key'=>$source, 'group_key'=>'family', 'rule_id'=>$rule->getId(), 'choice_count'=>1]);
            $this->db->insert('character_feature_choice', ['key'=>md5($source), 'character_id'=>$this->character->getId(), 'grant_key'=>$source, 'option_key'=>'a', 'slot'=>1, 'acquired_position'=>4, 'provenance'=>'{}']);
            $this->db->insert('feature_choice_legacy_rule', ['character_id'=>$this->character->getId(), 'rule_id'=>$rule->getId()]);
        }
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_feature_choice ORDER BY key');
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        foreach ($rules as $source => $rule) {
            $expected = in_array($source, ['feat', 'subclass'], true) ? $this->character->getDefaultBuild()->getId() : null;
            self::assertSame($expected, $this->db->fetchOne('SELECT build_id FROM character_feature_choice WHERE grant_key=?', [$source]));
            self::assertSame($expected, $this->db->fetchOne('SELECT build_id FROM feature_choice_legacy_rule WHERE rule_id=?', [$rule->getId()]));
            self::assertSame($expected !== null, FeatureChoiceReader::isBuildScoped($rule));
        }
        $after = $this->db->fetchAllAssociative('SELECT * FROM character_feature_choice ORDER BY key');
        foreach ($after as &$row) unset($row['build_id']);
        unset($row);
        self::assertSame($before, $after);
    }

    public function testScopeMigrationRefusesContradictoryProvenanceBeforeChangingRows(): void
    {
        $this->save([$this->selection('a')]);
        $this->restoreUnscopedChoiceSchema();
        $this->db->executeStatement("UPDATE character_feature_choice SET provenance = jsonb_build_object('classKey','unknown-source')");
        $this->db->executeStatement('SAVEPOINT scope_migration');
        try {
            \App\Tests\FeatureChoiceScopeSchema::install($this->db);
            self::fail('Ambiguous provenance must not receive a scope.');
        } catch (\Doctrine\DBAL\Exception\DriverException $exception) {
            self::assertStringContainsString('Ambiguous choice provenance', $exception->getMessage());
        } finally {
            $this->db->executeStatement('ROLLBACK TO SAVEPOINT scope_migration');
        }
        self::assertArrayNotHasKey('build_id', $this->db->createSchemaManager()->listTableColumns('character_feature_choice'));
        self::assertSame('unknown-source', $this->db->fetchOne("SELECT provenance->>'classKey' FROM character_feature_choice"));
    }

    public function testReplacementRetainsHistoryAndConsumesOnlyOneLevelEvent(): void
    {
        $old=$this->save([$this->selection()])['history'][0]['key'];
        $this->db->update('feature_choice_group',['replacement'=>'class-level'],['key'=>'family']);
        $before=$this->service->preview($this->character);
        $level=$this->addLevel();
        $this->service->applyLevel($this->character,$level,$before,[...[$this->selection('b')+['replacesKey'=>$old]]]);
        self::assertArrayNotHasKey('a',$this->resolver->resolve($this->character));
        self::assertArrayHasKey('b',$this->resolver->resolve($this->character));
        self::assertCount(2,$this->service->preview($this->character)['history']);
    }
    public function testNewLevelCannotLeaveNewRightsIncomplete(): void
    {
        $this->grant('second',2,1);
        $before=$this->service->preview($this->character);
        $level=$this->addLevel();
        $this->expectException(\DomainException::class);
        $this->service->applyLevel($this->character,$level,$before,[]);
    }

    public function testProjectedRightsAreReadOnlyAndShowReplacementPolicy(): void
    {
        $this->grant('second',2,2);
        $this->db->update('feature_choice_group',['replacement'=>'class-level'],['key'=>'family']);
        $preview=$this->service->previewLevel($this->character,'fixture-class',null);
        self::assertCount(2,$preview['grants']);
        self::assertTrue($preview['grants'][0]['replacementAvailable']);
        self::assertSame(1,$this->character->getTotalLevel());
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
    }

    public function testExistingCharacterWithoutAnyGrantCanLevelUp(): void
    {
        $this->db->executeStatement('DELETE FROM feature_choice_grant');
        $service = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class);
        $service->levelUp($this->character, $this->class);
        self::assertSame(2, $this->character->getTotalLevel());
        self::assertSame([], $this->service->preview($this->character)['missing']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
    }

    public function testFullLevelUpRollsBackWhenMandatoryChoiceIsMissing(): void
    {
        $this->grant('second',2,1);
        $id=$this->character->getId();
        $service=$this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class);
        try { $service->levelUp($this->character,$this->class); self::fail('Missing choice accepted'); }
        catch (\DomainException $error) {
            self::assertStringContainsString('obligatoire',$error->getMessage());
            self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM character_class_level WHERE character_id=?',[$id]));
            self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_choice'));
        }
    }

    public function testFullLevelUpPersistsOnlyNewChoicesAndLeavesHistoricalMissingRights(): void
    {
        $this->grant('second',2,1);
        $service=$this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterLevelUpService::class);
        $service->levelUp($this->character,$this->class,featureChoices:[$this->selection('b','second')]);
        self::assertSame(2,$this->character->getTotalLevel());
        self::assertSame(['first'],$this->service->preview($this->character)['missing']);
        self::assertArrayHasKey('b',$this->resolver->resolve($this->character));
    }

    public function testMultipleChoiceProvenancesAreNotDuplicatedAndSurviveOneSourceRetirement(): void
    {
        $this->save([$this->selection()]);
        $this->db->insert('feature_choice_group',['key'=>'other-family','name'=>'Other']);
        $this->db->insert('feature_choice_option',['key'=>'other-a','group_key'=>'other-family','feature_id'=>$this->features['a']->getId()]);
        $rule=CharacterFeatureRule::forClass($this->features['b'],$this->class,1);
        $this->em->persist($rule); $this->em->flush();
        $this->db->insert('feature_choice_grant',['key'=>'other-grant','group_key'=>'other-family','rule_id'=>$rule->getId(),'choice_count'=>1]);
        $this->save([$this->selection('other-a','other-grant')]);
        self::assertCount(4,$this->resolver->applicableRules($this->character));
        self::assertCount(3,$this->resolver->resolve($this->character));
        $this->db->update('feature_choice_grant',['enabled'=>false],['key'=>'first'],['enabled'=>'boolean']);
        self::assertArrayHasKey('a',$this->resolver->resolve($this->character));
    }

    public function testUnknownPrerequisitesFailClosedAndDoNotWrite(): void
    {
        $this->db->update('feature_choice_option',['prerequisites'=>'{"unknown":true}'],['key'=>'a']);
        self::assertContains('unsupported_prerequisite',$this->service->preview($this->character)['grants'][0]['options'][0]['reasons']);
        $this->expectException(\DomainException::class);
        $this->save([$this->selection()]);
    }

    public function testAnotherOwnerCannotRegularize(): void
    {
        $other=(new User())->setEmail('other@example.invalid')->setPassword('unused');
        $this->em->persist($other); $this->em->flush();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
        $this->service->regularize($this->character,$other,$this->service->preview($this->character)['fingerprint'],[$this->selection()],'forged');
    }

    public function testResourcesAndProgressionsArePreservedAndArmorEffectsUseExistingEngine(): void
    {
        $resource=new \App\Entity\TrackableResourceDefinition('fixture-resource','Resource',\App\Enum\ResourceRechargeType::LongRest,\App\Enum\ResourceMaximumType::Fixed,3);
        $this->features['a']->setResourceDefinition($resource)->configureArmorClassEffects([
            ['key'=>'fixture-bonus','label'=>'Fixture','type'=>'bonus','value'=>1],
        ]);
        $session=new \App\Entity\GameSession($this->character->getCampaign(),'fixture-session','Session');
        $state=new \App\Entity\CharacterSessionState($session,$this->character);
        $state->setState(['resources'=>[['id'=>'fixture-resource','currentValue'=>1],['id'=>'unrelated','currentValue'=>0]],
            'progressions'=>[['id'=>'unrelated','currentValue'=>7]], 'hitPoints'=>['current'=>9]]);
        foreach ([$resource,$session,$state] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->save([$this->selection()]);
        self::assertSame(1,$state->getState()['resources'][0]['currentValue']);
        self::assertSame(0,$state->getState()['resources'][1]['currentValue']);
        self::assertSame(7,$state->getState()['progressions'][0]['currentValue']);
        self::assertSame(['current'=>9],$state->getState()['hitPoints']);
        $profile=$this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterProfileSerializer::class)->serialize($this->character);
        self::assertSame(11,$profile['armorClass']['value']);
        self::assertContains('A',array_column($profile['armorClass']['contributions'],'source'));
    }

    public function testFeatureGrantedSpellAcquisitionUsesChoiceProvenance(): void
    {
        $spell=new \App\Entity\SpellDefinition('fixture-spell','Spell',0,\App\Enum\SpellSchool::cases()[0],'1 action','Contact','Instant','Test');
        $this->em->persist($spell); $this->em->flush();
        $this->db->insert('feature_spell_grant',['feature_id'=>$this->features['a']->getId(),'spell_id'=>$spell->getId(),'mode'=>'fixed','casting_ability'=>'INT']);
        $result=$this->save([$this->selection()]);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_spell WHERE active'));
        $status=$this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterFeatureSpellService::class)->status($this->character);
        self::assertSame([$result['history'][0]['key']],$status['known'][0]['castingRulesResolution']['provenance']['choiceKeys']);
        $this->save([$this->selection('b')+['replacesKey'=>$result['history'][0]['key']]]);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_spell WHERE active'));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_spell'));
    }

    public function testSubclassRestrictionIsEnforcedBySourceRule(): void
    {
        $subclass=new \App\Entity\CharacterSubclass($this->class,'fixture-subclass','Subclass');
        $this->em->persist($subclass); $this->em->flush();
        $rule=CharacterFeatureRule::forSubclass($this->features['source'],$subclass,1);
        $this->em->persist($rule); $this->em->flush();
        $this->db->insert('feature_choice_grant',['key'=>'subclass-grant','group_key'=>'family','rule_id'=>$rule->getId(),'choice_count'=>1]);
        self::assertCount(1,$this->service->preview($this->character)['grants']);
    }

    public function testConsumedReplacementCannotBeUsedTwiceInTheSameLevel(): void
    {
        $old=$this->save([$this->selection()])['history'][0]['key'];
        $this->db->update('feature_choice_group',['replacement'=>'class-level'],['key'=>'family']);
        $before=$this->service->preview($this->character);
        $level=$this->addLevel();
        $this->service->applyLevel($this->character,$level,$before,[$this->selection('b')+['replacesKey'=>$old]]);
        $active=array_values(array_filter($this->service->preview($this->character)['history'],fn ($r)=>$r['active']))[0];
        $this->expectException(\DomainException::class);
        $this->service->applyLevel($this->character,$level,$before,[$this->selection('c')+['replacesKey'=>$active['key']]]);
    }

    public function testCharacterDeletionRollsBackAfterFirstDeletion(): void
    {
        [$ids, $state] = $this->deletionCommandFixture();
        $this->installDeletionFailure($ids, $state);
        $before = $this->invocationSnapshot();
        $stateBefore = $state->getState();
        $depth = $this->db->getTransactionNestingLevel();
        try {
            $this->kernel->getContainer()->get('test.service_container')
                ->get(\App\Service\CharacterDeletion::class)->delete($ids, true);
            self::fail('The second deletion must fail after the first deletion and HP termination.');
        } catch (\Doctrine\DBAL\Exception\DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());
            self::assertStringContainsString('forced_after_first_delete_and_effect_termination', $exception->getMessage());
        }
        self::assertSame($depth, $this->db->getTransactionNestingLevel());
        self::assertSame($before, $this->invocationSnapshot());
        self::assertSame($stateBefore, $state->getState());
        $this->em->flush();
        self::assertSame($before, $this->invocationSnapshot(), 'A later flush must not replay rolled-back changes.');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deletionCommandCases')]
    public function testCharacterDeletionCommand(string $scenario, int $status, string $message): void
    {
        [$ids, $state] = $this->deletionCommandFixture();
        if ($scenario === 'sql-failure') $this->installDeletionFailure($ids, $state);
        if ($scenario === 'sql-apply-failure') $this->installDeletionFailure($ids, $state, true);
        $before = $this->invocationSnapshot();
        $stateBefore = $state->getState();
        $application = new \Symfony\Bundle\FrameworkBundle\Console\Application($this->kernel);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($application->find('app:character:delete'));
        $arguments = ['ids' => array_map('strval', $ids)];
        if ($scenario !== 'simulation') $arguments['--apply'] = true;
        if ($scenario === 'missing') $arguments['ids'][] = '2147483647';
        $tester->setInputs([$scenario === 'incorrect' ? 'supprimer' : 'SUPPRIMER']);
        self::assertSame($status, $tester->execute($arguments, ['interactive' => $scenario !== 'non-interactive']), $tester->getDisplay());
        self::assertStringContainsString($message, $tester->getDisplay());
        if ($scenario === 'sql-apply-failure') {
            self::assertSame(2, (int) $this->db->fetchOne('SELECT last_value FROM pg_temp.deletion_failure_pass'));
        }
        if ($scenario === 'confirmed') {
            foreach ($ids as $id) self::assertFalse($this->db->fetchOne('SELECT id FROM "character" WHERE id=?', [$id]));
            self::assertSame(['current' => 8, 'maximumAdjustment' => 0], $state->getState()['hitPoints']);
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_active_effect'));
            self::assertSame($state->getCharacter()->getId(), (int) $this->db->fetchOne('SELECT id FROM "character" WHERE id=?', [$state->getCharacter()->getId()]));
            return;
        }
        self::assertSame($before, $this->invocationSnapshot());
        self::assertSame($stateBefore, $state->getState());
        $this->em->flush();
        self::assertSame($before, $this->invocationSnapshot());
    }

    public static function deletionCommandCases(): iterable
    {
        yield 'Simulation' => ['simulation', 0, 'Aucune suppression enregistrée'];
        yield 'Non interactive apply' => ['non-interactive', 1, 'confirmation interactive est obligatoire'];
        yield 'Incorrect confirmation' => ['incorrect', 0, 'Suppression annulée'];
        yield 'Confirmed apply' => ['confirmed', 0, '2 personnage(s) supprimé(s)'];
        yield 'Missing identifier' => ['missing', 1, 'personnages sont introuvables'];
        yield 'SQL failure' => ['sql-failure', 1, 'forced_after_first_delete_and_effect_termination'];
        yield 'SQL failure after confirmation' => ['sql-apply-failure', 1, 'forced_after_first_delete_and_effect_termination'];
    }

    private function deletionCommandFixture(): array
    {
        $this->save([$this->selection()]);
        $campaign = $this->character->getCampaign();
        $second = new Character($campaign, 'second-deletion', 'Second deletion', Character::TYPE_PLAYER);
        $target = new Character($campaign, 'rollback-beneficiary', 'Rollback beneficiary', Character::TYPE_PLAYER);
        $level = new CharacterClassLevel($target, $this->class, 1, hitPointGain: 8,
            hitPointGainMethod: \App\Enum\HitPointGainMethod::FirstLevel);
        $target->addClassLevel($level);
        $session = new \App\Entity\GameSession($campaign, 'deletion-command', 'Deletion command');
        $state = new \App\Entity\CharacterSessionState($session, $target, ['hitPoints' => ['current' => 8, 'maximumAdjustment' => 0]]);
        $sourceState = new \App\Entity\CharacterSessionState($session, $this->character,
            ['resources' => [['id' => 'fixture', 'currentValue' => 2]]]);
        foreach ([$second, $target, $level, $session, $state, $sourceState] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $boost = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterHitPointBoostService::class);
        $boost->applyHitPointBoost($this->character, $state, 'aid', 5);
        $boost->applyHitPointBoost($this->character, $state, 'heroes-feast', 7);
        $this->em->flush();
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_active_effect'));
        self::assertSame(['current' => 20, 'maximumAdjustment' => 12], $state->getState()['hitPoints']);
        return [[$this->character->getId(), $second->getId()], $state];
    }

    private function installDeletionFailure(array $ids, \App\Entity\CharacterSessionState $state, bool $afterSimulation = false): void
    {
        foreach (['character', 'character_active_effect', 'character_session_state', 'character_feature_choice'] as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        }
        // A temporary test-only sequence survives the dry-run rollback to distinguish the apply pass.
        if ($afterSimulation) $this->db->executeStatement('CREATE TEMP SEQUENCE deletion_failure_pass');
        $this->db->executeStatement(<<<'SQL'
CREATE FUNCTION pg_temp.fail_second_character_deletion() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.id = TG_ARGV[1]::int THEN
        IF EXISTS (SELECT 1 FROM pg_temp.character WHERE id = TG_ARGV[0]::int)
            OR EXISTS (SELECT 1 FROM pg_temp.character_feature_choice WHERE character_id = TG_ARGV[0]::int)
            OR EXISTS (SELECT 1 FROM pg_temp.character_session_state WHERE character_id = TG_ARGV[0]::int)
            OR EXISTS (SELECT 1 FROM pg_temp.character_active_effect WHERE source_character_id = TG_ARGV[0]::int)
            OR NOT EXISTS (SELECT 1 FROM pg_temp.character_session_state WHERE id = TG_ARGV[2]::int
                AND state->'hitPoints'->>'maximumAdjustment' = '0' AND state->'hitPoints'->>'current' = '8') THEN
            RAISE EXCEPTION 'failure_fixture_preconditions_not_met';
        END IF;
        IF TG_ARGV[3] = '1' THEN
            IF nextval('pg_temp.deletion_failure_pass') = 1 THEN RETURN OLD; END IF;
        END IF;
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'forced_after_first_delete_and_effect_termination';
    END IF;
    RETURN OLD;
END $$
SQL);
        $this->db->executeStatement(sprintf(
            "CREATE TRIGGER fail_second_character_deletion BEFORE DELETE ON pg_temp.character
             FOR EACH ROW EXECUTE FUNCTION pg_temp.fail_second_character_deletion('%d', '%d', '%d', '%d')",
            $ids[0], $ids[1], $state->getId(), (int) $afterSimulation,
        ));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deletionHitPointEffects')]
    public function testCharacterDeletionTerminatesHitPointEffects(string $type, string $otherType, int $amount, ?string $missingContext = null): void
    {
        $container = $this->kernel->getContainer()->get('test.service_container');
        $campaign = $this->character->getCampaign();
        $target = new Character($campaign, 'beneficiary', 'Beneficiary', Character::TYPE_PLAYER);
        $other = new Character($campaign, 'other-caster', 'Other caster', Character::TYPE_PLAYER);
        $level = new CharacterClassLevel($target, $this->class, 1, hitPointGain: 8,
            hitPointGainMethod: \App\Enum\HitPointGainMethod::FirstLevel);
        $target->addClassLevel($level);
        $origin = new \App\Entity\GameSession($campaign, 'origin', 'Origin');
        $unrelated = new \App\Entity\GameSession($campaign, 'unrelated', 'Unrelated');
        $state = new \App\Entity\CharacterSessionState($origin, $target,
            ['hitPoints' => ['current' => 8, 'maximumAdjustment' => 2], 'progressions' => []]);
        $otherState = new \App\Entity\CharacterSessionState($unrelated, $target,
            ['hitPoints' => ['current' => 3, 'maximumAdjustment' => 1]]);
        foreach ([$target, $other, $level, $origin, $unrelated, $state, $otherState] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $boost = $container->get(\App\Service\CharacterHitPointBoostService::class);
        $boost->applyHitPointBoost($this->character, $state, $type, $amount);
        $boost->applyHitPointBoost($other, $state, $otherType, 7);
        $this->em->flush();
        $id = $this->character->getId();
        if ($missingContext === 'origin') {
            $this->db->executeStatement('UPDATE character_active_effect SET origin_session_id = NULL WHERE source_character_id = ?', [$id]);
        } elseif ($missingContext === 'state') {
            $this->db->delete('character_session_state', ['id' => $state->getId()]);
            $this->em->detach($state);
        }
        $otherEffect = $this->db->fetchAssociative('SELECT * FROM character_active_effect WHERE source_character_id = ?', [$other->getId()]);
        $before = $this->invocationSnapshot();
        $deletion = $container->get(\App\Service\CharacterDeletion::class);
        if ($missingContext !== null) {
            try {
                $deletion->delete([$id], true);
                self::fail('Missing session context must prevent deletion.');
            } catch (\DomainException $exception) {
                self::assertStringContainsString('session d’origine introuvable', $exception->getMessage());
            }
            $this->em->flush();
            self::assertSame($before, $this->invocationSnapshot());
            return;
        }
        $deletion->delete([$id]);
        self::assertSame($before, $this->invocationSnapshot());
        $this->em->flush();
        self::assertSame($before, $this->invocationSnapshot(), 'A later flush must not persist simulated changes.');
        $deletion->delete([$id], true);
        self::assertFalse($this->db->fetchOne('SELECT id FROM "character" WHERE id = ?', [$id]));
        self::assertSame($target->getId(), (int) $this->db->fetchOne('SELECT id FROM "character" WHERE id = ?', [$target->getId()]));
        self::assertSame(['current' => 17, 'maximumAdjustment' => 9], $state->getState()['hitPoints']);
        self::assertSame(['current' => 3, 'maximumAdjustment' => 1], $otherState->getState()['hitPoints']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_active_effect WHERE source_character_id = ?', [$id]));
        self::assertSame($otherEffect, $this->db->fetchAssociative('SELECT * FROM character_active_effect WHERE id = ?', [$otherEffect['id']]));
        $persisted = json_decode($this->db->fetchOne('SELECT state FROM character_session_state WHERE id = ?', [$state->getId()]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($state->getState()['hitPoints'], $persisted['hitPoints']);
        $persistedOther = json_decode($this->db->fetchOne('SELECT state FROM character_session_state WHERE id = ?', [$otherState->getId()]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($otherState->getState()['hitPoints'], $persistedOther['hitPoints']);
    }

    public static function deletionHitPointEffects(): iterable
    {
        yield 'Aide' => ['aid', 'heroes-feast', 5];
        yield 'Festin des héros' => ['heroes-feast', 'aid', 12];
        yield 'Missing origin' => ['aid', 'heroes-feast', 5, 'origin'];
        yield 'Missing state' => ['heroes-feast', 'aid', 12, 'state'];
    }

    public function testCharacterDeletionRemovesTransferredPactBook(): void
{
    $this->installDeletionSqlConstraints();
    $this->catalogue();
    $this->levels('warlock', 3);
    $this->save([$this->pick('pact-boon', 3, 'pact-of-the-tome')]);

    $book = $this->em
        ->getRepository(\App\Entity\CharacterMagicItem::class)
        ->findOneBy(['pactOwner' => $this->character]);

    self::assertNotNull($book);

    $other = new Character(
        $this->character->getCampaign(),
        'holder',
        'Holder',
        Character::TYPE_PLAYER
    );

    $this->em->persist($other);
    $book->transferTo($other);
    $this->em->flush();

    $deletion = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterDeletion::class);
    $before = $this->invocationSnapshot();
    $deletion->delete([$this->character->getId()]);
    self::assertSame($before, $this->invocationSnapshot());
    $deletion->delete([$this->character->getId()], true);

    self::assertFalse($this->db->fetchOne(
        'SELECT id FROM character_magic_item WHERE id = ?',
        [$book->getId()]
    ));

    self::assertSame($other->getId(), (int) $this->db->fetchOne(
        'SELECT id FROM "character" WHERE id = ?',
        [$other->getId()]
    ));
}

public function testCharacterDeletionPreservesForeignPactBook(): void
{
    $this->installDeletionSqlConstraints();
    $this->catalogue();
    $this->levels('warlock', 3);
    $this->save([$this->pick('pact-boon', 3, 'pact-of-the-tome')]);

    $book = $this->em
        ->getRepository(\App\Entity\CharacterMagicItem::class)
        ->findOneBy(['pactOwner' => $this->character]);

    self::assertNotNull($book);

    $other = new Character(
        $this->character->getCampaign(),
        'holder',
        'Holder',
        Character::TYPE_PLAYER
    );

    $this->em->persist($other);
    $book->transferTo($other);
    $this->em->flush();

    $deletion = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterDeletion::class);
    $before = $this->invocationSnapshot();
    $deletion->delete([$other->getId()]);
    self::assertSame($before, $this->invocationSnapshot());
    $report = $deletion->delete([$other->getId()], true);

    $row = $this->db->fetchAssociative(
        'SELECT * FROM character_magic_item WHERE id = ?',
        [$book->getId()]
    );

    self::assertSame(1, $report[$other->getId()]['preserved_pact_books']);
    self::assertNotFalse($row);
    self::assertNull($row['character_id']);
    self::assertSame($this->character->getId(), (int) $row['pact_owner_id']);
    self::assertSame($book->getPactChoiceKey(), $row['pact_choice_key']);
}

public function testCharacterDeletionRemovesFeatureChoiceHistory(): void
{
    $old = $this->save([$this->selection()])['history'][0]['key'];

    $this->db->update(
        'feature_choice_group',
        ['replacement' => 'class-level'],
        ['key' => 'family']
    );

    $before = $this->service->preview($this->character);
    $level = $this->addLevel();

    $this->service->applyLevel(
        $this->character,
        $level,
        $before,
        [$this->selection('b') + ['replacesKey' => $old]]
    );

    self::assertCount(
        2,
        $this->service->preview($this->character)['history']
    );

    $id = $this->character->getId();

    $report = ($this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterDeletion::class))
        ->delete([$id], true);

    self::assertSame(2, $report[$id]['feature_choices']);

    self::assertSame(0, (int) $this->db->fetchOne(
        'SELECT COUNT(*) FROM character_feature_choice WHERE character_id = ?',
        [$id]
    ));
}

public function testCharacterDeletionRemovesSpellHistory(): void
{
    $this->installDeletionSqlConstraints(true);
    $f = $this->invocationSpellFixture(
        'hex',
        ['maddening-hex'],
        false
    );

    $choices = [];

    foreach ($f['selected'] as $row) {
        $choices[] = $this->pick(
            'eldritch-invocations',
            2,
            'eldritch-invocation-devils-sight',
            $row['slot']
        ) + ['replacesKey' => $row['key']];
    }

    $this->kernel->getContainer()
        ->get('test.service_container')
        ->get(\App\Service\CharacterLevelUpService::class)
        ->levelUp(
            $this->character,
            $f['class'],
            authorization: $f['state'],
            spellChoices: $f['spells'],
            featureChoices: $choices
        );

    $id = $this->character->getId();

    $rows = $this->db->fetchAllAssociative('SELECT * FROM character_spell_acquisition WHERE character_id = ? ORDER BY id', [$id]);
    $other = new Character($this->character->getCampaign(), 'history-survivor', 'History survivor', Character::TYPE_PLAYER);
    $this->em->persist($other);
    $this->em->flush();
    $otherAcquisitions = [];
    foreach (array_slice($rows, 0, 2) as $position => $row) {
        $level = new CharacterClassLevel($other, $f['class'], $position + 1);
        $other->addClassLevel($level);
        $this->em->persist($level);
        $this->em->flush();
        $originalId = $row['id'];
        unset($row['id']);
        $row['character_id'] = $other->getId();
        $row['class_level_id'] = $level->getId();
        $row['replaces_id'] = $otherAcquisitions[0] ?? null;
        $this->db->insert('character_spell_acquisition', $row, array_fill_keys(
            ['known', 'in_spellbook', 'historical_validation'], \Doctrine\DBAL\Types\Types::BOOLEAN,
        ));
        $otherAcquisitions[] = (int) $this->db->lastInsertId();
        $choice = $this->db->fetchAssociative('SELECT * FROM character_spell_choice WHERE acquisition_id=?', [$originalId]);
        self::assertNotFalse($choice);
        $choice['acquisition_id'] = end($otherAcquisitions);
        $choice['opportunity_level_id'] = $level->getId();
        $this->db->insert('character_spell_choice', $choice, ['origin_known' => \Doctrine\DBAL\Types\Types::BOOLEAN]);
    }
    $subclass = $this->character->getClassLevels()->first()->getSubclass();
    $spell = $this->em->find(\App\Entity\SpellDefinition::class, $rows[0]['spell_id']);
    $grant = new \App\Entity\SpellSubclassGrant($subclass, $spell, \App\Enum\SpellGrantMode::Known, 1, $f['class']);
    $this->em->persist($grant);
    $this->em->flush();
    $this->db->insert('spell_grant_substitution_rule', [
        'grant_id' => $grant->getId(), 'version' => 1, 'budget_key' => 'deletion-fixture',
        'schools' => '[]', 'opportunities' => json_encode(array_fill(0, 20, 1)), 'provenance' => 'Deletion fixture',
    ]);
    $ruleId = (int) $this->db->lastInsertId();
    $this->seedDeletionSpellHistory($id, [(int) $rows[0]['id'], (int) $rows[1]['id']], $ruleId);
    $this->seedDeletionSpellHistory($other->getId(), $otherAcquisitions, $ruleId);
    $survivorBefore = $this->deletionSpellHistorySnapshot($other->getId());

    $tables = [
        'character_spell_acquisition',
        'character_spell_revision',
        'character_spell_substitution',
        'character_feature_choice',
    ];

    $counts = [];

    foreach ($tables as $table) {
        $counts[$table] = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM $table WHERE character_id = ?",
            [$id]
        );
    }

    self::assertGreaterThan(0, $counts['character_spell_acquisition']);
    self::assertSame(2, $counts['character_spell_revision']);
    self::assertSame(3, $counts['character_spell_substitution']);

    self::assertGreaterThan(0, (int) $this->db->fetchOne(
        'SELECT COUNT(*) FROM character_spell_acquisition
         WHERE character_id = ? AND replaces_id IS NOT NULL',
        [$id]
    ));

    $before = $this->invocationSnapshot();

    $service = $this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterDeletion::class);

    $service->delete([$id]);

    self::assertSame($before, $this->invocationSnapshot());

    $report = $service->delete([$id], true);
    self::assertSame(2, $report[$id]['spell_revisions']);
    self::assertSame(3, $report[$id]['spell_substitutions']);
    self::assertSame($survivorBefore, $this->deletionSpellHistorySnapshot($other->getId()));
    self::assertSame($other->getId(), (int) $this->db->fetchOne('SELECT id FROM "character" WHERE id = ?', [$other->getId()]));
    foreach (['character_spell_choice', 'character_spell_qualification'] as $table) {
        self::assertSame(count($survivorBefore[$table]), (int) $this->db->fetchOne("SELECT COUNT(*) FROM $table"));
    }

    self::assertSame(
        $counts['character_spell_acquisition'],
        $report[$id]['spell_acquisitions']
    );

    foreach ($tables as $table) {
        self::assertSame(0, (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM $table WHERE character_id = ?",
            [$id]
        ));
    }
}

private function installDeletionSqlConstraints(bool $spellHistory = false): void
{
    self::assertSame('t', $this->db->fetchOne("SELECT relpersistence FROM pg_class WHERE oid=to_regclass('character_magic_item')"));
    $this->db->executeStatement('ALTER TABLE pg_temp.character_magic_item DROP COLUMN pact_owner_id, DROP COLUMN pact_choice_key');
    $versions = ['Version20261109010000'];
    $tables = [];
    if ($spellHistory) {
        // Only empty, temporary ORM tables are replaced; never drop persistent tables.
        $tables = ['character_spell_choice', 'character_spell_qualification', 'character_spell_acquisition',
            'character_spell_revision', 'character_spell_substitution', 'spell_grant_substitution_list', 'spell_grant_substitution_rule'];
        foreach ($tables as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
            self::assertSame(0, (int) $this->db->fetchOne("SELECT COUNT(*) FROM pg_temp.$table"));
            $this->db->executeStatement("DROP TABLE pg_temp.$table");
        }
        $versions = [...$versions, 'Version20261017120000', 'Version20261017130000', 'Version20261017140000',
            'Version20261020120000', 'Version20261020130000', 'Version20261022120000'];
    }
    foreach ($versions as $version) {
        require_once dirname(__DIR__, 2).'/migrations/'.$version.'.php';
        $class = 'DoctrineMigrations\\'.$version;
        $migration = new $class($this->db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) {
            $sql = $query->getStatement();
            if ($version !== 'Version20261109010000'
                && !preg_match('/^(?:CREATE TABLE |ALTER TABLE |CREATE (?:UNIQUE )?INDEX \S+ ON )('.implode('|', $tables).')\b/', $sql)) continue;
            $this->db->executeStatement(preg_replace('/^CREATE TABLE /', 'CREATE TEMP TABLE ', $sql));
        }
    }
    $constraints = ['character_magic_item' => ['pact_choice_key']];
    if ($spellHistory) $constraints += ['character_spell_acquisition' => ['revision_id', 'retirement_id'], 'character_spell_substitution' => ['previous_id']];
    foreach ($constraints as $table => $columns) {
        foreach ($columns as $column) {
            self::assertSame('r', $this->db->fetchOne(
                'SELECT c.confdeltype FROM pg_constraint c JOIN pg_attribute a ON a.attrelid=c.conrelid AND a.attnum=ANY(c.conkey)
                 WHERE c.conrelid=to_regclass(?) AND c.contype=\'f\' AND a.attname=?', [$table, $column],
            ), "$table.$column must use the real RESTRICT foreign key");
        }
    }
}

private function seedDeletionSpellHistory(int $characterId, array $acquisitionIds, int $ruleId): void
{
    $acquisition = $this->db->fetchAssociative('SELECT * FROM character_spell_acquisition WHERE id = ?', [$acquisitionIds[0]]);
    $revisions = [];
    for ($i = 0; $i < 2; ++$i) {
        $this->db->insert('character_spell_revision', [
            'character_id' => $characterId, 'source_policy_id' => $acquisition['policy_definition_id'],
            'target_policy_id' => $acquisition['policy_definition_id'], 'decided_by_id' => $this->owner->getId(),
            'reason' => 'Deletion history fixture', 'override_rules' => false, 'decided_at' => '2026-12-01 12:00:00',
        ], ['override_rules' => \Doctrine\DBAL\Types\Types::BOOLEAN]);
        $revisions[] = (int) $this->db->lastInsertId();
    }
    foreach ($acquisitionIds as $acquisitionId) {
        $this->db->update('character_spell_acquisition', ['revision_id' => $revisions[0], 'retirement_id' => $revisions[1]], ['id' => $acquisitionId]);
        $choiceRule = $this->db->fetchOne('SELECT rule_id FROM character_spell_choice WHERE acquisition_id=?', [$acquisitionId]);
        $this->db->insert('character_spell_qualification', [
            'acquisition_id' => $acquisitionId, 'rule_id' => $choiceRule, 'decided_by_id' => $this->owner->getId(),
            'reason' => 'Deletion qualification fixture', 'decided_at' => '2026-12-01 12:00:00',
        ]);
    }
    $previous = null;
    for ($i = 0; $i < 3; ++$i) {
        $this->db->insert('character_spell_substitution', [
            'character_id' => $characterId, 'rule_id' => $ruleId, 'spell_id' => $acquisition['spell_id'],
            'class_level_id' => $acquisition['class_level_id'], 'previous_id' => $previous,
            'decided_by_id' => $this->owner->getId(), 'reason' => 'Deletion chain fixture',
            'decision_kind' => $i === 0 ? 'substitution' : 'correction', 'effective_position' => $i + 1,
            'decided_at' => '2026-12-01 12:00:00',
        ]);
        $previous = (int) $this->db->lastInsertId();
    }
    self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_spell_acquisition WHERE character_id=? AND revision_id IS NOT NULL AND retirement_id IS NOT NULL', [$characterId]));
    self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM character_spell_substitution WHERE character_id=? AND previous_id IS NOT NULL', [$characterId]));
}

private function deletionSpellHistorySnapshot(int $characterId): array
{
    $snapshot = [];
    foreach (['character_spell_acquisition', 'character_spell_revision', 'character_spell_substitution'] as $table) {
        $snapshot[$table] = $this->db->fetchAllAssociative("SELECT * FROM $table WHERE character_id=? ORDER BY id", [$characterId]);
    }
    foreach (['character_spell_choice', 'character_spell_qualification'] as $table) {
        $snapshot[$table] = $this->db->fetchAllAssociative("SELECT dependency.* FROM $table dependency
            JOIN character_spell_acquisition acquisition ON acquisition.id=dependency.acquisition_id
            WHERE acquisition.character_id=? ORDER BY acquisition.id", [$characterId]);
        self::assertNotEmpty($snapshot[$table]);
    }
    return $snapshot;
}

public function testCharacterDeletionRemovesMultipleCharacters(): void
{
    $other = new Character(
        $this->character->getCampaign(),
        'other',
        'Other',
        Character::TYPE_PLAYER
    );

    $survivor = new Character(
        $this->character->getCampaign(),
        'survivor',
        'Survivor',
        Character::TYPE_PLAYER
    );

    $this->em->persist($other);
    $this->em->persist($survivor);
    $this->em->flush();

    $ids = [
        $this->character->getId(),
        $other->getId(),
    ];

    $report = ($this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterDeletion::class))
        ->delete($ids, true);

    self::assertCount(2, $report);

    foreach ($ids as $id) {
        self::assertSame(1, $report[$id]['character']);

        self::assertFalse($this->db->fetchOne(
            'SELECT id FROM "character" WHERE id = ?',
            [$id]
        ));
    }

    self::assertSame(
        [$survivor->getId()],
        array_map('intval', $this->db->fetchFirstColumn(
            'SELECT id FROM "character"'
        ))
    );
}

public function testCharacterDeletionRejectsMissingCharacterAtomically(): void
{
    $before = $this->invocationSnapshot();

    try {
        ($this->kernel->getContainer()->get('test.service_container')->get(\App\Service\CharacterDeletion::class))
            ->delete([$this->character->getId(), 2147483647], true);

        self::fail('La suppression aurait dû être refusée.');
    } catch (\DomainException $exception) {
        self::assertStringContainsString(
            'introuvable',
            $exception->getMessage()
        );
    }

    self::assertSame($before, $this->invocationSnapshot());
}
}
