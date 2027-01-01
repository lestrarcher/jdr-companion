<?php
declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterBuild, CharacterBackground, CharacterClass, CharacterClassLevel, CharacterRace, CharacterFeatureDefinition, CharacterFeatureRule, CharacterFeatureAssignment, CharacterFeat, Feat, CharacterProgression, ProgressionDefinition, SpellDefinition, SpellClassListEntry, SpellcastingPolicyDefinition, SpellPolicyChoiceRule, User};
use App\Enum\{SpellSchool, SpellcastingProgressionType};
use App\Service\{CharacterSpellAcquisitions, CharacterFeatureSpellService, CharacterFeatureSpellAbilityChoice, CharacterFeatureSpellCastingResolver, PlayerSpellDirectory, Dnd2014SpellPolicies, Dnd2014AdvancedSpellPolicies, FeatureChoiceReader};
use App\Tests\SpellBuildScopeSchema;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class SpellBuildScopeTest extends TestCase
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
    private SpellcastingPolicyDefinition $policy;
    private array $levels;
    private array $spells;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test',true); $this->kernel->boot();
        $this->em = $this->service('doctrine')->getManager(); $this->db = $this->em->getConnection();
        self::assertSame('jdr_companion_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($metadata) as $sql) $this->temporary($sql);
        foreach (['Version20261108020000','Version20261108030000'] as $version) {
            require_once dirname(__DIR__,2).'/migrations/'.$version.'.php'; $class='DoctrineMigrations\\'.$version;
            foreach ($class::statements() as $sql) $this->temporary($sql);
        }
        foreach (['Version20261022220000','Version20261023001000','Version20261104020000'] as $version) {
            require_once dirname(__DIR__,2).'/migrations/'.$version.'.php'; $class='DoctrineMigrations\\'.$version;
            $migration = new $class($this->db,new \Psr\Log\NullLogger()); $migration->up(new \Doctrine\DBAL\Schema\Schema());
            foreach ($migration->getSql() as $sql) $this->temporary($sql->getStatement());
        }
        $this->db->executeStatement('ALTER TABLE feature_spell_grant ADD enabled BOOLEAN DEFAULT TRUE, ADD casting_ability VARCHAR(10), ADD casting_rules JSONB, ADD resource_definition_id INT, ADD managed_resource_id INT, ADD allowed_spell_ids JSONB');
        foreach ($metadata as $mapping) self::assertSame('t',$this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)',[$this->db->quoteIdentifier($mapping->getTableName())]));
        \App\Tests\FeatureChoiceScopeSchema::install($this->db);
        SpellBuildScopeSchema::install($this->db);
        $owner=(new User())->setEmail('spell-build@example.invalid')->setPassword('unused');
        $campaign=new Campaign($owner,'spell-build','Spell build');
        $this->hero=new Character($campaign,'hero','Hero',Character::TYPE_PLAYER);
        $this->a=$this->hero->getDefaultBuild(); $this->b=new CharacterBuild($this->hero,'B');
        $this->background=new CharacterBackground('spell-background','Background');
        $this->a->setBackground($this->background); $this->b->setBackground($this->background);
        $this->race=new CharacterRace('spell-race','Race'); $this->hero->setRace($this->race);
        $this->class=new CharacterClass('fixture-caster','Caster',8,3,SpellcastingProgressionType::Full);
        $this->levels=[new CharacterClassLevel($this->hero,$this->class,1),new CharacterClassLevel($this->hero,$this->class,2)];
        foreach ($this->levels as $level) $this->hero->addClassLevel($level);
        $this->policy=new SpellcastingPolicyDefinition($this->class,Dnd2014SpellPolicies::get('sorcerer-2014'));
        foreach ([$owner,$campaign,$this->hero,$this->background,$this->race,$this->class,$this->policy] as $entity) $this->em->persist($entity);
        foreach (['first'=>1,'second'=>1,'third'=>1,'minor'=>0,'other-minor'=>0] as $slug=>$level) {
            $spell=new SpellDefinition($slug,$slug,$level,SpellSchool::Evocation,'1 action','18 m','Instant','Fixture');
            $this->spells[$slug]=$spell; $this->em->persist($spell); $this->em->persist(new SpellClassListEntry($spell,$this->class));
        }
        $this->em->flush();
    }

    private function temporary(string $sql): void { $this->db->executeStatement(preg_replace(['/^CREATE TABLE /','/^CREATE SEQUENCE /'],['CREATE TEMP TABLE ','CREATE TEMP SEQUENCE '],$sql)); }
    private function service(string $name): object { return $this->kernel->getContainer()->get('test.service_container')->get($name); }
    protected function tearDown(): void { while ($this->db->isTransactionActive()) $this->db->rollBack(); $this->em->clear(); $this->kernel->shutdown(); }
    private function acquire(CharacterBuild $build, string $spell='first', int $level=0, ?int $replaces=null, ?int $rule=null): int
    {
        $choice=['spellId'=>$this->spells[$spell]->getId(),'classLevelId'=>$this->levels[$level]->getId()];
        if ($replaces!==null) $choice['replacesId']=$replaces;
        if ($rule!==null) $choice['ruleId']=$rule;
        return $this->service(CharacterSpellAcquisitions::class)->acquire($this->hero,$this->policy->getId(),[$choice],'level-history','Fixture',$this->hero->getCampaign()->getOwner(),$build)[0];
    }
    private function options(CharacterBuild $build): array { return $this->service(CharacterSpellAcquisitions::class)->options($this->hero,$this->policy->getId(),$this->hero->getCampaign()->getOwner(),build:$build); }
    private function grant(string $key, string $source, bool $fixed=false): int
    {
        $feature=new CharacterFeatureDefinition($key,$key); $this->em->persist($feature);
        if ($source==='manual') $rule=new CharacterFeatureAssignment($this->hero,$feature);
        elseif ($source==='progression') {
            $progression=new ProgressionDefinition('knowledge','Knowledge'); $this->em->persist($progression);
            $this->hero->addProgression(new CharacterProgression($this->hero,$progression));
            $rule=CharacterFeatureRule::forProgression($feature,$progression,3);
        } elseif ($source==='feat') {
            $feat=new Feat($key,$key); $this->em->persist($feat); $this->b->addFeat(new CharacterFeat($this->b,$feat));
            $rule=CharacterFeatureRule::forFeat($feature,$feat);
        } else $rule=match($source) {
            'race'=>CharacterFeatureRule::forRace($feature,$this->race),
            'background'=>CharacterFeatureRule::forBackground($feature,$this->background),
            'class'=>CharacterFeatureRule::forClass($feature,$this->class,1),
        };
        $this->em->persist($rule); $this->em->flush();
        return (int)$this->db->fetchOne('INSERT INTO feature_spell_grant (feature_id,mode,spell_id,spell_level,casting_ability) VALUES (?,?,?,?,?) RETURNING id',[$feature->getId(),$fixed?'fixed':'choice',$fixed?$this->spells['minor']->getId():null,$fixed?null:0,'CHOICE']);
    }

    public function testClassAcquisitionsReplacementRevisionAndDirectoryAreIsolated(): void
    {
        $a=$this->acquire($this->a); $b=$this->acquire($this->b);
        $next=$this->acquire($this->a,'second',1,$a);
        self::assertSame([$next],array_map('intval',array_column($this->options($this->a)['acquisitions'],'id')));
        self::assertSame([$b],array_map('intval',array_column($this->options($this->b)['acquisitions'],'id')));
        $directory=$this->service(PlayerSpellDirectory::class);
        self::assertContains('acquisition:'.$b,array_column($directory->forCharacter($this->hero,build:$this->b),'key'));
        self::assertNotContains('acquisition:'.$next,array_column($directory->forCharacter($this->hero,build:$this->b),'key'));
        $reader=$this->service(FeatureChoiceReader::class);
        self::assertSame([],$reader->reasons($this->hero,['spellsKnown'=>['first']],[],$this->b));
        self::assertNotSame([],$reader->reasons($this->hero,['spellsKnown'=>['first']],[],$this->a));
        $before=$this->db->fetchAssociative('SELECT * FROM character_spell_acquisition WHERE id=?',[$b]);
        $this->service(CharacterSpellAcquisitions::class)->revise($this->hero,$this->policy->getId(),$this->policy->getId(),[$this->spells['third']->getId()],[$next],'Revision',false,true,$this->hero->getCampaign()->getOwner(),build:$this->a);
        self::assertSame($before,$this->db->fetchAssociative('SELECT * FROM character_spell_acquisition WHERE id=?',[$b]));
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }

    public function testAdvancedChoicesAndHistoricalPreviewAreIsolated(): void
    {
        $data=Dnd2014AdvancedSpellPolicies::bard($this->class,2);
        $this->policy=new SpellcastingPolicyDefinition($this->class,$data['policy'],null,2); $this->em->persist($this->policy);
        foreach ($data['rules'] as $r) {
            $rule=new SpellPolicyChoiceRule($this->policy,$r['key'],$r['parameters'],$r['listClass']??null,$r['replacementListClass']??null,$r['castingClass']??null,$r['requiredSpell']??null);
            $this->em->persist($rule); if ($r['key']==='ordinary') $ordinary=$rule;
        }
        $this->em->flush();
        $a=$this->acquire($this->a,rule:$ordinary->getId());
        $choices=$this->db->fetchAllAssociative('SELECT * FROM character_spell_choice');
        $this->downgrade(); SpellBuildScopeSchema::migrate($this->db);
        self::assertSame($choices,$this->db->fetchAllAssociative('SELECT * FROM character_spell_choice'));
        self::assertSame($this->a->getId(),$this->db->fetchOne('SELECT build_id FROM character_spell_acquisition WHERE id=?',[$a]));
        $b=$this->acquire($this->b,rule:$ordinary->getId());
        $this->acquire($this->a,'second',1,$a,$ordinary->getId());
        $preview=$this->service(CharacterSpellAcquisitions::class)->historicalPreview($this->hero,$this->policy->getId(),$this->hero->getCampaign()->getOwner(),$this->b);
        self::assertSame([$b],$preview['expectedAcquisitionIds']);
        self::assertSame(3,(int)$this->db->fetchOne('SELECT count(*) FROM character_spell_choice'));
        self::assertSame([$b],array_map('intval',array_column($this->options($this->b)['acquisitions'],'id')));
    }

    public function testBackgroundSpellAndCastingChoicesDoNotCrossBuilds(): void
    {
        $grant=$this->grant('background-spell','background');
        $spells=$this->service(CharacterFeatureSpellService::class);
        $spells->choose($this->hero,$grant,$this->spells['minor']->getId(),$this->hero->getCampaign()->getOwner()->getId(),$this->a);
        $spells->choose($this->hero,$grant,$this->spells['other-minor']->getId(),$this->hero->getCampaign()->getOwner()->getId(),$this->b);
        $choices=$this->service(CharacterFeatureSpellAbilityChoice::class);
        $choices->choose($this->hero,$grant,'wisdom',build:$this->a); $choices->choose($this->hero,$grant,'charisma',build:$this->b);
        self::assertSame('wisdom',$choices->list($this->hero,build:$this->a)[0]['chosenAbility']);
        self::assertSame('charisma',$choices->list($this->hero,build:$this->b)[0]['chosenAbility']);
        self::assertSame($this->spells['other-minor']->getId(),$spells->status($this->hero,build:$this->b)['known'][0]['spellId']);
        $before=$this->db->fetchAssociative('SELECT * FROM character_feature_spell WHERE build_id=?',[$this->b->getId()]);
        $this->a->setBackground(null); $spells->synchronize($this->hero,resources:false,build:$this->a);
        self::assertSame($before,$this->db->fetchAssociative('SELECT * FROM character_feature_spell WHERE build_id=?',[$this->b->getId()]));
        self::assertSame([],$spells->status($this->hero,build:$this->a)['known']);
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }

    public function testSharedRaceProgressionManualAndBuildFeatGrants(): void
    {
        $race=$this->grant('race-spell','race'); $progression=$this->grant('progression-spell','progression',true);
        $manual=$this->grant('manual-spell','manual',true); $feat=$this->grant('feat-spell','feat',true);
        $spells=$this->service(CharacterFeatureSpellService::class);
        $spells->choose($this->hero,$race,$this->spells['minor']->getId(),$this->hero->getCampaign()->getOwner()->getId(),$this->b);
        $spells->synchronize($this->hero,resources:false,build:$this->a); $spells->synchronize($this->hero,resources:false,build:$this->b);
        foreach ([$this->a,$this->b] as $build) {
            $known=array_column($spells->status($this->hero,['knowledge'=>3],$build)['known'],'grantId');
            foreach ([$race,$progression,$manual] as $id) self::assertContains($id,$known);
            self::assertSame($build===$this->b,in_array($feat,$known,true));
            self::assertNotContains($progression,array_column($spells->status($this->hero,build:$build)['known'],'grantId'));
        }
        self::assertSame(3,(int)$this->db->fetchOne('SELECT count(*) FROM character_feature_spell WHERE build_id IS NULL'));
    }

    public function testForeignBuildAndCrossBuildReplacementAreRejected(): void
    {
        $b=$this->acquire($this->b); $this->acquire($this->a);
        try { $this->acquire($this->a,'second',1,$b); self::fail('Cross-build replacement accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\BadRequestHttpException) { self::assertTrue(true); }
        $foreign=new Character($this->hero->getCampaign(),'foreign','Foreign',Character::TYPE_PLAYER);
        foreach ([fn()=>$this->options($foreign->getDefaultBuild()), fn()=>$this->service(CharacterFeatureSpellService::class)->status($this->hero,build:$foreign->getDefaultBuild()), fn()=>$this->service(PlayerSpellDirectory::class)->forCharacter($this->hero,build:$foreign->getDefaultBuild())] as $call) {
            try { $call(); self::fail('Foreign build accepted'); } catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }

    private function downgrade(): void
    {
        foreach (['character_spell_acquisition','character_spell_revision','character_spell_substitution','character_feature_spell','character_spell_grant_ability_choice'] as $table) $this->db->executeStatement("ALTER TABLE $table DROP COLUMN build_id CASCADE");
        $this->db->executeStatement('ALTER TABLE character_feature_spell ADD CONSTRAINT old_spell_unique UNIQUE(character_id,grant_id)');
        $this->db->executeStatement('ALTER TABLE character_spell_grant_ability_choice ADD PRIMARY KEY(character_id,grant_id)');
    }

    public function testSubclassSubstitutionsRemainIndependentAndMigrationPreservesTheirHistory(): void
    {
        $subclass=new \App\Entity\CharacterSubclass($this->class,'fixture-subclass','Fixture');
        $this->em->persist($subclass); $this->levels[0]->setSubclass($subclass);
        $grant=new \App\Entity\SpellSubclassGrant($subclass,$this->spells['first'],\App\Enum\SpellGrantMode::Known,1,$this->class);
        $grant->setQuotaImpact(\App\Enum\SpellQuotaImpact::Free); $this->em->persist($grant);
        $rule=new \App\Entity\SpellGrantSubstitutionRule($grant,1,'fixture',[],array_fill(0,20,1),[$this->class],'Fixture');
        $this->em->persist($rule); $this->em->flush();
        $service=$this->service(\App\Service\CharacterSpellSubstitutions::class);
        $actor=$this->hero->getCampaign()->getOwner();
        $a=$service->substitute($this->hero,$rule->getId(),$this->levels[0]->getId(),$this->spells['second']->getId(),null,'First choice',true,$actor,build:$this->a);
        $next=$service->substitute($this->hero,$rule->getId(),$this->levels[1]->getId(),$this->spells['third']->getId(),$a,'Replacement',true,$actor,build:$this->a);
        $this->downgrade();
        $before=$this->db->fetchAllAssociative('SELECT * FROM character_spell_substitution ORDER BY id');
        SpellBuildScopeSchema::migrate($this->db);
        $after=$this->db->fetchAllAssociative('SELECT * FROM character_spell_substitution ORDER BY id');
        foreach ($after as &$row) { self::assertSame($this->a->getId(),$row['build_id']); unset($row['build_id']); }
        unset($row); self::assertSame($before,$after);
        $b=$service->substitute($this->hero,$rule->getId(),$this->levels[0]->getId(),$this->spells['second']->getId(),null,'Other build',true,$actor,build:$this->b);
        self::assertSame([$a,$next],array_map('intval',array_column($service->history($this->hero,$actor,$this->a),'id')));
        self::assertSame([$b],array_map('intval',array_column($service->history($this->hero,$actor,$this->b),'id')));
        self::assertSame($this->spells['third']->getId(),$service->options($this->hero,$actor,$this->a)['grants'][0]['currentSpell']['id']);
        self::assertSame($this->spells['second']->getId(),$service->options($this->hero,$actor,$this->b)['grants'][0]['currentSpell']['id']);
        self::assertSame($this->a,$this->hero->getActiveBuild());
    }

    public function testMigrationPreservesAcquisitionsChoicesAbilitiesAndReplacementIds(): void
    {
        $old=$this->acquire($this->a); $next=$this->acquire($this->a,'second',1,$old);
        $this->service(CharacterSpellAcquisitions::class)->revise($this->hero,$this->policy->getId(),$this->policy->getId(),[$this->spells['third']->getId()],[$next],'Preserve revision',false,true,$this->hero->getCampaign()->getOwner(),build:$this->a);
        $background=$this->grant('background-spell','background',true); $race=$this->grant('race-spell','race',true);
        $spells=$this->service(CharacterFeatureSpellService::class);
        $spells->synchronize($this->hero,resources:false,build:$this->a);
        $this->service(CharacterFeatureSpellAbilityChoice::class)->choose($this->hero,$background,'wisdom',build:$this->a);
        $this->service(CharacterFeatureSpellAbilityChoice::class)->choose($this->hero,$race,'intelligence',build:$this->a);
        $this->downgrade();
        $before=[];
        foreach (['character_spell_acquisition','character_spell_choice','character_spell_revision','character_feature_spell','character_spell_grant_ability_choice'] as $table) $before[$table]=$this->db->fetchAllAssociative("SELECT * FROM $table ORDER BY 1,2");
        SpellBuildScopeSchema::migrate($this->db);
        foreach ($before as $table=>$rows) {
            $after=$this->db->fetchAllAssociative("SELECT * FROM $table ORDER BY 1,2");
            foreach ($after as &$row) {
                if (array_key_exists('build_id',$row)) {
                    self::assertSame(($row['grant_id']??null)===$race?null:$this->a->getId(),$row['build_id']);
                    unset($row['build_id']);
                }
            }
            unset($row); self::assertSame($rows,$after);
        }
        self::assertSame($old,(int)$this->db->fetchOne('SELECT replaces_id FROM character_spell_acquisition WHERE id=?',[$next]));
        $this->db->insert('character_feature_spell',['character_id'=>$this->hero->getId(),'build_id'=>$this->b->getId(),'grant_id'=>$background,'spell_id'=>$this->spells['other-minor']->getId()]);
        foreach ($this->db->fetchAllAssociative('SELECT * FROM character_feature_spell') as $row) {
            unset($row['id']); $this->db->createSavepoint('invalid_spell');
            try { $this->db->insert('character_feature_spell',$row); self::fail('Duplicate accepted'); }
            catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) { self::assertTrue(true); }
            finally { $this->db->rollbackSavepoint('invalid_spell'); }
        }
        $this->db->createSavepoint('invalid_replacement');
        try { $this->db->executeStatement('UPDATE character_spell_acquisition SET build_id=? WHERE id=?',[$this->b->getId(),$next]); self::fail('Cross-build chain accepted'); }
        catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) { self::assertTrue(true); }
        finally { $this->db->rollbackSavepoint('invalid_replacement'); }
    }

    public function testAmbiguousFeatureProvenanceIsRefusedWithoutMovingHistory(): void
    {
        $grant=$this->grant('mixed-spell','background',true);
        $feature=$this->em->find(CharacterFeatureDefinition::class,$this->db->fetchOne('SELECT feature_id FROM feature_spell_grant WHERE id=?',[$grant]));
        $this->em->persist(CharacterFeatureRule::forRace($feature,$this->race)); $this->em->flush();
        try { $this->service(CharacterFeatureSpellService::class)->synchronize($this->hero,resources:false,build:$this->a); self::fail('Mixed scope accepted'); }
        catch (\DomainException $error) { self::assertStringContainsString('mixte',$error->getMessage()); }
        $this->downgrade();
        $this->db->insert('character_feature_spell',['character_id'=>$this->hero->getId(),'grant_id'=>$grant,'spell_id'=>$this->spells['minor']->getId()]);
        $before=$this->db->fetchAllAssociative('SELECT * FROM character_feature_spell');
        $this->db->createSavepoint('ambiguous_spell');
        try { SpellBuildScopeSchema::migrate($this->db); self::fail('Mixed migration accepted'); }
        catch (\Doctrine\DBAL\Exception $error) { self::assertStringContainsString('Ambiguous spell provenance',$error->getMessage()); }
        finally { $this->db->rollbackSavepoint('ambiguous_spell'); }
        self::assertSame($before,$this->db->fetchAllAssociative('SELECT * FROM character_feature_spell'));
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM pg_attribute WHERE attrelid='character_feature_spell'::regclass AND attname='build_id' AND NOT attisdropped"));
    }
}
