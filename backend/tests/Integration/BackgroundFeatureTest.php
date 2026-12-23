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
}
