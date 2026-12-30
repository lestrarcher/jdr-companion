<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterBackground, CharacterFeatureDefinition, CharacterFeatureRule, User};
use App\Repository\CharacterFeatureRuleRepository;
use App\Service\{CharacterFeatureResolver, CustomReferenceFeatureRuleService, ReferenceVisibility};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class BackgroundFeatureTest extends TestCase
{
    private \App\Kernel $kernel;
    private EntityManagerInterface $em;
    private Connection $db;

    protected function setUp(): void
    {
        $this->kernel = new \App\Kernel('test', true);
        $this->kernel->boot();
        $this->em = $this->kernel->getContainer()->get('doctrine')->getManager();
        $this->db = $this->em->getConnection();
        $this->db->beginTransaction();
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        foreach ((new SchemaTool($this->em))->getCreateSchemaSql($metadata) as $sql) {
            $this->db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
        }
        foreach ($metadata as $table) {
            self::assertSame('t', $this->db->fetchOne('SELECT relpersistence FROM pg_class WHERE oid=to_regclass(?)', [$this->db->quoteIdentifier($table->getTableName())]));
        }
    }

    protected function tearDown(): void
    {
        try {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
        } finally {
            $this->em->clear();
            $this->kernel->shutdown();
        }
    }

    public function testMigrationAndResolutionRespectBackgroundAndOwner(): void
    {
        $owner = (new User())->setEmail('background-owner@example.invalid')->setPassword('unused');
        $other = (new User())->setEmail('background-other@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'background-test', 'Background test');
        $otherCampaign = new Campaign($other, 'background-other', 'Other');
        $official = new CharacterBackground('background-fixture', 'Official background');
        $personal = CharacterBackground::forOwner($owner, 'background-personal-fixture', 'Personal background');
        $empty = new CharacterBackground('background-empty-fixture', 'Empty background');
        $hero = (new Character($campaign, 'hero', 'Hero', Character::TYPE_PLAYER))->setBackground($official);
        $stranger = (new Character($otherCampaign, 'stranger', 'Stranger', Character::TYPE_PLAYER))->setBackground($official);
        foreach ([$owner,$other,$campaign,$otherCampaign,$official,$personal,$empty,$hero,$stranger] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $this->db->update('character_background', ['feature_name'=>'Shelter', 'feature_description'=>'Exact text.'], ['id'=>$official->getId()]);
        $this->db->update('character_background', ['feature_description'=>'Personal description.'], ['id'=>$personal->getId()]);

        require_once dirname(__DIR__,2).'/migrations/Version20261223130000.php';
        $this->db->executeStatement(\DoctrineMigrations\Version20261223130000::legacyBackfillSql());

        $repository = $this->em->getRepository(CharacterFeatureRule::class);
        self::assertInstanceOf(CharacterFeatureRuleRepository::class, $repository);
        $resolver = new CharacterFeatureResolver($repository, $this->em);

        $rules = $resolver->resolve($hero);
        self::assertCount(1, $rules);
        $rule = $rules['background-aptitude-background-fixture'];
        self::assertSame('background', $rule->sourceType());
        self::assertSame($official->getId(), $rule->sourceId());
        self::assertSame('Official background', $rule->sourceName());
        self::assertSame('Exact text.', $rule->getFeatureDefinition()->getDescription());
        self::assertSame('passive', $rule->getFeatureDefinition()->getActivationType()->value);
        self::assertCount(1, $resolver->acquisitionRules($hero));
        self::assertCount(1, $resolver->resolve($stranger));

        $hero->setBackground($personal);
        $rules = $resolver->resolve($hero);
        self::assertArrayNotHasKey('background-aptitude-background-fixture', $rules);
        $custom = $rules['background-aptitude-background-personal-fixture'];
        self::assertSame('Aptitude — Personal background', $custom->getFeatureDefinition()->getName());
        self::assertSame($owner->getId(), $custom->getOwner()->getId());
        self::assertFalse(ReferenceVisibility::allows($custom, $other));
        $stranger->setBackground($personal);
        self::assertSame([], $resolver->resolve($stranger));
        $hero->setBackground($empty);
        self::assertSame([], $resolver->resolve($hero));
        $hero->setBackground(null);
        self::assertSame([], $resolver->resolve($hero));

        // The editor can grant an ordinary feature to a background, not only migrated text.
        $extra = new CharacterFeatureDefinition('background-extra-fixture', 'Extra');
        $this->em->persist($extra);
        $this->em->flush();
        $editor = new CustomReferenceFeatureRuleService($this->db);
        $payload = ['featureDefinitionId'=>$extra->getId(), 'sourceType'=>'background', 'sourceId'=>$official->getId(), 'unlockLevel'=>1];
        $saved = $editor->create($payload, $owner);
        self::assertSame('background', $saved['source']['type']);
        self::assertSame($official->getId(), $saved['source']['id']);
        $hero->setBackground($official);
        self::assertArrayHasKey('background-extra-fixture', $resolver->resolve($hero));
        $stranger->setBackground($official);
        self::assertArrayNotHasKey('background-extra-fixture', $resolver->resolve($stranger));
        $this->expectException(BadRequestHttpException::class);
        $editor->create(array_replace($payload, ['unlockLevel'=>2]), $owner);
    }

    public function testExplicitBackgroundResolutionAndAbilityEffectsPreserveActiveBuild(): void
    {
        $owner = (new User())->setEmail('explicit-background@example.invalid')->setPassword('unused');
        $campaign = new Campaign($owner, 'explicit-background', 'Explicit background');
        $hero = new Character($campaign, 'hero', 'Hero', Character::TYPE_PLAYER);
        $first = $hero->getDefaultBuild();
        $second = new \App\Entity\CharacterBuild($hero, 'Second');
        $empty = new \App\Entity\CharacterBuild($hero, 'No background');
        $official = new CharacterBackground('explicit-official', 'Official');
        $personal = CharacterBackground::forOwner($owner, 'explicit-personal', 'Personal');
        $first->setBackground($official);
        $second->setBackground($personal);
        $race = new \App\Entity\CharacterRace('explicit-race', 'Race');
        $hero->setRace($race);
        $progression = new \App\Entity\ProgressionDefinition('explicit-progression', 'Progression');
        $assignment = new \App\Entity\CharacterProgression($hero, $progression);
        $hero->addProgression($assignment);
        foreach ([$owner, $campaign, $hero, $official, $personal, $race, $progression, $assignment] as $entity) $this->em->persist($entity);
        $rules = [];
        foreach (['official'=>2, 'personal'=>-3, 'race'=>1, 'progression'=>1] as $key => $value) {
            $feature = new CharacterFeatureDefinition('explicit-'.$key, $key);
            $feature->configureAbilityScoreEffects([['key'=>'wisdom', 'label'=>$key, 'ability'=>'wisdom', 'value'=>$value]]);
            $rule = match ($key) {
                'official' => CharacterFeatureRule::forBackground($feature, $official),
                'personal' => CharacterFeatureRule::forBackground($feature, $personal),
                'race' => CharacterFeatureRule::forRace($feature, $race),
                'progression' => CharacterFeatureRule::forProgression($feature, $progression, 1),
            };
            if ($key === 'personal') foreach ([$feature, $rule] as $reference) {
                (new \ReflectionProperty($reference, 'origin'))->setValue($reference, \App\Enum\ReferenceOrigin::Custom);
                (new \ReflectionProperty($reference, 'owner'))->setValue($reference, $owner);
            }
            $this->em->persist($feature); $this->em->persist($rule);
            $rules[$key] = $rule;
        }
        $hero->addClassLevel(new \App\Entity\CharacterClassLevel($hero, new \App\Entity\CharacterClass('explicit-class', 'Class', 8, 3), 1));
        $this->em->persist($hero->getClassLevels()->first()->getCharacterClass());
        foreach ([$first, $second, $empty] as $build) $build->getAbilityScore(\App\Enum\Ability::Wisdom)->setBaseValue(10);
        $this->em->flush();
        $resolver = new CharacterFeatureResolver($this->em->getRepository(CharacterFeatureRule::class), $this->em);
        $calculator = new \App\Service\CharacterAbilityCalculator($resolver);
        $values = ['explicit-progression'=>1];
        $before = $this->db->fetchAllAssociative('SELECT * FROM character_build ORDER BY id');
        foreach ([[$first, 'official', 14], [$second, 'personal', 9], [$empty, null, 12]] as [$build, $key, $score]) {
            $resolved = $resolver->resolve($hero, $values, $build);
            foreach (['official', 'personal'] as $candidate) self::assertSame($key === $candidate, isset($resolved['explicit-'.$candidate]));
            foreach ([$resolver->applicableRules($hero, $values, build: $build), $resolver->acquisitionRules($hero, build: $build)] as $applicable) {
                foreach (['official', 'personal'] as $candidate) self::assertSame($key === $candidate, in_array($rules[$candidate], $applicable, true));
            }
            self::assertSame($score, $calculator->calculate($hero, \App\Enum\Ability::Wisdom, progressionValues: $values, build: $build)->effectiveValue);
            self::assertSame($first, $hero->getActiveBuild());
        }
        self::assertSame(14, $calculator->calculate($hero, \App\Enum\Ability::Wisdom, progressionValues: $values)->effectiveValue);
        // A projection cache for the active build must not contaminate the inactive calculation.
        \App\Dto\CharacterFeatureReadContext::read($hero, $values, $resolver, function ($context) use ($calculator, $hero, $second, $values): array {
            self::assertSame(9, $calculator->calculate($hero, \App\Enum\Ability::Wisdom, progressionValues: $values, featureContext: $context, build: $second)->effectiveValue);
            return [];
        });
        $this->em->flush();
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM character_build ORDER BY id'));

        $strangerOwner = (new User())->setEmail('explicit-stranger@example.invalid')->setPassword('unused');
        $strangerCampaign = new Campaign($strangerOwner, 'stranger', 'Stranger');
        $stranger = new Character($strangerCampaign, 'stranger', 'Stranger', Character::TYPE_PLAYER);
        foreach ([$strangerOwner, $strangerCampaign, $stranger] as $entity) $this->em->persist($entity);
        $this->em->flush();
        $stranger->getDefaultBuild()->setBackground($personal);
        self::assertSame([], $resolver->resolve($stranger, build: $stranger->getDefaultBuild()));
        $stranger->getDefaultBuild()->setBackground($official);
        self::assertArrayHasKey('explicit-official', $resolver->resolve($stranger, build: $stranger->getDefaultBuild()));
        foreach (['resolve', 'applicableRules', 'acquisitionRules'] as $method) {
            try {
                $resolver->$method($hero, build: $stranger->getDefaultBuild());
                self::fail('A foreign build must be rejected by '.$method);
            } catch (\InvalidArgumentException) {
                self::assertSame($first, $hero->getActiveBuild());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $calculator->calculate($hero, \App\Enum\Ability::Wisdom, build: $stranger->getDefaultBuild());
    }
}
