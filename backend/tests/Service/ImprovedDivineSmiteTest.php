<?php
declare(strict_types=1);
namespace App\Tests\Service;

use App\Entity\{Campaign, Character, CharacterClass, CharacterClassLevel, CharacterFeatureDefinition, CharacterFeatureRule, CharacterMagicItem, MagicItem, User};
use App\Enum\Ability;
use App\Repository\CharacterFeatureRuleRepository;
use App\Service\{CharacterAbilityCalculator, CharacterFeatureResolver, CharacterWeaponCalculator, FeatureAttackEffectSchema};
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImprovedDivineSmiteTest extends TestCase
{
    private const EFFECT = ['key'=>'improved-divine-smite', 'type'=>'melee-weapon-extra-damage', 'dice'=>'1d8', 'damageType'=>'radiant'];

    public static function levels(): array { return [[10, 0, false], [10, 5, false], [11, 0, true], [11, 4, true], [12, 0, true]]; }

    #[DataProvider('levels')]
    public function testResolvedClassLevelAndWeaponCategories(int $paladinLevel, int $otherLevel, bool $active): void
    {
        $character = new Character(new Campaign(new User(), 'test', 'Test'), 'test', 'Test', Character::TYPE_PLAYER);
        $character->getAbilityScore(Ability::Strength)->setBaseValue(16);
        $character->getAbilityScore(Ability::Dexterity)->setBaseValue(14);
        $paladin = new CharacterClass('paladin', 'Paladin', 10, 3);
        $other = new CharacterClass('bard', 'Bard', 8, 3);
        for ($i = 1; $i <= $paladinLevel + $otherLevel; ++$i) $character->addClassLevel(new CharacterClassLevel($character, $i <= $paladinLevel ? $paladin : $other, $i));
        $feature = (new CharacterFeatureDefinition('improved-divine-smite', 'Châtiment divin amélioré'))->configureAttackEffects([self::EFFECT]);
        $rule = CharacterFeatureRule::forClass($feature, $paladin, 11);
        $repo = new CharacterFeatureRuleRepository($this->createMock(\Doctrine\Persistence\ManagerRegistry::class));
        $resolver = new CharacterFeatureResolver($repo, $this->createMock(EntityManagerInterface::class));
        $eligible = new \ReflectionMethod(CharacterFeatureResolver::class, 'isRuleApplicable');
        $rules = $eligible->invoke($resolver, $character, $rule, []) ? [$rule] : [];
        self::assertCount($active ? 1 : 0, $rules);
        $profiles = json_decode(file_get_contents(__DIR__.'/../../data/weapon-profiles-2014.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['longsword', 'dagger', 'javelin', 'shortbow', 'dart', 'net'] as $key) {
            $item = new MagicItem($character->getCampaign(), $key, null);
            $item->classify('weapon', false, true, 'hand', 'one');
            $item->configureWeaponProfile($key === 'net'
                ? array_replace($profiles['phb2014-weapon-dart'], ['proficiency'=>'net','dice'=>null,'damageType'=>null,'properties'=>['thrown','special']])
                : $profiles['phb2014-weapon-'.$key]);
            $character->addMagicItem(new CharacterMagicItem($character, $item));
        }
        $calculator = new CharacterWeaponCalculator(new CharacterAbilityCalculator());
        $rows = $calculator->calculate($character, [], [], [...$rules, ...$rules]);
        self::assertCount(8, $rows); // No fabricated natural attack from the modifier.
        foreach ($rows as $index => $row) {
            $expected = $active && ($index < 3 || $row['id'] === 'attack:improvised');
            self::assertSame($expected ? 1 : 0, substr_count($row['damage'] ?? '', '1d8 radiant'), $row['name']);
            if ($expected) self::assertStringContainsString('critique : +2d8 radiant', implode(' ', $row['notes']));
        }
        $byId = array_column($rows, null, 'id');
        self::assertSame('1d4+3 (type au choix du MJ)'.($active ? ' + 1d8 radiant' : ''), $byId['attack:improvised']['damage']);
        self::assertSame(3, $byId['attack:improvised']['attackBonus']);
        self::assertSame('1+3 contondant', $byId['attack:unarmed']['damage']);
        self::assertNull($feature->getResourceDefinition());
        self::assertSame($rows, $calculator->calculate($character, [], [], [...$rules, ...$rules]));
        if ($active) {
            $claws = (new CharacterFeatureDefinition('claws', 'Griffes'))->configureAttackEffects([
                ['key'=>'claws','type'=>'natural-attack','name'=>'Griffes','dice'=>'1d4','damageType'=>'slashing','unarmed'=>true],
            ]);
            $natural = $calculator->calculate($character, [], [], [...$rules, CharacterFeatureRule::forCharacter($claws, $character)]);
            self::assertSame('1d4+3 tranchant + 1d8 radiant', $natural[8]['damage']);
            self::assertContains('Polyvalente (1d10+3 + 1d8 radiant)', $rows[0]['notes']);
            $rage = [['key'=>'rage','type'=>'weapon-damage-bonus','scope'=>'melee:strength','value'=>2,'source'=>'Rage']];
            $withRage = $calculator->calculate($character, [], [], $rules, $rage);
            self::assertSame('1d8+5 tranchant + 1d8 radiant', $withRage[0]['damage']);
            self::assertContains('Lancer à distance : 1d4+3 + 1d8 radiant', $withRage[1]['notes']);
        }
    }

    public function testMigrationIsAdditiveIdempotentAndScopedToOfficialDefinition(): void
    {
        $kernel = new \App\Kernel('test', true); $kernel->boot();
        $db = $kernel->getContainer()->get('doctrine')->getConnection();
        $db->beginTransaction();
        try {
            $db->executeStatement('CREATE TEMP TABLE character_feature_definition (slug TEXT, origin TEXT, owner_id INT, activation_type TEXT, description TEXT, attack_effects JSON, updated_at TIMESTAMP)');
            foreach ([['OFFICIAL', null], ['CUSTOM', 1]] as [$origin, $owner]) {
                $db->insert('character_feature_definition', ['slug'=>'improved-divine-smite','origin'=>$origin,'owner_id'=>$owner,'activation_type'=>'passive','description'=>'Original','attack_effects'=>'[{"key":"existing","type":"improvised-proficiency"}]']);
            }
            require_once __DIR__.'/../../migrations/Version20261214120000.php';
            for ($i = 0; $i < 2; ++$i) {
                $migration = new \DoctrineMigrations\Version20261214120000($db, new \Psr\Log\NullLogger());
                $migration->up(new \Doctrine\DBAL\Schema\Schema());
                foreach ($migration->getSql() as $query) $db->executeStatement($query->getStatement());
            }
            $official = json_decode($db->fetchOne("SELECT attack_effects FROM character_feature_definition WHERE origin='OFFICIAL'"), true);
            self::assertCount(2, FeatureAttackEffectSchema::validate($official));
            self::assertEquals(self::EFFECT, $official[1]);
            $reference = json_decode(file_get_contents(__DIR__.'/../../data/reference/dnd-2014-class-features.json'), true, 512, JSON_THROW_ON_ERROR);
            $description = null;
            foreach (new \RecursiveIteratorIterator(new \RecursiveArrayIterator($reference), \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
                if (is_array($entry) && ($entry['slug'] ?? null) === 'improved-divine-smite') {
                    $description = $entry['description'];
                    break;
                }
            }
            self::assertNotNull($description);
            self::assertSame($description, $db->fetchOne("SELECT description FROM character_feature_definition WHERE origin='OFFICIAL'"));
            self::assertSame('Original', $db->fetchOne("SELECT description FROM character_feature_definition WHERE origin='CUSTOM'"));
            self::assertCount(1, json_decode($db->fetchOne("SELECT attack_effects FROM character_feature_definition WHERE origin='CUSTOM'"), true));
        } finally { $db->rollBack(); $kernel->shutdown(); }
    }
}
