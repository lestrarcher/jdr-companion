<?php
declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Campaign, Character, CharacterClass, CharacterClassLevel, CharacterFeatureDefinition, CharacterFeatureRule, User};
use App\Service\{CharacterFeatureResolver, CharacterRollModifierCollector};
use PHPUnit\Framework\TestCase;

final class JackOfAllTradesTest extends TestCase
{
    public function testClassEligibilityAndGlobalProficiencyWithoutWritingDevelopmentCharacters(): void
    {
        $kernel = new \App\Kernel('test', true);
        $kernel->boot();
        $em = $kernel->getContainer()->get('test.service_container')->get('doctrine')->getManager();
        $db = $em->getConnection();
        $db->beginTransaction();
        try {
            foreach ((new \Doctrine\ORM\Tools\SchemaTool($em))->getCreateSchemaSql($em->getMetadataFactory()->getAllMetadata()) as $sql) {
                $db->executeStatement(preg_replace(['/^CREATE TABLE /', '/^CREATE SEQUENCE /'], ['CREATE TEMP TABLE ', 'CREATE TEMP SEQUENCE '], $sql));
            }
            self::assertSame('t', $db->fetchOne("SELECT relpersistence FROM pg_class WHERE oid=to_regclass('character_feature_rule')"));
            $owner = (new User())->setEmail('jack-test@example.test')->setPassword('unused');
            $bard = new CharacterClass('bard', 'Barde', 8, 3);
            $other = new CharacterClass('fighter', 'Guerrier', 10, 3);
            $feature = new CharacterFeatureDefinition('jack-of-all-trades', 'Touche-à-tout');
            $rule = CharacterFeatureRule::forClass($feature, $bard, 2);
            foreach ([$owner, $bard, $other, $feature, $rule] as $entity) $em->persist($entity);
            $em->flush();
            $resolver = new CharacterFeatureResolver($em->getRepository(CharacterFeatureRule::class), $em);
            foreach ([[1, 0, 0], [1, 8, 0], [2, 0, 1], [5, 0, 1], [9, 0, 2], [13, 0, 2], [17, 0, 3], [2, 7, 2]] as [$bardLevels, $otherLevels, $expected]) {
                $character = new Character(new Campaign($owner, 'test', 'Test'), 'test', 'Test', Character::TYPE_PLAYER);
                for ($i = 1; $i <= $bardLevels + $otherLevels; ++$i) {
                    $character->addClassLevel(new CharacterClassLevel($character, $i <= $bardLevels ? $bard : $other, $i));
                }
                $rows = CharacterRollModifierCollector::fromFeatures($resolver->resolve($character), [], $character->getProficiencyBonus());
                self::assertCount($expected === 0 ? 0 : 7, $rows);
                foreach ($rows as $row) {
                    self::assertSame($expected, $row['value']);
                    self::assertTrue($row['proficiencyContribution']);
                    self::assertSame('ability-check-bonus', $row['type']);
                    self::assertSame('Touche-à-tout', $row['source']);
                }
            }
        } finally {
            $db->rollBack();
            $em->close();
            $kernel->shutdown();
        }
    }
}
