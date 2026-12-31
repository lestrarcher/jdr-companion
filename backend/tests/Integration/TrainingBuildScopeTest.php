<?php
declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterBuild, CharacterBackground, CharacterClass, CharacterClassLevel, CharacterRace, CharacterProficiencyChoice, CharacterProficiencySubstitution, CharacterExpertiseChoice, CharacterManualGrant, ProficiencyDefinition, ProficiencyGrantRule, ExpertiseGrantRule, LanguageDefinition, CharacterFeatureDefinition, CharacterFeatureRule, ProgressionDefinition, CharacterProgression, User};
use App\Enum\ProficiencyType;
use App\Service\{CharacterProficiencyChoiceService, CharacterProficiencyResolver, CharacterTrainingService, CharacterTrainingResolver, CharacterTrainingPresenter, TrainingAcquisitionScope};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class TrainingBuildScopeTest extends TestCase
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
    private array $definitions;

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
        foreach (['thieves-tools','woodcarvers-tools','herbalism-kit','lute'] as $key) {
            $this->definitions[$key] = new ProficiencyDefinition($key, $key, ProficiencyType::Tool);
            $this->em->persist($this->definitions[$key]);
        }
        $this->em->flush();
    }

    private function temporary(string $sql): void { $this->db->executeStatement(preg_replace(['/^CREATE TABLE /','/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ','CREATE TEMP SEQUENCE '], $sql)); }
    private function service(string $name): object { return $this->kernel->getContainer()->get('test.service_container')->get($name); }
    protected function tearDown(): void { while ($this->db->isTransactionActive()) $this->db->rollBack(); $this->em->clear(); $this->kernel->shutdown(); }
    private function rule(string $source, array $options, int $count = 0): ProficiencyGrantRule
    {
        $rule = new ProficiencyGrantRule($source.' rule');
        match ($source) { 'background'=>$rule->setCharacterBackground($this->background), 'race'=>$rule->setCharacterRace($this->race), 'class'=>$rule->setCharacterClass($this->class) };
        foreach ($options as $key) $rule->addOption($this->definitions[$key]);
        $rule->setChoiceCount($count); $this->em->persist($rule); $this->em->flush();
        return $rule;
    }
    private function apply(array $payload, CharacterBuild $build): array { return $this->service(CharacterTrainingService::class)->apply($this->hero, $payload, $this->hero->getCampaign()->getOwner(), false, build: $build); }
    private function resolved(CharacterBuild $build): array { return $this->service(CharacterTrainingResolver::class)->resolve($this->hero, build: $build); }
    private function substitute(ProficiencyGrantRule $rule, string $to, CharacterBuild $build): void
    {
        $this->apply(['substitutions'=>[['ruleId'=>$rule->getId(),'originalProficiencyId'=>$this->definitions['thieves-tools']->getId(),'replacementProficiencyId'=>$this->definitions[$to]->getId()]]], $build);
        $this->em->flush();
    }

    public function testSameRuleIndependentChoicesAndBackgroundsWithoutSwitching(): void
    {
        $rule = $this->rule('background', ['thieves-tools','woodcarvers-tools','lute'], 1);
        $racial = $this->rule('race', ['herbalism-kit']);
        $writer = $this->service(CharacterProficiencyChoiceService::class);
        $writer->replaceChoices($this->hero,$rule,[$this->definitions['thieves-tools']],build:$this->a);
        $writer->replaceChoices($this->hero,$rule,[$this->definitions['woodcarvers-tools']],build:$this->b);
        $this->em->flush();
        $bId = $this->hero->getProficiencyChoices()->last()->getId();
        $writer->replaceChoices($this->hero,$rule,[$this->definitions['lute']],build:$this->a);
        $this->em->flush();
        self::assertArrayHasKey('lute',$this->resolved($this->a)['proficiencies']);
        self::assertArrayNotHasKey('lute',$this->resolved($this->b)['proficiencies']);
        self::assertSame($bId,(int)$this->db->fetchOne('SELECT id FROM character_proficiency_choice WHERE build_id=?',[$this->b->getId()]));
        foreach ([$this->a,$this->b] as $build) self::assertArrayHasKey('herbalism-kit',$this->resolved($build)['proficiencies']);
        $this->b->setBackground(null);
        self::assertArrayNotHasKey('woodcarvers-tools',$this->resolved($this->b)['proficiencies']);
        $other = new CharacterBackground('other','Other'); $this->em->persist($other);
        $this->b->setBackground($other);
        self::assertArrayNotHasKey('woodcarvers-tools',$this->resolved($this->b)['proficiencies']);
        self::assertSame($this->a,$this->hero->getActiveBuild());
        $this->service(CharacterTrainingPresenter::class)->options($this->hero,build:$this->b);
    }

    public function testSubstitutionsReplaceOnlyTheirSourceAndTheirBuild(): void
    {
        $background = $this->rule('background',['thieves-tools']);
        $racial = $this->rule('race',['thieves-tools']);
        $this->substitute($background,'woodcarvers-tools',$this->a);
        $this->substitute($background,'herbalism-kit',$this->b);
        $firstId = $this->hero->getProficiencySubstitutions()->first()->getId();
        $this->substitute($background,'lute',$this->a);
        self::assertSame($firstId,$this->hero->getProficiencySubstitutions()->first()->getId());
        foreach ([$this->a,$this->b] as $build) self::assertSame([$racial],$this->resolved($build)['proficiencies']['thieves-tools']['grants']);
        self::assertArrayNotHasKey('lute',$this->resolved($this->b)['proficiencies']);
        self::assertArrayNotHasKey('herbalism-kit',$this->resolved($this->a)['proficiencies']);
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }

    public function testRacialSubstitutionRemainsSharedAndManualGrantsArePreserved(): void
    {
        $racial = $this->rule('race',['thieves-tools']);
        $this->rule('background',['thieves-tools']);
        $this->substitute($racial,'woodcarvers-tools',$this->a);
        self::assertNull($this->hero->getProficiencySubstitutions()->first()->getBuild());
        $manual = new CharacterManualGrant($this->hero,'PROFICIENCY',$this->hero->getCampaign()->getOwner(),'Manual',$this->definitions['lute'],null);
        $this->hero->addManualGrant($manual); $this->em->flush();
        foreach ([$this->a,$this->b] as $build) {
            self::assertArrayHasKey('woodcarvers-tools',$this->resolved($build)['proficiencies']);
            self::assertSame([$manual],$this->resolved($build)['proficiencies']['lute']['manualGrants']);
        }
        $this->b->setBackground(null);
        self::assertArrayHasKey('thieves-tools',$this->resolved($this->b)['proficiencies']);
        self::assertArrayNotHasKey('woodcarvers-tools',$this->resolved($this->b)['proficiencies']);
    }

    public function testExpertiseChoicesAndValidationUseRequestedBuild(): void
    {
        $p = $this->rule('class',['thieves-tools','woodcarvers-tools','lute'],1);
        $e = (new ExpertiseGrantRule('expertise-build','Expertise',1,1))->setCharacterClass($this->class);
        foreach (['thieves-tools','woodcarvers-tools'] as $key) $e->addOption($this->definitions[$key]);
        $this->em->persist($e); $this->em->flush();
        foreach ([[$this->a,'thieves-tools'],[$this->b,'woodcarvers-tools']] as [$build,$key]) {
            $id = $this->definitions[$key]->getId();
            $this->apply(['proficiencyChoices'=>[['ruleId'=>$p->getId(),'proficiencyIds'=>[$id]]], 'expertiseChoices'=>[['ruleId'=>$e->getId(),'proficiencyIds'=>[$id]]]],$build);
        }
        $this->em->flush();
        self::assertArrayHasKey('thieves-tools',$this->resolved($this->a)['expertises']);
        self::assertArrayNotHasKey('thieves-tools',$this->resolved($this->b)['expertises']);
        self::assertArrayHasKey('woodcarvers-tools',$this->resolved($this->b)['expertises']);
        // Changing A's expertise preserves the IDs and selection of B.
        $this->rule('race',['woodcarvers-tools']);
        $bChoices = $this->db->fetchAllAssociative('SELECT * FROM character_expertise_choice WHERE build_id=?',[$this->b->getId()]);
        $this->apply(['expertiseChoices'=>[['ruleId'=>$e->getId(),'proficiencyIds'=>[$this->definitions['woodcarvers-tools']->getId()]]]],$this->a);
        $this->em->flush();
        self::assertSame($bChoices,$this->db->fetchAllAssociative('SELECT * FROM character_expertise_choice WHERE build_id=?',[$this->b->getId()]));
        $this->apply(['expertiseChoices'=>[['ruleId'=>$e->getId(),'proficiencyIds'=>[$this->definitions['thieves-tools']->getId()]]]],$this->a);
        $this->em->flush();
        $b = $this->db->fetchAllAssociative('SELECT * FROM character_expertise_choice WHERE build_id=?',[$this->b->getId()]);
        try {
            $this->apply(['proficiencyChoices'=>[['ruleId'=>$p->getId(),'proficiencyIds'=>[$this->definitions['lute']->getId()]]]],$this->a);
            self::fail('Losing a proficiency required by acquired expertise must fail.');
        } catch (\DomainException) {
            self::assertSame($b,$this->db->fetchAllAssociative('SELECT * FROM character_expertise_choice WHERE build_id=?',[$this->b->getId()]));
            self::assertSame($this->a,$this->hero->getActiveBuild());
        }
    }

    public function testSharedExpertiseDoesNotGrantMissingProficiency(): void
    {
        $p = $this->rule('background',['thieves-tools','lute'],1);
        $e = (new ExpertiseGrantRule('expertise-race','Expertise',1,1))->setCharacterRace($this->race)->addOption($this->definitions['thieves-tools']);
        $this->em->persist($e); $this->em->flush();
        $this->apply(['proficiencyChoices'=>[['ruleId'=>$p->getId(),'proficiencyIds'=>[$this->definitions['thieves-tools']->getId()]]], 'expertiseChoices'=>[['ruleId'=>$e->getId(),'proficiencyIds'=>[$this->definitions['thieves-tools']->getId()]]]],$this->a);
        self::assertNull($this->hero->getExpertiseChoices()->first()->getBuild());
        self::assertArrayHasKey('thieves-tools',$this->resolved($this->a)['expertises']);
        self::assertArrayNotHasKey('thieves-tools',$this->resolved($this->b)['expertises']);
    }

    public function testFeatureProgressionScopeAndMixedSources(): void
    {
        $progression = new ProgressionDefinition('training-progress','Progress');
        $assignment = new CharacterProgression($this->hero,$progression); $this->hero->addProgression($assignment);
        $feature = new CharacterFeatureDefinition('training-feature','Training');
        $source = CharacterFeatureRule::forProgression($feature,$progression,1);
        $rule = (new ProficiencyGrantRule('Feature'))->setCharacterFeatureDefinition($feature)->setChoiceCount(1)->addOption($this->definitions['lute']);
        foreach ([$progression,$assignment,$feature,$source,$rule] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->service(CharacterProficiencyChoiceService::class)->replaceChoices($this->hero,$rule,[$this->definitions['lute']],build:$this->b);
        self::assertNull($this->hero->getProficiencyChoices()->first()->getBuild());
        foreach ([$this->a,$this->b] as $build) self::assertArrayHasKey('lute',$this->service(CharacterProficiencyResolver::class)->resolve($this->hero,['training-progress'=>1],build:$build));
        $this->em->persist(CharacterFeatureRule::forBackground($feature,$this->background)); $this->em->flush();
        $this->expectException(\DomainException::class);
        $this->service(TrainingAcquisitionScope::class)->forRule($this->hero,$rule,$this->b);
    }

    public function testForeignBuildRejectedByEveryPublicEntryPoint(): void
    {
        $foreign = new Character($this->hero->getCampaign(),'foreign','Foreign',Character::TYPE_PLAYER);
        $build = $foreign->getDefaultBuild(); $p = $this->rule('class',['lute'],1);
        $calls = [
            fn()=>$this->service(CharacterProficiencyResolver::class)->resolve($this->hero,build:$build),
            fn()=>$this->service(CharacterProficiencyResolver::class)->resolveBase($this->hero,build:$build),
            fn()=>$this->service(CharacterProficiencyResolver::class)->isApplicable($this->hero,$p,build:$build),
            fn()=>$this->service(CharacterProficiencyChoiceService::class)->replaceChoices($this->hero,$p,[$this->definitions['lute']],build:$build),
            fn()=>$this->service(CharacterTrainingResolver::class)->resolve($this->hero,build:$build),
            fn()=>$this->service(CharacterTrainingService::class)->applyChoices($this->hero,[],build:$build),
            fn()=>$this->service(CharacterTrainingPresenter::class)->options($this->hero,build:$build),
        ];
        foreach ($calls as $call) {
            try { $call(); self::fail('Foreign build accepted'); }
            catch (\InvalidArgumentException) { self::assertSame($this->a,$this->hero->getActiveBuild()); }
        }
    }

    public function testFeatProficienciesAndExpertiseBelongToInactiveBuild(): void
    {
        $feat = new \App\Entity\Feat('training-feat','Training feat');
        $this->b->addFeat(new \App\Entity\CharacterFeat($this->b,$feat));
        $p = (new ProficiencyGrantRule('Feat proficiency'))->setFeat($feat)->addOption($this->definitions['lute']);
        $e = (new ExpertiseGrantRule('feat-expertise','Feat expertise',1,1))->setFeat($feat)->addOption($this->definitions['lute']);
        foreach ([$feat,$p,$e] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->apply(['expertiseChoices'=>[['ruleId'=>$e->getId(),'proficiencyIds'=>[$this->definitions['lute']->getId()]]]],$this->b);
        self::assertArrayHasKey('lute',$this->resolved($this->b)['expertises']);
        self::assertArrayNotHasKey('lute',$this->resolved($this->a)['proficiencies']);
        self::assertSame($this->b,$this->hero->getExpertiseChoices()->first()->getBuild());
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }

    public function testFeatureChoiceKeepsItsActualBuildProvenance(): void
    {
        $parent = new CharacterFeatureDefinition('training-parent','Parent');
        $option = new CharacterFeatureDefinition('training-option','Option');
        $source = CharacterFeatureRule::forBackground($parent,$this->background);
        $rule = (new ProficiencyGrantRule('Chosen feature'))->setCharacterFeatureDefinition($option)->setChoiceCount(1)->addOption($this->definitions['lute']);
        foreach ([$parent,$option,$source,$rule] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->db->insert('feature_choice_group',['key'=>'training-family','name'=>'Training']);
        $this->db->insert('feature_choice_grant',['key'=>'training-grant','group_key'=>'training-family','rule_id'=>$source->getId(),'choice_count'=>1]);
        $this->db->insert('feature_choice_option',['key'=>'training-option','group_key'=>'training-family','feature_id'=>$option->getId()]);
        $this->db->insert('character_feature_choice',['key'=>'training-acquisition','character_id'=>$this->hero->getId(),'build_id'=>$this->b->getId(),'grant_key'=>'training-grant','option_key'=>'training-option','slot'=>1,'acquired_position'=>1,'provenance'=>'{}']);
        $this->service(CharacterProficiencyChoiceService::class)->replaceChoices($this->hero,$rule,[$this->definitions['lute']],build:$this->b);
        self::assertSame($this->b,$this->hero->getProficiencyChoices()->first()->getBuild());
        self::assertArrayHasKey('lute',$this->resolved($this->b)['proficiencies']);
        self::assertArrayNotHasKey('lute',$this->resolved($this->a)['proficiencies']);
        $preview = new Character($this->hero->getCampaign(),'preview','Preview',Character::TYPE_PLAYER);
        $preview->setRace($this->race)->setBackground($this->background);
        $preview->addClassLevel(new CharacterClassLevel($preview,$this->class,1));
        $count = $this->db->fetchOne('SELECT count(*) FROM character_proficiency_choice');
        $this->service(CharacterTrainingService::class)->apply($preview,['proficiencyChoices'=>[['ruleId'=>$rule->getId(),'proficiencyIds'=>[$this->definitions['lute']->getId()]]]],$this->hero->getCampaign()->getOwner(),false,[$option->getId()]);
        self::assertNull($preview->getId());
        self::assertSame($preview->getDefaultBuild(),$preview->getProficiencyChoices()->first()->getBuild());
        self::assertSame($count,$this->db->fetchOne('SELECT count(*) FROM character_proficiency_choice'));
    }

    public function testMigrationRefusesMixedFeatureProvenanceBeforeChangingRows(): void
    {
        $feature = new CharacterFeatureDefinition('mixed-training','Mixed');
        $rule = (new ProficiencyGrantRule('Mixed'))->setCharacterFeatureDefinition($feature)->setChoiceCount(1)->addOption($this->definitions['lute']);
        foreach ([$feature,$rule,CharacterFeatureRule::forRace($feature,$this->race),CharacterFeatureRule::forBackground($feature,$this->background)] as $entity) $this->em->persist($entity);
        $this->em->flush(); $this->downgrade();
        $this->db->insert('character_proficiency_choice',['character_id'=>$this->hero->getId(),'grant_rule_id'=>$rule->getId(),'proficiency_definition_id'=>$this->definitions['lute']->getId()]);
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_proficiency_choice');
        $this->db->createSavepoint('migration_precheck');
        try { $this->migrate(); self::fail('Mixed feature provenance accepted'); }
        catch (\Doctrine\DBAL\Exception $error) { self::assertStringContainsString('Ambiguous training provenance',$error->getMessage()); }
        finally { $this->db->rollbackSavepoint('migration_precheck'); }
        self::assertSame($before,$this->db->fetchAllAssociative('SELECT * FROM character_proficiency_choice'));
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM pg_attribute WHERE attrelid='character_proficiency_choice'::regclass AND attname='build_id' AND NOT attisdropped"));
    }

    private function downgrade(): void
    {
        foreach (['proficiency_choice'=>'proficiency_definition_id','expertise_choice'=>'proficiency_definition_id','proficiency_substitution'=>'original_id'] as $kind=>$target) {
            $this->db->executeStatement("ALTER TABLE character_$kind DROP COLUMN build_id CASCADE");
            $this->db->executeStatement("CREATE UNIQUE INDEX old_$kind ON character_$kind(character_id,grant_rule_id,$target)");
        }
    }
    private function migrate(): void
    {
        require_once dirname(__DIR__,2).'/migrations/Version20261230010000.php';
        $migration = new \DoctrineMigrations\Version20261230010000($this->db,new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
    }

    public function testMigrationPreservesLocalSubstitutionProvenanceAndAllIds(): void
    {
        $bg = $this->rule('background',['thieves-tools']);
        $bg->setImportKey('phb-2014-background-urchin-phb-tools-automatic');
        $race = $this->rule('race',['lute','herbalism-kit'],1);
        $class = $this->rule('class',['lute','herbalism-kit'],1);
        $e = (new ExpertiseGrantRule('migration-expertise','Expertise',1,1))->setCharacterClass($this->class)->addOption($this->definitions['lute']);
        $this->em->persist($e);
        $this->hero->addProficiencyChoice(new CharacterProficiencyChoice($this->hero,$race,$this->definitions['lute']));
        $this->hero->addProficiencyChoice(new CharacterProficiencyChoice($this->hero,$class,$this->definitions['herbalism-kit']));
        $this->hero->addProficiencySubstitution(new CharacterProficiencySubstitution($this->hero,$bg,$this->definitions['thieves-tools'],$this->definitions['woodcarvers-tools']));
        $this->hero->addExpertiseChoice(new CharacterExpertiseChoice($this->hero,$e,$this->definitions['lute']));
        $sharedExpertise = (new ExpertiseGrantRule('migration-race-expertise','Shared expertise',1,1))->setCharacterRace($this->race)->addOption($this->definitions['lute']);
        $this->em->persist($sharedExpertise);
        $this->hero->addExpertiseChoice(new CharacterExpertiseChoice($this->hero,$sharedExpertise,$this->definitions['lute']));
        $this->hero->addProficiencySubstitution(new CharacterProficiencySubstitution($this->hero,$race,$this->definitions['lute'],$this->definitions['woodcarvers-tools']));
        $this->em->flush(); $this->downgrade();
        $before = [];
        foreach (['proficiency_choice','proficiency_substitution','expertise_choice'] as $kind) $before[$kind] = $this->db->fetchAllAssociative("SELECT * FROM character_$kind ORDER BY id");
        $this->migrate();
        foreach ($before as $kind=>$rows) {
            $after = $this->db->fetchAllAssociative("SELECT * FROM character_$kind ORDER BY id");
            foreach ($after as &$row) {
                $sharedRule = $kind === 'expertise_choice' ? $sharedExpertise->getId() : $race->getId();
                self::assertSame((int)$row['grant_rule_id']===$sharedRule ? null : $this->a->getId(),$row['build_id']);
                unset($row['build_id']);
            }
            unset($row); self::assertSame($rows,$after);
        }
        // Same selection in B is valid; duplicates in either scope and foreign owners are not.
        $this->db->insert('character_proficiency_choice',['character_id'=>$this->hero->getId(),'build_id'=>$this->b->getId(),'grant_rule_id'=>$class->getId(),'proficiency_definition_id'=>$this->definitions['herbalism-kit']->getId()]);
        foreach (['character_proficiency_choice','character_expertise_choice','character_proficiency_substitution'] as $table) {
            if ($table !== 'character_proficiency_choice') {
                $row = $this->db->fetchAssociative("SELECT * FROM $table WHERE build_id=?",[$this->a->getId()]);
                unset($row['id']); $row['build_id'] = $this->b->getId();
                $this->db->insert($table,$row);
            }
            foreach ($this->db->fetchAllAssociative("SELECT * FROM $table") as $row) {
                unset($row['id']); $this->db->createSavepoint('invalid_training');
                try { $this->db->insert($table,$row); self::fail('Duplicate accepted'); }
                catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) { self::assertTrue(true); }
                finally { $this->db->rollbackSavepoint('invalid_training'); }
            }
        }
        $foreign = new Character($this->hero->getCampaign(),'foreign','Foreign',Character::TYPE_PLAYER);
        $this->em->persist($foreign); $this->em->flush();
        foreach (['character_proficiency_choice','character_expertise_choice','character_proficiency_substitution'] as $table) {
            $row = $this->db->fetchAssociative("SELECT * FROM $table WHERE build_id=?",[$this->a->getId()]);
            unset($row['id']); $row['build_id'] = $foreign->getDefaultBuild()->getId();
            $this->db->createSavepoint('foreign_training');
            try { $this->db->insert($table,$row); self::fail('Foreign build accepted'); }
            catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) { self::assertTrue(true); }
            finally { $this->db->rollbackSavepoint('foreign_training'); }
        }
    }
}
