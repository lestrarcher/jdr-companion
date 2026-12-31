<?php
declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterBuild, CharacterBackground, CharacterClass, CharacterClassLevel, CharacterRace, CharacterLanguageChoice, LanguageGrantRule, CharacterSubclass, CharacterFeat, Feat, CharacterManualGrant, LanguageDefinition, CharacterFeatureDefinition, CharacterFeatureRule, ProgressionDefinition, CharacterProgression, User};
use App\Service\{CharacterTrainingService, CharacterTrainingResolver, CharacterTrainingPresenter};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class LanguageBuildScopeTest extends TestCase
{
    private \App\Kernel $kernel;
    private \Doctrine\ORM\EntityManagerInterface $em;
    private \Doctrine\DBAL\Connection $db;
    private Character $hero;
    private CharacterBuild $a;
    private CharacterBuild $b;
    private CharacterBackground $background;
    private CharacterRace $race;
    private CharacterClass $class;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->service('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        self::assertSame('jdr_companion_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($metadata) as $sql) $this->temporary($sql);
        foreach (['Version20261108020000', 'Version20261108030000'] as $version) {
            require_once dirname(__DIR__,2).'/migrations/'.$version.'.php';
            $class = 'DoctrineMigrations\\'.$version;
            foreach ($class::statements() as $sql) $this->temporary($sql);
        }
        foreach ($metadata as $mapping) self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$this->db->quoteIdentifier($mapping->getTableName())]));
        foreach (['character_feature_choice','feature_choice_group','feature_choice_grant','feature_choice_option','feature_choice_rule_gate','feature_choice_legacy_rule'] as $table) self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$table]));
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        $owner = (new User())->setEmail('training-build@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'training-build', 'Training');
        $this->hero = new Character($campaign, 'hero', 'Hero', Character::TYPE_PLAYER);
        $this->a = $this->hero->getDefaultBuild();
        $this->b = new CharacterBuild($this->hero, 'B');
        $this->background = new CharacterBackground('urchin-phb', 'Urchin');
        $this->a->setBackground($this->background); $this->b->setBackground($this->background);
        $this->race = (new CharacterRace('fixture-race', 'Race'))->setLanguages(['common']);
        $this->hero->setRace($this->race);
        $this->class = new CharacterClass('fixture-class', 'Class', 8, 3);
        $this->hero->addClassLevel(new CharacterClassLevel($this->hero, $this->class, 1));
        foreach ([$owner,$campaign,$this->hero,$this->background,$this->race,$this->class,new LanguageDefinition('common','Common')] as $entity) $this->em->persist($entity);
        $this->em->flush();
    }

    private function temporary(string $sql): void { $this->db->executeStatement(preg_replace(['/^CREATE TABLE /','/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ','CREATE TEMP SEQUENCE '], $sql)); }
    private function service(string $name): object { return $this->kernel->getContainer()->get('test.service_container')->get($name); }
    protected function tearDown(): void { while ($this->db->isTransactionActive()) $this->db->rollBack(); $this->em->clear(); $this->kernel->shutdown(); }
    private function language(string $slug): LanguageDefinition
    {
        $language = new LanguageDefinition($slug, $slug);
        $this->em->persist($language); $this->em->flush();
        return $language;
    }

    private function rule(string $key, object $source, array $languages, int $count = 1): LanguageGrantRule
    {
        $rule = new LanguageGrantRule($key, $key, 1, $count);
        match (true) {
            $source instanceof CharacterBackground => $rule->setCharacterBackground($source),
            $source instanceof CharacterClass => $rule->setCharacterClass($source),
            $source instanceof CharacterFeatureDefinition => $rule->setCharacterFeatureDefinition($source),
        };
        foreach ($languages as $language) $rule->addOption($language);
        $this->em->persist($rule); $this->em->flush();
        return $rule;
    }

    private function choose(string $key, string $slug, ?CharacterBuild $build = null): array
    {
        $result = $this->service(CharacterTrainingService::class)->applyChoices($this->hero,
            ['languageChoices'=>[['sourceKey'=>$key,'languageSlugs'=>[$slug]]]], $build);
        $this->em->flush();
        return $result;
    }

    private function languages(CharacterBuild $build, array $values = []): array
    {
        return $this->service(CharacterTrainingResolver::class)->resolve($this->hero, progressionValues: $values, build: $build)['languages'];
    }

    public function testIndependentChoicesReplacementAndInactiveBackgroundWithoutSwitching(): void
    {
        $elvish = $this->language('elvish'); $dwarvish = $this->language('dwarvish'); $gnomish = $this->language('gnomish');
        $this->rule('background-language', $this->background, [$elvish,$dwarvish,$gnomish]);
        $this->choose('background-language','elvish');
        $this->choose('background-language','dwarvish',$this->b);
        $bId = $this->db->fetchOne('SELECT id FROM character_language_choice WHERE build_id=?',[$this->b->getId()]);
        $this->choose('background-language','gnomish',$this->a);
        $this->choose('background-language','gnomish',$this->a);
        self::assertSame($bId,$this->db->fetchOne('SELECT id FROM character_language_choice WHERE build_id=?',[$this->b->getId()]));
        self::assertCount(2,$this->hero->getLanguageChoices());
        self::assertSame(['common','gnomish'],array_keys($this->languages($this->a)));
        self::assertSame(['common','dwarvish'],array_keys($this->languages($this->b)));
        $options = $this->service(CharacterTrainingPresenter::class)->options($this->hero,build:$this->b);
        self::assertSame(['dwarvish'],$options['choices'][0]['selected']);
        self::assertContains('dwarvish',array_column($options['resolved']['languages'],'slug'));
        $other = new CharacterBackground('other-background','Other'); $this->em->persist($other);
        $this->rule('other-language',$other,[$elvish],0);
        $this->b->setBackground($other);
        self::assertSame(['common','elvish'],array_keys($this->languages($this->b)));
        $this->b->setBackground(null);
        self::assertSame(['common'],array_keys($this->languages($this->b)));
        self::assertCount(2,$this->hero->getLanguageChoices());
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }

    public function testRaceProgressionAndManualLanguagesRemainShared(): void
    {
        $elvish = $this->language('elvish'); $dwarvish = $this->language('dwarvish'); $gnomish = $this->language('gnomish');
        $this->race->setLanguageChoiceCount(1);
        $progression = new ProgressionDefinition('knowledge','Knowledge');
        $feature = new CharacterFeatureDefinition('knowledge-language','Language');
        foreach ([$progression,$feature,CharacterFeatureRule::forProgression($feature,$progression,3)] as $entity) $this->em->persist($entity);
        $this->hero->addProgression(new CharacterProgression($this->hero,$progression));
        $this->rule('progression-language',$feature,[$dwarvish]);
        $manual = new CharacterManualGrant($this->hero,'LANGUAGE',$this->hero->getCampaign()->getOwner(),'Manual',null,$gnomish);
        $this->hero->addManualGrant($manual);
        $this->choose('race:fixture-race','elvish',$this->a);
        $this->choose('progression-language','dwarvish',$this->b);
        foreach ($this->hero->getLanguageChoices() as $choice) self::assertNull($choice->getBuild());
        foreach ([$this->a,$this->b] as $build) {
            self::assertSame(['common','elvish','gnomish'],array_keys($this->languages($build)));
            self::assertSame(['common','dwarvish','elvish','gnomish'],array_keys($this->languages($build,['knowledge'=>3])));
        }
        self::assertSame($manual,$this->hero->getManualGrants()->first());
        self::assertNotNull($manual->getId());
        $this->language('halfling');
        $this->choose('race:fixture-race','halfling',$this->b);
        foreach ([$this->a,$this->b] as $build) {
            self::assertArrayHasKey('halfling',$this->languages($build));
            self::assertArrayNotHasKey('elvish',$this->languages($build));
        }
    }

    public function testClassSubclassAndFeatSourcesUseRequestedBuild(): void
    {
        $elvish = $this->language('elvish'); $dwarvish = $this->language('dwarvish');
        $this->rule('class-language',$this->class,[$elvish,$dwarvish]);
        $this->choose('class-language','elvish',$this->a);
        $this->choose('class-language','dwarvish',$this->b);
        $subclass = new CharacterSubclass($this->class,'language-subclass','Subclass');
        $feat = new Feat('language-feat','Feat');
        $subFeature = new CharacterFeatureDefinition('subclass-language','Subclass language');
        $featFeature = new CharacterFeatureDefinition('feat-language','Feat language');
        foreach ([$subclass,$feat,$subFeature,$featFeature,CharacterFeatureRule::forSubclass($subFeature,$subclass,1),CharacterFeatureRule::forFeat($featFeature,$feat)] as $entity) $this->em->persist($entity);
        $this->hero->getClassLevels()->first()->setSubclass($subclass);
        $this->b->addFeat(new CharacterFeat($this->b,$feat));
        $this->rule('subclass-language',$subFeature,[$this->language('gnomish'),$this->language('orc')]);
        $this->rule('feat-language',$featFeature,[$this->language('infernal')]);
        $this->choose('subclass-language','gnomish',$this->a);
        $this->choose('subclass-language','orc',$this->b);
        $this->choose('feat-language','infernal',$this->b);
        self::assertSame(['common','elvish','gnomish'],array_keys($this->languages($this->a)));
        self::assertSame(['common','dwarvish','infernal','orc'],array_keys($this->languages($this->b)));
        foreach ($this->hero->getLanguageChoices() as $choice) self::assertNotNull($choice->getBuild());
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }

    public function testChosenFeatureAndPreviewUseExplicitBuild(): void
    {
        $elvish = $this->language('elvish'); $dwarvish = $this->language('dwarvish');
        $parent = new CharacterFeatureDefinition('language-parent','Parent');
        $option = new CharacterFeatureDefinition('language-option','Option');
        $source = CharacterFeatureRule::forBackground($parent,$this->background);
        foreach ([$parent,$option,$source] as $entity) $this->em->persist($entity);
        $this->rule('chosen-language',$option,[$elvish,$dwarvish]);
        $this->rule('direct-feature-language',$parent,[$this->language('gnomish')],0);
        $this->db->insert('feature_choice_group',['key'=>'language-family','name'=>'Languages']);
        $this->db->insert('feature_choice_grant',['key'=>'language-grant','group_key'=>'language-family','rule_id'=>$source->getId(),'choice_count'=>1]);
        $this->db->insert('feature_choice_option',['key'=>'language-option','group_key'=>'language-family','feature_id'=>$option->getId()]);
        $this->db->insert('character_feature_choice',['key'=>'language-acquisition','character_id'=>$this->hero->getId(),'build_id'=>$this->b->getId(),'grant_key'=>'language-grant','option_key'=>'language-option','slot'=>1,'acquired_position'=>1,'provenance'=>'{}']);
        $this->choose('chosen-language','elvish',$this->b);
        self::assertArrayNotHasKey('elvish',$this->languages($this->a));
        self::assertArrayHasKey('elvish',$this->languages($this->b));
        $preview = new Character($this->hero->getCampaign(),'preview','Preview',Character::TYPE_PLAYER);
        $preview->setRace($this->race);
        $preview->addClassLevel(new CharacterClassLevel($preview,$this->class,1));
        $inactive = new CharacterBuild($preview,'Inactive');
        $inactive->setBackground($this->background);
        $count = $this->db->fetchOne('SELECT count(*) FROM character_language_choice');
        $result = $this->service(CharacterTrainingService::class)->apply($preview,
            ['languageChoices'=>[['sourceKey'=>'chosen-language','languageSlugs'=>['dwarvish']]]],
            $this->hero->getCampaign()->getOwner(),false,[$option->getId()],$inactive);
        self::assertArrayHasKey('dwarvish',$result['languages']);
        self::assertArrayHasKey('gnomish',$result['languages']);
        self::assertSame($inactive,$preview->getLanguageChoices()->first()->getBuild());
        $options = $this->service(CharacterTrainingPresenter::class)->options($preview,previewFeatureIds:[$option->getId()],build:$inactive);
        self::assertSame(['dwarvish'],$options['choices'][0]['selected']);
        self::assertContains('dwarvish',array_column($options['resolved']['languages'],'slug'));
        self::assertSame($preview->getDefaultBuild(),$preview->getActiveBuild());
        self::assertNull($preview->getId());
        self::assertSame($count,$this->db->fetchOne('SELECT count(*) FROM character_language_choice'));
    }

    private function downgrade(): void
    {
        $this->db->executeStatement('ALTER TABLE character_language_choice DROP COLUMN build_id CASCADE');
        $this->db->executeStatement('CREATE UNIQUE INDEX old_language_choice ON character_language_choice(character_id,source_key,language_id)');
    }

    private function migrate(): void
    {
        require_once dirname(__DIR__,2).'/migrations/Version20261231010000.php';
        $migration = new \DoctrineMigrations\Version20261231010000($this->db,new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
    }

    public function testMigrationPreservesIdsSourcesAndSelectionsAndEnforcesBothScopes(): void
    {
        $language = $this->language('elvish');
        $this->rule('background-language',$this->background,[$language]);
        $this->rule('class-language',$this->class,[$language]);
        $progression = new ProgressionDefinition('knowledge','Knowledge');
        $feature = new CharacterFeatureDefinition('knowledge-language','Language');
        $backgroundFeature = new CharacterFeatureDefinition('background-feature-language','Language');
        $backgroundRule = CharacterFeatureRule::forBackground($backgroundFeature,$this->background);
        foreach ([$progression,$feature,$backgroundFeature,CharacterFeatureRule::forProgression($feature,$progression,3),$backgroundRule] as $entity) $this->em->persist($entity);
        $this->hero->addProgression(new CharacterProgression($this->hero,$progression));
        $this->rule('progression-language',$feature,[$language]);
        $this->rule('background-feature-language',$backgroundFeature,[$language]);
        $chosen = new CharacterFeatureDefinition('chosen-language','Chosen language'); $this->em->persist($chosen);
        $this->rule('chosen-language',$chosen,[$language]);
        $this->db->insert('feature_choice_group',['key'=>'migration-family','name'=>'Languages']);
        $this->db->insert('feature_choice_grant',['key'=>'migration-grant','group_key'=>'migration-family','rule_id'=>$backgroundRule->getId(),'choice_count'=>1]);
        $this->db->insert('feature_choice_option',['key'=>'migration-option','group_key'=>'migration-family','feature_id'=>$chosen->getId()]);
        $this->db->insert('character_feature_choice',['key'=>'migration-acquisition','character_id'=>$this->hero->getId(),'build_id'=>$this->a->getId(),'grant_key'=>'migration-grant','option_key'=>'migration-option','slot'=>1,'acquired_position'=>1,'provenance'=>'{}']);
        $this->hero->addManualGrant(new CharacterManualGrant($this->hero,'LANGUAGE',$this->hero->getCampaign()->getOwner(),'Manual',null,$language));
        $this->em->flush();
        $manualBefore = $this->db->fetchAllAssociative('SELECT * FROM character_manual_grant');
        $this->downgrade();
        foreach (['race:fixture-race','progression-language','background-language','class-language','background-feature-language','chosen-language'] as $key) {
            $this->db->insert('character_language_choice',['character_id'=>$this->hero->getId(),'source_key'=>$key,'language_id'=>$language->getId()]);
        }
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_language_choice ORDER BY id');
        $this->migrate();
        $after = $this->db->fetchAllAssociative('SELECT * FROM character_language_choice ORDER BY id');
        foreach ($after as &$row) {
            self::assertSame(in_array($row['source_key'],['race:fixture-race','progression-language'],true) ? null : $this->a->getId(),$row['build_id']);
            unset($row['build_id']);
        }
        unset($row);
        self::assertSame($before,$after);
        self::assertSame($manualBefore,$this->db->fetchAllAssociative('SELECT * FROM character_manual_grant'));
        $this->db->insert('character_language_choice',['character_id'=>$this->hero->getId(),'source_key'=>'background-language','language_id'=>$language->getId(),'build_id'=>$this->b->getId()]);
        foreach ($this->db->fetchAllAssociative('SELECT * FROM character_language_choice') as $row) {
            unset($row['id']); $this->db->createSavepoint('duplicate_language');
            try { $this->db->insert('character_language_choice',$row); self::fail('Duplicate accepted'); }
            catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) { self::assertTrue(true); }
            finally { $this->db->rollbackSavepoint('duplicate_language'); }
        }
        $foreign = new Character($this->hero->getCampaign(),'foreign','Foreign',Character::TYPE_PLAYER);
        $this->em->persist($foreign); $this->em->flush();
        $this->db->createSavepoint('foreign_language');
        try {
            $this->db->insert('character_language_choice',['character_id'=>$this->hero->getId(),'source_key'=>'background-language','language_id'=>$language->getId(),'build_id'=>$foreign->getDefaultBuild()->getId()]);
            self::fail('Foreign build accepted');
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) { self::assertTrue(true); }
        finally { $this->db->rollbackSavepoint('foreign_language'); }
    }

    public function testMigrationRejectsUnknownAndMixedProvenanceBeforeChangingRows(): void
    {
        $language = $this->language('elvish');
        $feature = new CharacterFeatureDefinition('mixed-language','Mixed');
        foreach ([$feature,CharacterFeatureRule::forRace($feature,$this->race),CharacterFeatureRule::forBackground($feature,$this->background)] as $entity) $this->em->persist($entity);
        $this->rule('mixed-language',$feature,[$language]);
        // Scope cannot be inferred from default alone when another build has
        // a competing source for the same feature.
        $this->a->setBackground(null); $this->em->flush();
        $this->downgrade();
        foreach (['mixed-language','race:unknown-race','missing-source'] as $source) {
            $this->db->createSavepoint('invalid_language');
            $this->db->insert('character_language_choice',['character_id'=>$this->hero->getId(),'source_key'=>$source,'language_id'=>$language->getId()]);
            $before = $this->db->fetchAllAssociative('SELECT * FROM character_language_choice');
            $this->db->createSavepoint('migration_language');
            try { $this->migrate(); self::fail('Unproven scope accepted'); }
            catch (\Doctrine\DBAL\Exception $error) { self::assertStringContainsString('Ambiguous language provenance',$error->getMessage()); }
            finally { $this->db->rollbackSavepoint('migration_language'); }
            self::assertSame($before,$this->db->fetchAllAssociative('SELECT * FROM character_language_choice'));
            self::assertFalse($this->db->fetchOne("SELECT 1 FROM pg_attribute WHERE attrelid='character_language_choice'::regclass AND attname='build_id' AND NOT attisdropped"));
            $this->db->rollbackSavepoint('invalid_language');
        }
    }

    public function testMixedFeatureSourceIsRefusedAndForeignBuildCannotBeUsed(): void
    {
        $elvish = $this->language('elvish');
        $feature = new CharacterFeatureDefinition('mixed-language','Mixed');
        foreach ([$feature,CharacterFeatureRule::forRace($feature,$this->race),CharacterFeatureRule::forBackground($feature,$this->background)] as $entity) $this->em->persist($entity);
        $rule = $this->rule('mixed-language',$feature,[$elvish]);
        try { $this->choose('mixed-language','elvish',$this->b); self::fail('Mixed scope accepted'); }
        catch (\DomainException $error) { self::assertStringContainsString('arbitrage',$error->getMessage()); }
        self::assertCount(0,$this->hero->getLanguageChoices());
        $foreign = new Character($this->hero->getCampaign(),'foreign','Foreign',Character::TYPE_PLAYER);
        $build = $foreign->getDefaultBuild();
        foreach ([
            fn () => $this->languages($build),
            fn () => $this->choose('mixed-language','elvish',$build),
            fn () => $this->service(CharacterTrainingPresenter::class)->options($this->hero,build:$build),
            fn () => $this->service(CharacterTrainingResolver::class)->applicable($this->hero,$rule,build:$build),
            fn () => new CharacterLanguageChoice($this->hero,'mixed-language',$elvish,$build),
        ] as $call) {
            try { $call(); self::fail('Foreign build accepted'); }
            catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }
}
