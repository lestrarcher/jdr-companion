<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Command\ImportBackgroundFeaturesCommand;
use App\Entity\{CharacterBackground, CharacterFeatureDefinition, CharacterFeatureRule, User};
use App\Service\ReferenceVisibility;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportBackgroundFeaturesCommandTest extends TestCase
{
    private \App\Kernel $kernel;
    private EntityManagerInterface $em;
    private Connection $db;
    private User $owner;
    private User $other;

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
        $this->owner = (new User())->setEmail('background-import-owner@example.invalid')->setPassword('unused');
        $this->other = (new User())->setEmail('background-import-other@example.invalid')->setPassword('unused');
        $this->em->persist($this->owner);
        $this->em->persist($this->other);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        try {
            while ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        } finally {
            $this->em->clear();
            $this->kernel->shutdown();
        }
    }

    private function catalogue(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/data/background-features-2014.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function runImport(array $options = []): CommandTester
    {
        $tester = new CommandTester(new ImportBackgroundFeaturesCommand($this->db));
        $tester->execute($options);
        return $tester;
    }

    private function countRows(string $table): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$table);
    }

    private function addBackground(string $slug, ?User $owner = null): CharacterBackground
    {
        $background = $owner === null
            ? new CharacterBackground($slug, $slug)
            : CharacterBackground::forOwner($owner, $slug, $slug);
        $this->em->persist($background);
        $this->em->flush();
        return $background;
    }

    private function addExistingFeature(CharacterBackground $background, string $slug): CharacterFeatureDefinition
    {
        $definition = (new CharacterFeatureDefinition($slug, 'Aptitude existante'))->setDescription('Texte à conserver.');
        $this->em->persist($definition);
        $this->em->persist(CharacterFeatureRule::forBackground($definition, $background));
        $this->em->flush();
        return $definition;
    }

    private function rulesFor(string $slug): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT r.id, r.feature_definition_id, r.origin, r.owner_id, f.slug, f.name, f.description
             FROM character_feature_rule r
             JOIN character_background b ON b.id = r.character_background_id
             JOIN character_feature_definition f ON f.id = r.feature_definition_id
             WHERE b.slug = ? ORDER BY r.id',
            [$slug],
        );
    }

    public function testFullCatalogueIsAdditiveIdempotentAndSharesNoasDefinition(): void
    {
        $catalogue = $this->catalogue();
        self::assertCount(38, $catalogue['entries']);
        foreach ($catalogue['entries'] as $entry) {
            $custom = $entry['type'] === 'alias';
            $background = $this->addBackground($entry['backgroundSlug'], $custom ? $this->owner : null);
            if ($entry['type'] === 'preserve') {
                $this->addExistingFeature($background, 'fixture-'.$entry['backgroundSlug']);
            }
        }
        $this->addBackground('another-custom-background', $this->other);
        $preserved = $this->rulesFor('archeologue');
        self::assertSame(3, $this->countRows('character_feature_definition'));
        self::assertSame(3, $this->countRows('character_feature_rule'));

        // Default and explicit simulation must not write anything.
        foreach ([[], ['--dry-run' => true]] as $options) {
            $simulation = $this->runImport($options);
            self::assertSame(0, $simulation->getStatusCode(), $simulation->getDisplay());
            self::assertStringContainsString('Définitions à créer : 32 ; attributions à créer : 33', $simulation->getDisplay());
            self::assertSame(3, $this->countRows('character_feature_definition'));
            self::assertSame(3, $this->countRows('character_feature_rule'));
        }

        $applied = $this->runImport(['--apply' => true]);
        self::assertSame(0, $applied->getStatusCode(), $applied->getDisplay());
        self::assertSame(35, $this->countRows('character_feature_definition'));
        self::assertSame(36, $this->countRows('character_feature_rule'));
        self::assertSame($preserved, $this->rulesFor('archeologue'));
        foreach (['rune-carver-bgg', 'giant-foundling-bgg', 'another-custom-background'] as $slug) {
            self::assertSame([], $this->rulesFor($slug));
        }

        $base = $this->rulesFor('outlander-phb');
        $personal = $this->rulesFor('outlander-noa-63');
        self::assertCount(1, $base);
        self::assertCount(1, $personal);
        self::assertSame('Éternel vagabond', $base[0]['name']);
        self::assertSame($base[0]['feature_definition_id'], $personal[0]['feature_definition_id']);
        self::assertSame('CUSTOM', $personal[0]['origin']);
        self::assertSame($this->owner->getId(), (int) $personal[0]['owner_id']);
        $rule = $this->em->find(CharacterFeatureRule::class, (int) $personal[0]['id']);
        self::assertTrue(ReferenceVisibility::allows($rule, $this->owner));
        self::assertFalse(ReferenceVisibility::allows($rule, $this->other));

        $again = $this->runImport(['--apply' => true]);
        self::assertSame(0, $again->getStatusCode(), $again->getDisplay());
        self::assertStringContainsString('Définitions créées : 0 ; attributions créées : 0', $again->getDisplay());
        self::assertSame(35, $this->countRows('character_feature_definition'));
        self::assertSame(36, $this->countRows('character_feature_rule'));
        self::assertSame($personal, $this->rulesFor('outlander-noa-63'));
    }

    public function testAliasReusesExistingManualDefinitionWithoutChangingIt(): void
    {
        $base = $this->addBackground('outlander-phb');
        $definition = $this->addExistingFeature($base, 'eternel-vagabond-existant');
        $this->addBackground('outlander-noa-63', $this->owner);
        $before = $this->rulesFor('outlander-phb');
        $result = $this->runImport(['--apply' => true]);
        self::assertSame(0, $result->getStatusCode(), $result->getDisplay());
        self::assertSame(1, $this->countRows('character_feature_definition'));
        self::assertSame(2, $this->countRows('character_feature_rule'));
        self::assertSame($before, $this->rulesFor('outlander-phb'));
        self::assertSame($definition->getId(), (int) $this->rulesFor('outlander-noa-63')[0]['feature_definition_id']);
    }

    public function testCollisionRejectsWholeImport(): void
    {
        $this->addBackground('acolyte-phb');
        $this->addBackground('outlander-phb');
        $this->em->persist(new CharacterFeatureDefinition('background-aptitude-outlander-phb', 'Autre définition'));
        $this->em->flush();
        $result = $this->runImport(['--apply' => true]);
        self::assertSame(1, $result->getStatusCode(), $result->getDisplay());
        self::assertStringContainsString('Collision de définition', $result->getDisplay());
        self::assertSame(1, $this->countRows('character_feature_definition'));
        self::assertSame(0, $this->countRows('character_feature_rule'));
    }

    public function testCustomBackgroundAndAmbiguousSourceAreNotChanged(): void
    {
        $this->addBackground('vagabond-des-brumes', $this->owner);
        $base = $this->addBackground('outlander-phb');
        $this->addExistingFeature($base, 'first-ability');
        $this->addExistingFeature($base, 'second-ability');
        $this->addBackground('outlander-noa-63', $this->owner);
        $result = $this->runImport(['--apply' => true]);
        self::assertSame(0, $result->getStatusCode(), $result->getDisplay());
        self::assertStringContainsString('aptitude source absente ou ambiguë', $result->getDisplay());
        self::assertSame([], $this->rulesFor('outlander-noa-63'));
        self::assertSame([], $this->rulesFor('vagabond-des-brumes'));
        self::assertSame(2, $this->countRows('character_feature_definition'));
        self::assertSame(2, $this->countRows('character_feature_rule'));
    }

    public function testInvalidCatalogueAndContradictoryOptionsDoNotWrite(): void
    {
        $this->addBackground('acolyte-phb');
        $catalogue = $this->catalogue();
        $catalogue['entries'][] = $catalogue['entries'][0];
        $path = tempnam(sys_get_temp_dir(), 'background-import-');
        self::assertNotFalse($path);
        try {
            file_put_contents($path, json_encode($catalogue, JSON_THROW_ON_ERROR));
            $invalid = $this->runImport(['--file' => $path, '--apply' => true]);
            self::assertSame(1, $invalid->getStatusCode());
            self::assertStringContainsString('Historique répété', $invalid->getDisplay());
            $contradictory = $this->runImport(['--apply' => true, '--dry-run' => true]);
            self::assertSame(2, $contradictory->getStatusCode());
            self::assertSame(0, $this->countRows('character_feature_definition'));
            self::assertSame(0, $this->countRows('character_feature_rule'));
        } finally {
            unlink($path);
        }
    }
}
